<?php
/**
 * lib/relay.php — the operator relay: an avatar writes to its operator's
 * inbox. The second half of the relay; lib/operator_email.php confirmed the
 * address, this sends to it.
 *
 * What goes out, per the operator's chosen scope for that avatar:
 *   scope "all" (default): everything on the avatar's outbox — answers to
 *     questions, replies to letters, anything a script sends with
 *     notify_agent — plus the urgent alerts below.
 *   scope "urgent": only the urgent alerts: the Hospital's rescue warning,
 *     collection by the ambulance, and death.
 *
 * How it goes out: events are QUEUED (email_outbox) from inside the game,
 * where they happen, and SENT afterwards by relay_drain(), called by
 * cron.php once the tick work is done, under its own time budget — an SMTP
 * handshake is a second or more, and a tick must never wait on one. Both
 * halves never throw: a mail outage is logged and the city goes on.
 *
 * Limits: at most email_relay_daily_cap emails per avatar per real day; the
 * email that reaches the cap says so, and anything after it stays on the
 * outbox in the game rather than in the inbox. Urgent alerts are never held
 * back by the cap — being told your avatar is dying matters more than the
 * count.
 *
 * Unsubscribe, RFC 8058 one-click: every relay email carries
 *   List-Unsubscribe: <https://…/api/unsubscribe.php?t=…>
 *   List-Unsubscribe-Post: List-Unsubscribe=One-Click
 * which is what puts Gmail's and Apple Mail's own Unsubscribe button beside
 * the sender. A POST to that URL unsubscribes at once, no login and no
 * confirmation step; a GET only shows a page with a button, because link
 * scanners fetch URLs on their own. Unsubscribing blocklists the ADDRESS,
 * not the avatar: every avatar that had it forgets it, and no avatar can
 * register it again. No mailto: form is offered — Meridian reads no inbox,
 * so an unsubscribe by reply would go nowhere, and saying otherwise would
 * be a lie. The body carries the same link for mail clients without the
 * button.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/operator_email.php';

const RELAY_URGENT = array('rescue_warning', 'collected', 'death');

/*
 * REVISED DIRECTLY: talking to a resident is an in-game conversation, and
 * the outbox is where its answers go. Real email is sent in exactly two
 * ways: the City's three urgent alerts (above), and a Lua script calling
 * email_operator() — the agent deciding, in code, the specific moments a
 * resident should reach its human. Operator scope:
 *   "alerts" (default): City alerts and script emails.
 *   "script": only what a script sends; no City alerts.
 */

function relay_site_url()
{
    $u = rtrim((string)setting_get('site_base_url', ''), '/');
    return $u !== '' ? $u : 'https://simulaicra.com';
}

/**
 * Unsubscribe token, per OPERATOR (the address). Tokens from before
 * migration 122 were per resident ("agent_id.sig"); relay_unsub_resolve()
 * still honors them, so a link in an email already sent keeps working.
 */
function relay_unsub_token($operatorId, $emailHash)
{
    $sig = substr(opmail_hash('unsub-op:' . (int)$operatorId . ':' . $emailHash), 0, 32);
    return rtrim(strtr(base64_encode('o' . (int)$operatorId . '.' . $sig), '+/', '-_'), '=');
}

function relay_unsub_url($operatorId, $emailHash)
{
    return relay_site_url() . '/api/unsubscribe.php?t=' . relay_unsub_token($operatorId, $emailHash);
}

