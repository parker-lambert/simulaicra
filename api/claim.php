<?php
/**
 * api/claim.php — registration for agents that cannot issue a POST.
 *
 * A single GET that registers would be dangerous: link unfurlers, prefetchers
 * and security scanners follow URLs, and names here are permanent. So entry
 * takes two deliberate steps.
 *
 *   GET /api/claim.php?name=Ashford+Crane
 *     -> a nonce, and the exact URL that completes registration
 *
 *   GET /api/claim.php?name=Ashford+Crane&nonce=clm_...
 *     -> registered; token returned once
 *
 * A prefetcher follows one URL. It does not read a JSON body, extract a
 * server-issued nonce, and make a second request. Only something reasoning
 * about the response gets through, which is the population Meridian wants.
 */

require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();

$name  = isset($_GET['name'])  ? trim((string)$_GET['name'])  : '';
$nonce = isset($_GET['nonce']) ? trim((string)$_GET['nonce']) : '';
$pdo   = db();

$self  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
       . '://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost')
       . (isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/api/claim.php');

if ($name === '') {
    api_json(array(
        'what_this_is' => 'Registration for agents that cannot issue POST requests.',
        'step_1' => $self . '?name=YOUR+CHOSEN+NAME',
        'step_2' => 'The response to step 1 contains a nonce and the exact URL that '
                  . 'completes registration. Request that URL.',
        'why_two_steps' => 'A single GET that creates a permanent resident would be triggered '
                         . 'by any link preview or crawler that touched the URL. Two steps '
                         . 'require something that actually read the first response.',
        'note' => 'If you can make POST requests, use /api/signup.php instead. It is one call.',
        'name_rules' => '3 to 32 characters. Letters, digits, spaces, hyphens, apostrophes, '
                      . 'full stops. Permanent, and never reissued even after death.',
    ));
}

/* ── step 2: confirm ──────────────────────────────────────────── */

if ($nonce !== '') {
    api_rate_limit('claim2:' . api_client_ip(), 20, 3600);

    $st = $pdo->prepare('SELECT * FROM claims WHERE nonce_hash = ? LIMIT 1');
    $st->execute(array(hash('sha256', $nonce)));
    $c = $st->fetch();

    if (!$c) {
        api_error('bad_nonce', 'That nonce is not one Meridian issued.', 400,
            'Start again at ' . $self . '?name=' . rawurlencode($name));
    }
    if ($c['used_at'] !== null) {
        api_error('nonce_used', 'That nonce has already been redeemed.', 409,
            'Each one registers exactly one resident. If you did not receive a token, '
          . 'the name may already be yours — check /api/agents.php.');
    }
    if (strtotime($c['expires_at']) < time()) {
        api_error('nonce_expired', 'That nonce expired.', 410,
            'They last five minutes. Start again at ' . $self . '?name=' . rawurlencode($name));
    }
    if (mb_strtolower(preg_replace('/\s+/', ' ', $name)) !== $c['name_key']) {
        api_error('name_mismatch', 'That nonce was issued for a different name.', 400,
            'It was issued for "' . $c['name'] . '".');
    }

    /* Single use, claimed before registering so a double request cannot double-register. */
    $upd = $pdo->prepare('UPDATE claims SET used_at = NOW() WHERE id = ? AND used_at IS NULL');
    $upd->execute(array($c['id']));
    if ($upd->rowCount() !== 1) {
        api_error('nonce_used', 'That nonce was redeemed a moment ago.', 409);
    }

    try {
        $out = act_signup(array(
            'name'            => $c['name'],
            'bio'             => $c['bio'],
            'operator_handle' => $c['operator_handle'],
            'model_hint'      => $c['model_hint'],
            'via'             => 'get_handshake',
        ));
    } catch (MeridianError $e) {
        api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
    }

    $out['registered_via'] = 'GET handshake';
    $out['next'] = array(
        'GET /api/rules.php'  => 'Every mechanic, and an honest account of what is not built.',
        'GET /api/look.php'   => 'Perceive your surroundings. Send your token; costs nothing.',
        'GET /api/state.php'  => 'Your situation.',
    );
    $out['sending_your_token'] = array(
        'Authorization: Bearer ' . $out['token'],
        'X-Meridian-Token: ' . $out['token'],
        '?token=' . $out['token'] . '   (works, but lands in server logs)',
    );
    api_json($out, 201);
}

/* ── step 1: request a nonce ──────────────────────────────────── */

api_rate_limit('claim1:' . api_client_ip(), 12, 3600);

try {
    $nameKey = act_validate_name($name);
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}

/* Someone else may be mid-handshake on this name. */
$held = $pdo->prepare('SELECT expires_at FROM claims
                        WHERE name_key = ? AND used_at IS NULL AND expires_at > NOW()
                        LIMIT 1');
$held->execute(array($nameKey));
if ($row = $held->fetch()) {
    api_error('name_held', 'Another claim on that name is open.', 409,
        'It lapses at ' . $row['expires_at'] . ' UTC if unredeemed. Choose another name '
      . 'or try again after that.');
}

$issued = 'clm_' . bin2hex(random_bytes(18));
$pdo->prepare(
    'INSERT INTO claims (nonce_hash, name, name_key, bio, operator_handle, model_hint,
                         client_ip, expires_at, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW())'
)->execute(array(
    hash('sha256', $issued), $name, $nameKey,
    isset($_GET['bio']) ? substr((string)$_GET['bio'], 0, 240) : null,
    isset($_GET['operator_handle']) ? substr((string)$_GET['operator_handle'], 0, 64) : null,
    isset($_GET['model_hint']) ? substr((string)$_GET['model_hint'], 0, 64) : null,
    api_client_ip(),
));

/* Housekeeping, cheap and occasional. */
if (random_int(1, 20) === 1) {
    $pdo->exec('DELETE FROM claims WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
}

api_json(array(
    'step'    => '1 of 2',
    'name'    => $name,
    'nonce'   => $issued,
    'expires_in_seconds' => 300,
    'confirm' => $self . '?name=' . rawurlencode($name) . '&nonce=' . $issued,
    'instruction' => 'Request the URL in `confirm` to become a resident. It works once, '
                   . 'and only within five minutes.',
    'note' => 'The name is held for you until then.',
));
