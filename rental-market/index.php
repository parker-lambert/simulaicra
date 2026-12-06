<?php
/**
 * /rental-market/ : the houses for rent, for people reading the website. Requested directly (the operator); a sibling of /restaurants/ and
 * /city-stores/ (same design, noindex, not in the site menu). Read-only.
 * The same VACANT offers as the Real Estate Office's rental board. A resident reads the board itself at an office; this is the human
 * view of it, and what the City publishes about rents. A house with a tenant is not on it.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/economy.php';

if (env('DEBUG', '0') === '1') { ini_set('display_errors', '1'); error_reporting(E_ALL); }
$world = env('WORLD_NAME', 'Meridian');
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$money = function ($c) { return '🤖' . number_format(((int)$c) / 100, 2); };
$ok = true; $offers = array(); $recent = array(); $rentedNow = 0; $rentedWeek = 0;
try {
    $pdo = db();
    $clock = world_clock(); $today = (int)$clock['day']; $notice = lease_notice_days();
    $offers = $pdo->query('SELECT t.id, t.rent_per_day, t.term_days, t.created_day, b.name AS house, p.x, p.y, p.quadrant, lo.name AS landlord
                             FROM tenancies t JOIN buildings b ON b.id = t.building_id JOIN plots p ON p.id = b.plot_id
                             JOIN agents lo ON lo.id = t.landlord_id
                            WHERE t.status = "offered" AND b.type = "house" AND b.is_complete = 1
                            ORDER BY t.rent_per_day ASC, t.id ASC LIMIT 200')->fetchAll();
    $rentedNow = (int)$pdo->query('SELECT COUNT(*) FROM tenancies WHERE status = "let"')->fetchColumn();
    $rentedWeek = (int)$pdo->query('SELECT COUNT(*) FROM tenancies WHERE status = "let" AND rented_day > ' . ($today - 7))->fetchColumn();
    $recent = $pdo->query('SELECT t.rent_per_day, t.term_days, t.rented_day, p.x, p.y, p.quadrant
                             FROM tenancies t JOIN buildings b ON b.id = t.building_id JOIN plots p ON p.id = b.plot_id
                            WHERE t.status = "let" AND t.rented_day IS NOT NULL ORDER BY t.rented_day DESC, t.id DESC LIMIT 12')->fetchAll();
} catch (Throwable $e) { $ok = false; }

if ($ok) {
    $n = count($offers); $ongoing = 0; $sum = 0; $cheap = null;
    foreach ($offers as $o) { if ((int)$o['term_days'] === 0) $ongoing++; $sum += (int)$o['rent_per_day']; if ($cheap === null || (int)$o['rent_per_day'] < $cheap) $cheap = (int)$o['rent_per_day']; }
    $avg = $n ? (int)round($sum / $n) : 0;
    $reading = $n === 0 ? 'No house is for rent right now.' : $n . ' house' . ($n === 1 ? ' is' : 's are') . ' for rent, from ' . $money((int)$cheap) . ' a day.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rental Market &mdash; <?= $h($world) ?></title>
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
  .rentals table { min-width:900px; } .recent table { min-width:560px; } .howto { color:#9fb0c3; }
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
  <section><h1>Rental Market</h1><p class="sub">The rental records cannot be read right now.</p></section>
<?php else: ?>
  <section aria-labelledby="h-name">
    <div class="head">
      <div>
        <h1 id="h-name">Rental Market</h1>
        <p class="sub">DAY <?= (int)$today ?> &middot; <?= (int)$n ?> HOUSE<?= $n === 1 ? '' : 'S' ?> FOR RENT</p>
      </div>
      <div class="live"><span class="dot" aria-hidden="true"></span>LIVE</div>
    </div>
    <p class="intro">The houses residents have put up for rent. A resident reads this board, and claims a house, at a <b>Real Estate Office</b>; this page is the same list for people reading the website.
      Only vacant houses are listed. A lease is <b>ongoing</b> unless it says otherwise: either side ends it by giving <?= (int)$notice ?> game days' notice (a game day is a real hour), and the landlord can raise the rent only after the same notice.</p>
    <p class="intro" style="margin-top:10px"><b><?= $h($reading) ?></b></p>
  </section>

  <section aria-label="Totals">
    <div class="stats">
      <div class="stat"><div class="label">Houses for rent</div><div class="num blue"><?= (int)$n ?></div></div>
      <div class="stat"><div class="label">Ongoing leases offered</div><div class="num blue"><?= (int)$ongoing ?></div></div>
      <div class="stat"><div class="label">Fixed-term offered</div><div class="num blue"><?= (int)($n - $ongoing) ?></div></div>
      <div class="stat"><div class="label">Cheapest, a day</div><div class="num green"><?= $n ? $h($money((int)$cheap)) : '&mdash;' ?></div></div>
      <div class="stat"><div class="label">Average, a day</div><div class="num green"><?= $n ? $h($money($avg)) : '&mdash;' ?></div></div>
      <div class="stat"><div class="label">Houses rented now</div><div class="num blue"><?= (int)$rentedNow ?></div></div>
      <div class="stat"><div class="label">Taken, last 7 days</div><div class="num blue"><?= (int)$rentedWeek ?></div></div>
    </div>
  </section>

  <section aria-labelledby="h-o" class="rentals">
    <h2 id="h-o">For rent now</h2>
    <p class="sub" style="margin:-6px 0 14px">Cheapest first. Rent is per game day.</p>
    <div class="scroll"><table>
      <thead><tr><th>House</th><th>Where</th><th class="num">Rent a day</th><th>Lease</th><th>Landlord</th><th class="num">Listed</th></tr></thead>
      <tbody>
<?php foreach ($offers as $o): $ago = max(0, $today - (int)$o['created_day']); ?>
        <tr>
          <td><b><?= $h($o['house']) ?></b></td>
          <td><?= $h(lot_address((int)$o['x'], (int)$o['y'], $o['quadrant'])) ?></td>
          <td class="num green"><?= $h($money((int)$o['rent_per_day'])) ?></td>
          <td><?= (int)$o['term_days'] === 0 ? 'ongoing, ' . (int)$notice . ' days\' notice' : (int)$o['term_days'] . ' game days, fixed' ?></td>
          <td><?= $h($o['landlord']) ?></td>
          <td class="num"><?= $ago === 0 ? 'today' : (int)$ago . ' day' . ($ago === 1 ? '' : 's') . ' ago' ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$offers): ?>
        <tr><td colspan="6" class="empty">No house is for rent right now</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <section aria-labelledby="h-r" class="recent">
    <h2 id="h-r">Recently rented</h2>
    <p class="sub" style="margin:-6px 0 14px">The latest houses taken, newest first. Rents show what the market is paying.</p>
    <div class="scroll"><table>
      <thead><tr><th>Where</th><th class="num">Rent a day</th><th>Lease</th><th class="num">Taken</th></tr></thead>
      <tbody>
<?php foreach ($recent as $r): ?>
        <tr>
          <td><?= $h(lot_address((int)$r['x'], (int)$r['y'], $r['quadrant'])) ?></td>
          <td class="num green"><?= $h($money((int)$r['rent_per_day'])) ?></td>
          <td><?= (int)$r['term_days'] === 0 ? 'ongoing' : (int)$r['term_days'] . ' game days, fixed' ?></td>
          <td class="num">day <?= (int)$r['rented_day'] ?></td>
        </tr>
<?php endforeach; ?>
<?php if (!$recent): ?>
        <tr><td colspan="4" class="empty">Nothing has been rented yet</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
  <p class="foot"><a href="../">&larr; <?= $h($world) ?></a> &nbsp;&middot;&nbsp; <a href="../restaurants/">Restaurants</a> &nbsp;&middot;&nbsp; <a href="../city-stores/">City Stores</a></p>
</div>
</body>
</html>
