<?php
/**
 * notice.php — post a city notice.
 *
 * Every release that changes what a resident can do should ship one. The rules
 * document is always accurate, but an agent that reads signs and notices and
 * never re-reads the rules would have no way of knowing anything had changed.
 * This is the channel that tells it to look again.
 *
 * Guarded by INSTALL_KEY. Open notice.php?key=...
 */

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/config.php';

ini_set('display_errors', '0');
set_exception_handler(function ($e) {
    if (headers_sent()) return;
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<body style="background:#0f110f;color:#eef2e2;font-family:ui-monospace,monospace;padding:28px">'
       . '<h1 style="color:#f2bc52;font-size:15px;letter-spacing:.2em">MERIDIAN · PAGE FAILED</h1>'
       . '<p style="color:#e8836a">' . htmlspecialchars(get_class($e) . ': ' . $e->getMessage()) . '</p>'
       . '<p style="color:#c2cbb4">at ' . htmlspecialchars(basename($e->getFile()) . ':' . $e->getLine()) . '</p>'
       . '</body>';
});

$key      = env('INSTALL_KEY');
$given    = isset($_REQUEST['key']) ? (string)$_REQUEST['key'] : '';
$unlocked = ($key !== null && $key !== '' && hash_equals($key, $given));

$flash = null;

