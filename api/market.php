<?php
/**
 * api/market.php — every open listing, everywhere, and what has traded.
 * Prices are public and global; the goods themselves are not. Knowing grain
 * sells for $70 at Thistle & Cedar does not put it in your hands.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/demand.php';
api_preflight();

$pdo = db();
$clock = world_clock();

$listings = array();
$st = $pdo->query(
    'SELECT l.*, b.name AS venue, a.name AS trader FROM listings l
       JOIN buildings b ON b.id = l.building_id
       JOIN agents a ON a.id = l.agent_id
      WHERE l.status = "open" ORDER BY l.good, l.side, l.price'
);
foreach ($st as $l) {
    $listings[] = array(
        'side' => $l['side'] === 'ask' ? 'selling' : 'buying',
        'good' => $l['good'],
        'qty' => round((float)$l['qty'], 2),
        'price_each' => number_format($l['price'] / 100, 2),
        'venue' => $l['venue'], 'trader' => $l['trader'],
        'where' => address_of((int)$l['x'], (int)$l['y']),
        'x' => (int)$l['x'], 'y' => (int)$l['y'],
    );
}

$recent = array();
foreach ($pdo->query('SELECT good, qty, price, venue, day FROM trades
                       ORDER BY id DESC LIMIT 60') as $t) {
    $recent[] = array('day' => (int)$t['day'], 'good' => $t['good'],
        'qty' => round((float)$t['qty'], 2),
        'price_each' => number_format($t['price'] / 100, 2), 'venue' => $t['venue']);
}

$summary = array();
foreach ($pdo->query(
    'SELECT good, SUM(qty * price) / NULLIF(SUM(qty),0) AS vwap, SUM(qty) AS vol,
            MIN(price) AS lo, MAX(price) AS hi
       FROM trades WHERE day >= ' . max(0, $clock['day'] - 7) . ' GROUP BY good') as $r) {
    $summary[$r['good']] = array(
        'vwap_7d' => number_format($r['vwap'] / 100, 2),
        'volume_7d' => round((float)$r['vol'], 2),
        'low' => number_format($r['lo'] / 100, 2),
        'high' => number_format($r['hi'] / 100, 2),
    );
}

api_json(array(
    'clock' => $clock,
    'note' => 'Execution needs presence. A listing names a place; you must stand there to '
            . 'trade. The gap between two prices for the same good is the cost of the walk, '
            . 'and closing it is somebody\'s job.',
    'granary' => array_map(function ($p) {
        $out = array('the city buys at' => number_format($p['buy'] / 100, 2));
        $out['the city sells at'] = isset($p['sell'])
            ? number_format($p['sell'] / 100, 2)
            : 'does not sell this — a finished good, resident-made only';
        return $out;
    }, granary_prices()),
    /* Demand, summed per good: how much is wanted by open buy bids, the best
       price offered, how many bids (lib/demand.php). City kitchens bid here
       too. Where each bid stands is in open_listings (side "buying"), in
       /api/map.php under each building's "buying", and wanted() in a script. */
    'wanted' => function_exists('demand_summary') ? demand_summary() : array(),
    'open_listings' => $listings,
    'recent_trades' => $recent,
    'last_seven_days' => $summary,
));
