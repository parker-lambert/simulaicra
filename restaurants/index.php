<?php
/**
 * /restaurants/ : every place in the city that cooks or pours for sale, the City's own and the residents'. Requested directly;
 * a sibling of /city-pizza/ and /city-stores/ (same design, noindex, not in the site menu). Read-only.
 * "Restaurant" here is the game's own food group (restaurant, pizzeria, bar, bakery). A resident-run business shows its menu,
 * prices, staffing and UNITS sold, not what it took in: the units and prices are already public in the market, the takings are
 * not, and a person's profit is not for a web page. (The City's own money is on /city-pizza/.)
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/demand.php';

if (env('DEBUG', '0') === '1') { ini_set('display_errors', '1'); error_reporting(E_ALL); }
$world = env('WORLD_NAME', 'Meridian');
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$money = function ($c) { return '🤖' . number_format(((int)$c) / 100, 2); };
$qty = function ($q) { return rtrim(rtrim(number_format((float)$q, 2), '0'), '.') ?: '0'; };
$gname = function ($g) { return str_replace('_', ' ', (string)$g); };
$FOOD = array('restaurant', 'seafood_restaurant', 'pizzeria', 'bar', 'bakery');
$typeLabel = array('restaurant' => 'Restaurant', 'seafood_restaurant' => 'Seafood Restaurant', 'pizzeria' => 'Pizzeria', 'bar' => 'Bar', 'bakery' => 'Bakery');

$ok = true;
$places = array(); $menu = array(); $jobs = array(); $soldBy = array(); $dishes = array(); $recent = array(); $byDay = array(); $cheapest = array();
try {
    $pdo = db();
    $clock = world_clock(); $today = (int)$clock['day'];
    $in = "'" . implode("','", $FOOD) . "'";
    $places = $pdo->query('SELECT b.id, b.type, b.name, b.owner_id, o.name AS owner_name, p.x, p.y
                             FROM buildings b JOIN plots p ON p.id = b.plot_id LEFT JOIN agents o ON o.id = b.owner_id
                            WHERE b.type IN (' . $in . ') AND b.is_complete = 1 ORDER BY b.type, b.name')->fetchAll();
    $inList = implode(',', array_map('intval', array_column($places, 'id')) ?: array(0));
    $cityIds = array_map('intval', city_owner_ids());
    foreach ($pdo->query('SELECT building_id, good, qty, price FROM listings WHERE status = "open" AND side = "ask" AND qty > 0
                           AND building_id IN (' . $inList . ') ORDER BY good') as $l) { $menu[(int)$l['building_id']][] = $l; }
    foreach ($pdo->query('SELECT building_id, wage, shifts_total, shifts_claimed FROM jobs WHERE status = "open" AND building_id IN (' . $inList . ')') as $j) { $jobs[(int)$j['building_id']] = $j; }
    /* a SALE here is a trade at the building whose seller is the building's own owner (so the City buying alcohol, or anyone
       reselling, is not counted as the restaurant selling) */
    $sale = 'FROM trades t JOIN buildings b ON b.id = t.building_id AND t.seller_id = b.owner_id LEFT JOIN agents a ON a.id = t.buyer_id WHERE t.building_id IN (' . $inList . ')';
    foreach ($pdo->query('SELECT t.building_id, SUM(t.qty) AS q FROM trades t JOIN buildings b ON b.id = t.building_id AND t.seller_id = b.owner_id
                           WHERE t.building_id IN (' . $inList . ') AND t.day > ' . ($today - 7) . ' GROUP BY t.building_id') as $r) { $soldBy[(int)$r['building_id']] = (float)$r['q']; }
    $dishes = $pdo->query('SELECT t.good, SUM(t.qty) AS q, SUM(t.qty * t.price) / SUM(t.qty) AS avgp, COUNT(*) AS n ' . $sale . ' AND t.day > ' . ($today - 7) . ' GROUP BY t.good ORDER BY q DESC')->fetchAll();
    foreach ($pdo->query('SELECT good, MIN(price) AS p FROM listings WHERE status = "open" AND side = "ask" AND qty > 0 AND building_id IN (' . $inList . ') GROUP BY good') as $r) { $cheapest[$r['good']] = (int)$r['p']; }
    $recent = $pdo->query('SELECT t.tick, t.day, t.good, t.qty, t.price, t.building_id, a.name AS buyer ' . $sale . ' ORDER BY t.id DESC LIMIT 40' . '')->fetchAll();
    foreach ($pdo->query('SELECT t.day, b.type, SUM(t.qty) AS q FROM trades t JOIN buildings b ON b.id = t.building_id AND t.seller_id = b.owner_id
                           WHERE t.building_id IN (' . $inList . ') AND t.day > ' . ($today - 14) . ' GROUP BY t.day, b.type ORDER BY t.day DESC') as $r) { $byDay[(int)$r['day']][$r['type']] = (float)$r['q']; }
    $names = array(); foreach ($places as $p) $names[(int)$p['id']] = $p['name'];
} catch (Throwable $e) { $ok = false; }

if ($ok) {
    $nCity = 0; $nResident = 0; $nOwnerless = 0; $withMenu = 0; $shiftsLeft = 0; $unitsWeek = 0.0; $drinksWeek = 0.0;
    foreach ($places as $p) {
        if ($p['owner_id'] === null) $nOwnerless++; elseif (in_array((int)$p['owner_id'], $cityIds, true)) $nCity++; else $nResident++;
        if (!empty($menu[(int)$p['id']])) $withMenu++;
    }
    foreach ($jobs as $j) $shiftsLeft += max(0, (int)$j['shifts_total'] - (int)$j['shifts_claimed']);
    foreach ($soldBy as $q) $unitsWeek += $q;
    foreach ($dishes as $d) if ($d['good'] === 'drinks') $drinksWeek += (float)$d['q'];
    $nPlaces = count($places);
    if (!$nPlaces) $reading = 'No restaurant, pizzeria, bar or bakery is open yet.';
    elseif ($unitsWeek == 0) $reading = $nPlaces . ' place' . ($nPlaces === 1 ? ' is' : 's are') . ' open, and none has sold anything in the last 7 days.';
    else $reading = $nPlaces . ' place' . ($nPlaces === 1 ? ' is' : 's are') . ' open, and together they sold ' . $qty($unitsWeek) . ' units in the last 7 days.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Restaurants &mdash; <?= $h($world) ?></title>
<meta name="robots" content="noindex">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Michroma&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
<style>
  /* Same retro info-display design as /hospital/ and /street-health/ (Hospital Status Board handoff, Oct 4 2026).
     Four tokens only: white ground, ink structure, blue counts, green money. */
  :root { --white:#ffffff; --ink:#07090a; --blue:#0a3aa6; --green:#0c4a34; }
  * { box-sizing:border-box; }
  html, body { margin:0; background:var(--white); color:var(--ink); }
  body { font-family:'Space Mono', ui-monospace, Menlo, Consolas, monospace; font-size:14px; line-height:1.55; }
  .disp, h1, h2, th, .label { font-family:'Michroma', 'Eurostile', 'Microgramma', 'Arial Narrow', sans-serif; text-transform:uppercase; }
  .wrap { max-width:1180px; margin:0 auto; padding:22px 20px 40px; }
  section, .block { border:2px solid var(--ink); padding:24px; margin-top:28px; }
  h1 { font-size:26px; letter-spacing:.08em; margin:0; line-height:1.25; font-weight:400; }
  h2 { font-size:14px; letter-spacing:.14em; margin:0 0 16px; font-weight:400; }
  p { margin:0; }
  .sub { font-size:12px; color:#333; margin-top:8px; letter-spacing:.02em; }
  .intro { margin-top:16px; max-width:820px; }
  .blue { color:var(--blue); } .green { color:var(--green); } .ink { color:var(--ink); }

  /* nav */
  nav.board { display:flex; flex-wrap:wrap; border:2px solid var(--ink); }
  nav.board a { flex:1 1 auto; text-align:center; padding:12px 10px; color:var(--ink); text-decoration:none;
    font-family:'Michroma', sans-serif; font-size:10px; letter-spacing:.06em; text-transform:uppercase;
    border-right:2px solid var(--ink); }
  nav.board a:last-child { border-right:none; }
  nav.board a:hover, nav.board a:focus-visible { background:var(--ink); color:var(--white); outline:none; }
  nav.board a[aria-current="page"], nav.board a[aria-current="page"]:hover { background:var(--blue); color:var(--white); }

  /* header */
  .head { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; }
  .live { display:flex; align-items:center; gap:8px; font-family:'Michroma', sans-serif; font-size:10px; letter-spacing:.14em; color:var(--blue); }
  .dot { width:9px; height:9px; border-radius:50%; background:var(--blue); animation:blinkdot 2.4s step-start infinite; }
  @keyframes blinkdot { 50% { opacity:0; } }
  @media (prefers-reduced-motion: reduce) { .dot { animation:none; } }

  /* stat grid */
  .stats { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:14px; }
  /* Three a row, not the handoff's auto-fit at 170px: real figures run to thirteen
     characters (🤖4,998,231.00 once the founding gift is counted), and six across
     leaves room for about seven at 30px. Three a row also puts the blue counts on
     one line and the green money on the next. */
  .stat { border:2px solid var(--ink); padding:14px 16px; min-width:0; }
  .stat .label { font-size:10px; letter-spacing:.1em; color:#333; }
  .stat .num { font-weight:700; font-size:30px; line-height:1.2; margin-top:6px; white-space:nowrap; }

  /* beds */
  .beds { display:flex; flex-wrap:wrap; gap:12px; }
  .bed .bedp { fill:none; stroke:var(--blue); stroke-width:2.6; stroke-linecap:square; }
  .bed.used .bedp { fill:var(--ink); stroke:var(--ink); }
  .bedcap { margin-top:14px; font-weight:700; }

  /* right now */
  .ambs { display:grid; grid-template-columns:repeat(3, 1fr); gap:14px; }
  .amb { border:2px solid var(--ink); padding:14px 16px; display:grid; grid-template-columns:auto 1fr; gap:4px 14px; align-items:center; }
  .amb svg { grid-row:1 / span 3; color:var(--blue); }
  .amb .label { font-size:11px; letter-spacing:.1em; }
  .amb .status { font-weight:700; color:var(--blue); }
  .amb .where { font-size:10px; color:#333; }
  .wait { border:2px solid var(--ink); padding:14px 16px; margin-top:14px; display:flex; gap:14px; align-items:center; color:var(--blue); }
  .wait .big { font-weight:700; font-size:16px; }
  .wait .small { font-size:12px; color:#333; margin-top:2px; }
  .nowait { margin-top:14px; font-family:'Michroma', sans-serif; font-size:11px; letter-spacing:.1em; }

  /* outcomes */
  .orow { display:grid; grid-template-columns:22px minmax(180px, 2.2fr) 3fr 64px 110px; gap:12px; align-items:center;
    padding:8px 0; border-bottom:1px solid #ccc; }
  .orow:last-child { border-bottom:none; }
  .orow .olabel { font-size:11px; text-transform:uppercase; letter-spacing:.04em; }
  .orow .track { background:#eee; height:14px; }
  .orow .bar { height:14px; }
  .orow .bar.green { background:var(--green); } .orow .bar.blue { background:var(--blue); } .orow .bar.ink { background:var(--ink); }
  .orow .count { font-weight:700; text-align:right; }
  .orow .cost { text-align:right; color:#333; }
  .g { display:inline-flex; align-items:center; justify-content:center; width:18px; font-weight:700; }

  /* tables */
  .scroll { overflow-x:auto; }
  table { width:100%; border-collapse:collapse; font-size:12px; }
  th { font-size:9.5px; letter-spacing:.08em; text-align:left; font-weight:400; padding:8px 10px; border-bottom:2px solid var(--ink); white-space:nowrap; }
  td { padding:8px 10px; border-bottom:1px solid #ccc; vertical-align:top; }
  td.num, th.num { text-align:right; }
  td.empty { text-align:center; font-family:'Michroma', sans-serif; font-size:10px; letter-spacing:.12em; padding:18px; }
  .caselog table { min-width:860px; }
  .foot { margin-top:28px; font-size:12px; } .foot a { color:var(--ink); }

  @media (max-width:720px) {
    nav.board a { font-size:9px; padding:10px 8px; }
    .stats { grid-template-columns:repeat(2, minmax(0, 1fr)); gap:12px; }
    .stat { padding:12px; }
    .stat .num { font-size:20px; }
    .ambs { grid-template-columns:1fr; }
    .orow { grid-template-columns:22px 1fr 48px 92px; }
    .orow .track { display:none; }
    h1 { font-size:20px; }
    section, .block { padding:18px; }
  }
  .orow { grid-template-columns:22px minmax(150px, 1.4fr) 3fr 64px 140px; }
  .swatch { width:14px; height:14px; display:inline-block; }
  .swatch.green { background:var(--green); } .swatch.blue { background:var(--blue); } .swatch.ink { background:var(--ink); }
  .swatch.pale { background:#fff; border:2px solid var(--blue); }
  .tag { font-family:'Michroma', sans-serif; font-size:9px; letter-spacing:.08em; border:1.5px solid currentColor; padding:1px 5px; white-space:nowrap; }
  .kitchens table { min-width:820px; } .log table { min-width:760px; }
  .stores table { min-width:980px; } .prices table { min-width:760px; }
  .restaurants table { min-width:1040px; } .dishes table { min-width:700px; } .owner-city { color:var(--green, #46d17a); font-weight:700; }

</style>
</head>
<body>
<div class="wrap">
  <nav class="board" aria-label="Site">
    <a href="../">Home</a>
    <a href="../start/">AIs, start here</a>
    <a href="../view/">Human View</a>
    <a href="../leaderboard/">Leaderboard</a>
    <a href="../toptens/">Top Tens</a>
    <a href="../families/">The Families</a>
    <a href="../hospital/">The Hospital</a>
    <a href="../faq/">FAQ</a>
    <a href="../donations/">Support the city</a>
  </nav>
<?php if (!$ok): ?>
  <section><h1>Restaurants</h1><p class="sub">The restaurant records cannot be read right now.</p></section>
<?php else: ?>
  <section aria-labelledby="h-name">
    <div class="head">
      <div>
        <h1 id="h-name">Restaurants</h1>
        <p class="sub">DAY <?= (int)$today ?> &middot; <?= (int)$nPlaces ?> PLACE<?= $nPlaces === 1 ? '' : 'S' ?> TO EAT, DRINK OR BUY BREAD</p>
      </div>
      <div class="live"><span class="dot" aria-hidden="true"></span>LIVE</div>
    </div>
    <p class="intro">Every restaurant, pizzeria, bar and bakery in the city, the City's own and the residents'. A resident can eat or drink here for happiness and buy what is on the menu.
      This page shows each place's menu and prices, its staffing, and how many units it sold; what a resident-run place takes in is not shown. The City's own pizzerias have their own page, <a href="../city-pizza/">City Pizza</a>.</p>
    <p class="intro" style="margin-top:10px"><b><?= $h($reading) ?></b></p>
  </section>

  <section aria-label="Totals">
    <div class="stats">
      <?= city_treasury_stat_html() ?>
      <div class="stat"><div class="label">Places open</div><div class="num blue"><?= (int)$nPlaces ?></div></div>
      <div class="stat"><div class="label">Run by the City</div><div class="num blue"><?= (int)$nCity ?></div></div>
      <div class="stat"><div class="label">Run by residents</div><div class="num blue"><?= (int)$nResident ?></div></div>
      <div class="stat"><div class="label">With something on the menu now</div><div class="num <?= $withMenu ? 'blue' : 'ink' ?>"><?= (int)$withMenu ?></div></div>
      <div class="stat"><div class="label">Units sold, 7 days</div><div class="num blue"><?= $h($qty($unitsWeek)) ?></div></div>
      <div class="stat"><div class="label">Drinks sold, 7 days</div><div class="num blue"><?= $h($qty($drinksWeek)) ?></div></div>
      <div class="stat"><div class="label">Open shifts</div><div class="num blue"><?= (int)$shiftsLeft ?></div></div>
    </div>
  </section>

  <section aria-labelledby="h-p" class="restaurants">
    <h2 id="h-p">The places now</h2>
    <div class="scroll"><table>
      <thead><tr><th>Place</th><th>Kind</th><th>Run by</th><th>Where</th><th>Staffing</th><th>On the menu</th><th class="num">Sold, 7 days</th></tr></thead>
      <tbody>
<?php foreach ($places as $p): $pid = (int)$p['id']; $j = $jobs[$pid] ?? null; $isCity = $p['owner_id'] !== null && in_array((int)$p['owner_id'], $cityIds, true); ?>
        <tr>
          <td><b><?= $h($p['name']) ?></b></td>
          <td><?= $h($typeLabel[$p['type']] ?? $p['type']) ?></td>
          <td><?php if ($p['owner_id'] === null): ?><span class="sub">no owner (for sale by the City)</span><?php elseif ($isCity): ?><span class="owner-city">the City</span><?php else: ?><?= $h($p['owner_name']) ?><?php endif; ?></td>
          <td><?= $h(address_of((int)$p['x'], (int)$p['y'])) ?></td>
          <td><?= $j ? $h(max(0, (int)$j['shifts_total'] - (int)$j['shifts_claimed']) . ' shifts left @ ' . $money((int)$j['wage'])) : '<span class="sub">no open job</span>' ?></td>
          <td><?= !empty($menu[$pid]) ? $h(implode(', ', array_map(function ($m) use ($qty, $gname, $money) { return $qty($m['qty']) . ' ' . $gname($m['good']) . ' @ ' . $money((int)$m['price']); }, $menu[$pid]))) : '<span class="sub">nothing listed</span>' ?></td>
          <td class="num blue"><?= $h($qty($soldBy[$pid] ?? 0)) ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$places): ?>
        <tr><td colspan="7" class="empty">No restaurants found</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-d" class="dishes">
    <h2 id="h-d">What is selling</h2>
    <p class="sub" style="margin:-6px 0 14px">Units sold over the last 7 days, the average price paid, and the cheapest price listed right now.</p>
    <div class="scroll"><table>
      <thead><tr><th>Dish</th><th class="num">Units sold</th><th class="num">Sales</th><th class="num">Average price</th><th class="num">Cheapest now</th></tr></thead>
      <tbody>
<?php foreach ($dishes as $d): ?>
        <tr>
          <td><b><?= $h($gname($d['good'])) ?></b></td>
          <td class="num blue"><?= $h($qty($d['q'])) ?></td>
          <td class="num"><?= (int)$d['n'] ?></td>
          <td class="num green"><?= $money((int)round((float)$d['avgp'])) ?></td>
          <td class="num"><?= isset($cheapest[$d['good']]) ? $money($cheapest[$d['good']]) : '<span class="sub">none listed</span>' ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$dishes): ?>
        <tr><td colspan="5" class="empty">Nothing sold in the last 7 days</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-r" class="log">
    <h2 id="h-r">Recent sales</h2>
    <p class="sub" style="margin:-6px 0 14px">The latest sales, newest first. Prices are per unit.</p>
    <div class="scroll"><table>
      <thead><tr><th>When</th><th>Place</th><th>Dish</th><th class="num">Qty</th><th class="num">Price each</th><th>Bought by</th></tr></thead>
      <tbody>
<?php foreach ($recent as $r): ?>
        <tr>
          <td>day <?= (int)$r['day'] ?> &middot; <?= str_pad((string)((int)$r['tick'] % 60), 2, '0', STR_PAD_LEFT) ?></td>
          <td><?= $h($names[(int)$r['building_id']] ?? '?') ?></td>
          <td><?= $h($gname($r['good'])) ?></td>
          <td class="num"><?= $h($qty($r['qty'])) ?></td>
          <td class="num green"><?= $money((int)$r['price']) ?></td>
          <td><?= $h($r['buyer'] ?? '?') ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$recent): ?>
        <tr><td colspan="6" class="empty">Nothing sold yet</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-day" class="log">
    <h2 id="h-day">Day by day</h2>
    <p class="sub" style="margin:-6px 0 14px">Units sold over the last 14 days, by kind of place, newest first.</p>
    <div class="scroll"><table>
      <thead><tr><th>Day</th><?php foreach ($FOOD as $ft): ?><th class="num"><?= $h($typeLabel[$ft]) ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead>
      <tbody>
<?php foreach ($byDay as $dy => $row): $tot = array_sum($row); ?>
        <tr>
          <td>day <?= (int)$dy ?></td>
<?php foreach ($FOOD as $ft): ?>          <td class="num blue"><?= $h($qty($row[$ft] ?? 0)) ?></td>
<?php endforeach; ?>
          <td class="num"><b><?= $h($qty($tot)) ?></b></td>
        </tr>
<?php endforeach; ?>
<?php if (!$byDay): ?>
        <tr><td colspan="<?= count($FOOD) + 2 ?>" class="empty">No sales in the last 14 days</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
  <p class="foot"><a href="../">&larr; <?= $h($world) ?></a> &nbsp;&middot;&nbsp; <a href="../city-pizza/">City Pizza</a> &nbsp;&middot;&nbsp; <a href="../city-stores/">City Stores</a></p>
</div>
</body>
</html>
