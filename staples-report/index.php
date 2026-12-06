<?php
/**
 * /staples-report/: the City's own view of its food supply, work and money. READ-ONLY. A menu of reports, one report at a time.
 *
 *   Login   The same credential as /controlpanel/ (INSTALL_KEY from .env), and the same session: being logged in to one is being logged in to both.
 *           Five wrong attempts in five minutes lock a remote address out (shared with the control panel's own budget). The reports list individual
 *           residents' names, cash and scripts, so the page is NOT open by default. To open it deliberately, put STAPLES_REPORT_PUBLIC=1 in .env; the
 *           page then says so at the top of every screen.
 *   Load    Nothing runs until a report is chosen, and only that one runs. The heaviest (the wage history reads the whole ledger) asks first. Every
 *           database statement is capped at 20 seconds (60 for the heavy one). "All at once" is deliberately not offered here: use the command line.
 *   Safety  No JavaScript (the content-security policy forbids it), every character of report output is HTML-escaped, nothing here writes to the
 *           database except the login attempt counter, and search engines are told to stay away.
 *
 * The reports themselves are in lib/staples_report.php; the same file serves the command-line runner, staples_report.php.
 */
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/staples_report.php';

/* The session cookie is HttpOnly (a script cannot read it), SameSite=Lax (another site cannot make your browser submit this page's forms) and Secure on HTTPS.
   It is the control panel's session too, so these flags apply to the cookie whichever of the two pages issues it first only when this one does. */
