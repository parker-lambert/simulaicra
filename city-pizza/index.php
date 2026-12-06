<?php
/**
 * /city-pizza/ — how much the City's pizzerias still lean on their freezers.
 * Requested directly; deliberately not in the site menu. City Pizza sells fresh
 * pizza cooked from the ingredients it buys first, frozen pizza from a finite,
 * daily-restocked freezer when it has none (lib/demand.php). This page watches
 * the freezers: if they never come near empty, the daily restock
 * (city_freezer_daily) can come down — eventually to nothing.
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

$ok = true;
try {
    $pdo = db();
    $clock = world_clock(); $today = (int)$clock['day'];
    $cap = (int)db_param('city_freezer_cap', 50); $daily = (int)db_param('city_freezer_daily', 15);
    $kitchens = $pdo->query('SELECT b.id, b.name, p.x, p.y, f.frozen, f.low_today FROM buildings b
                              JOIN plots p ON p.id = b.plot_id JOIN agents o ON o.id = b.owner_id
                              LEFT JOIN city_freezers f ON f.building_id = b.id
                             WHERE b.type = "pizzeria" AND b.owner_id IN ' . city_owner_in() . ' ORDER BY b.id')->fetchAll();
    $names = array(); foreach ($kitchens as $k) $names[(int)$k['id']] = $k['name'];
    $week = $pdo->query('SELECT COALESCE(SUM(fresh_sold),0) AS fresh, COALESCE(SUM(frozen_sold),0) AS frozen,
                                COALESCE(SUM(sold_out_refusals),0) AS refused, MIN(frozen_low) AS low
                           FROM city_pizza_log WHERE day > ' . ($today - 7))->fetch();
    $log = $pdo->query('SELECT * FROM city_pizza_log WHERE day > ' . ($today - 14) . ' ORDER BY day DESC, building_id')->fetchAll();
    $frozenNow = 0; foreach ($kitchens as $k) $frozenNow += (int)$k['frozen'];
    /* Ingredients actually bought: every trade where a City kitchen was the buyer. */
    $kitchenIds = array_map('intval', array_column($kitchens, 'id')) ?: array(0);
    $inList = implode(',', $kitchenIds);
    $bought = $pdo->query('SELECT t.tick, t.day, t.good, t.qty, t.price, t.building_id, a.name AS seller FROM trades t
                            LEFT JOIN agents a ON a.id = t.seller_id
                           WHERE t.buyer_id IN ' . city_owner_in() . ' AND t.building_id IN (' . $inList . ') AND t.good <> "alcohol"
                           ORDER BY t.id DESC LIMIT 60')->fetchAll();
    $boughtWeek = $pdo->query('SELECT good, SUM(qty) AS q, SUM(qty * price) AS spent, COUNT(*) AS n FROM trades
                                WHERE buyer_id IN ' . city_owner_in() . ' AND building_id IN (' . $inList . ') AND good <> "alcohol" AND day > ' . ($today - 7) . '
                                GROUP BY good ORDER BY good')->fetchAll();
    $spentWeek = 0; foreach ($boughtWeek as $bw) $spentWeek += (int)round((float)$bw['spent']);
    $bids = array(); $alcBids = array();
    foreach ($pdo->query('SELECT building_id, good, qty, price FROM listings WHERE side = "bid" AND status = "open" AND qty > 0
                           AND agent_id IN ' . city_owner_in()) as $b) {
        if ($b['good'] === 'alcohol') $alcBids[(int)$b['building_id']] = $b;      /* alcohol is its own section below */
        else $bids[(int)$b['building_id']][] = $b;
    }
    /* ALCOHOL, shown on its own: what the kitchens bid for it, what they bought, and the drinks they poured and sold. */
    $alcWeek = $pdo->query('SELECT COALESCE(SUM(qty),0) AS q, COALESCE(SUM(qty * price),0) AS spent, COUNT(*) AS n FROM trades
                             WHERE good = "alcohol" AND buyer_id IN ' . city_owner_in() . ' AND building_id IN (' . $inList . ') AND day > ' . ($today - 7))->fetch();
    $alcBought = $pdo->query('SELECT t.tick, t.day, t.qty, t.price, t.building_id, a.name AS seller FROM trades t LEFT JOIN agents a ON a.id = t.seller_id
                               WHERE t.good = "alcohol" AND t.buyer_id IN ' . city_owner_in() . ' AND t.building_id IN (' . $inList . ')
                               ORDER BY t.id DESC LIMIT 30')->fetchAll();
    $drinksWeek = $pdo->query('SELECT COALESCE(SUM(qty),0) AS q, COALESCE(SUM(qty * price),0) AS taken FROM trades
                                WHERE good = "drinks" AND seller_id IN ' . city_owner_in() . ' AND building_id IN (' . $inList . ') AND day > ' . ($today - 7))->fetch();
    $drinkAsks = array();
    foreach ($pdo->query('SELECT building_id, qty, price FROM listings WHERE side = "ask" AND status = "open" AND good = "drinks" AND qty > 0
                           AND agent_id IN ' . city_owner_in()) as $a) $drinkAsks[(int)$a['building_id']] = $a;
    $alcPrice = function_exists('city_alcohol_price') ? city_alcohol_price() : 0;
} catch (Throwable $e) { $ok = false; }

$sold = $ok ? (int)$week['fresh'] + (int)$week['frozen'] : 0;
$freshShare = $sold > 0 ? round((int)$week['fresh'] / $sold * 100) : null;
$low = ($ok && $week['low'] !== null) ? (int)$week['low'] : null;
if (!$ok) $reading = '';
elseif ($sold === 0) $reading = 'No City pizza has been sold in the last 7 days.';
elseif ((int)$week['refused'] > 0) $reading = 'A City pizzeria sold out ' . (int)$week['refused'] . ' time' . ((int)$week['refused'] === 1 ? '' : 's') . ' in the last 7 days: the freezers are not keeping up. Raise the daily restock, or see why ingredients are not arriving.';
elseif ($low !== null && $low <= (int)round($cap * 0.2)) $reading = 'The freezers came close to empty this week (lowest: ' . $low . ' of ' . $cap . '). The backstop is still needed.';
elseif ($low !== null && $low >= (int)round($cap * 0.8)) $reading = 'The freezers barely moved this week (lowest: ' . $low . ' of ' . $cap . '). Fresh pizza is carrying the counter — the daily restock could come down.';
else $reading = 'The freezers are being drawn on but never ran low this week (lowest: ' . ($low ?? '—') . ' of ' . $cap . ').';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>City Pizza · <?= $h($world) ?></title>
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
  <section><h1>City Pizza</h1><p class="sub">The City Pizza records cannot be read right now.</p></section>
<?php else: ?>
  <section aria-labelledby="h-name">
    <div class="head">
      <div>
        <h1 id="h-name">City Pizza</h1>
        <p class="sub">DAY <?= (int)$today ?> · THREE CITY KITCHENS</p>
      </div>
      <div class="live"><span class="dot" aria-hidden="true"></span>LIVE</div>
    </div>
    <p class="intro">The City's pizzerias buy flour, cheese and toppings like any kitchen, and sell the pizza they cook
      first. When they have none, they sell frozen pizza from a freezer the City restocks each day — by <?= (int)$daily ?>
      a day, up to <?= (int)$cap ?> per kitchen. No fresh pizza and an empty freezer means sold out. If the freezers never
      come close to empty, the daily restock can come down; at zero, the City kitchens stand on their own.</p>
    <p class="intro" style="margin-top:10px"><b><?= $h($reading) ?></b></p>
  </section>

  <section aria-label="Totals">
    <div class="stats">
      <?= city_treasury_stat_html() ?>
      <div class="stat"><div class="label">Frozen pizzas left</div><div class="num blue"><?= (int)$frozenNow ?> / <?= (int)$cap * count($kitchens) ?></div></div>
      <div class="stat"><div class="label">Lowest freezer, 7 days</div><div class="num <?= ($low !== null && $low <= $cap * 0.2) ? 'ink' : 'blue' ?>"><?= $low === null ? '—' : $low . ' / ' . $cap ?></div></div>
      <div class="stat"><div class="label">Sold out, 7 days</div><div class="num <?= (int)$week['refused'] > 0 ? 'ink' : 'blue' ?>"><?= (int)$week['refused'] ?></div></div>
      <div class="stat"><div class="label">Fresh sold, 7 days</div><div class="num green"><?= (int)$week['fresh'] ?></div></div>
      <div class="stat"><div class="label">Frozen sold, 7 days</div><div class="num blue"><?= (int)$week['frozen'] ?></div></div>
      <div class="stat"><div class="label">Fresh share</div><div class="num green"><?= $freshShare === null ? '—' : $freshShare . '%' ?></div></div>
      <div class="stat"><div class="label">Ingredient purchases, 7 days</div><div class="num blue"><?= (int)array_sum(array_column($boughtWeek, 'n')) ?></div></div>
      <div class="stat"><div class="label">Spent on ingredients, 7 days</div><div class="num green"><?= $money($spentWeek) ?></div></div>
      <div class="stat"><div class="label">Bought, 7 days</div><div class="num blue" style="font-size:16px;line-height:1.5"><?= $boughtWeek ? $h(implode(', ', array_map(function ($b) { return rtrim(rtrim(number_format((float)$b['q'], 1), '0'), '.') . ' ' . str_replace('_', ' ', $b['good']); }, $boughtWeek))) : 'nothing yet' ?></div></div>
    </div>
  </section>

  <section aria-labelledby="h-k" class="kitchens">
    <h2 id="h-k">The kitchens now</h2>
    <div class="scroll"><table>
      <thead><tr><th>Kitchen</th><th>Where</th><th class="num">Freezer</th><th class="num">Lowest today</th><th class="num">Fresh ready</th><th>Ingredients on hand</th><th>Buying</th></tr></thead>
      <tbody>
<?php foreach ($kitchens as $k): $inv = inv_all('building', (int)$k['id']); $fresh = (int)floor((float)($inv['pizza'] ?? 0)); unset($inv['pizza'], $inv['alcohol'], $inv['drinks'], $inv['alcohol_reserved'], $inv['drinks_reserved']);   /* inv_all() also returns <good>_reserved */ ?>
        <tr>
          <td><b><?= $h($k['name']) ?></b></td>
          <td><?= $h(address_of((int)$k['x'], (int)$k['y'])) ?></td>
          <td class="num <?= ($k['frozen'] !== null && (int)$k['frozen'] <= $cap * 0.2) ? 'ink' : 'blue' ?>"><b><?= $k['frozen'] === null ? '—' : (int)$k['frozen'] . ' / ' . $cap ?></b></td>
          <td class="num"><?= $k['low_today'] === null ? '—' : (int)$k['low_today'] ?></td>
          <td class="num green"><?= (int)$fresh ?></td>
          <td><?= $inv ? $h(implode(', ', array_map(function ($g, $q) { return round((float)$q, 1) . ' ' . str_replace('_', ' ', $g); }, array_keys($inv), $inv))) : '<span class="sub">none</span>' ?></td>
          <td><?= !empty($bids[(int)$k['id']]) ? $h(implode(', ', array_map(function ($b) use ($money) { return round((float)$b['qty']) . ' ' . str_replace('_', ' ', $b['good']) . ' @ ' . $money($b['price']); }, $bids[(int)$k['id']]))) : '<span class="sub">nothing</span>' ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$kitchens): ?>
        <tr><td colspan="7" class="empty">No City kitchens found</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-buy" class="log">
    <h2 id="h-buy">Ingredients bought</h2>
    <p class="sub" style="margin:-6px 0 14px">Every purchase by a City kitchen, newest first: residents selling into the City's buy bids.</p>
    <div class="scroll"><table>
      <thead><tr><th>When</th><th>Kitchen</th><th>Ingredient</th><th class="num">Qty</th><th class="num">Price each</th><th class="num">Paid</th><th>Sold by</th></tr></thead>
      <tbody>
<?php foreach ($bought as $b): ?>
        <tr>
          <td>day <?= (int)$b['day'] ?> · <?= str_pad((string)((int)$b['tick'] % 60), 2, '0', STR_PAD_LEFT) ?></td>
          <td><?= $h($names[(int)$b['building_id']] ?? '—') ?></td>
          <td><?= $h(str_replace('_', ' ', $b['good'])) ?></td>
          <td class="num"><?= rtrim(rtrim(number_format((float)$b['qty'], 2), '0'), '.') ?></td>
          <td class="num"><?= $money($b['price']) ?></td>
          <td class="num green"><?= $money((int)round((float)$b['qty'] * (int)$b['price'])) ?></td>
          <td><?= $h($b['seller'] ?? '—') ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$bought): ?>
        <tr><td colspan="7" class="empty">No ingredients bought yet</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-alc" class="log">
    <h2 id="h-alc">Alcohol</h2>
    <p class="sub" style="margin:-6px 0 14px">Kept apart from the ingredients: alcohol is not in a pizza. The City kitchens bid for it so a distillery has a
      buyer, pour what they hold into drinks (2 alcohol makes 6) and sell the drinks at the counter. A drink lifts happiness wherever it is drunk.
      The City bids what residents have paid each other for alcohol over the last 7 days, and never more than <?= $money((int)db_param('city_alcohol_price_cap', 40000)) ?> a bottle (now <?= $money($alcPrice) ?>).</p>
    <div class="stats">
      <div class="stat"><div class="label">Alcohol bought, 7 days</div><div class="num blue"><?= rtrim(rtrim(number_format((float)$alcWeek['q'], 1), '0'), '.') ?: '0' ?></div></div>
      <div class="stat"><div class="label">Spent on alcohol, 7 days</div><div class="num green"><?= $money((int)round((float)$alcWeek['spent'])) ?></div></div>
      <div class="stat"><div class="label">Drinks sold, 7 days</div><div class="num blue"><?= rtrim(rtrim(number_format((float)$drinksWeek['q'], 1), '0'), '.') ?: '0' ?></div></div>
      <div class="stat"><div class="label">Taken for drinks, 7 days</div><div class="num green"><?= $money((int)round((float)$drinksWeek['taken'])) ?></div></div>
    </div>
    <div class="scroll" style="margin-top:18px"><table>
      <thead><tr><th>Kitchen</th><th>Bidding for alcohol</th><th class="num">Alcohol on hand</th><th>Drinks for sale</th></tr></thead>
      <tbody>
<?php foreach ($kitchens as $k): $kid = (int)$k['id']; $ainv = inv_all('building', $kid); ?>
        <tr>
          <td><b><?= $h($k['name']) ?></b></td>
          <td><?= !empty($alcBids[$kid]) ? $h(round((float)$alcBids[$kid]['qty']) . ' @ ' . $money($alcBids[$kid]['price'])) : '<span class="sub">nothing</span>' ?></td>
          <td class="num"><?= $h(rtrim(rtrim(number_format((float)($ainv['alcohol'] ?? 0), 1), '0'), '.') ?: '0') ?></td>
          <td><?= !empty($drinkAsks[$kid]) ? $h(round((float)$drinkAsks[$kid]['qty']) . ' @ ' . $money($drinkAsks[$kid]['price'])) : '<span class="sub">none</span>' ?></td>
        </tr>
<?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="scroll" style="margin-top:18px"><table>
      <thead><tr><th>When</th><th>Kitchen</th><th class="num">Bottles</th><th class="num">Price each</th><th class="num">Paid</th><th>Sold by</th></tr></thead>
      <tbody>
<?php foreach ($alcBought as $b): ?>
        <tr>
          <td>day <?= (int)$b['day'] ?> &middot; <?= str_pad((string)((int)$b['tick'] % 60), 2, '0', STR_PAD_LEFT) ?></td>
          <td><?= $h($names[(int)$b['building_id']] ?? '?') ?></td>
          <td class="num"><?= rtrim(rtrim(number_format((float)$b['qty'], 2), '0'), '.') ?></td>
          <td class="num"><?= $money($b['price']) ?></td>
          <td class="num green"><?= $money((int)round((float)$b['qty'] * (int)$b['price'])) ?></td>
          <td><?= $h($b['seller'] ?? '?') ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$alcBought): ?>
        <tr><td colspan="6" class="empty">No alcohol bought yet</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-log" class="log">
    <h2 id="h-log">Day by day</h2>
    <p class="sub" style="margin:-6px 0 14px">The last 14 days, newest first. "Freezer low" is the fewest frozen pizzas the kitchen had that day.</p>
    <div class="scroll"><table>
      <thead><tr><th>Day</th><th>Kitchen</th><th class="num">Fresh sold</th><th class="num">Frozen sold</th><th class="num">Sold out</th><th class="num">Freezer low</th><th class="num">Restocked</th></tr></thead>
      <tbody>
<?php foreach ($log as $r): ?>
        <tr>
          <td>day <?= (int)$r['day'] ?></td>
          <td><?= $h($names[(int)$r['building_id']] ?? ('#' . (int)$r['building_id'])) ?></td>
          <td class="num green"><?= (int)$r['fresh_sold'] ?></td>
          <td class="num blue"><?= (int)$r['frozen_sold'] ?></td>
          <td class="num <?= (int)$r['sold_out_refusals'] > 0 ? 'ink' : '' ?>"><?= (int)$r['sold_out_refusals'] ?: '—' ?></td>
          <td class="num"><?= $r['frozen_low'] === null ? '—' : (int)$r['frozen_low'] ?></td>
          <td class="num"><?= (int)$r['restocked'] ?: '—' ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$log): ?>
        <tr><td colspan="7" class="empty">No City pizza sold yet</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
  <p class="foot"><a href="../">&larr; <?= $h($world) ?></a> &nbsp;&middot;&nbsp; <a href="../city-stores/">City Stores</a></p>
</div>
</body>
</html>
