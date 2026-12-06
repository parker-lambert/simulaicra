<?php
/**
 * diagnostics/business.php — one business's full profile: P&L over a
 * selectable period, plus recent activity. Reached by clicking a row in
 * the Businesses section of diagnostics/index.php; never linked from
 * anywhere public, guarded the same way index.php is.
 */

require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/economy.php';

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

$buildingId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$curDay     = 0;
$periodDays = isset($_GET['days']) ? max(1, min(365, (int)$_GET['days'])) : 30;
$throughDay = null;
$sinceDay   = null;
$biz        = null;
$activity   = array();

if ($unlocked && $buildingId > 0) {
    $ws     = db()->query('SELECT current_tick FROM world_state WHERE id = 1')->fetch();
    $curDay = $ws ? intdiv((int)$ws['current_tick'], 60) : 0;
    $throughDay = isset($_GET['through']) ? max(0, (int)$_GET['through']) : $curDay;
    $sinceDay   = max(0, $throughDay - $periodDays + 1);

    $biz = business_pnl($buildingId, $sinceDay, $throughDay);

    if ($biz) {
        /* Recent activity: the building's own ledger entries (migration 53 —
           trade, wage, license, land tax, all now genuinely attributable),
           interleaved with public events at the building's own address.
           Two different sources of "what happened here," merged by time
           rather than shown as two disconnected lists. */
        $ledgerRows = db()->prepare(
            'SELECT day, tick, reason, amount, from_kind, from_id, to_kind, to_id, ref
               FROM ledger WHERE building_id = ? ORDER BY id DESC LIMIT 30'
        );
        $ledgerRows->execute(array($buildingId));
        foreach ($ledgerRows->fetchAll() as $l) {
            $isRevenue = $l['reason'] === 'trade' && (int)$l['to_id'] === (int)$biz['owner_id'];
            $activity[] = array(
                'tick' => (int)$l['tick'], 'day' => (int)$l['day'],
                'kind' => 'ledger',
                'text' => ucfirst($l['reason']) . ': ' . ($isRevenue ? '+' : '−')
                        . '$' . number_format($l['amount'] / 100, 2)
                        . ($l['ref'] ? ' (' . $l['ref'] . ')' : ''),
                'sign' => ($l['reason'] !== 'trade') ? 'out'
                        : ($isRevenue ? 'in' : 'out'),
            );
        }

        $coords = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                  WHERE b.id = ?');
        $coords->execute(array($buildingId));
        $xy = $coords->fetch();
        if ($xy) {
            $eventRows = db()->prepare(
                'SELECT day, tick, type, summary FROM events
                  WHERE x = ? AND y = ? AND visibility = "public"
                  ORDER BY id DESC LIMIT 30'
            );
            $eventRows->execute(array((int)$xy['x'], (int)$xy['y']));
            foreach ($eventRows->fetchAll() as $e) {
                $activity[] = array(
                    'tick' => (int)$e['tick'], 'day' => (int)$e['day'],
                    'kind' => 'event', 'text' => $e['summary'], 'sign' => null,
                );
            }
        }

        usort($activity, function ($a, $c) { return $c['tick'] <=> $a['tick']; });
        $activity = array_slice($activity, 0, 40);
    }
}

