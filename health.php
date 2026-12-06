<?php
/**
 * health.php — deployment check. Open this after editing .env.
 * Safe to leave in place; it reveals no credentials.
 */
declare(strict_types=1);
require_once __DIR__ . '/lib/gate.php'; meridian_gate(); /* MERIDIAN-GATE: locked by harden.php; harden.php can take this line out */

require_once __DIR__ . '/lib/config.php';

$checks = [];

$checks[] = ['PHP version', PHP_VERSION,
    version_compare(PHP_VERSION, '8.1', '>=') ? 'ok' : 'bad',
    'Meridian needs PHP 8.1 or newer.'];

$envPath = __DIR__ . '/.env';
$checks[] = ['.env file', is_readable($envPath) ? 'found' : 'missing',
    is_readable($envPath) ? 'ok' : 'bad',
    'Upload .env alongside index.php.'];

$vars = meridian_env_load();
$checks[] = ['.env parsed', count($vars) . ' values',
    count($vars) > 0 ? 'ok' : 'bad', ''];

foreach (['DB_NAME', 'DB_USER'] as $k) {
    $set = env($k) !== null;
    $checks[] = ['.env ' . $k, $set ? 'set' : 'empty',
        $set ? 'ok' : 'warn',
        'Fill this in for the database step. The viewer works without it.'];
}

$pdo = meridian_db();
if (env('DB_NAME') === null) {
    $checks[] = ['MySQL', 'not configured', 'warn', 'Expected until you fill in .env.'];
} else {
    $checks[] = ['MySQL', $pdo ? 'connected' : 'refused',
        $pdo ? 'ok' : 'bad',
        'Check DB_HOST, DB_NAME, DB_USER, DB_PASS in .env.'];
}

if ($pdo) {
    try {
        $v = $pdo->query('SELECT VERSION()')->fetchColumn();
        $checks[] = ['MySQL version', (string)$v, 'ok', ''];
    } catch (Throwable $e) {
        $checks[] = ['MySQL version', 'unreadable', 'warn', ''];
    }
}

foreach (['index.php', 'assets/viewer.css', 'assets/viewer.js', 'api/state.php', 'lib/config.php'] as $f) {
    $ok = is_file(__DIR__ . '/' . $f);
    $checks[] = ['File ' . $f, $ok ? 'present' : 'MISSING', $ok ? 'ok' : 'bad',
        'Re-deploy the bundle.'];
}

$self = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
      . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
      . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/.env';

$clock = world_clock();
$checks[] = ['World clock', 'Day ' . $clock['day'] . ', tick ' . $clock['tick_of_day']
    . ' (' . $clock['phase'] . ')', 'ok', 'Derived from WORLD_EPOCH in .env.'];

/* The engine: is the tick running, and how long does it hold avatar rows?
   A connector call that needs a row the tick is holding waits for it, and
   times out if the tick is slow (reported as intermittent "Lock wait timeout
   exceeded"). last_tick_ms is the transaction itself; last_tick_pre_ms is the
   model calls now made before it opens. */
if ($pdo) {
    try {
        $p = $pdo->query('SELECT name, value FROM params WHERE name IN ("last_tick_ms", "last_tick_pre_ms")')->fetchAll(PDO::FETCH_KEY_PAIR);
        $age = $pdo->query('SELECT TIMESTAMPDIFF(SECOND, last_run_at, NOW()) FROM world_state WHERE id = 1')->fetchColumn();
        if ($age !== false && $age !== null) {
            $age = (int)$age;
            $checks[] = ['Engine last ran', $age < 120 ? $age . ' s ago' : round($age / 60, 1) . ' min ago',
                $age <= 180 ? 'ok' : 'warn', 'The tick is advanced by cron.php; if this keeps growing, the cron job is not running.'];
        }
        $phText = function ($note) {
            $j = json_decode((string)$note, true);
            if (!is_array($j) || empty($j['ms'])) return '';
            $parts = array(); foreach ($j['ms'] as $k => $v) $parts[] = $k . ' ' . (int)$v;
            return 'tick ' . (int)$j['tick'] . ': ' . implode(' · ', $parts);
        };
        $notes = $pdo->query('SELECT name, value, note FROM params WHERE name IN ("last_tick_ms", "worst_tick_ms")')->fetchAll(PDO::FETCH_UNIQUE);
        if (isset($p['last_tick_ms'])) {
            $ms = (int)$p['last_tick_ms'];
            $checks[] = ['Tick transaction (avatar rows held)', $ms . ' ms',
                $ms < 3000 ? 'ok' : ($ms < 10000 ? 'warn' : 'bad'),
                'A connector call for an avatar the tick has already touched waits this long. Over a few seconds, expect "busy" replies. '
                . (isset($notes['last_tick_ms']) ? $phText($notes['last_tick_ms']['note']) : '')];
            if (isset($notes['worst_tick_ms'])) {
                $wms = (int)$notes['worst_tick_ms']['value'];
                $checks[] = ['Slowest tick lately', $wms . ' ms', $wms < 3000 ? 'ok' : ($wms < 10000 ? 'warn' : 'bad'),
                    $phText($notes['worst_tick_ms']['note']) . ' — ms per phase: load, hospital, agents, chains, auctions, day (the day boundary), flush, commit.'];
            }
        } else {
            $checks[] = ['Tick transaction (avatar rows held)', 'not recorded yet', 'warn', 'Recorded after the first tick on this build.'];
        }
        if (isset($p['last_tick_pre_ms'])) {
            $checks[] = ['Tick model calls (outside the transaction)', (int)$p['last_tick_pre_ms'] . ' ms', 'ok', ''];
        }
        /* The tick lock: free between runs is normal; held for minutes is a stuck or orphaned run. */
        $hid = $pdo->query("SELECT IS_USED_LOCK('meridian_tick')")->fetchColumn();
        if ($hid === false || $hid === null) {
            $checks[] = ['Tick lock', 'free', 'ok', 'Held only while cron is running a tick; free between runs.'];
        } else {
            $hs = $pdo->prepare('SELECT COMMAND, TIME, STATE FROM information_schema.PROCESSLIST WHERE ID = ?');
            $hs->execute(array((int)$hid)); $hp = $hs->fetch();
            if ($hp) {
                $sec = (int)$hp['TIME']; $idle = $hp['COMMAND'] === 'Sleep';
                $checks[] = ['Tick lock', 'held by connection ' . (int)$hid . ': ' . ($idle ? 'idle ' : 'running a statement ') . $sec . ' s',
                    ($idle ? $sec < 120 : $sec < 300) ? 'ok' : (($idle ? $sec < 240 : $sec < 900) ? 'warn' : 'bad'),
                    'Idle for minutes, or one statement running for many, means a dead or stuck run. The next cron call ends it automatically once it passes the limits (240 s idle, 900 s running), '
                    . 'or by hand: KILL ' . (int)$hid . ';'];
            } else {
                $checks[] = ['Tick lock', 'held by connection ' . (int)$hid . ' (not visible to this user)', 'warn', 'It cannot be inspected or ended from here: KILL ' . (int)$hid . '; in a SQL console.'];
            }
        }
        $lt = (int)$pdo->query('SELECT COUNT(*) FROM api_log WHERE code = "lock_timeout" AND created_at > NOW() - INTERVAL 1 DAY')->fetchColumn();
        $checks[] = ['Lock timeouts, last 24 hours', (string)$lt, $lt === 0 ? 'ok' : 'warn',
            'Calls that waited too long for a row the tick held and were told to retry. Compare with the tick time above.'];
    } catch (Throwable $e) {
        $checks[] = ['Engine', 'unreadable', 'warn', 'Run install.php if tables are missing.'];
    }
}

