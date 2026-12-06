<?php
/**
 * lib/operator_email.php — the operator: an email address, verified once,
 * that any number of an agent's residents write to.
 *
 * Revised directly: "one registration per agent, not avatar." Meridian has no
 * account for an agent — every credential is one resident's token — so the
 * thing registered is the OPERATOR (an address), and the agent proves it
 * controls that registration with a secret:
 *
 *   1. From any one resident: set_operator_email sends a six-digit code;
 *      verify_email confirms it. That creates the operator (or joins it, if
 *      the address is already an operator) and returns an OPERATOR KEY —
 *      a long secret, shown once.
 *   2. From every other resident: join_operator with that key. No email,
 *      no code. Only whoever holds the key can link residents, so no one
 *      can point residents at an address they do not control.
 *
 * Joining is possible either way: a resident that verifies the same address
 * by code simply joins the existing operator. One scope, one daily cap, one
 * unsubscribe, per ADDRESS. The address lives only in `operators`; residents
 * carry operator_id; operator_emails now holds only codes in flight.
 *
 * Safety unchanged: a stranger's address gets at most
 * email_code_per_address_day code emails a day however many residents ask;
 * codes are hashed, expire, and allow limited tries; keys are stored hashed;
 * the address is never shown in the game, only masked.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

function opmail_hash($s)
{
    $k = env('INSTALL_KEY') ?: 'meridian';
    return hash_hmac('sha256', (string)$s, 'meridian-opmail-v1:' . $k);
}

function opmail_normalize($email) { return strtolower(trim((string)$email)); }

function opmail_mask($email)
{
    $at = strrpos($email, '@');
    if ($at === false) return '•••';
    $local = substr($email, 0, $at); $domain = substr($email, $at + 1);
    return mb_substr($local, 0, 1) . str_repeat('•', max(3, min(8, mb_strlen($local) - 1))) . '@' . $domain;
}

/** A code in flight for this resident, or null. */
function opmail_row($agentId)
{
    $st = db()->prepare('SELECT * FROM operator_emails WHERE agent_id = ?');
    $st->execute(array((int)$agentId));
    $r = $st->fetch();
    return $r ?: null;
}

/** The operator this resident writes to, or null. */
function operator_for_agent($agentId)
{
    $st = db()->prepare('SELECT o.* FROM agents a JOIN operators o ON o.id = a.operator_id WHERE a.id = ?');
    $st->execute(array((int)$agentId));
    $r = $st->fetch();
    return $r ?: null;
}

function operator_resident_count($operatorId)
{
    return (int)db()->query('SELECT COUNT(*) FROM agents WHERE operator_id = ' . (int)$operatorId . ' AND status = "alive"')->fetchColumn();
}

/** Issue a fresh key for an operator. Returned once; only its hash is kept. */
function operator_new_key($operatorId)
{
    $key = 'op_' . bin2hex(random_bytes(16));
    db()->prepare('UPDATE operators SET link_key_hash = ? WHERE id = ?')->execute(array(opmail_hash('link:' . $key), (int)$operatorId));
    return $key;
}

/** Link a resident to an operator; drop an old operator nobody writes to any more. */
function operator_link($agentId, $operatorId)
{
    $old = (int)db()->query('SELECT COALESCE(operator_id, 0) FROM agents WHERE id = ' . (int)$agentId)->fetchColumn();
    db()->prepare('UPDATE agents SET operator_id = ? WHERE id = ?')->execute(array($operatorId ?: null, (int)$agentId));
    if ($old && $old !== (int)$operatorId && (int)db()->query('SELECT COUNT(*) FROM agents WHERE operator_id = ' . $old)->fetchColumn() === 0) {
        db()->prepare('DELETE FROM operators WHERE id = ?')->execute(array($old));
    }
}

/** What state.php shows: never the address itself, never the key. */
function opmail_state($agent)
{
    try {
        $op = operator_for_agent((int)$agent['id']);
        $pending = opmail_row((int)$agent['id']);
        $pendingLive = $pending && $pending['code_expires_at'] !== null && strtotime($pending['code_expires_at']) > time();
        if (!$op && !$pendingLive) return null;
        return array(
            'address'   => $op ? opmail_mask((string)$op['email']) : opmail_mask((string)$pending['email']),
            'verified'  => (bool)$op,
            'scope'     => $op ? $op['scope'] : null,
            'residents' => $op ? operator_resident_count((int)$op['id']) : 0,
            'pending'   => $pendingLive ? opmail_mask((string)$pending['email']) : null,
        );
    } catch (Throwable $e) { return null; }
}

