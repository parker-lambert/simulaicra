<?php
/**
 * install.php — creates and upgrades the schema. Safe to re-run; migrations
 * are versioned and each applies once.
 *
 * Protected by INSTALL_KEY in .env. Add a line like:
 *     INSTALL_KEY=some-long-random-string
 */

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/economy.php';

/* Show the fault. A blank 500 on the page whose whole job is repairing the
   database is the least useful thing this file could do. */
ini_set('display_errors', '0');
set_exception_handler(function ($e) { meridian_page_fatal($e); });
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        meridian_page_fatal(null, $e['message'], $e['file'], $e['line']);
    }
});

function meridian_page_fatal($ex = null, $msg = null, $file = null, $line = null)
{
    if (headers_sent()) { echo '<pre style="color:#e8836a">' . htmlspecialchars(
        $ex ? $ex->getMessage() : (string)$msg) . '</pre>'; return; }
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $m = $ex ? get_class($ex) . ': ' . $ex->getMessage() : (string)$msg;
    $w = $ex ? basename($ex->getFile()) . ':' . $ex->getLine()
             : basename((string)$file) . ':' . (int)$line;
    echo '<body style="background:#0f110f;color:#eef2e2;font-family:ui-monospace,monospace;padding:28px">'
       . '<h1 style="color:#f2bc52;font-size:15px;letter-spacing:.2em">MERIDIAN · INSTALL FAILED</h1>'
       . '<p style="color:#e8836a">' . htmlspecialchars($m) . '</p>'
       . '<p style="color:#c2cbb4">at ' . htmlspecialchars($w) . '</p>'
       . '<p style="color:#94a086">Send this to whoever is building the city. '
       . 'Nothing was left half-applied that a second run cannot finish.</p></body>';
}

$key      = env('INSTALL_KEY');
$given    = isset($_REQUEST['key']) ? (string)$_REQUEST['key'] : '';
$unlocked = ($key !== null && $key !== '' && hash_equals($key, $given));

$log = array();
$ran = false;
if ($unlocked && isset($_POST['run'])) {
    $log = db_migrate();
    $ran = true;
}

$pdo = meridian_db();
$connected = ($pdo !== null);
$applied = array();
if ($connected) {
    try { $applied = db_applied_versions(); } catch (Exception $e) { $applied = array(); }
}
$pending = array();
foreach (migrations() as $v => $m) if (!in_array($v, $applied, true)) $pending[$v] = $m[0];