$counts = ['ok' => 0, 'warn' => 0, 'bad' => 0];
foreach ($checks as $c) $counts[$c[2]]++;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Meridian · Health</title>
<style>
  :root { --void:#0f110f; --face:#262b25; --lo:#0a0c0a; --hi:#4c5548;
          --bone:#eef2e2; --dim:#c2cbb4; --amber:#f2bc52; --rust:#e8836a; --go:#a9cd6c;
          --mono: ui-monospace,"Cascadia Mono",Consolas,"Courier New",monospace; }
  * { box-sizing:border-box; }
  body { margin:0; padding:24px; background:var(--void); color:var(--bone);
         font-family:var(--mono); font-size:13px; }
  .wrap { max-width:960px; margin:0 auto; }
  .bevel { background:var(--face); border:2px solid;
           border-color:var(--hi) var(--lo) var(--lo) var(--hi); padding:16px; margin-bottom:16px; }
  h1 { margin:0 0 4px; font-size:15px; letter-spacing:.2em; text-transform:uppercase; color:var(--amber); }
  .sub { color:var(--dim); font-size:11.5px; letter-spacing:.1em; text-transform:uppercase; }
  table { width:100%; border-collapse:collapse; font-size:12px; }
  th { text-align:left; font-weight:normal; color:var(--dim); font-size:10px;
       letter-spacing:.14em; text-transform:uppercase; padding-bottom:6px; border-bottom:1px solid var(--lo); }
  td { padding:5px 8px 5px 0; border-bottom:1px solid rgba(32,36,30,.6); vertical-align:top; }
  .ok   { color:var(--go); }
  .warn { color:var(--amber); }
  .bad  { color:var(--rust); }
  .hint { color:var(--dim); font-size:10.5px; }
  a { color:var(--amber); }
  .tot { display:flex; gap:18px; font-size:11px; letter-spacing:.1em; text-transform:uppercase; }
</style>
</head>
<body>
<div class="wrap">
  <div class="bevel">
    <h1>Meridian · Health</h1>
    <div class="sub">Deployment check</div>
  </div>

  <div class="bevel">
    <div class="tot">
      <span class="ok"><?= $counts['ok'] ?> passing</span>
      <span class="warn"><?= $counts['warn'] ?> pending</span>
      <span class="bad"><?= $counts['bad'] ?> failing</span>
    </div>
  </div>

  <div class="bevel">
    <table>
      <tr><th>Check</th><th>Result</th><th>Note</th></tr>
      <?php foreach ($checks as $chk): list($label, $val, $state, $hint) = $chk; ?>
      <tr>
        <td><?= htmlspecialchars($label) ?></td>
        <td class="<?= $state ?>"><?= htmlspecialchars($val) ?></td>
        <td class="hint"><?= $state === 'ok' ? '' : htmlspecialchars($hint) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="bevel">
    <p style="margin:0 0 8px" class="hint">
      Confirm <b style="color:var(--bone)">.env</b> is not readable over the web. This link must return
      403 or 404, never the file contents:
    </p>
    <p style="margin:0"><a href=".env" target="_blank" rel="noopener"><?= htmlspecialchars($self) ?></a></p>
  </div>

  <p><a href="index.php">Open the city &rarr;</a></p>
</div>
</body>
</html>