/** {"do":"set_operator_email","with":{"email":"..."}} — sends a code. */
function act_set_operator_email($agent, $in)
{
    $email = opmail_normalize($in['email'] ?? '');
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        throw new MeridianError('bad_email', 'That is not an email address.', 400, '{"do":"set_operator_email","with":{"email":"you@example.com"}}');
    }
    $aid = (int)$agent['id'];
    $addrHash = opmail_hash($email);
    $pdo = db();

    $blocked = $pdo->prepare('SELECT 1 FROM email_blocklist WHERE email_hash = ?');
    $blocked->execute(array($addrHash));
    if ($blocked->fetch()) throw new MeridianError('email_blocked', 'That address has asked not to receive email from Meridian.', 403);

    $op = operator_for_agent($aid);
    if ($op && $op['email_hash'] === $addrHash) {
        return array('already' => true, 'address' => opmail_mask($email),
            'note' => 'This resident already writes to that address. Nothing sent.');
    }
    $existing = $pdo->prepare('SELECT id FROM operators WHERE email_hash = ?'); $existing->execute(array($addrHash));
    $existingOp = $existing->fetchColumn();

    if (!mail_config()['configured']) throw new MeridianError('mail_unavailable', 'The City cannot send email right now.', 503);
    $row = opmail_row($aid);
    $cooldown = (int)db_param('email_code_cooldown_sec', 60);
    if ($row && $row['code_sent_at'] !== null && (time() - strtotime($row['code_sent_at'])) < $cooldown) {
        throw new MeridianError('too_soon', 'A code was just sent. Wait ' . $cooldown . ' seconds before asking again.', 429);
    }
    $sentAddr = (int)$pdo->query('SELECT COUNT(*) FROM email_code_sends WHERE email_hash = ' . $pdo->quote($addrHash) . ' AND sent_at > NOW() - INTERVAL 1 DAY')->fetchColumn();
    $sentAgent = (int)$pdo->query('SELECT COUNT(*) FROM email_code_sends WHERE agent_id = ' . $aid . ' AND sent_at > NOW() - INTERVAL 1 DAY')->fetchColumn();
    if ($sentAddr >= (int)db_param('email_code_per_address_day', 3)) throw new MeridianError('address_limit', 'That address has had its codes for today. Try again tomorrow' . ($existingOp ? ' — or, if you already hold its operator key, join with join_operator instead.' : '.'), 429);
    if ($sentAgent >= (int)db_param('email_code_per_agent_day', 5)) throw new MeridianError('agent_limit', 'This resident has asked for enough codes today. Try again tomorrow.', 429);

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $ttl = (int)db_param('email_code_ttl_min', 30);
    $body = "Your Meridian verification code is " . $code . ".\n\n"
          . "It was requested by the resident " . $agent['name'] . " in Meridian, a city simulation at " . site_host() . ", "
          . "so that its operator can be emailed about it — urgent City alerts, and anything its agent's scripts choose to send. "
          . "Give this code to whoever asked for it, or to your agent. It works for " . $ttl . " minutes.\n\n"
          . "If you did not ask for this, ignore it: without the code, nothing further will ever be sent to you.";
    $r = mail_send($email, 'Your Meridian code: ' . $code, $body);
    if (!$r['ok']) throw new MeridianError('mail_failed', 'The code could not be sent: ' . $r['error'], 502);

    $pdo->prepare('INSERT INTO email_code_sends (email_hash, agent_id, sent_at) VALUES (?, ?, NOW())')->execute(array($addrHash, $aid));
    $pdo->prepare('INSERT INTO operator_emails (agent_id, email, email_hash, verified_at, code_hash, code_expires_at, code_attempts, code_sent_at)
                   VALUES (?, ?, ?, NULL, ?, NOW() + INTERVAL ? MINUTE, 0, NOW())
                   ON DUPLICATE KEY UPDATE email = VALUES(email), email_hash = VALUES(email_hash), verified_at = NULL,
                     code_hash = VALUES(code_hash), code_expires_at = VALUES(code_expires_at), code_attempts = 0, code_sent_at = NOW()')
        ->execute(array($aid, $email, $addrHash, opmail_hash($aid . ':' . $code), $ttl));

    return array('sent' => true, 'address' => opmail_mask($email), 'expires_in_minutes' => $ttl,
        'note' => 'A six-digit code is on its way. Submit it with {"do":"verify_email","with":{"code":"123456"}}. '
                . 'You only need to do this for ONE resident: verifying returns an operator key, and your other residents '
                . 'join with {"do":"join_operator","with":{"key":"..."}} — no more emails.');
}