$agents = null;
if ($connected) {
    try { $agents = (int)$pdo->query('SELECT COUNT(*) FROM agents')->fetchColumn(); }
    catch (Exception $e) { $agents = null; }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Meridian · Install</title>
<style>
  :root { --void:#0f110f; --face:#262b25; --panel:#171a16; --lo:#0a0c0a; --hi:#4c5548;
          --bone:#eef2e2; --dim:#c2cbb4; --amber:#f2bc52; --rust:#e8836a; --go:#a9cd6c;
          --mono: ui-monospace,"Cascadia Mono",Consolas,"Courier New",monospace; }
  * { box-sizing:border-box; }
  body { margin:0; padding:24px; background:var(--void); color:var(--bone);
         font-family:var(--mono); font-size:13px; line-height:1.5; }
  .wrap { max-width:960px; margin:0 auto; }
  .bevel { background:var(--face); border:2px solid;
           border-color:var(--hi) var(--lo) var(--lo) var(--hi); padding:16px; margin-bottom:16px; }
  h1 { margin:0; font-size:15px; letter-spacing:.2em; text-transform:uppercase; color:var(--amber); }
  h2 { margin:0 0 10px; font-size:10px; letter-spacing:.2em; text-transform:uppercase;
       color:var(--dim); border-bottom:1px solid var(--lo); padding-bottom:5px; }
  .sub { color:var(--dim); font-size:11.5px; letter-spacing:.1em; text-transform:uppercase; }
  code, pre { background:var(--void); padding:2px 6px; color:var(--amber); }
  pre { padding:10px 12px; overflow:auto; margin:8px 0; }
  button { font-family:var(--mono); font-size:12px; letter-spacing:.12em; text-transform:uppercase;
           padding:9px 20px; cursor:pointer; color:var(--bone); background:var(--face);
           border:2px solid; border-color:var(--hi) var(--lo) var(--lo) var(--hi); }
  button:hover { background:#333a31; }
  input { font-family:var(--mono); font-size:13px; padding:8px; background:var(--void);
          color:var(--bone); border:2px solid; border-color:var(--lo) var(--hi) var(--hi) var(--lo);
          width:100%; max-width:340px; }
  .row { display:flex; justify-content:space-between; padding:3px 0; gap:12px; }
  .row span:first-child { color:var(--dim); }
  .ok{color:var(--go)} .bad{color:var(--rust)} .warn{color:var(--amber)}
  .log div { font-size:11px; padding:1px 0; }
  .log .ok::before{content:"+ ";color:var(--go)}
  .log .skip::before{content:"- ";color:var(--dim)}
  .log .err::before{content:"! ";color:var(--rust)}
  .log .skip,.log .err{color:var(--dim)}
  a { color:var(--amber); }
</style>
</head>
<body><div class="wrap">

<div class="bevel">
  <h1>Meridian · Install</h1>
  <div class="sub">Schema and seed data</div>
</div>

<?php if ($key === null || $key === ''): ?>
  <div class="bevel">
    <h2>Set an install key first</h2>
    <p>Add this line to <code>.env</code>, then reload with <code>?key=…</code>:</p>
    <pre>INSTALL_KEY=<?= htmlspecialchars(bin2hex(random_bytes(12))) ?></pre>
    <p class="sub">A fresh suggestion is generated on each load. Any long random string works.</p>
  </div>

<?php elseif (!$unlocked): ?>
  <div class="bevel">
    <h2>Install key</h2>
    <form method="get">
      <input type="password" name="key" autofocus placeholder="value of INSTALL_KEY in .env">
      <div style="margin-top:12px"><button type="submit">Unlock</button></div>
    </form>
  </div>

<?php else: ?>

  <div class="bevel">
    <h2>Database</h2>
    <div class="row"><span>Connection</span>
      <span class="<?= $connected ? 'ok' : 'bad' ?>"><?= $connected ? 'connected' : 'FAILED' ?></span></div>
    <div class="row"><span>Name</span><span><?= htmlspecialchars((string)env('DB_NAME', '—')) ?></span></div>
    <div class="row"><span>Migrations applied</span>
      <span><?= $applied ? implode(', ', $applied) : 'none' ?></span></div>
    <div class="row"><span>Pending</span>
      <span class="<?= $pending ? 'warn' : 'ok' ?>"><?= $pending ? implode(', ', array_keys($pending)) : 'none' ?></span></div>
    <?php if ($agents !== null): ?>
      <div class="row"><span>Residents registered</span><span><?= $agents ?></span></div>
    <?php endif; ?>
  </div>

  <?php if (!$connected): ?>
    <div class="bevel">
      <h2>Cannot continue</h2>
      <p>Fill in <code>DB_NAME</code>, <code>DB_USER</code> and <code>DB_PASS</code> in
      <code>.env</code>, then reload. <a href="health.php">health.php</a> reports more detail.</p>
    </div>
  <?php else: ?>
    <?php if ($ran): ?>
      <div class="bevel">
        <h2>Result</h2>
        <div class="log">
          <?php foreach ($log as $entry): list($k, $v, $label) = $entry; ?>
            <div class="<?= $k ?>"><?= (int)$v ?> — <?= htmlspecialchars($label) ?></div>
          <?php endforeach; ?>
          <?php if (!$log): ?><div class="skip">Nothing to do.</div><?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="bevel">
      <h2><?= $pending ? 'Apply pending migrations' : 'Up to date' ?></h2>
      <?php if ($pending): ?>
        <ul style="margin:0 0 12px 18px;padding:0;color:var(--dim)">
          <?php foreach ($pending as $v => $label): ?>
            <li><?= (int)$v ?> — <?= htmlspecialchars($label) ?></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p style="color:var(--dim);margin:0 0 12px">The schema matches this build.</p>
      <?php endif; ?>
      <form method="post">
        <input type="hidden" name="key" value="<?= htmlspecialchars($given) ?>">
        <button type="submit" name="run" value="1"><?= $pending ? 'Run migrations' : 'Re-check' ?></button>
      </form>
    </div>

    <?php
      $gaps = array();
      try {
        foreach (db_schema_report() as $t => $r) {
          if (!$r['exists']) $gaps[] = $t . ' — table missing';
          elseif ($r['missing_columns']) $gaps[] = $t . ' — missing ' . implode(', ', $r['missing_columns']);
        }
      } catch (Exception $e) { $gaps[] = 'could not read the schema: ' . $e->getMessage(); }
    ?>
    <div class="bevel">
      <h2><?= $gaps ? 'Schema gaps' : 'Schema check' ?></h2>
      <?php if (!$gaps): ?>
        <p class="hint" style="margin:0;color:var(--go)">Every table and column this build
        expects is present.</p>
      <?php else: ?>
        <p class="hint" style="margin:0 0 8px;color:var(--rust)">These are missing. Endpoints
        that need them will fail until the migrations complete.</p>
        <ul style="margin:0 0 0 18px;padding:0;color:var(--bone)">
          <?php foreach ($gaps as $g): ?><li><?= htmlspecialchars($g) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

    <div class="bevel">
      <h2>Then</h2>
      <div class="row"><span>Watch the city</span><a href="index.php">index.php</a></div>
      <div class="row"><span>Agent entry point</span><a href="api/rules">api/rules</a></div>
      <div class="row"><span>Orientation text</span><a href="api/welcome">api/welcome</a></div>
      <div class="row"><span>Endpoint index</span><a href="api/">api/</a></div>
      <div class="row"><span>Health of the city</span><a href="api/selftest.php">api/selftest.php</a></div>
    </div>
  <?php endif; ?>
<?php endif; ?>

</div></body></html>