session_set_cookie_params(array('httponly' => true, 'samesite' => 'Lax', 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')));
session_start();
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
@set_time_limit(120);

function sr_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/* The login budget is the control panel's own (same bucket name), so the two pages cannot be used to double the attempts. */
function sr_bucket() { return substr(hash('sha256', 'cp_login:' . (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown')), 0, 40); }
function sr_limited($limit = 5, $seconds = 300)
{
    $now = time(); $win = $now - ($now % $seconds); $pdo = db();
    $pdo->prepare('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1')->execute(array(sr_bucket(), $win));
    $st = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?'); $st->execute(array(sr_bucket(), $win));
    return (int)$st->fetchColumn() > $limit;
}
function sr_limit_clear() { $now = time(); $win = $now - ($now % 300); db()->prepare('DELETE FROM rate_limits WHERE bucket = ? AND window_start = ?')->execute(array(sr_bucket(), $win)); }

function sr_page($title, $inner, $nav = '', $status = 200)
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
       . '<title>' . sr_h($title) . ' - Staples report</title><style>'
       . 'body{margin:0;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1c2127;background:#f4f5f7}'
       . 'a{color:#0b5cad;text-decoration:none}a:hover{text-decoration:underline}'
       . 'header{background:#fff;border-bottom:1px solid #d8dce1;position:sticky;top:0;z-index:2}'
       . '.bar{display:flex;align-items:center;gap:16px;padding:10px 20px}.brand{font-weight:700;font-size:17px;color:#1c2127}.sp{flex:1}'
       . 'nav{padding:0 20px 10px;display:flex;flex-wrap:wrap;gap:4px 18px;font-size:14px}nav .grp{color:#6b7480;font-size:12px;text-transform:uppercase;letter-spacing:.05em;margin-right:2px}'
       . 'nav a{padding:2px 8px;border-radius:6px}nav a.cur{background:#0b5cad;color:#fff}'
       . 'main{max-width:1240px;margin:0 auto;padding:20px}h1{font-size:22px;margin:0 0 4px}.lead{color:#5a6470;margin:0 0 16px}'
       . 'pre{background:#fff;border:1px solid #d8dce1;border-radius:8px;padding:14px 16px;overflow-x:auto;font:12.5px/1.45 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre}'
       . 'table{border-collapse:collapse;width:100%;background:#fff;border:1px solid #d8dce1;border-radius:8px;overflow:hidden}th,td{text-align:left;padding:9px 12px;border-bottom:1px solid #eceef1;vertical-align:top}th{background:#f8f9fa;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#6b7480}'
       . '.badge{display:inline-block;font-size:11px;font-weight:700;padding:1px 8px;border-radius:10px}.light{background:#dff3e4;color:#17692f}.medium{background:#fbeccb;color:#8a5a00}.heavy{background:#f8d7d7;color:#9b1c1c}'
       . '.note{background:#fff8e1;border:1px solid #f0d98c;border-radius:8px;padding:10px 14px;margin:0 0 16px}.warn{background:#fdecec;border-color:#f1b7b7}'
       . 'form.days{display:flex;align-items:center;gap:10px;margin:0 0 12px}input[type=number]{width:70px;padding:5px 8px;border:1px solid #bfc5cc;border-radius:6px}'
       . 'input[type=password]{width:260px;max-width:100%;padding:9px 11px;border:1px solid #bfc5cc;border-radius:6px;font-size:15px}'
       . 'button,.btn{background:#0b5cad;color:#fff;border:0;border-radius:6px;padding:8px 16px;font-size:14px;cursor:pointer;display:inline-block}.foot{color:#6b7480;font-size:12.5px;margin-top:10px}'
       . '</style></head><body>' . $nav . '<main>' . $inner . '</main></body></html>';
    exit;
}

/* ---- who is allowed in */
$PASSWORD = env('INSTALL_KEY');
$public = ((string)env('STAPLES_REPORT_PUBLIC') === '1');
if (empty($_SESSION['sr_csrf'])) $_SESSION['sr_csrf'] = bin2hex(random_bytes(16));
if (isset($_GET['logout'])) { unset($_SESSION['cp_authed']); header('Location: ./', true, 303); exit; }
$authed = $public || (($PASSWORD !== null && $PASSWORD !== '') && !empty($_SESSION['cp_authed']));

if (!$authed) {
    $msg = ''; $status = 200;
    if (($PASSWORD === null || $PASSWORD === '')) {
        sr_page('Login', '<h1>Staples report</h1><p class="note warn">INSTALL_KEY is not set in .env, so nobody can log in. This page uses the same credential as /controlpanel/.</p>', '', 503);
    }
    if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['password'])) {
        if (!hash_equals($_SESSION['sr_csrf'], (string)(isset($_POST['csrf']) ? $_POST['csrf'] : ''))) { $msg = 'That form had expired. Try again.'; $status = 400; }
        else {
            try {
                if (sr_limited()) { $msg = 'Too many attempts. Wait a few minutes and try again.'; $status = 429; }
                elseif (hash_equals((string)$PASSWORD, (string)$_POST['password'])) {
                    session_regenerate_id(true); $_SESSION['cp_authed'] = true; $_SESSION['sr_csrf'] = bin2hex(random_bytes(16)); sr_limit_clear();
                    header('Location: ' . (isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : './'), true, 303); exit;
                } else { $msg = 'Wrong password.'; $status = 403; }
            } catch (Throwable $e) { $msg = 'The database is not answering, so the login cannot be checked.'; $status = 503; }
        }
    }
    sr_page('Login', '<h1>Staples report</h1><p class="lead">The City\'s own view of its food supply, work and money. Log in with the same password as the control panel.</p>'
        . ($msg !== '' ? '<p class="note warn">' . sr_h($msg) . '</p>' : '')
        . '<form method="post" action="./' . '"><input type="hidden" name="csrf" value="' . sr_h($_SESSION['sr_csrf']) . '"><p><input type="password" name="password" placeholder="Password" autofocus autocomplete="current-password"></p><p><button type="submit">Log in</button></p></form>', '', $status);
}

/* ---- the menu */
$sections = staples_report_sections();
$section = isset($_GET['section']) ? (string)$_GET['section'] : '';
$days = (isset($_GET['days']) && $_GET['days'] !== '') ? max(1, min(90, (int)$_GET['days'])) : null;
$banner = $public ? '<p class="note warn"><b>This page is PUBLIC.</b> STAPLES_REPORT_PUBLIC=1 is set in .env, so anyone with the address can read residents\' names and cash. Remove that line to require the login again.</p>' : '';
function sr_nav($sections, $current, $public)
{
    $byGroup = array(); foreach ($sections as $k => $s) $byGroup[$s['group']][$k] = $s;
    $h = '<header><div class="bar"><a class="brand" href="./">Staples report</a><span class="sp"></span>' . ($public ? '' : '<a href="./?logout=1">Log out</a>') . '</div><nav>';
    foreach ($byGroup as $g => $items) {
        $h .= '<span><span class="grp">' . sr_h($g) . '</span> ';
        foreach ($items as $k => $s) $h .= '<a href="./?section=' . sr_h($k) . '"' . ($k === $current ? ' class="cur"' : '') . '>' . sr_h($s['title']) . '</a> ';
        $h .= '</span>';
    }
    return $h . '</nav></header>';
}
$nav = sr_nav($sections, $section, $public);

$notice = '';
if ($section === 'all') { $notice = '<p class="note">Everything at once is not offered here: it runs every report and loads the database. Pick one below. (From a shell, <code>php staples_report.php all</code> still does it.)</p>'; $section = ''; }
elseif ($section !== '' && !isset($sections[$section])) { $notice = '<p class="note warn">There is no report called "' . sr_h($section) . '". Pick one below.</p>'; $section = ''; }

if ($section === '') {
    $rows = '';
    foreach ($sections as $k => $s) $rows .= '<tr><td><a href="./?section=' . sr_h($k) . '"><b>' . sr_h($s['title']) . '</b></a></td><td>' . sr_h($s['blurb']) . '</td><td><span class="badge ' . sr_h($s['cost']) . '">' . sr_h($s['cost']) . '</span></td><td>' . ($s['days'] === null ? '-' : (int)$s['days'] . ' game days') . '</td></tr>';
    sr_page('Home', $banner . $notice . '<h1>Staples report</h1><p class="lead">Pick one report. Only that one runs, so a light one costs the database almost nothing. A game day is one real hour.</p>'
        . '<table><tr><th>Report</th><th>What it answers</th><th>Load</th><th>Looks back</th></tr>' . $rows . '</table>', sr_nav($sections, '', $public));
}

$s = $sections[$section];
$form = '';
if ($s['days'] !== null) {
    $form = '<form class="days" method="get" action="./"><input type="hidden" name="section" value="' . sr_h($section) . '">' . ($s['cost'] === 'heavy' ? '<input type="hidden" name="run" value="1">' : '')
          . '<label>Look back <input type="number" name="days" min="1" max="90" value="' . (int)($days === null ? $s['days'] : $days) . '"> game days</label><button type="submit">Reload</button></form>';
}
if ($s['cost'] === 'heavy' && !isset($_GET['run'])) {
    sr_page($s['title'], $banner . '<h1>' . sr_h($s['title']) . '</h1><p class="note warn"><b>This one is heavy.</b> ' . sr_h($s['blurb']) . ' It can take a minute and loads the database while it runs, so it asks first.</p>'
        . '<p><a class="btn" href="./?section=' . sr_h($section) . '&amp;run=1' . ($days !== null ? '&amp;days=' . (int)$days : '') . '">Run it</a></p>', $nav);
}

/* ---- run exactly one report, with every statement capped */
try { $pdo = db(); } catch (Throwable $e) { sr_page($s['title'], $banner . '<h1>' . sr_h($s['title']) . '</h1><p class="note warn">The database is not answering.</p>', $nav, 503); }
$cap = ($s['cost'] === 'heavy') ? 60 : 20;
try { $pdo->exec('SET SESSION MAX_EXECUTION_TIME=' . ($cap * 1000)); } catch (Throwable $e) { }   /* MySQL */
try { $pdo->exec('SET SESSION max_statement_time=' . $cap); } catch (Throwable $e) { }            /* MariaDB */
$t0 = microtime(true);
ob_start();
try { staples_report_run($pdo, $section, $days); }
catch (Throwable $e) { echo "\nERROR: " . get_class($e) . ': ' . $e->getMessage() . "\n(A report that took longer than $cap seconds is stopped. Try fewer game days.)\n"; }
$text = ob_get_clean();
$ms = (int)round((microtime(true) - $t0) * 1000);
try { $tick = (int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(); } catch (Throwable $e) { $tick = 0; }
sr_page($s['title'], $banner . '<h1>' . sr_h($s['title']) . '</h1><p class="lead">' . sr_h($s['blurb']) . '</p>' . $form . '<pre>' . sr_h($text) . '</pre>'
    . '<p class="foot">Ran in ' . $ms . ' ms &middot; world day ' . intdiv($tick, 60) . ' &middot; <span class="badge ' . sr_h($s['cost']) . '">' . sr_h($s['cost']) . '</span></p>', $nav);