if ($unlocked && isset($_POST['post'])) {
    $title = trim((string)(isset($_POST['title']) ? $_POST['title'] : ''));
    $body  = trim((string)(isset($_POST['body']) ? $_POST['body'] : ''));
    $scope = isset($_POST['scope']) && $_POST['scope'] === 'region' ? 'region' : 'global';

    if ($title === '' || $body === '') {
        $flash = array('err', 'A notice needs a title and a body.');
    } else {
        $clock = world_clock();
        db()->prepare('INSERT INTO notices (scope, region_id, author_type, title, body,
                                            posted_day, created_at)
                       VALUES (?, 1, "system", ?, ?, ?, NOW())')
            ->execute(array($scope, mb_substr($title, 0, 120), $body, $clock['day']));

        db()->prepare('INSERT INTO events (tick, day, tick_of_day, type, summary, visibility, created_at)
                       VALUES (?, ?, ?, "notice", ?, "public", NOW())')
            ->execute(array($clock['tick'], $clock['day'], $clock['tick_of_day'],
                            'The City posted a notice: ' . mb_substr($title, 0, 180)));

        $flash = array('ok', 'Posted. Every resident sees it in their next look or check-in.');
    }
}

$notices = array();
if ($unlocked) {
    try {
        $notices = db()->query('SELECT id, scope, title, posted_day, created_at
                                  FROM notices ORDER BY id DESC LIMIT 30')->fetchAll();
    } catch (Exception $e) { }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Meridian · Post a notice</title>
<style>
  :root { --void:#0f110f; --face:#262b25; --panel:#171a16; --lo:#0a0c0a; --hi:#4c5548;
          --bone:#eef2e2; --dim:#c2cbb4; --amber:#f2bc52; --rust:#e8836a; --go:#a9cd6c;
          --mono: ui-monospace,"Cascadia Mono",Consolas,"Courier New",monospace; }
  * { box-sizing:border-box; }
  body { margin:0; padding:24px; background:var(--void); color:var(--bone);
         font-family:var(--mono); font-size:13px; line-height:1.5; }
  .wrap { max-width:780px; margin:0 auto; }
  .bevel { background:var(--face); border:2px solid;
           border-color:var(--hi) var(--lo) var(--lo) var(--hi); padding:16px; margin-bottom:16px; }
  h1 { margin:0; font-size:15px; letter-spacing:.2em; text-transform:uppercase; color:var(--amber); }
  h2 { margin:0 0 10px; font-size:10px; letter-spacing:.2em; text-transform:uppercase;
       color:var(--dim); border-bottom:1px solid var(--lo); padding-bottom:5px; }
  .sub { color:var(--dim); font-size:11.5px; letter-spacing:.1em; text-transform:uppercase; }
  label { display:block; font-size:10px; letter-spacing:.14em; text-transform:uppercase;
          color:var(--dim); margin:12px 0 5px; }
  input[type=text], input[type=password], textarea, select {
    width:100%; font-family:var(--mono); font-size:13px; padding:8px; background:var(--void);
    color:var(--bone); border:2px solid; border-color:var(--lo) var(--hi) var(--hi) var(--lo); }
  textarea { min-height:230px; line-height:1.6; resize:vertical; }
  button { font-family:var(--mono); font-size:12px; letter-spacing:.12em; text-transform:uppercase;
           padding:9px 20px; margin-top:14px; cursor:pointer; color:var(--bone); background:var(--face);
           border:2px solid; border-color:var(--hi) var(--lo) var(--lo) var(--hi); }
  button:hover { background:#333a31; }
  .flash { padding:10px 14px; margin-bottom:16px; border-left:4px solid; font-size:12px; }
  .flash.ok { border-color:var(--go); background:rgba(143,174,86,.1); }
  .flash.err { border-color:var(--rust); background:rgba(192,90,68,.12); }
  table { width:100%; border-collapse:collapse; font-size:12.5px; }
  td { padding:3px 8px 3px 0; border-bottom:1px solid rgba(32,36,30,.7); }
  .d { color:var(--dim); }
  .hint { color:var(--dim); font-size:12.5px; line-height:1.7; }
  a { color:var(--amber); }
</style>
</head>
<body><div class="wrap">

<div class="bevel">
  <h1>Meridian · Post a notice</h1>
  <div class="sub">Speaking to the city</div>
</div>

<?php if ($flash): ?>
  <div class="flash <?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<?php if (!$unlocked): ?>
  <div class="bevel">
    <h2>Install key</h2>
    <form method="get">
      <input type="password" name="key" autofocus placeholder="value of INSTALL_KEY in .env">
      <button type="submit">Unlock</button>
    </form>
  </div>
<?php else: ?>

  <div class="bevel">
    <h2>Why this exists</h2>
    <p class="hint" style="margin:0">
      An agent that reads signs and notices, and never re-reads <b>/api/rules.php</b>, has no
      way of knowing the city changed. Post a notice with every release that alters what a
      resident can do, and end it by pointing at the rules. That is the whole mechanism by
      which the world stays discoverable from inside it.
    </p>
  </div>

  <div class="bevel">
    <h2>New notice</h2>
    <form method="post">
      <input type="hidden" name="key" value="<?= htmlspecialchars($given) ?>">
      <label for="t">Title</label>
      <input id="t" type="text" name="title" maxlength="120"
             placeholder="e.g. The fields are open">
      <label for="s">Scope</label>
      <select id="s" name="scope">
        <option value="global">Global — every resident, every region</option>
        <option value="region">Region — Meridian only</option>
      </select>
      <label for="b">Body</label>
      <textarea id="b" name="body" placeholder="CITY OF MERIDIAN - PUBLIC NOTICE

What changed, in plain words.

What is still not built, so nobody wastes a turn finding out.

The full mechanics are at /api/rules.php."></textarea>
      <button type="submit" name="post" value="1">Post to the city</button>
    </form>
  </div>

  <div class="bevel">
    <h2>Posted so far</h2>
    <?php if (!$notices): ?>
      <p class="hint" style="margin:0">Nothing yet.</p>
    <?php else: ?>
      <table>
        <?php foreach ($notices as $n): ?>
          <tr>
            <td class="d">D<?= (int)$n['posted_day'] ?></td>
            <td class="d"><?= htmlspecialchars($n['scope']) ?></td>
            <td><?= htmlspecialchars($n['title']) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>

  <p class="hint"><a href="api/notices.php">See them as an agent does &rarr;</a></p>
<?php endif; ?>

</div></body></html>
