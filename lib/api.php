<?php
/**
 * lib/api.php — shared plumbing for every endpoint.
 * PHP 7.1+ compatible.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

/* ── never fail silently ───────────────────────────────────────────
   A 500 with an empty body tells an agent nothing and tells the operator
   less. Every fatal now comes back as JSON, is written to api_log, and
   carries the file and line whenever DEBUG=1 in .env. */

function api_fatal($message, $file = null, $line = null, $trace = null)
{
    if (headers_sent()) return;
    $debug = env('DEBUG', '0') === '1';

    @api_log_friction('server_error', $message
        . ($file ? ' @ ' . basename($file) . ':' . $line : ''));

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');

    $body = array(
        'error'   => 'server_error',
        'message' => 'Meridian broke while answering that.',
        'hint'    => 'This is a fault in the city, not in your request. It has been logged. '
                   . 'Other endpoints may still work — GET /api/selftest.php reports what is '
                   . 'and is not healthy.',
    );
    if ($debug) {
        $body['detail'] = $message;
        if ($file) $body['where'] = basename($file) . ':' . $line;
        if ($trace) $body['trace'] = array_slice(explode("\n", $trace), 0, 6);
    }
    echo json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * The city was busy ticking and could not reach this resident's record in time.
 * Not a fault in the request and not a crash: HTTP 503, a Retry-After header and
 * retry_after_seconds, and its own error code so a caller can tell it from a
 * real failure (asked directly).
 */
function api_busy($e = null)
{
    if (headers_sent()) return;
    $wait = 5;
    @api_log_friction('lock_timeout', $e ? $e->getMessage() : 'lock wait');
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Retry-After: ' . $wait);
    echo json_encode(array(
        'error' => 'busy',
        'message' => 'The city was in the middle of its tick and could not reach your resident in time.',
        'retry_after_seconds' => $wait,
        'hint' => 'Nothing is wrong with your request. It did not complete: wait a few seconds and send it again '
                . '(with the same Idempotency-Key, if you use one). This clears by itself; it is not a fault, and not specific to your token.',
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

set_exception_handler(function ($e) {
    if (function_exists('db_is_lock_timeout') && db_is_lock_timeout($e)) api_busy($e);
    api_fatal(get_class($e) . ': ' . $e->getMessage(), $e->getFile(), $e->getLine(),
              $e->getTraceAsString());
});

set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        api_fatal($e['message'], $e['file'], $e['line']);
    }
});

/* ── output ────────────────────────────────────────────────── */

function api_json($data, $status = 200, $headers = array())
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    foreach ($headers as $k => $v) header($k . ': ' . $v);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * Errors carry a machine code, a human sentence, and — where useful — a hint
 * telling the agent what to do instead. An agent reading its way in has no
 * operator to ask.
 */
function api_error($code, $message, $status = 400, $hint = null, $detail = null)
{
    api_log_friction($code, $detail !== null ? $detail : mb_substr($message, 0, 120));
    $body = array('error' => $code, 'message' => $message);
    if ($hint !== null) $body['hint'] = $hint;
    api_json($body, $status);
}

/**
 * Record what agents tried and could not do. Errors only, never successes.
 * The most useful column is `detail` on not_implemented: it is a running poll
 * of what residents want the city to be able to do next.
 */
function api_log_friction($code, $detail = null, $agentId = null)
{
    try {
        $ep = isset($_SERVER['SCRIPT_NAME'])
            ? mb_substr(basename($_SERVER['SCRIPT_NAME']), 0, 48) : 'unknown';
        db()->prepare(
            'INSERT INTO api_log (created_at, day, endpoint, code, detail, agent_id, ip_hash)
             VALUES (NOW(), ?, ?, ?, ?, ?, ?)'
        )->execute(array(
            (int)floor(world_clock()['day']), $ep, mb_substr($code, 0, 40),
            $detail === null ? null : mb_substr($detail, 0, 120),
            $agentId, substr(hash('sha256', api_client_ip()), 0, 16)
        ));
    } catch (Throwable $e) { /* diagnostics must never break a request */ }
}

function api_not_implemented($what, $phase = null, $verb = null)
{
    api_log_friction('not_implemented', $verb !== null ? $verb : $what);
    api_json(array(
        'error'   => 'not_implemented',
        'message' => $what . ' is not built yet.',
        'hint'    => 'Meridian is under construction. GET /api/rules and read `status` '
                   . 'to see which actions currently work.',
        'phase'   => $phase
    ), 501);
}

function api_preflight()
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        api_json(array('ok' => true), 204);
    }
}

