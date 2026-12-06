<?php
/**
 * /controlpanel/ — a password-gated dashboard for every live-tunable
 * number in the economy: goods properties, every building's every
 * recipe quantity, Granary buy/sell prices, and the existing hand-picked
 * engine constants (params table). One Apply button commits everything
 * staged; changes can also be saved and loaded as named, complete
 * configurations via param_presets.
 *
 * Deliberately a different visual language from the rest of the site
 * (the dark, bevel/inset diagnostic aesthetic) — white, modern, full
 * screen, meant to be lived in by an operator tuning the game, not read
 * once like a diagnostic printout.
 */
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/economy.php';

session_start();

/* Login attempts, 5 per 5-minute window, keyed by remote address —
   deliberately separate from any per-account bucket, since there is
   only ever one password here, not one per user. The key is hashed
   the same way api_rate_limit() already hashes its own bucket names,
   so a raw IP address is never sitting in the table as plain text. */
function cp_client_bucket()
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return substr(hash('sha256', 'cp_login:' . $ip), 0, 40);
}

function cp_login_rate_limited($limit = 5, $seconds = 300)
{
    $pdo = db();
    $key = cp_client_bucket();
    $now = time();
    $win = $now - ($now % $seconds);
    $pdo->prepare('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)
                    ON DUPLICATE KEY UPDATE hits = hits + 1')
        ->execute(array($key, $win));
    $st = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?');
    $st->execute(array($key, $win));
    return (int)$st->fetchColumn() > $limit;
}

/* A correct password clears the window immediately rather than making
   a legitimate operator wait out the rest of a 5-minute window just
   because they mistyped it twice beforehand. */
function cp_login_rate_limit_clear()
{
    $pdo = db();
    $key = cp_client_bucket();
    $now = time();
    $win = $now - ($now % 300);
    $pdo->prepare('DELETE FROM rate_limits WHERE bucket = ? AND window_start = ?')
        ->execute(array($key, $win));
}

/* Reuses INSTALL_KEY rather than a separate, second secret — it's
   already the one credential this deployment treats as "whoever holds
   this may reconfigure the world" (it's install.php's own gate), so a
   fresh CONTROLPANEL_PASSWORD would just be one more value to keep in
   sync with no real gain in safety. */
$PASSWORD = env('INSTALL_KEY');
$authed = ($PASSWORD !== null && $PASSWORD !== '') && !empty($_SESSION['cp_authed']);

/* ── POST actions — login/logout need no prior auth; everything else does ── */
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    header('Content-Type: application/json');
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) $body = $_POST;
    $action = isset($body['action']) ? (string)$body['action'] : '';

    if ($action === 'login') {
        /* A password-gated admin page with no rate limit at all invites
           exactly the kind of brute-forcing this gate exists to stop —
           5 attempts per 5-minute window, per remote address, reusing
           the same rate_limits table every other endpoint in this
           codebase already writes to (bucket, window_start, hits),
           rather than inventing a second mechanism. A locked-out
           attempt does not even reach hash_equals() — no point paying
           the comparison cost on a request that is refused outright. */
        if (cp_login_rate_limited()) {
            http_response_code(429);
            echo json_encode(array('ok' => false,
                'error' => 'Too many attempts. Wait a few minutes and try again.'));
            exit;
        }
        if ($PASSWORD !== null && $PASSWORD !== ''
            && hash_equals($PASSWORD, (string)($body['password'] ?? ''))) {
            $_SESSION['cp_authed'] = true;
            cp_login_rate_limit_clear();
            echo json_encode(array('ok' => true));
        } else {
            http_response_code(403);
            echo json_encode(array('ok' => false, 'error' => 'Wrong password.'));
        }
        exit;
    }
    if ($action === 'logout') {
        unset($_SESSION['cp_authed']);
        echo json_encode(array('ok' => true));
        exit;
    }

    if (!$authed) {
        http_response_code(401);
        echo json_encode(array('ok' => false, 'error' => 'Not authenticated.'));
        exit;
    }

    try {
        /* Same self-healing as the GET dashboard: safe to run every time,
           correct whether or not anything was actually pending. */
        db_migrate();
        if ($action === 'save_mail' || $action === 'test_mail') {
            require_once __DIR__ . '/../lib/mailer.php';
            if ($action === 'save_mail') {
                $m = isset($body['mail']) && is_array($body['mail']) ? $body['mail'] : array();
                $host = trim((string)($m['host'] ?? '')); $port = (int)($m['port'] ?? 0);
                $user = trim((string)($m['username'] ?? '')); $from = trim((string)($m['from'] ?? '')); $name = trim((string)($m['from_name'] ?? ''));
                if ($host === '' || $port <= 0 || $port > 65535) { echo json_encode(array('ok' => false, 'error' => 'Host and a valid port are required.')); exit; }
                if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) { echo json_encode(array('ok' => false, 'error' => 'The From address is not a valid email address.')); exit; }
                setting_set('mail_host', $host); setting_set('mail_port', $port); setting_set('mail_username', $user);
                setting_set('mail_from_address', $from); setting_set('mail_from_name', $name !== '' ? $name : 'Meridian');
                $site = rtrim(trim((string)($m['site'] ?? '')), '/');
                if ($site !== '' && !preg_match('#^https://[a-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#i', $site)) { echo json_encode(array('ok' => false, 'error' => 'The site address must start with https:// (it goes in every unsubscribe link).')); exit; }
                if ($site !== '') setting_set('site_base_url', $site);
                /* A blank key field means "keep the one already saved". */
                if (isset($m['password']) && (string)$m['password'] !== '') setting_set('mail_password_enc', mail_encrypt((string)$m['password']));
                $c = mail_config();
                echo json_encode(array('ok' => true, 'configured' => $c['configured']));
            } else {
                $to = trim((string)($body['to'] ?? ''));
                $r = mail_send($to, 'Meridian relay test',
                    "This is a test from the Meridian relay.\n\nIf you are reading this, the SMTP settings in the control panel work.\n\nSent " . date('r') . '.');
                setting_set('mail_last_test', json_encode(array('at' => date('Y-m-d H:i:s'), 'to' => $to, 'ok' => $r['ok'], 'error' => $r['error'])));
                echo json_encode($r);
            }
            exit;
        }
        if ($action === 'save') {
            $values = isset($body['values']) && is_array($body['values']) ? $body['values'] : array();
            $paramValues = isset($body['params']) && is_array($body['params']) ? $body['params'] : array();
            tune_save_batch($values);
            if ($paramValues) {
                $pdo = db();
                $now = date('Y-m-d H:i:s');
                $upd = $pdo->prepare('UPDATE params SET value = ?, updated_at = ? WHERE name = ?');
                foreach ($paramValues as $k => $v) $upd->execute(array((float)$v, $now, (string)$k));
            }
            echo json_encode(array('ok' => true, 'changed' => count($values) + count($paramValues)));
        } elseif ($action === 'save_preset') {
            tune_preset_save((string)($body['name'] ?? ''));
            echo json_encode(array('ok' => true, 'presets' => tune_preset_list()));
        } elseif ($action === 'load_preset') {
            $ok = tune_preset_load((int)($body['id'] ?? 0));
            echo json_encode(array('ok' => $ok));
        } elseif ($action === 'delete_preset') {
            db()->prepare('DELETE FROM param_presets WHERE id = ?')->execute(array((int)($body['id'] ?? 0)));
            echo json_encode(array('ok' => true, 'presets' => tune_preset_list()));
        } else {
            http_response_code(400);
            echo json_encode(array('ok' => false, 'error' => 'Unknown action.'));
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(array('ok' => false, 'error' => $e->getMessage()));
    }
    exit;
}