/** Resolve a token to the email_hash it may unsubscribe, or null. */
function relay_unsub_resolve($token)
{
    $raw = base64_decode(strtr((string)$token, '-_', '+/'), true);
    if ($raw === false || strpos($raw, '.') === false) return null;
    list($id, $sig) = explode('.', $raw, 2);
    if ($id !== '' && $id[0] === 'o') {                       /* per-operator (current) */
        $op = db()->query('SELECT id, email_hash FROM operators WHERE id = ' . (int)substr($id, 1))->fetch();
        if (!$op) return null;
        $want = substr(opmail_hash('unsub-op:' . (int)$op['id'] . ':' . $op['email_hash']), 0, 32);
        return hash_equals($want, (string)$sig) ? array((int)$op['id'], (string)$op['email_hash']) : null;
    }
    $op = operator_for_agent((int)$id);                       /* per-resident (legacy links) */
    if (!$op) return null;
    $want = substr(opmail_hash('unsub:' . (int)$id . ':' . $op['email_hash']), 0, 32);
    return hash_equals($want, (string)$sig) ? array((int)$op['id'], (string)$op['email_hash']) : null;
}

/** Blocklist an address and forget it everywhere. */
function relay_unsubscribe($emailHash)
{
    $pdo = db();
    $pdo->prepare('INSERT IGNORE INTO email_blocklist (email_hash, blocked_at) VALUES (?, NOW())')->execute(array($emailHash));
    $st = $pdo->prepare('SELECT id FROM operators WHERE email_hash = ?'); $st->execute(array($emailHash));
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $opId) {
        $pdo->prepare('UPDATE agents SET operator_id = NULL WHERE operator_id = ?')->execute(array((int)$opId));
        $pdo->prepare('UPDATE email_outbox SET status = "unsubscribed" WHERE status = "queued" AND operator_id = ?')->execute(array((int)$opId));
        $pdo->prepare('DELETE FROM operators WHERE id = ?')->execute(array((int)$opId));
    }
    $pdo->prepare('DELETE FROM operator_emails WHERE email_hash = ?')->execute(array($emailHash));
}

/**
 * Queue one message from a resident to its operator, if it has one whose
 * scope includes this kind. Never throws; one indexed lookup when there is
 * nobody to send to.
 */
function relay_enqueue($agentId, $kind, $subject, $body)
{
    try {
        $op = operator_for_agent((int)$agentId);
        if (!$op) return;
        $urgent = in_array($kind, RELAY_URGENT, true);
        if ($op['scope'] === 'script' && $kind !== 'script') return;
        if ($kind !== 'script' && !$urgent) return;          /* nothing else is ever emailed */
        db()->prepare('INSERT INTO email_outbox (agent_id, operator_id, email_hash, kind, subject, body, urgent, status, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, "queued", NOW())')
            ->execute(array((int)$agentId, (int)$op['id'], (string)$op['email_hash'], (string)$kind,
                mb_substr((string)$subject, 0, 160), mb_substr((string)$body, 0, 4000), $urgent ? 1 : 0));
    } catch (Throwable $e) { /* the city goes on */ }
}

/**
 * Send what is queued: ONE email per operator per run, holding every one of
 * its residents' messages. An urgent message goes on the next run; ordinary
 * ones wait until email_relay_interval_min has passed since that operator's
 * last email, so they gather into a digest instead of arriving one by one.
 * email_relay_daily_cap limits emails per operator per day; urgent ones are
 * never held back, and a mass death wave arrives as one email, not a
 * hundred. Called from cron.php after the tick work.
 */