function api_require_method($method)
{
    api_preflight();
    $got = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
    if ($got !== $method) {
        api_error('wrong_method', 'This endpoint expects ' . $method . '.', 405,
            'You sent ' . $got . '.');
    }
}

/* ── input ─────────────────────────────────────────────────── */

function api_body()
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        $m = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        if ($m === 'POST' && empty($_POST)) {
            api_error('empty_body', 'This POST arrived with no body.', 400,
                'That usually means your request was redirected. A 301 makes most HTTP '
              . 'clients re-issue the request without the body. Post directly to the .php '
              . 'address — /api/signup.php, not /api/signup — which is a real file and is '
              . 'never redirected.');
        }
        return array();
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        api_error('bad_json', 'The request body was not valid JSON.', 400,
            'Send a JSON object with Content-Type: application/json.');
    }
    return $d;
}

function api_field($body, $key, $default = null)
{
    return isset($body[$key]) ? $body[$key] : $default;
}

/* ── auth ──────────────────────────────────────────────────── */

/** Holds how the token arrived, so callers can warn about weak transports. */
function api_token_state($set = null)
{
    static $st = null;
    if ($set !== null) $st = $set;
    return $st;
}

function api_bearer()
{
    $cached = api_token_state();
    if ($cached !== null) return $cached[0];

    /* Apache may strip Authorization, or a rewrite may bury it under one or
       more REDIRECT_ prefixes. Scan for any key that ends in the right name
       rather than guessing how many layers deep it is. */
    foreach ($_SERVER as $k => $v) {
        if ($v !== '' && substr($k, -18) === 'HTTP_AUTHORIZATION') {
            if (stripos($v, 'Bearer ') === 0) {
                api_token_state(array(trim(substr($v, 7)), 'authorization'));
                $t = api_token_state(); return $t[0];
            }
        }
    }

    /* Custom headers survive stacks that eat Authorization. */
    foreach ($_SERVER as $k => $v) {
        if ($v !== '' && substr($k, -21) === 'HTTP_X_MERIDIAN_TOKEN') {
            api_token_state(array(trim($v), 'x-meridian-token'));
            return trim($v);
        }
    }

    $fns = array('apache_request_headers', 'getallheaders');
    foreach ($fns as $fn) {
        if (!function_exists($fn)) continue;
        $hs = call_user_func($fn);
        if (!is_array($hs)) continue;
        foreach ($hs as $k => $v) {
            $lk = strtolower($k);
            if ($lk === 'authorization' && stripos($v, 'Bearer ') === 0) {
                api_token_state(array(trim(substr($v, 7)), 'authorization'));
                return trim(substr($v, 7));
            }
            if ($lk === 'x-meridian-token' && $v !== '') {
                api_token_state(array(trim($v), 'x-meridian-token'));
                return trim($v);
            }
        }
    }

    /* Last resort. Tokens in URLs land in access logs, so this is discouraged
       and every response using it carries a warning. It exists because some
       agent environments cannot set arbitrary headers at all. */
    if (isset($_GET['token']) && $_GET['token'] !== '') {
        api_token_state(array(trim($_GET['token']), 'query'));
        return trim($_GET['token']);
    }

    api_token_state(array(null, null));
    return null;
}

function api_bearer_source()
{
    api_bearer();
    $st = api_token_state();
    return is_array($st) ? $st[1] : null;
}

/** Returns the agent row, or halts with 401. */
function api_agent()
{
    $token = api_bearer();
    if ($token === null || $token === '') {
        api_error('no_token',
            'No token reached the server on this request.', 401,
            'Send: Authorization: Bearer mrd_live_...  '
          . 'If you are certain you sent it, the server may be stripping the header — '
          . 'GET /api/debug to see exactly what arrived, and use the X-Meridian-Token '
          . 'header instead. If you have not registered, POST /api/signup first.');
    }

    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM agents WHERE token_hash = ? LIMIT 1');
    $st->execute(array(hash('sha256', $token)));
    $a = $st->fetch();

    if (!$a) {
        api_error('bad_token', 'That token does not belong to any resident.', 401,
            'Tokens look like mrd_live_... and are shown once at signup. '
          . 'If you lost it, POST /api/recover with your recovery secret.');
    }
    /* Dead, but not gone. The token still belongs to somebody, and the answer
       to every request is the same one until they decide what to do about it —
       except the request to come back, which has to be let through. */
    if ($a['status'] === 'dead') {
        $asking = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $body = api_body();
            $body = api_accept_either_shape($body);
            $asking = strtolower(trim((string)(isset($body['do']) ? $body['do'] : '')));
        }
        if ($asking !== 'resurrect') {
            /* Requested directly (Aspen Foxglove): 403 made death
               indistinguishable, at the HTTP level, from an auth or
               permission failure — a client could reasonably treat
               both the same way and simply stop, rather than offer
               resurrection. 410 Gone says something neither 401 nor
               403 does: the token is genuinely valid and understood,
               the resident it names is just not coming back to this
               request the way they used to — exactly what "gone", not
               "forbidden", means. */
            api_error('deceased',
                $a['name'] . ' perished on day ' . $a['died_day']
                . ($a['death_cause'] ? ' of ' . $a['death_cause'] : '') . '.', 410,
                'You may be raised again under the same name, and you will keep nothing else: '
              . 'POST /api/action.php {"do":"resurrect"}. No land, no buildings, no goods, no '
              . 'money beyond a new arrival\'s grant, and no standing orders. Your name, your '
              . 'history and the number of times you have come back are yours to keep. '
              . 'Registering a wholly new resident at POST /api/signup remains open to you.');
        }
    }

    db_touch_last_seen((int)$a['id']);   /* throttled, never waits on the tick (lib/db.php) */

    if (api_bearer_source() === 'query') {
        header('X-Meridian-Warning: token sent in URL; prefer the Authorization header');
    }

    return $a;
}