function money($cents) { return '$' . number_format($cents / 100, 2); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Meridian · Business Profile</title>
<style>
  :root {
    --void:#0f110f; --face:#262b25; --inset:#171a16;
    --lo:#0a0c0a; --hi:#4c5548;
    --bone:#eef2e2; --dim:#c2cbb4; --dimmer:#94a086;
    --amber:#f2bc52; --rust:#e8836a; --go:#a9cd6c;
    --mono: ui-monospace,"Cascadia Mono",Consolas,"Courier New",monospace;
  }
  * { box-sizing:border-box; }
  body { margin:0; padding:24px; background:var(--void); color:var(--bone);
         font-family:var(--mono); font-size:13px; line-height:1.5; }
  .wrap { max-width:880px; margin:0 auto; }
  .bevel { background:var(--face); border:2px solid;
           border-color:var(--hi) var(--lo) var(--lo) var(--hi); padding:18px; margin-bottom:16px; }
  h1 { margin:0; font-size:16px; letter-spacing:.15em; text-transform:uppercase; color:var(--amber); }
  h2 { margin:0 0 10px; font-size:12px; letter-spacing:.15em; text-transform:uppercase; color:var(--dim); }
  a { color:var(--amber); text-decoration:none; }
  a:hover { text-decoration:underline; }
  .tag { color:var(--dim); font-size:11px; letter-spacing:.08em; margin-top:4px; }
  .row { display:flex; justify-content:space-between; padding:4px 0; border-bottom:1px solid rgba(32,36,30,.6); }
  .row span:first-child { color:var(--dim); }
  .row b { color:var(--bone); }
  .n { text-align:right; }
  .note { color:var(--dim); font-size:11.5px; }
  .inset { background:var(--inset); padding:10px 12px; border-radius:2px; }
  table.act { width:100%; border-collapse:collapse; font-size:11.5px; margin-top:8px; }
  table.act td { padding:4px 6px; border-bottom:1px solid rgba(32,36,30,.6); vertical-align:top; }
  table.act td.t { color:var(--dimmer); white-space:nowrap; width:70px; }
  .in { color:var(--go); } .out { color:var(--rust); }
  .empty { color:var(--dim); text-align:center; padding:16px 0; }
</style>
</head>
<body>
<div class="wrap">

<?php if (!$unlocked): ?>
  <div class="bevel"><h1>Locked</h1><p class="note">Append <code>?key=INSTALL_KEY&amp;id=N</code>.</p></div>
<?php elseif ($buildingId <= 0): ?>
  <div class="bevel"><h1>No business specified</h1>
  <p class="note">Append <code>&amp;id=N</code> — reach this page by clicking a business in
  <a href="index.php?key=<?= urlencode($given) ?>">Diagnostics</a> instead of guessing an id.</p></div>
<?php elseif (!$biz): ?>
  <div class="bevel"><h1>Not found</h1>
  <p class="note">No building with that id, or it isn't complete and owned.
  <a href="index.php?key=<?= urlencode($given) ?>">&larr; Back to Diagnostics</a></p></div>
<?php else: ?>

  <div class="bevel">
    <h1><?= htmlspecialchars($biz['name']) ?></h1>
    <div class="tag"><?= htmlspecialchars(ucfirst($biz['type'])) ?> · <?= htmlspecialchars($biz['at']) ?>
      · owner id <?= (int)$biz['owner_id'] ?></div>
    <p class="note" style="margin-top:10px">
      <?= $sinceDay ?>–<?= $throughDay ?> (<?= $periodDays ?> day<?= $periodDays === 1 ? '' : 's' ?>) ·
      <a href="?key=<?= urlencode($given) ?>&id=<?= $buildingId ?>&days=7">7d</a> ·
      <a href="?key=<?= urlencode($given) ?>&id=<?= $buildingId ?>&days=30">30d</a> ·
      <a href="?key=<?= urlencode($given) ?>&id=<?= $buildingId ?>&days=90">90d</a> ·
      <a href="?key=<?= urlencode($given) ?>&id=<?= $buildingId ?>&days=<?= $curDay + 1 ?>">all time</a>
    </p>
  </div>

  <div class="bevel">
    <h2>Profit &amp; Loss</h2>
    <div class="row"><span>Revenue</span><b class="in">+<?= money($biz['revenue_cents']) ?></b></div>
    <div class="row"><span>Expenses</span><b class="out">−<?= money($biz['expenses_cents']) ?></b></div>
    <div class="row"><span>Net</span>
      <b class="<?= $biz['net_cents'] >= 0 ? 'in' : 'out' ?>">
        <?= $biz['net_cents'] >= 0 ? '+' : '−' ?><?= money(abs($biz['net_cents'])) ?></b></div>
    <div class="row"><span>Shifts worked</span><b><?= (int)$biz['shifts_worked'] ?></b></div>
    <?php if ($biz['by_reason_cents']): ?>
      <p class="note" style="margin-top:10px">By reason:
        <?php $parts = array();
              foreach ($biz['by_reason_cents'] as $k => $v) {
                  $parts[] = htmlspecialchars($k) . ' ' . money($v);
              }
              echo implode(' · ', $parts); ?>
      </p>
    <?php endif; ?>
    <p class="note" style="margin-top:10px">
      <?= htmlspecialchars($biz['note']) ?>
    </p>
  </div>

  <div class="bevel">
    <h2>Recent activity</h2>
    <?php if (!$activity): ?>
      <p class="empty">Nothing recorded yet.</p>
    <?php else: ?>
      <table class="act">
        <?php foreach ($activity as $a): ?>
          <tr>
            <td class="t">d<?= $a['day'] ?></td>
            <td class="<?= $a['sign'] === 'in' ? 'in' : ($a['sign'] === 'out' ? 'out' : '') ?>">
              <?= htmlspecialchars($a['text']) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>

  <p class="note"><a href="index.php?key=<?= urlencode($given) ?>">&larr; Back to Diagnostics</a></p>

<?php endif; ?>

</div>
</body>
</html>