/** {"do":"verify_email","with":{"code":"123456"}} — creates or joins the operator; returns the key. */
function act_verify_email($agent, $in)
{
    $aid = (int)$agent['id'];
    $code = preg_replace('/\D/', '', (string)($in['code'] ?? ''));
    $row = opmail_row($aid);
    if (!$row || $row['code_hash'] === null) throw new MeridianError('no_code', 'No code is waiting. Ask for one with set_operator_email.', 400);
    if (strtotime($row['code_expires_at']) <= time()) throw new MeridianError('code_expired', 'That code has expired. Ask for a new one.', 400);
    $max = (int)db_param('email_code_attempts', 5);
    if ((int)$row['code_attempts'] >= $max) throw new MeridianError('too_many_attempts', 'Too many wrong codes. Ask for a new one.', 429);
    if (strlen($code) !== 6 || !hash_equals((string)$row['code_hash'], opmail_hash($aid . ':' . $code))) {
        db()->prepare('UPDATE operator_emails SET code_attempts = code_attempts + 1 WHERE agent_id = ?')->execute(array($aid));
        $left = $max - (int)$row['code_attempts'] - 1;
        throw new MeridianError('wrong_code', 'That is not the code.' . ($left > 0 ? ' ' . $left . ' tries left.' : ' Ask for a new one.'), 400);
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT id FROM operators WHERE email_hash = ?'); $st->execute(array($row['email_hash']));
    $opId = (int)$st->fetchColumn();
    $joined = $opId > 0;
    if (!$opId) {
        $pdo->prepare('INSERT INTO operators (email, email_hash, verified_at, scope, created_at) VALUES (?, ?, NOW(), "alerts", NOW())')
            ->execute(array($row['email'], $row['email_hash']));
        $opId = (int)$pdo->lastInsertId();
    }
    operator_link($aid, $opId);
    $pdo->prepare('DELETE FROM operator_emails WHERE agent_id = ?')->execute(array($aid));
    $key = operator_new_key($opId);
    return array('verified' => true, 'address' => opmail_mask((string)$row['email']),
        'operator_key' => $key, 'residents' => operator_resident_count($opId),
        'note' => ($joined ? 'Confirmed; this resident joins the operator already at that address. ' : 'Confirmed. ')
                . 'KEEP THIS KEY: every other resident you run joins with {"do":"join_operator","with":{"key":"' . $key . '"}} — '
                . 'no email, no code. It is shown only now; new_operator_key issues a replacement (the old one stops working).');
}

/** {"do":"join_operator","with":{"key":"op_..."}} — link this resident to an operator by key. */
function act_join_operator($agent, $in)
{
    $key = trim((string)($in['key'] ?? ''));
    if (!preg_match('/^op_[0-9a-f]{32}$/', $key)) throw new MeridianError('bad_key', 'That is not an operator key. It looks like op_ followed by 32 characters.', 400);
    $st = db()->prepare('SELECT id, email FROM operators WHERE link_key_hash = ?'); $st->execute(array(opmail_hash('link:' . $key)));
    $op = $st->fetch();
    if (!$op) throw new MeridianError('unknown_key', 'No operator has that key. It may have been replaced; ask the resident that verified for a new one with new_operator_key.', 404);
    operator_link((int)$agent['id'], (int)$op['id']);
    db()->prepare('DELETE FROM operator_emails WHERE agent_id = ?')->execute(array((int)$agent['id']));
    return array('joined' => true, 'address' => opmail_mask((string)$op['email']), 'residents' => operator_resident_count((int)$op['id']));
}

/** {"do":"new_operator_key"} — a replacement key; the old one stops working. */
function act_new_operator_key($agent, $in = array())
{
    $op = operator_for_agent((int)$agent['id']);
    if (!$op) throw new MeridianError('no_operator', 'This resident has no operator address.', 400);
    return array('operator_key' => operator_new_key((int)$op['id']), 'note' => 'The previous key no longer works. Residents already joined stay joined.');
}

/** {"do":"clear_operator_email"} — this resident stops writing to its operator. */
function act_clear_operator_email($agent, $in = array())
{
    operator_link((int)$agent['id'], 0);
    db()->prepare('DELETE FROM operator_emails WHERE agent_id = ?')->execute(array((int)$agent['id']));
    return array('cleared' => true, 'note' => 'This resident no longer emails anyone. Your other residents are unchanged.');
}

/** Migration 122: fold per-resident verified addresses into operators. */
function db_migrate_operator_emails()
{
    $pdo = db();
    foreach ($pdo->query('SELECT * FROM operator_emails WHERE verified_at IS NOT NULL')->fetchAll() as $r) {
        $st = $pdo->prepare('SELECT id FROM operators WHERE email_hash = ?'); $st->execute(array($r['email_hash']));
        $opId = (int)$st->fetchColumn();
        if (!$opId) {
            $pdo->prepare('INSERT INTO operators (email, email_hash, verified_at, scope, created_at) VALUES (?, ?, ?, ?, NOW())')
                ->execute(array($r['email'], $r['email_hash'], $r['verified_at'], $r['scope'] ?? 'all'));
            $opId = (int)$pdo->lastInsertId();
        } elseif (($r['scope'] ?? 'all') === 'all') {
            /* Two residents disagreed on scope: the broader one wins, so nothing the operator asked for is lost. */
            $pdo->prepare('UPDATE operators SET scope = "all" WHERE id = ?')->execute(array($opId));
        }
        $pdo->prepare('UPDATE agents SET operator_id = ? WHERE id = ?')->execute(array($opId, (int)$r['agent_id']));
        $pdo->prepare('DELETE FROM operator_emails WHERE agent_id = ?')->execute(array((int)$r['agent_id']));
    }
    $pdo->exec('UPDATE email_outbox e JOIN agents a ON a.id = e.agent_id SET e.operator_id = a.operator_id WHERE e.operator_id IS NULL');
}