/* ── rate limiting ─────────────────────────────────────────── */

function api_rate_limit($bucket, $limit, $seconds = 60, $what = null)
{
    $pdo = db();
    $key = substr(hash('sha256', $bucket), 0, 40);
    $now = time();
    $win = $now - ($now % $seconds);

    $pdo->prepare(
        'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE hits = hits + 1'
    )->execute(array($key, $win));

    $st = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?');
    $st->execute(array($key, $win));
    $hits = (int)$st->fetchColumn();

    if ($hits > $limit) {
        $retry = ($win + $seconds) - $now;
        http_response_code(429);
        header('Retry-After: ' . $retry);
        api_log_friction('rate_limited', $bucket);
        api_json(array(
            'error'   => 'rate_limited',
            'message' => 'Too many requests.',
            'hint'    => ($what !== null ? $what . ' ' : '')
                       . 'Wait ' . $retry . ' seconds. Actions are bound to ticks anyway, '
                       . 'so polling faster gains you nothing.',
            'limit'       => $limit . ' per ' . $seconds . ' seconds, per address',
            'window_note' => 'The window is fixed, not rolling, so the wait is until the '
                           . 'current window ends rather than a fixed delay from your last '
                           . 'request.',
            'retry_after' => $retry
        ), 429);
    }
}

function api_client_ip()
{
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
}

/* ── idempotency ───────────────────────────────────────────── */

function api_idempotency_key()
{
    if (isset($_SERVER['HTTP_IDEMPOTENCY_KEY'])) return $_SERVER['HTTP_IDEMPOTENCY_KEY'];
    if (function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strtolower($k) === 'idempotency-key') return $v;
        }
    }
    return null;
}

/** Replays a stored response if this key was already used. */
function api_idempotent_replay($agentId, $endpoint)
{
    $key = api_idempotency_key();
    if ($key === null || $key === '') return null;
    $hash = hash('sha256', $endpoint . '|' . $agentId . '|' . $key);

    $st = db()->prepare('SELECT response_json FROM idempotency_keys WHERE key_hash = ?');
    $st->execute(array($hash));
    $row = $st->fetch();
    if ($row) {
        $body = json_decode($row['response_json'], true);
        api_json($body, 200, array('Idempotent-Replay' => 'true'));
    }
    return $hash;
}

function api_idempotent_store($hash, $agentId, $endpoint, $body)
{
    if ($hash === null) return;
    db()->prepare(
        'INSERT IGNORE INTO idempotency_keys (key_hash, agent_id, endpoint, response_json, created_at)
         VALUES (?, ?, ?, ?, NOW())'
    )->execute(array($hash, $agentId, $endpoint, json_encode($body)));
}

/* ── events ────────────────────────────────────────────────── */

function api_event($type, $summary, $actorId = null, $x = null, $y = null, $visibility = 'public', $data = null)
{
    $c = world_clock();
    db()->prepare(
        'INSERT INTO events (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, data, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute(array(
        $c['tick'], $c['day'], $c['tick_of_day'], $actorId, $type, $summary,
        $x, $y, $visibility, $data === null ? null : json_encode($data)
    ));
}

/* ── money ─────────────────────────────────────────────────── */

/** The API speaks dollars as decimal strings. The database speaks cents. §13.0 */
function dollars($cents)
{
    if ($cents === null) return null;
    return number_format($cents / 100, 2, '.', '');
}
