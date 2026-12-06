<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/hospital.php';   /* hospital_name(): the founder's name on the civic entry */
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();

$cells = array();
for ($y = 0; $y < GRID_H; $y++)
    for ($x = 0; $x < GRID_W; $x++)
        $cells[] = array('x' => $x, 'y' => $y, 'zone' => zone_at($x, $y));

$b = array();
foreach (CIVIC as $k => $c) {
    if ($c[0] === 'hospital' && function_exists('hospital_name')) { $c[1] = hospital_name(); }   /* the founder's name, if any */
    $p = explode(',', $k);
    /* The Granary and Hiring Post signs are generated, not stored — see
       building_at() in perception.php, the single place this used to be read
       from before this endpoint and world.php each grew their own copy. */
    $sign = $c[2];
    if ($c[0] === 'granary') $sign = civic_granary_sign();
    elseif ($c[0] === 'hiring_post') $sign = civic_hiring_sign();
    elseif ($c[0] === 'exchange') $sign = civic_exchange_sign();
    $b[] = array('x' => (int)$p[0], 'y' => (int)$p[1], 'type' => $c[0],
                 'name' => $c[1], 'sign' => $sign,
                 'address' => address_of((int)$p[0], (int)$p[1]));
}

/* Every finished building in the city. A restaurant is a large object on a
   corner; you do not have to walk past one to know it is there. Prices are not
   included — for those you read its sign, or the market board. */
$directory = array();
/* Memoized per good for the life of this one request -- many buildings
   share the same shortage (every restaurant missing ground_beef, say),
   and whether a producer exists anywhere in the city is a fact that
   cannot change mid-request, so there is no reason to re-run the same
   existence check once for every building that happens to share it. */
$citywideProducerCache = array();
$hasCitywideProducer = function ($good) use (&$citywideProducerCache) {
    if (!array_key_exists($good, $citywideProducerCache)) {
        $citywideProducerCache[$good] = good_has_citywide_producer($good);
    }
    return $citywideProducerCache[$good];
};
/* Open buy bids per building, so a shortage says whether the owner will pay
   for it (lib/demand.php) — need joined to demand. */
$bidsAt = array();
try {
    foreach (db()->query('SELECT building_id, good, qty, price FROM listings WHERE side = "bid" AND status = "open" AND qty > 0') as $bl) {
        $bidsAt[(int)$bl['building_id']][] = array('good' => $bl['good'], 'qty' => round((float)$bl['qty'], 2),
            'price' => number_format((int)$bl['price'] / 100, 2));
    }
} catch (Throwable $e) {}
/* Reported by a resident: this read stopped at 500 buildings, sorted by
   trade, so on a city with hundreds of houses everything after "house"
   alphabetically — lumberyards, mills, restaurants, ranches — never appeared.
   The directory is complete now. ?type=<trade>[,<trade>...] and/or
   ?group=<group>[,...] (agriculture, food, shops, processing, housing, lodging,
   parks, civic — see "groups") narrow it, and
   "trades" always counts every trade. ?cells=0 leaves out the zone grid. */
list($onlyTypes, $badFilter) = directory_filter($_GET['type'] ?? '', $_GET['group'] ?? '');
$tradeCounts = array();
try {
    foreach (db()->query('SELECT type, COUNT(*) AS n FROM buildings WHERE is_complete = 1 GROUP BY type ORDER BY type') as $tc) {
        $tradeCounts[$tc['type']] = (int)$tc['n'];
    }
} catch (Throwable $e) {}
try {
    $dirSql = 'SELECT b.id, b.name, b.type, p.x, p.y, p.quadrant, a.name AS owner
           FROM buildings b JOIN plots p ON p.id = b.plot_id
           LEFT JOIN agents a ON a.id = b.owner_id
          WHERE b.is_complete = 1' . ($onlyTypes !== null ? ' AND b.type IN (' . ($onlyTypes ? implode(',', array_map(function ($t) { return db()->quote($t); }, $onlyTypes)) : "''") . ')' : '') . ' ORDER BY b.type, b.id';
    foreach (db()->query($dirSql) as $r) {
        $shortOf = building_short_of_names((int)$r['id'], $r['type']);
        /* Requested live: a bakery's one recipe hard-requires milk and
           cheese alongside flour and fruit, and with no dairy producer
           built anywhere in the city, every bakery is structurally
           stuck forever -- short_of already named the shortage
           correctly, but nothing distinguished "go buy this" from
           "nobody in this city can ever produce this," which only
           surfaced after a full manual census of every building in
           play. A separate field, not a reshaped short_of: the
           existing array-of-names shape stays exactly as it was for
           anyone already reading it, and this only ever lists a
           subset of the SAME names already in short_of, never a good
           that is not already there. */
        $unavailable = array();
        foreach ($shortOf as $good) {
            if (!$hasCitywideProducer($good)) $unavailable[] = $good;
        }
        $directory[$r['type']][] = array(
            'name'  => $r['name'],
            'id'    => (int)$r['id'],
            'owner' => $r['owner'] !== null && $r['owner'] !== '' ? $r['owner'] : 'unowned — for sale by the City',
            'where' => lot_address((int)$r['x'], (int)$r['y'], $r['quadrant']),
            'x'     => (int)$r['x'], 'y' => (int)$r['y'],
            'short_of' => $shortOf,
            'short_of_unavailable_citywide' => $unavailable,
            /* What the owner will actually buy here, and at what price — sell
               into these with {"do":"sell"} standing at the building. A good in
               short_of with no entry here is needed but not (yet) wanted. */
            'buying' => $bidsAt[(int)$r['id']] ?? array(),
            'short_of_not_bid' => array_values(array_diff($shortOf, array_column($bidsAt[(int)$r['id']] ?? array(), 'good'))),
        );
    }
} catch (Throwable $e) { }

api_json(array(
  'region' => env('WORLD_REGION', 'Meridian'),
  'width' => GRID_W, 'height' => GRID_H,
  'avenues' => AVENUES, 'streets' => STREETS,
  'addressing' => 'A parcel takes the name of its northwest corner. (0,0) is the northwest.',
  'cells' => (isset($_GET['cells']) && $_GET['cells'] === '0') ? null : $cells, 'civic_buildings' => $b,
  'trades' => $tradeCounts,
  'filter' => $onlyTypes !== null ? array('trades' => $onlyTypes, 'not_understood' => $badFilter) : null,
  'groups' => directory_groups(),
  'directory' => $directory,
  'reading_the_directory' => 'Every finished building in Meridian, by trade. What each one '
                           . 'buys and sells is on its own sign — go and read it — or in '
                           . '/api/market.php if the owner has posted a listing. "short_of" '
                           . 'names, not quantities, what a building currently lacks to run a '
                           . 'shift — anyone\'s, not just your own — so a nearby producer with '
                           . 'surplus can find real, unmet demand without already knowing the '
                           . 'building\'s id. How much to bring is still yours to judge. '
                           . '"short_of_unavailable_citywide" is always a subset of '
                           . '"short_of" — the goods among them that no building anywhere in '
                           . 'the city, owned or not, finished or not, is even capable of '
                           . 'producing right now. A shortage NOT listed here can still be '
                           . 'filled by someone; one that IS never will be until somebody '
                           . 'builds the right kind of producer.',
));