/* ── GET: locked (no password configured at all) ── */
if ($PASSWORD === null || $PASSWORD === '') {
    ?><!doctype html><html><head><meta charset="utf-8">
    <title>Control Panel — Locked</title>
    <style>body{font-family:-apple-system,'Segoe UI',sans-serif;background:#f7f8fa;color:#1f2430;
      display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
      .card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:40px 44px;
      box-shadow:0 8px 30px rgba(20,25,40,.06);max-width:480px}
      h1{font-size:19px;margin:0 0 10px}code{background:#f1f2f5;padding:2px 6px;border-radius:6px}
      p{color:#5b6270;line-height:1.6;font-size:14.5px}</style></head><body>
    <div class="card"><h1>Control Panel isn't configured yet</h1>
    <p>Set <code>INSTALL_KEY</code> in <code>.env</code> to enable this page — the same key
    install.php itself already gates on. Nothing here is reachable until that's set.</p></div>
    </body></html><?php
    exit;
}

/* ── GET, not authed: login form ── */
if (!$authed) {
    ?><!doctype html><html><head><meta charset="utf-8">
    <title>Control Panel — Sign in</title>
    <style>
      *{box-sizing:border-box}
      body{font-family:-apple-system,'Segoe UI',Roboto,sans-serif;background:#f7f8fa;color:#1f2430;
        display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
      .card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:44px;
        box-shadow:0 8px 30px rgba(20,25,40,.07);width:360px}
      .brand{display:flex;align-items:center;gap:10px;margin-bottom:22px}
      .brand-mark{width:34px;height:34px;border-radius:9px;background:linear-gradient(135deg,#4f6df5,#7c5cf0);
        display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:15px}
      .brand-text b{display:block;font-size:14.5px;letter-spacing:.02em}
      .brand-text span{display:block;font-size:10.5px;letter-spacing:.16em;color:#8890a0}
      h1{font-size:18px;margin:0 0 6px}
      p.sub{color:#6b7280;font-size:13.5px;margin:0 0 22px}
      input{width:100%;padding:11px 13px;border:1px solid #dde1e8;border-radius:9px;font-size:14px;
        margin-bottom:14px;outline:none}
      input:focus{border-color:#4f6df5;box-shadow:0 0 0 3px rgba(79,109,245,.12)}
      button{width:100%;padding:11px;border:none;border-radius:9px;background:#4f6df5;color:#fff;
        font-size:14px;font-weight:600;cursor:pointer}
      button:hover{background:#3d5ce0}
      .err{color:#d1453b;font-size:13px;margin:-6px 0 14px;display:none}
    </style></head><body>
    <form class="card" id="loginForm">
      <div class="brand"><div class="brand-mark">M</div>
        <div class="brand-text"><b>Meridian</b><span>CONTROL PANEL</span></div></div>
      <h1>Sign in</h1>
      <p class="sub">Tune the live world without redeploying.</p>
      <div class="err" id="err">Wrong password.</div>
      <input type="password" name="password" placeholder="Password" autofocus>
      <button type="submit">Enter</button>
    </form>
    <script>
      document.getElementById('loginForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var pw = this.password.value;
        fetch('', {method:'POST', headers:{'Content-Type':'application/json'},
          body: JSON.stringify({action:'login', password: pw})})
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (d.ok) { location.reload(); return; }
          var err = document.getElementById('err');
          err.textContent = d.error || 'Wrong password.';
          err.style.display = 'block';
        });
      });
    </script>
    </body></html><?php
    exit;
}

/* ── GET, authed: the dashboard itself ── */

/* Self-healing: a fresh bundle deploy that skips the separate,
   explicit install.php/migrate step (confirmed live as the actual
   cause of a reported 500 here — tunable_overrides and param_presets
   simply didn't exist yet) should not leave this page permanently
   broken until someone remembers to visit install.php first.
   db_migrate() is already idempotent (skips whatever's already
   applied, tracked in schema_migrations) and this is the exact same
   call install.php itself makes — safe to run on every authenticated
   load, and correct regardless of whether anything was actually
   pending. */
try {
    db_migrate();
} catch (Throwable $e) {
    /* Even a migration failure should not show a raw PHP error page —
       fall through to the same friendly wrapper below, which will
       explain plainly rather than dumping a stack trace at an
       operator who just wants to tune some numbers. */
}

try {
    $schema = tune_schema();
    $paramsRows = db()->query('SELECT name, value, note FROM params ORDER BY name')->fetchAll();
    /* Jev usage — what the City has actually spent asking the model. Read
       from jev_calls (every call, with its token count); cost is estimated
       at the published rate, $0.042 per million input tokens, output free.
       The TypeSafe console is the bill; this is the meter. Requested
       directly, the day jev_enabled was first switched on. */
    $jevUsage = array('calls_24h' => 0, 'tokens_24h' => 0, 'fail_24h' => 0, 'calls_all' => 0, 'tokens_all' => 0, 'ms_24h' => null, 'enabled' => false, 'paused_until' => 0, 'opted_in' => 0);
    try {
        $nowTick = (int)db()->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn();
        $r = db()->query('SELECT COUNT(*) c, COALESCE(SUM(input_tokens),0) t, SUM(ok = 0) f, AVG(ms) m FROM jev_calls WHERE tick >= ' . max(0, $nowTick - 1440))->fetch();
        $jevUsage['calls_24h'] = (int)$r['c']; $jevUsage['tokens_24h'] = (int)$r['t']; $jevUsage['fail_24h'] = (int)$r['f']; $jevUsage['ms_24h'] = $r['m'] !== null ? (int)$r['m'] : null;
        $r = db()->query('SELECT COUNT(*) c, COALESCE(SUM(input_tokens),0) t FROM jev_calls')->fetch();
        $jevUsage['calls_all'] = (int)$r['c']; $jevUsage['tokens_all'] = (int)$r['t'];
        $jevUsage['opted_in'] = (int)db()->query('SELECT COUNT(*) FROM agents WHERE status = "alive" AND decisions_enabled = 1')->fetchColumn();
        foreach ($paramsRows as $pr) {
            if ($pr['name'] === 'jev_enabled') $jevUsage['enabled'] = (float)$pr['value'] >= 1;
            if ($pr['name'] === 'jev_pause_until_tick') $jevUsage['paused_until'] = (int)$pr['value'];
        }
        $jevUsage['paused'] = $jevUsage['paused_until'] > $nowTick;
    } catch (Throwable $e) { /* table not migrated yet: the box just shows zeros */ }
    $jevCost = function ($tokens) { return '$' . number_format($tokens / 1000000 * 0.042, 4); };
    $mailCfg = null; $mailLast = null;
    try {
        require_once __DIR__ . '/../lib/mailer.php';
        $mailCfg = mail_config();
        $mailLast = json_decode((string)setting_get('mail_last_test', ''), true);
    } catch (Throwable $e) { $mailCfg = null; }
    /* The Hospital at a glance — and the one number that says whether the
       rescue system is missing anyone: residents who look eligible right now
       (emergency + silent controller + not declined) with no open case. */
    $hosp = array('stages' => array(), 'ambulances' => array(), 'beds' => null, 'fund' => 0, 'founder' => null, 'target' => 0,
                  'directives' => array(), 'eligible_no_case' => array(), 'last_dispatch' => null, 'name' => 'The City Hospital', 'where' => null, 'closed' => array());
    try {
        require_once __DIR__ . '/../lib/hospital.php';
        $hosp['name'] = hospital_name();
        $hosp['where'] = hospital_at() ? address_of(hospital_at()[0], hospital_at()[1]) : null;
        foreach (db()->query('SELECT stage, COUNT(*) n FROM rescue_cases WHERE stage <> "closed" GROUP BY stage') as $r) $hosp['stages'][$r['stage']] = (int)$r['n'];
        foreach (db()->query('SELECT outcome, COUNT(*) n FROM rescue_cases WHERE stage = "closed" GROUP BY outcome') as $r) $hosp['closed'][$r['outcome'] ?: '?'] = (int)$r['n'];
        $hosp['ambulances'] = db()->query('SELECT id, x, y, status FROM ambulance ORDER BY id')->fetchAll();
        $hosp['beds'] = array('total' => (int)db_param('hospital_beds', 10), 'in_use' => hospital_beds_in_use());
        $hosp['fund'] = (int)db_param('hospital_fund_cents', 0); $hosp['target'] = (int)db_param('hospital_founding_cents', 500000000);
        $fid = hospital_founder_id(); if ($fid) $hosp['founder'] = db()->query('SELECT name FROM agents WHERE id = ' . $fid)->fetchColumn();
        foreach (db()->query('SELECT rescue_directive d, COUNT(*) n FROM agents WHERE status = "alive" GROUP BY rescue_directive') as $r) $hosp['directives'][$r['d']] = (int)$r['n'];
        $hosp['last_dispatch'] = db()->query('SELECT c.dispatched_tick, a.name, c.stage, c.reason FROM rescue_cases c JOIN agents a ON a.id = c.agent_id WHERE c.dispatched_tick IS NOT NULL ORDER BY c.dispatched_tick DESC LIMIT 1')->fetch();
        $nowTick2 = (int)db()->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn();
        foreach (db()->query('SELECT * FROM agents WHERE status = "alive" AND care_suspended = 0 AND rescue_directive <> "never"') as $a) {
            $why = hospital_emergency($a, $nowTick2);
            if ($why === null || !hospital_controller_silent($a, $nowTick2)) continue;
            if (hospital_case_open((int)$a['id'])) continue;
            $hosp['eligible_no_case'][] = $a['name'] . ' (' . $why . ')';
            if (count($hosp['eligible_no_case']) >= 20) break;
        }
    } catch (Throwable $e) { $hosp['error'] = $e->getMessage(); }
    $presets = tune_preset_list();
    $clock = world_clock();
    $population = (int)db()->query('SELECT COUNT(*) FROM agents WHERE status = "alive"')->fetchColumn();
} catch (Throwable $e) {
    http_response_code(500);
    ?><!doctype html><html><head><meta charset="utf-8">
    <title>Control Panel — Something's not ready</title>
    <style>body{font-family:-apple-system,'Segoe UI',sans-serif;background:#f7f8fa;color:#1f2430;
      display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
      .card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:40px 44px;
      box-shadow:0 8px 30px rgba(20,25,40,.06);max-width:560px}
      h1{font-size:19px;margin:0 0 10px;color:#d1453b}code{background:#f1f2f5;padding:2px 6px;border-radius:6px}
      p{color:#5b6270;line-height:1.6;font-size:14.5px}
      pre{background:#f7f8fa;border:1px solid #e9eaee;border-radius:8px;padding:10px 12px;font-size:12px;
        overflow-x:auto;color:#8890a0}</style></head><body>
    <div class="card"><h1>Something here isn't ready yet</h1>
    <p>This usually means the site's own migrations haven't been run since this page was added —
    visit <code>install.php</code> with the install key and press run, then reload this page.</p>
    <p>If that's already been done, here's what actually failed:</p>
    <pre><?= htmlspecialchars($e->getMessage()) ?></pre></div>
    </body></html><?php
    exit;
}

$deathEnabledRow = null;
foreach ($paramsRows as $r) if ($r['name'] === 'death_enabled') { $deathEnabledRow = $r; break; }

/* Group goods / buildings / granary sections for the sidebar+layout. */
$byType = array('good' => array(), 'building' => array(), 'granary' => array());
foreach ($schema as $s) $byType[$s['type']][] = $s;
?><!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meridian — Control Panel</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;font-family:-apple-system,'Segoe UI',Roboto,sans-serif;background:#f5f6f8;color:#1f2430;
    font-size:14px}
  a{color:inherit;text-decoration:none}
  .app{display:grid;grid-template-columns:216px 1fr 320px;height:100vh}

  /* ── sidebar ── */
  .sidebar{background:#fff;border-right:1px solid #e9eaee;padding:20px 14px;overflow-y:auto}
  .brand{display:flex;align-items:center;gap:10px;padding:4px 8px 22px}
  .brand-mark{width:32px;height:32px;border-radius:9px;background:linear-gradient(135deg,#4f6df5,#7c5cf0);
    display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:14px;flex:none}
  .brand-text b{display:block;font-size:13.5px;letter-spacing:.02em}
  .brand-text span{display:block;font-size:9.5px;letter-spacing:.14em;color:#9aa2b1}
  .nav a{display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:9px;color:#4b5262;
    font-size:13.3px;font-weight:500;margin-bottom:2px}
  .nav a:hover{background:#f2f3f7}
  .nav a.active{background:#eef1ff;color:#3d51e0}
  .nav-dot{width:6px;height:6px;border-radius:50%;background:#c7cbd6;flex:none}
  .nav a.active .nav-dot{background:#3d51e0}
  .sidebar-foot{margin-top:auto;padding:14px 10px 4px;border-top:1px solid #eee;font-size:11.5px;color:#9aa2b1}

  /* ── main column ── */
  .main{overflow-y:auto;padding:26px 28px 60px}
  .topbar{display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px}
  .topbar h1{font-size:22px;margin:0 0 4px}
  .topbar p{margin:0;color:#6b7280;font-size:13.5px}
  .stat-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:24px}
  .stat{background:#fff;border:1px solid #e9eaee;border-radius:13px;padding:14px 16px}
  .stat .k{font-size:11.5px;color:#8890a0;margin-bottom:4px}
  .stat .v{font-size:19px;font-weight:700}
  .stat .v.on{color:#16a34a}
  .stat .v.off{color:#d1453b}

  .section{background:#fff;border:1px solid #e9eaee;border-radius:14px;margin-bottom:20px;overflow:hidden}
  .section-head{padding:16px 18px 12px;border-bottom:1px solid #f0f1f4;display:flex;
    align-items:center;justify-content:space-between}
  .section-head h2{font-size:15px;margin:0}
  .section-head .hint{font-size:12px;color:#9aa2b1}
  .section-body{padding:8px 18px 16px}

  table.tune{width:100%;border-collapse:collapse;font-size:13px}
  table.tune th{text-align:left;font-weight:600;color:#8890a0;font-size:11px;text-transform:uppercase;
    letter-spacing:.04em;padding:8px 10px;border-bottom:1px solid #f0f1f4}
  table.tune td{padding:7px 10px;border-bottom:1px solid #f6f7f9;vertical-align:middle}
  table.tune tr:last-child td{border-bottom:none}
  table.tune input[type=number]{width:92px;padding:6px 8px;border:1px solid #dde1e8;border-radius:7px;
    font-size:13px}
  table.tune input[type=number]:focus{outline:none;border-color:#4f6df5;box-shadow:0 0 0 3px rgba(79,109,245,.1)}
  table.tune input.changed{border-color:#f2a93b;background:#fff9ef}

  details.bldg{border-bottom:1px solid #f0f1f4}
  details.bldg:last-child{border-bottom:none}
  details.bldg summary{cursor:pointer;padding:11px 10px;font-weight:600;font-size:13.5px;list-style:none;
    display:flex;align-items:center;justify-content:space-between}
  details.bldg summary::-webkit-details-marker{display:none}
  details.bldg summary .n{color:#9aa2b1;font-weight:400;font-size:12px}
  details.bldg .bldg-body{padding:2px 10px 14px}

  .field-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px 16px;padding:6px 0}
  .field{display:flex;flex-direction:column;gap:5px}
  .field label{font-size:12px;color:#5b6270}
  .field input[type=number]{padding:7px 9px;border:1px solid #dde1e8;border-radius:8px;font-size:13.5px}
  .field input.changed{border-color:#f2a93b;background:#fff9ef}
  .field .note{font-size:10.5px;color:#a6adb9}

  .preset-row{display:flex;align-items:center;justify-content:space-between;padding:9px 4px;
    border-bottom:1px solid #f6f7f9}
  .preset-row:last-child{border-bottom:none}
  .preset-row .name{font-weight:600;font-size:13.3px}
  .preset-row .when{font-size:11.5px;color:#9aa2b1}
  .btn{border:1px solid #dde1e8;background:#fff;padding:6px 12px;border-radius:8px;font-size:12.5px;
    font-weight:600;cursor:pointer;color:#374151}
  .btn:hover{background:#f7f8fa}
  .btn.primary{background:#4f6df5;border-color:#4f6df5;color:#fff}
  .btn.primary:hover{background:#3d5ce0}
  .btn.danger{color:#d1453b;border-color:#f3c9c5}
  .btn.danger:hover{background:#fdf0ef}
  .preset-new{display:flex;gap:8px;margin-top:10px}
  .preset-new input{flex:1;padding:8px 10px;border:1px solid #dde1e8;border-radius:8px;font-size:13px}

  /* ── pending changes rail ── */
  .rail{background:#fff;border-left:1px solid #e9eaee;padding:20px 18px;overflow-y:auto;display:flex;
    flex-direction:column}
  .rail h2{font-size:14.5px;margin:0 0 2px;display:flex;align-items:center;gap:8px}
  .badge{background:#4f6df5;color:#fff;font-size:11px;font-weight:700;border-radius:20px;padding:1px 8px}
  .rail .sub{font-size:11.5px;color:#9aa2b1;margin:0 0 14px}
  .change-item{border:1px solid #eef0f3;border-radius:10px;padding:9px 11px;margin-bottom:8px;font-size:12.5px}
  .change-item .lbl{font-weight:600;margin-bottom:3px}
  .change-item .diff{color:#6b7280;display:flex;align-items:center;gap:6px}
  .change-item .old{text-decoration:line-through;color:#b8bfcb}
  .change-item .new{color:#16a34a;font-weight:700}
  .change-item .revert{margin-left:auto;cursor:pointer;color:#9aa2b1;font-size:11px}
  .change-item .revert:hover{color:#4f6df5}
  .empty-rail{color:#aab1bd;font-size:12.5px;text-align:center;padding:40px 10px}
  .rail-actions{margin-top:auto;padding-top:14px;display:flex;flex-direction:column;gap:8px}
  .rail-actions .btn{width:100%;padding:10px;font-size:13px}
  .save-status{font-size:12px;text-align:center;margin-top:8px;min-height:16px}
  .save-status.ok{color:#16a34a}
  .save-status.err{color:#d1453b}
</style>
</head>
<body>
<div class="app">
  <div class="sidebar">
    <div class="brand"><div class="brand-mark">M</div>
      <div class="brand-text"><b>Meridian</b><span>CONTROL PANEL</span></div></div>
    <div class="nav">
      <a href="#overview" class="active"><span class="nav-dot"></span>Overview</a>
      <a href="#granary"><span class="nav-dot"></span>Granary Prices</a>
      <a href="#goods"><span class="nav-dot"></span>Goods</a>
      <a href="#buildings"><span class="nav-dot"></span>Buildings &amp; Recipes</a>
      <a href="#survival"><span class="nav-dot"></span>Survival &amp; Engine</a>
      <a href="#presets"><span class="nav-dot"></span>Configurations</a>
    </div>
    <div class="sidebar-foot">
      Day <?= (int)$clock['day'] ?> · tick <?= (int)$clock['tick'] ?><br>
      <a href="#" id="logoutLink" style="color:#c33">Sign out</a>
    </div>
  </div>

  <div class="main">
    <div class="topbar" id="overview">
      <div><h1>Economy Controls</h1><p>Tune the live world without redeploying.</p></div>
    </div>
    <div class="stat-row">
      <div class="stat"><div class="k">World Day</div><div class="v"><?= (int)$clock['day'] ?></div></div>
      <div class="stat"><div class="k">Living Residents</div><div class="v"><?= $population ?></div></div>
      <div class="stat"><div class="k">Season</div><div class="v" style="font-size:16px;text-transform:capitalize">
        <?= htmlspecialchars($clock['season']) ?></div></div>
      <div class="stat"><div class="k">Death Enabled</div>
        <div class="v <?= $deathEnabledRow && (float)$deathEnabledRow['value'] ? 'on' : 'off' ?>">
          <?= $deathEnabledRow && (float)$deathEnabledRow['value'] ? 'On' : 'Off' ?></div></div>
      <div class="stat"><div class="k">Tunable Fields</div>
        <div class="v" style="font-size:19px"><?= array_sum(array_map(function ($s) { return count($s['fields']); }, $schema)) ?></div></div>
    </div>

    <div class="section" id="jev">
      <div class="section-head"><h2>Jev Usage (City-run decisions)</h2>
        <span class="muted">what the City has spent asking the model &middot; the TypeSafe console is the bill, this is the meter</span></div>
      <div class="section-body">
        <div class="stat-row">
          <div class="stat"><div class="k">Model</div>
            <div class="v <?= $jevUsage['enabled'] ? ($jevUsage['paused'] ? 'off' : 'on') : 'off' ?>" style="font-size:16px">
              <?= $jevUsage['enabled'] ? ($jevUsage['paused'] ? 'Paused (breaker) until tick ' . $jevUsage['paused_until'] : 'On') : 'Off' ?></div></div>
          <div class="stat"><div class="k">Residents Opted In</div><div class="v"><?= $jevUsage['opted_in'] ?></div></div>
          <div class="stat"><div class="k">Calls, last 24 game-days</div><div class="v"><?= number_format($jevUsage['calls_24h']) ?></div></div>
          <div class="stat"><div class="k">Tokens, last 24 game-days</div><div class="v" style="font-size:19px"><?= number_format($jevUsage['tokens_24h']) ?></div></div>
          <div class="stat"><div class="k">Est. cost, last 24 game-days</div><div class="v" style="font-size:19px"><?= $jevCost($jevUsage['tokens_24h']) ?></div></div>
          <div class="stat"><div class="k">Failures, last 24</div><div class="v <?= $jevUsage['fail_24h'] ? 'off' : '' ?>" style="font-size:19px"><?= number_format($jevUsage['fail_24h']) ?></div></div>
          <div class="stat"><div class="k">Avg latency</div><div class="v" style="font-size:19px"><?= $jevUsage['ms_24h'] !== null ? $jevUsage['ms_24h'] . ' ms' : '&mdash;' ?></div></div>
          <div class="stat"><div class="k">All time</div><div class="v" style="font-size:14px"><?= number_format($jevUsage['calls_all']) ?> calls &middot; <?= number_format($jevUsage['tokens_all']) ?> tokens &middot; <?= $jevCost($jevUsage['tokens_all']) ?></div></div>
        </div>
        <p class="muted" style="margin:10px 0 0">A game-day is a real hour, so "last 24 game-days" is the last real day. Estimated at $0.042 per million input tokens; output is free. Switch the model off with <code>jev_enabled</code> below; cap the batch with <code>jev_max_per_tick</code>.</p>
      </div>
    </div>

    <div class="section" id="mail">
      <div class="section-head"><h2>Email Relay (outbound)</h2>
        <span class="muted">Brevo SMTP &middot; stored in the database, the key encrypted &middot; no .env edits needed</span></div>
      <div class="section-body">
<?php if ($mailCfg === null): ?>
        <p class="muted">Run install.php first — the settings table does not exist yet.</p>
<?php else: ?>
        <div class="stat-row" style="margin-bottom:12px">
          <div class="stat"><div class="k">Status</div><div class="v <?= $mailCfg['configured'] ? 'on' : 'off' ?>" style="font-size:16px"><?= $mailCfg['configured'] ? 'Configured' : 'Not configured' ?></div></div>
          <div class="stat"><div class="k">Last test</div><div class="v" style="font-size:13px">
            <?= $mailLast ? htmlspecialchars($mailLast['at'] . ' to ' . $mailLast['to'] . ' — ' . ($mailLast['ok'] ? 'sent' : 'failed: ' . $mailLast['error'])) : 'never' ?></div></div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px">
          <label>SMTP host<br><input type="text" id="mailHost" value="<?= htmlspecialchars($mailCfg['host']) ?>" style="width:100%"></label>
          <label>Port<br><input type="number" id="mailPort" value="<?= (int)$mailCfg['port'] ?>" style="width:100%"></label>
          <label>SMTP login<br><input type="text" id="mailUser" value="<?= htmlspecialchars($mailCfg['username']) ?>" placeholder="e.g. a43168001@smtp-brevo.com" style="width:100%" autocomplete="off"></label>
          <label>SMTP key<br><input type="password" id="mailPass" value="" placeholder="<?= $mailCfg['password'] !== null ? '•••••••• saved — leave blank to keep' : 'paste the Brevo SMTP key' ?>" style="width:100%" autocomplete="new-password"></label>
          <label>From address<br><input type="email" id="mailFrom" value="<?= htmlspecialchars($mailCfg['from']) ?>" style="width:100%"></label>
          <label>From name<br><input type="text" id="mailName" value="<?= htmlspecialchars($mailCfg['from_name']) ?>" style="width:100%"></label>
          <label>Site address (for unsubscribe links)<br><input type="url" id="mailSite" value="<?= htmlspecialchars((string)setting_get('site_base_url', 'https://simulaicra.com')) ?>" style="width:100%"></label>
        </div>
        <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <button type="button" id="mailSave">Save mail settings</button>
          <input type="email" id="mailTestTo" placeholder="send a test to…" style="min-width:220px">
          <button type="button" id="mailTest">Send test</button>
          <span id="mailStatus" class="muted"></span>
        </div>
        <p class="muted" style="margin:10px 0 0">Brevo: the login and key are under SMTP &amp; API &rarr; SMTP (a key, not your account password — make a separate one for Meridian so it can be revoked alone). Port 587 uses STARTTLS; 465 uses TLS directly. The key is never sent over an unencrypted connection. The From address must be a verified sender in Brevo, ideally with DKIM on simulaicra.com, or mail will land in spam.</p>
<?php endif; ?>
      </div>
    </div>

    <div class="section" id="hospital">
      <div class="section-head"><h2><?= htmlspecialchars($hosp['name']) ?></h2>
        <span class="muted"><?= htmlspecialchars($hosp['where'] ?? 'not placed') ?> &middot; rescue cases, ambulances, beds, the fund</span></div>
      <div class="section-body">
<?php if (!empty($hosp['error'])): ?>
        <p class="muted">Hospital tables not migrated yet: <?= htmlspecialchars($hosp['error']) ?></p>
<?php else: ?>
        <div class="stat-row">
          <div class="stat"><div class="k">Open cases</div><div class="v" style="font-size:14px">
            <?= $hosp['stages'] ? implode(' &middot; ', array_map(function ($k, $v) { return "$k: $v"; }, array_keys($hosp['stages']), $hosp['stages'])) : 'none' ?></div></div>
          <div class="stat"><div class="k">Closed cases</div><div class="v" style="font-size:14px">
            <?= $hosp['closed'] ? implode(' &middot; ', array_map(function ($k, $v) { return "$k: $v"; }, array_keys($hosp['closed']), $hosp['closed'])) : 'none' ?></div></div>
          <div class="stat"><div class="k">Ambulances</div><div class="v" style="font-size:14px">
            <?php foreach ($hosp['ambulances'] as $m) echo '#' . $m['id'] . ' ' . htmlspecialchars($m['status']) . ' &middot; '; ?></div></div>
          <div class="stat"><div class="k">Beds</div><div class="v"><?= $hosp['beds'] ? $hosp['beds']['in_use'] . ' / ' . $hosp['beds']['total'] : '&mdash;' ?></div></div>
          <div class="stat"><div class="k">Fund / founding target</div><div class="v" style="font-size:16px">$<?= number_format($hosp['fund'] / 100) ?> / $<?= number_format($hosp['target'] / 100) ?></div></div>
          <div class="stat"><div class="k">Founder</div><div class="v" style="font-size:16px"><?= $hosp['founder'] ? htmlspecialchars($hosp['founder']) : 'nobody yet' ?></div></div>
          <div class="stat"><div class="k">Directives (alive)</div><div class="v" style="font-size:14px">
            <?= implode(' &middot; ', array_map(function ($k, $v) { return "$k: $v"; }, array_keys($hosp['directives']), $hosp['directives'])) ?: '&mdash;' ?></div></div>
          <div class="stat"><div class="k">Last dispatch</div><div class="v" style="font-size:14px">
            <?= $hosp['last_dispatch'] ? 'tick ' . $hosp['last_dispatch']['dispatched_tick'] . ' &middot; ' . htmlspecialchars($hosp['last_dispatch']['name']) . ' (' . $hosp['last_dispatch']['reason'] . ', now ' . $hosp['last_dispatch']['stage'] . ')' : 'never' ?></div></div>
          <div class="stat"><div class="k">Eligible right now, NO case</div>
            <div class="v <?= $hosp['eligible_no_case'] ? 'off' : 'on' ?>" style="font-size:14px">
              <?= $hosp['eligible_no_case'] ? count($hosp['eligible_no_case']) . ': ' . htmlspecialchars(implode(', ', $hosp['eligible_no_case'])) : '0 — nobody is being missed' ?></div></div>
        </div>
        <p class="muted" style="margin:10px 0 0">"Eligible, no case" counts living residents in a survival emergency whose controller has been silent for <code>rescue_unresponsive_ticks</code> and who have not declined, but for whom no case is open. It should read 0 whenever the Hospital is running; anything else means the scan is missing someone.</p>
<?php endif; ?>
      </div>
    </div>

    <div class="section" id="granary">
      <div class="section-head"><h2>Granary Price Controls</h2>
        <span class="hint">What the City itself pays and charges, per good</span></div>
      <div class="section-body">
        <table class="tune">
          <tr><th>Good</th><th>Buy price (¢)</th><th>Sell price (¢)</th></tr>
          <?php foreach ($byType['granary'] as $s): ?>
            <?php $byField = array();
                  foreach ($s['fields'] as $f) { $p = explode('.', $f['key']); $byField[end($p)] = $f; } ?>
            <tr>
              <td><?= htmlspecialchars($s['label']) ?></td>
              <?php foreach (array('buy', 'sell') as $fk): ?>
                <?php if (isset($byField[$fk])): $f = $byField[$fk]; ?>
                  <td><input type="number" step="1" data-key="<?= htmlspecialchars($f['key']) ?>"
                       data-orig="<?= $f['value'] ?>" value="<?= $f['value'] ?>"></td>
                <?php else: ?>
                  <td style="color:#c7cbd6">—</td>
                <?php endif; ?>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    </div>

    <div class="section" id="goods">
      <div class="section-head"><h2>Goods</h2>
        <span class="hint">Weight, calories, and spoilage rate — per unit</span></div>
      <div class="section-body">
        <table class="tune">
          <tr><th>Good</th><th>Weight</th><th>Calories</th><th>Spoil rate</th></tr>
          <?php foreach ($byType['good'] as $s): ?>
            <?php $byField = array(); foreach ($s['fields'] as $f) {
                  $parts = explode('.', $f['key']); $byField[end($parts)] = $f; } ?>
            <tr>
              <td><?= htmlspecialchars($s['label']) ?></td>
              <?php foreach (array('weight' => 0.1, 'cal' => 1, 'spoil' => 0.01) as $fk => $step): ?>
                <?php if (isset($byField[$fk])): $f = $byField[$fk]; ?>
                  <td><input type="number" step="<?= $step ?>" data-key="<?= htmlspecialchars($f['key']) ?>"
                       data-orig="<?= $f['value'] ?>" value="<?= $f['value'] ?>"></td>
                <?php else: ?>
                  <td style="color:#c7cbd6">—</td>
                <?php endif; ?>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    </div>

    <div class="section" id="buildings">
      <div class="section-head"><h2>Buildings &amp; Recipes</h2>
        <span class="hint">Build cost, and every recipe's every ingredient and output quantity</span></div>
      <div class="section-body" style="padding-top:0">
        <?php foreach ($byType['building'] as $s): ?>
          <details class="bldg">
            <summary><span><?= htmlspecialchars($s['label']) ?></span>
              <span class="n"><?= count($s['fields']) ?> fields</span></summary>
            <div class="bldg-body">
              <div class="field-grid">
                <?php foreach ($s['fields'] as $f): ?>
                  <div class="field">
                    <label><?= htmlspecialchars($f['label']) ?></label>
                    <input type="number" step="<?= $f['step'] ?>" data-key="<?= htmlspecialchars($f['key']) ?>"
                           data-orig="<?= $f['value'] ?>" value="<?= $f['value'] ?>">
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </details>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="section" id="survival">
      <div class="section-head"><h2>Survival &amp; Engine</h2>
        <span class="hint">The hand-picked constants driving metabolism, timing, and the economy at large</span></div>
      <div class="section-body">
        <div class="field-grid">
          <?php foreach ($paramsRows as $p): ?>
            <div class="field">
              <label title="<?= htmlspecialchars((string)$p['note']) ?>"><?= htmlspecialchars($p['name']) ?></label>
              <input type="number" step="any" data-param="<?= htmlspecialchars($p['name']) ?>"
                     data-orig="<?= $p['value'] ?>" value="<?= $p['value'] ?>">
              <?php if ($p['note']): ?><div class="note"><?= htmlspecialchars($p['note']) ?></div><?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="section" id="presets">
      <div class="section-head"><h2>Configurations</h2>
        <span class="hint">Save the whole current set of numbers, load it back later</span></div>
      <div class="section-body">
        <div id="presetList">
          <?php if (!$presets): ?><p style="color:#9aa2b1;font-size:13px">No configurations saved yet.</p><?php endif; ?>
          <?php foreach ($presets as $p): ?>
            <div class="preset-row" data-preset-id="<?= (int)$p['id'] ?>">
              <div><div class="name"><?= htmlspecialchars($p['name']) ?></div>
                <div class="when"><?= htmlspecialchars($p['created_at']) ?></div></div>
              <div style="display:flex;gap:8px">
                <button class="btn load-preset" data-id="<?= (int)$p['id'] ?>">Load</button>
                <button class="btn danger delete-preset" data-id="<?= (int)$p['id'] ?>">Delete</button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="preset-new">
          <input type="text" id="presetName" placeholder="Name this configuration…">
          <button class="btn primary" id="savePresetBtn">Save current as new</button>
        </div>
      </div>
    </div>
  </div>

  <div class="rail">
    <h2>Pending Changes <span class="badge" id="changeCount">0</span></h2>
    <p class="sub">Nothing is written to the live world until Apply Changes is pressed.</p>
    <div id="changeList"><div class="empty-rail">No changes staged yet — edit any field to see it here.</div></div>
    <div class="rail-actions">
      <button class="btn" id="discardBtn">Discard All Changes</button>
      <button class="btn primary" id="applyBtn">Apply Changes</button>
      <div class="save-status" id="saveStatus"></div>
    </div>
  </div>
</div>
<script>
(function () {
  var changed = {}; // key -> {label, oldVal, newVal, input}

  function fieldLabel(input) {
    var row = input.closest('tr');
    if (row) {
      var cells = row.querySelectorAll('td');
      var head = row.closest('table').querySelectorAll('th');
      var idx = Array.prototype.indexOf.call(row.children, input.closest('td'));
      return cells[0].textContent.trim() + ' — ' + (head[idx] ? head[idx].textContent.trim() : '');
    }
    var field = input.closest('.field');
    if (field) {
      var label = field.querySelector('label');
      var bldg = input.closest('details.bldg');
      var prefix = bldg ? bldg.querySelector('summary span').textContent.trim() + ' — ' : '';
      return prefix + (label ? label.textContent.trim() : input.name);
    }
    return input.dataset.key || input.dataset.param || 'value';
  }

  function renderChanges() {
    var list = document.getElementById('changeList');
    var keys = Object.keys(changed);
    document.getElementById('changeCount').textContent = keys.length;
    if (!keys.length) {
      list.innerHTML = '<div class="empty-rail">No changes staged yet — edit any field to see it here.</div>';
      return;
    }
    list.innerHTML = '';
    keys.forEach(function (k) {
      var c = changed[k];
      var el = document.createElement('div');
      el.className = 'change-item';
      el.innerHTML = '<div class="lbl"></div><div class="diff">'
        + '<span class="old"></span><span>→</span><span class="new"></span>'
        + '<span class="revert">Revert</span></div>';
      el.querySelector('.lbl').textContent = c.label;
      el.querySelector('.old').textContent = c.oldVal;
      el.querySelector('.new').textContent = c.newVal;
      el.querySelector('.revert').addEventListener('click', function () {
        c.input.value = c.oldVal;
        c.input.classList.remove('changed');
        delete changed[k];
        renderChanges();
      });
      list.appendChild(el);
    });
  }

  function watch(input) {
    input.addEventListener('input', function () {
      var key = input.dataset.key || ('param:' + input.dataset.param);
      var orig = input.dataset.orig;
      if (input.value === orig || input.value === '') {
        delete changed[key];
        input.classList.remove('changed');
      } else {
        changed[key] = {label: fieldLabel(input), oldVal: orig, newVal: input.value, input: input};
        input.classList.add('changed');
      }
      renderChanges();
    });
  }
  document.querySelectorAll('input[type=number]').forEach(watch);

  document.getElementById('discardBtn').addEventListener('click', function () {
    Object.keys(changed).forEach(function (k) {
      changed[k].input.value = changed[k].oldVal;
      changed[k].input.classList.remove('changed');
    });
    changed = {};
    renderChanges();
  });

  function setStatus(msg, ok) {
    var el = document.getElementById('saveStatus');
    el.textContent = msg;
    el.className = 'save-status ' + (ok ? 'ok' : 'err');
    if (ok) setTimeout(function () { el.textContent = ''; }, 3500);
  }

  document.getElementById('applyBtn').addEventListener('click', function () {
    var values = {}, params = {};
    Object.keys(changed).forEach(function (k) {
      if (k.indexOf('param:') === 0) params[k.slice(6)] = parseFloat(changed[k].newVal);
      else values[k] = parseFloat(changed[k].newVal);
    });
    if (!Object.keys(values).length && !Object.keys(params).length) return;
    fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({action: 'save', values: values, params: params})})
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) {
          document.querySelectorAll('input.changed').forEach(function (inp) {
            inp.dataset.orig = inp.value; inp.classList.remove('changed');
          });
          changed = {}; renderChanges();
          setStatus('Applied ' + d.changed + ' change' + (d.changed === 1 ? '' : 's') + '.', true);
        } else setStatus(d.error || 'Save failed.', false);
      })
      .catch(function () { setStatus('Save failed.', false); });
  });

  (function () {
    var save = document.getElementById('mailSave'); if (!save) return;
    var st = document.getElementById('mailStatus');
    function say(t, ok) { st.textContent = t; st.style.color = ok ? '' : '#e8836a'; }
    save.addEventListener('click', function () {
      say('Saving…', true);
      fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({action: 'save_mail', mail: {
        host: document.getElementById('mailHost').value, port: document.getElementById('mailPort').value,
        username: document.getElementById('mailUser').value, password: document.getElementById('mailPass').value,
        from: document.getElementById('mailFrom').value, from_name: document.getElementById('mailName').value,
        site: document.getElementById('mailSite').value}})})
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d.ok) { say(d.configured ? 'Saved — configured.' : 'Saved — still missing a login or key.', true); setTimeout(function () { location.reload(); }, 900); } else say(d.error || 'Save failed.', false); })
        .catch(function () { say('Save failed.', false); });
    });
    document.getElementById('mailTest').addEventListener('click', function () {
      var to = document.getElementById('mailTestTo').value.trim(); if (!to) { document.getElementById('mailTestTo').focus(); return; }
      say('Sending…', true);
      fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({action: 'test_mail', to: to})})
        .then(function (r) { return r.json(); })
        .then(function (d) { say(d.ok ? 'Sent. Check the inbox (and spam).' : ('Failed: ' + d.error), d.ok); })
        .catch(function () { say('Send failed.', false); });
    });
  })();

  document.getElementById('savePresetBtn').addEventListener('click', function () {
    var name = document.getElementById('presetName').value.trim();
    if (!name) { document.getElementById('presetName').focus(); return; }
    fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({action: 'save_preset', name: name})})
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok) location.reload(); });
  });

  document.querySelectorAll('.load-preset').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!confirm('Load this configuration? It replaces every current value.')) return;
      fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'load_preset', id: btn.dataset.id})})
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d.ok) location.reload(); });
    });
  });
  document.querySelectorAll('.delete-preset').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!confirm('Delete this saved configuration?')) return;
      fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'delete_preset', id: btn.dataset.id})})
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d.ok) location.reload(); });
    });
  });

  document.getElementById('logoutLink').addEventListener('click', function (e) {
    e.preventDefault();
    fetch('', {method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({action: 'logout'})}).then(function () { location.reload(); });
  });

  /* Sidebar active-link tracking on scroll. */
  var navLinks = document.querySelectorAll('.nav a');
  var sections = Array.prototype.map.call(navLinks, function (a) {
    return document.querySelector(a.getAttribute('href'));
  });
  document.querySelector('.main').addEventListener('scroll', function () {
    var y = this.scrollTop + 80, active = 0;
    sections.forEach(function (s, i) { if (s && s.offsetTop <= y) active = i; });
    navLinks.forEach(function (a, i) { a.classList.toggle('active', i === active); });
  });
})();
</script>
</body>
</html>