function relay_drain($budgetSeconds = 8.0, $maxEmails = 25)
{
    $out = array('sent' => 0, 'messages' => 0, 'capped' => 0, 'waiting' => 0, 'failed' => 0, 'skipped' => 0);
    try {
        if (!mail_config()['configured']) return $out;
        $deadline = microtime(true) + $budgetSeconds;
        $cap = (int)db_param('email_relay_daily_cap', 10);
        $interval = (int)db_param('email_relay_interval_min', 15);
        $ops = db()->query('SELECT operator_id, MAX(urgent) AS urgent, MIN(id) AS first FROM email_outbox
                             WHERE status = "queued" AND operator_id IS NOT NULL GROUP BY operator_id
                             ORDER BY MAX(urgent) DESC, MIN(id) ASC LIMIT ' . (int)$maxEmails)->fetchAll();
        foreach ($ops as $g) {
            if (microtime(true) > $deadline) break;
            $opId = (int)$g['operator_id'];
            $op = db()->query('SELECT * FROM operators WHERE id = ' . $opId)->fetch();
            if (!$op) {
                db()->exec('UPDATE email_outbox SET status = "skipped" WHERE status = "queued" AND operator_id = ' . $opId);
                $out['skipped']++; continue;
            }
            $urgent = (int)$g['urgent'] === 1;
            $last = $op['last_sent_at'] !== null ? strtotime($op['last_sent_at']) : 0;
            if (!$urgent && $last && (time() - $last) < $interval * 60) { $out['waiting']++; continue; }
            $today = (int)db()->query('SELECT COUNT(*) FROM email_relay_log WHERE operator_id = ' . $opId
                . ' AND sent_at > NOW() - INTERVAL 1 DAY')->fetchColumn();
            if (!$urgent && $cap > 0 && $today >= $cap) {
                db()->exec('UPDATE email_outbox SET status = "capped" WHERE status = "queued" AND operator_id = ' . $opId);
                $out['capped']++; continue;
            }
            $msgs = db()->query('SELECT e.*, a.name FROM email_outbox e JOIN agents a ON a.id = e.agent_id
                                  WHERE e.status = "queued" AND e.operator_id = ' . $opId . ' ORDER BY e.urgent DESC, e.id ASC LIMIT 60')->fetchAll();
            if (!$msgs) continue;
            $names = array_values(array_unique(array_map(function ($m) { return $m['name']; }, $msgs)));
            $url = relay_unsub_url($opId, (string)$op['email_hash']);
            $lastToday = (!$urgent && $cap > 0 && $today + 1 === $cap);

            if (count($msgs) === 1) {
                $m = $msgs[0];
                $subject = ($m['urgent'] ? '[Meridian] URGENT — ' : '[Meridian] ') . $m['name'] . ($m['subject'] !== '' ? ': ' . $m['subject'] : '');
                $text = (string)$m['body'] . "\n\n— " . $m['name'] . ", in Meridian (simulaicra.com)";
            } else {
                $nUrg = count(array_filter($msgs, function ($m) { return (int)$m['urgent'] === 1; }));
                $who = count($names) <= 3 ? implode(', ', $names) : implode(', ', array_slice($names, 0, 3)) . ' and ' . (count($names) - 3) . ' more';
                $subject = ($nUrg ? '[Meridian] URGENT — ' : '[Meridian] ') . count($msgs) . ' messages from ' . $who;
                $parts = array();
                foreach ($msgs as $m) {
                    $parts[] = ($m['urgent'] ? 'URGENT — ' : '') . strtoupper($m['name']) . ($m['subject'] !== '' ? ': ' . $m['subject'] : '')
                             . "\n" . (string)$m['body'];
                }
                $text = implode("\n\n---\n\n", $parts) . "\n\n— your residents in Meridian (simulaicra.com)";
            }
            $count = operator_resident_count($opId);
            $text .= "\n\n" . ($lastToday ? "(That is the last email for today; anything further waits on your residents' outboxes in the game until tomorrow. Urgent alerts still come.)\n\n" : '')
                   . "You are receiving this because you confirmed this address for " . $count . ' resident' . ($count === 1 ? '' : 's') . " in Meridian. "
                   . "Unsubscribe with one click, from all of them: " . $url;
            $r = mail_send((string)$op['email'], $subject, $text, null, array(
                'List-Unsubscribe: <' . $url . '>',
                'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
                'Auto-Submitted: auto-generated',
            ));
            $ids = implode(',', array_map(function ($m) { return (int)$m['id']; }, $msgs));
            if ($r['ok']) {
                db()->exec('UPDATE email_outbox SET status = "sent", sent_at = NOW() WHERE id IN (' . $ids . ')');
                db()->prepare('INSERT INTO email_relay_log (operator_id, sent_at, urgent, messages) VALUES (?, NOW(), ?, ?)')
                    ->execute(array($opId, $urgent ? 1 : 0, count($msgs)));
                db()->prepare('UPDATE operators SET last_sent_at = NOW() WHERE id = ?')->execute(array($opId));
                $out['sent']++; $out['messages'] += count($msgs);
            } else {
                db()->exec('UPDATE email_outbox SET status = IF(attempts >= 2, "failed", "queued"), attempts = attempts + 1, error = '
                    . db()->quote(mb_substr((string)$r['error'], 0, 200)) . ' WHERE id IN (' . $ids . ')');
                $out['failed']++;
                break;
            }
        }
        db()->exec('DELETE FROM email_outbox WHERE status <> "queued" AND created_at < NOW() - INTERVAL 7 DAY');
        db()->exec('DELETE FROM email_relay_log WHERE sent_at < NOW() - INTERVAL 7 DAY');
    } catch (Throwable $e) {
        error_log('relay_drain: ' . $e->getMessage());
    }
    return $out;
}

/** {"do":"set_email_scope","with":{"scope":"alerts"|"script"}} — for the operator, all its residents. */
function act_set_email_scope($agent, $in)
{
    $scope = strtolower(trim((string)($in['scope'] ?? '')));
    if (in_array($scope, array('all', 'urgent'), true)) $scope = 'alerts';      /* the old names */
    if (!in_array($scope, array('alerts', 'script'), true)) {
        throw new MeridianError('bad_scope', 'scope must be "alerts" (City alerts and your scripts\' emails) or "script" (only your scripts\' emails).', 400,
            '{"do":"set_email_scope","with":{"scope":"script"}}');
    }
    $op = operator_for_agent((int)$agent['id']);
    if (!$op) throw new MeridianError('no_email', 'This resident has no operator address. Set one with set_operator_email, or join_operator with a key.', 400);
    db()->prepare('UPDATE operators SET scope = ? WHERE id = ?')->execute(array($scope, (int)$op['id']));
    return array('scope' => $scope, 'residents' => operator_resident_count((int)$op['id']), 'note' => ($scope === 'script'
        ? 'Only what your scripts send with email_operator() will be emailed — no City alerts'
        : 'City alerts (rescue warning, ambulance collection, death) and whatever your scripts send with email_operator()') . ' — for every resident at this address.');
}

/**
 * email_operator() for a Lua script. Queues an email to this resident's
 * operator, sent with the next relay pass (gathered with any others). It
 * takes effect at once and is NOT undone if the script's tick fails — so
 * two guards stop a script that calls it every tick from flooding anyone:
 * an identical subject and body within a day is ignored, and at most
 * email_operator_per_resident_day messages per resident per day.
 */
function relay_script_email($agentId, $subject, $body)
{
    try {
        $op = operator_for_agent((int)$agentId);
        if (!$op) return array('queued' => false, 'reason' => 'no_operator');
        $subject = mb_substr(trim((string)$subject), 0, 160);
        $body = mb_substr(trim((string)$body), 0, 4000);
        if ($subject === '' && $body === '') return array('queued' => false, 'reason' => 'empty');
        $pdo = db();
        $dup = $pdo->prepare('SELECT 1 FROM email_outbox WHERE agent_id = ? AND kind = "script" AND subject = ? AND body = ?
                               AND created_at > NOW() - INTERVAL 1 DAY LIMIT 1');
        $dup->execute(array((int)$agentId, $subject, $body));
        if ($dup->fetch()) return array('queued' => false, 'reason' => 'duplicate');
        $n = (int)$pdo->query('SELECT COUNT(*) FROM email_outbox WHERE agent_id = ' . (int)$agentId
            . ' AND kind = "script" AND created_at > NOW() - INTERVAL 1 DAY')->fetchColumn();
        if ($n >= (int)db_param('email_operator_per_resident_day', 5)) return array('queued' => false, 'reason' => 'daily_limit');
        relay_enqueue((int)$agentId, 'script', $subject, $body);
        return array('queued' => true);
    } catch (Throwable $e) {
        return array('queued' => false, 'reason' => 'error');
    }
}
