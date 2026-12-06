<?php
/**
 * lib/gate.php: the lock for a page that should not be public. One call, meridian_gate(), at the top of the page.
 *
 *   - It uses the SAME credential and the SAME session as /controlpanel/, /staples-report/ and /harden.php (INSTALL_KEY from .env). Being logged in to
 *     any of them is being logged in to all of them. There is no second password to keep in step.
 *   - A visitor who is not logged in gets a login form with HTTP 401 (not a blank 200), so a crawler or an agent can tell the page is locked.
 *   - Five wrong passwords in five minutes lock an address out, with the control panel's own budget. The count lives in the database when it can
 *     and in a small file in the system temp folder when it cannot, so a page like health.php still works on the day the database does not.
 *   - From a command line it does nothing (cron and shells are not visitors).
 *
 * harden.php adds the line  require_once ... 'lib/gate.php'; meridian_gate();  to the top of a page and can take it out again. This file only
 * needs lib/config.php. It prints nothing when you are let through.
 */
if (!function_exists('meridian_gate')) {

function mg_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function mg_bucket() { return substr(hash('sha256', 'cp_login:' . (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown')), 0, 40); }

/** Count this attempt; true if the address is over its budget. Database first, a temp file if the database is unavailable. */
function mg_over_budget($limit = 5, $seconds = 300)
{
    $now = time(); $win = $now - ($now % $seconds);
    try {
        require_once __DIR__ . '/db.php';
        $pdo = db();
        $pdo->prepare('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1')->execute(array(mg_bucket(), $win));
        $st = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?'); $st->execute(array(mg_bucket(), $win));
        return (int)$st->fetchColumn() > $limit;
    } catch (Throwable $e) {
        $f = rtrim(sys_get_temp_dir(), '/\\') . '/meridian_gate_' . mg_bucket() . '.json';
        $d = @json_decode((string)@file_get_contents($f), true); if (!is_array($d) || (int)$d['win'] !== $win) $d = array('win' => $win, 'hits' => 0);
        $d['hits']++; @file_put_contents($f, json_encode($d), LOCK_EX);
        return $d['hits'] > $limit;
    }
}

function mg_clear_budget($seconds = 300)
{
    $now = time(); $win = $now - ($now % $seconds);
    try { require_once __DIR__ . '/db.php'; db()->prepare('DELETE FROM rate_limits WHERE bucket = ? AND window_start = ?')->execute(array(mg_bucket(), $win)); }
    catch (Throwable $e) { @unlink(rtrim(sys_get_temp_dir(), '/\\') . '/meridian_gate_' . mg_bucket() . '.json'); }
}

function mg_page($status, $msg, $csrf, $showForm)
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow'); header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>Locked</title>'
       . '<style>body{margin:0;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f4f5f7;color:#1c2127}main{max-width:420px;margin:12vh auto;padding:0 20px}'
       . 'h1{font-size:20px;margin:0 0 6px}p{color:#5a6470}.n{background:#fdecec;border:1px solid #f1b7b7;border-radius:8px;padding:9px 13px;color:#1c2127}'
       . 'input{width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid #bfc5cc;border-radius:6px;font-size:15px}button{background:#0b5cad;color:#fff;border:0;border-radius:6px;padding:9px 18px;font-size:14px;cursor:pointer}</style>'
       . '</head><body><main><h1>This page is locked</h1><p>Log in with the same password as the control panel.</p>'
       . ($msg !== '' ? '<p class="n">' . mg_h($msg) . '</p>' : '')
       . ($showForm ? '<form method="post"><input type="hidden" name="mg_csrf" value="' . mg_h($csrf) . '"><p><input type="password" name="mg_password" placeholder="Password" autofocus autocomplete="current-password"></p><p><button type="submit">Log in</button></p></form>' : '')
       . '</main></body></html>';
    exit;
}

function meridian_gate()
{
    if (PHP_SAPI === 'cli') return;
    require_once __DIR__ . '/config.php';
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(array('httponly' => true, 'samesite' => 'Lax', 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')));
        @session_start();
    }
    $pw = env('INSTALL_KEY');
    if ($pw === null || $pw === '') mg_page(503, 'INSTALL_KEY is not set in .env, so nobody can log in to a locked page.', '', false);
    if (!empty($_SESSION['cp_authed'])) return;
    if (empty($_SESSION['mg_csrf'])) $_SESSION['mg_csrf'] = bin2hex(random_bytes(16));
    $msg = ''; $status = 401;
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mg_password'])) {
        if (!hash_equals($_SESSION['mg_csrf'], (string)(isset($_POST['mg_csrf']) ? $_POST['mg_csrf'] : ''))) { $msg = 'That form had expired. Try again.'; $status = 400; }
        elseif (mg_over_budget()) { $msg = 'Too many attempts. Wait a few minutes and try again.'; $status = 429; }
        elseif (hash_equals((string)$pw, (string)$_POST['mg_password'])) {
            session_regenerate_id(true); $_SESSION['cp_authed'] = true; $_SESSION['mg_csrf'] = bin2hex(random_bytes(16)); mg_clear_budget();
            $to = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
            if ($to === '' || $to[0] !== '/' || strpos($to, '//') === 0 || strpos($to, '\\') !== false) $to = '/';   /* a path on this site only: never an open redirect */
            header('Location: ' . $to, true, 303); exit;
        } else { $msg = 'Wrong password.'; $status = 403; }
    }
    mg_page($status, $msg, $_SESSION['mg_csrf'], true);
}

}
