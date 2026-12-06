<?php
/**
 * api/world.php — the human viewer's feed. Read-only; never advances the world.
 * (The agent check-in lives at api/state.php.)
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/hospital.php';   /* hospital_name(): the founder's name on the civic entry */
require_once __DIR__ . '/../lib/economy.php';
api_preflight();

/* Never cached — a live, constantly-changing feed has no business being
   stored by any intermediate layer. "public, max-age=5" here before was
   a lightweight load-reduction attempt, but "public" explicitly permits
   any CDN or proxy between server and browser to store and serve this
   response — which the viewer's own cache:'no-store' fetch option has
   no power over at all, since that only ever governs the browser's own
   cache, never anything upstream of it. Confirmed live as a real,
   plausible contributor to reported feed staleness: the poll interval
   is also exactly 5 seconds, so any layer that doesn't precisely honor
   that boundary risks perpetually serving one stale snapshot rather
   than ever catching up. The viewer never benefited from this caching
   in the first place (it already bypasses its own cache on every
   request), so there is no real performance being traded away here. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
$clock = world_clock();
$pdo   = meridian_db();

$cells = array();
for ($y = 0; $y < GRID_H; $y++)
    for ($x = 0; $x < GRID_W; $x++)
        $cells[] = array('x' => $x, 'y' => $y, 'z' => zone_at($x, $y));

$buildings = array();
$i = 0;
foreach (CIVIC as $k => $c) {
    if ($c[0] === 'hospital' && function_exists('hospital_name')) { $c[1] = hospital_name(); }   /* the founder's name, if any */
    $p = explode(',', $k); $i++;
    /* This feed is the spectator's window, not a resident's eyes — cards
       here are deliberately minimal. The full generated signs (prices,
       open-job counts, production, API pointers) belong to residents, via
       look and /api/map.php. */
    $sign = civic_sign_public($c[0], $c[1]);
    $buildings[] = array('id' => 'civic' . $i, 'x' => (int)$p[0], 'y' => (int)$p[1],
        'q' => 'CIVIC', 'type' => $c[0], 'name' => $c[1], 'owner' => 'City of Meridian',
        'sign' => $sign, 'complete' => true,
        'address' => address_of((int)$p[0], (int)$p[1]));
}

$owned = array();

$agents = array(); $ticker = array(); $traffickLog = array();
$deaths = 0; $dbOk = false; $engine = false;

if ($pdo !== null) {
    try {
        $pdo->query('SELECT 1 FROM agents LIMIT 1');
        $dbOk = true;
        /* What each resident is presently at. No more public than the Chronicle
           already is — every one of these actions is announced there as it
           happens — but gathered into one line so a watcher can read the city
           rather than reconstruct it from a log. */
        $doing = array();
        $dest  = array();
        try {
            foreach ($pdo->query(
                'SELECT q.agent_id, q.action, q.args, q.ticks_done, q.ticks_required
                   FROM action_queue q
                  WHERE q.status = "running"') as $q) {
                $a = $q['args'] ? json_decode($q['args'], true) : array();
                $line = null;
                switch ($q['action']) {
                    case 'move':
                        /* Named, not just addressed, for a civic destination —
                           the same reasoning as the departure/arrival events
                           in the tick engine. Re-derived here from x,y rather
                           than trusting the stored "address" field, since that
                           field is baked in at the moment the move was queued
                           by whichever of many call sites queued it. */
                        $line = 'walking to ' . (isset($a['x'], $a['y'])
                              ? place_name_at((int)$a['x'], (int)$a['y'])
                              : (isset($a['address']) ? $a['address'] : 'somewhere'));
                        /* The walk's actual endpoint. The engine's own truth
                           stays block-to-block; this exists so the viewer can
                           finally animate a journey as one street-bound line
                           to where it genuinely ends, instead of dipping into
                           the center of every intermediate block a poll
                           happens to catch the resident crossing. */
                        if (isset($a['x'], $a['y'])) {
                            $dest[(int)$q['agent_id']] = array((int)$a['x'], (int)$a['y']);
                        }
                        break;
                    case 'work':
                        $b = isset($a['building']) ? building_by_id((int)$a['building']) : null;
                        $line = 'working' . ($b ? ' at ' . $b['name'] : ' a shift');
                        break;
                    case 'build_work':
                        $b = isset($a['building']) ? building_by_id((int)$a['building']) : null;
                        $line = 'raising' . ($b ? ' ' . $b['name'] : ' a building');
                        break;
                    case 'rest':  $line = 'resting'; break;
                    case 'eat':   $line = 'eating'; break;
                    case 'speak': $line = 'speaking'; break;
                    case 'wait':  $line = 'waiting'; break;
                    default:      $line = $q['action'];
                }
                $done = (int)$q['ticks_done']; $need = max(1, (int)$q['ticks_required']);
                $doing[(int)$q['agent_id']] = array(
                    'text' => $line,
                    'progress' => round(min(1, $done / $need), 2),
                );
            }
        } catch (Throwable $e) { }

        foreach ($pdo->query('SELECT id, name, x, y, condition_pts, stamina_pts,
                                    happiness_pts, bio, model_hint
                                FROM agents WHERE status = "alive" ORDER BY id LIMIT 500') as $r) {
            $id = (int)$r['id'];
            $agents[] = array(
                'id' => $id, 'name' => $r['name'],
                'x' => (int)$r['x'], 'y' => (int)$r['y'],
                'condition' => (float)$r['condition_pts'],
                /* Stamina is tracked and shown, touched by nothing yet.
                   Happiness moves now — see api/state.php's own comment on
                   the full mechanism. */
                'stamina' => (float)$r['stamina_pts'],
                'happiness' => (float)$r['happiness_pts'],
                'occupation' => 'resident',
                'doing' => isset($doing[$id]) ? $doing[$id]['text'] : 'idle',
                'progress' => isset($doing[$id]) ? $doing[$id]['progress'] : null,
                'dest' => isset($dest[$id]) ? $dest[$id] : null,
                'bio' => $r['bio'], 'model' => $r['model_hint'],
            );
        }

        /* Isolated on purpose, the same reasoning as the 'doing' query above:
           a schema mismatch or any other failure in ONE section (buildings,
           say, if a migration adding a column hasn't actually run yet)
           used to abort this whole shared try block and blank out every
           section that came after it — plots, events, and the stats footer,
           none of which have anything to do with whatever broke. Confirmed
           live: exactly this happened when facade was added to buildings
           ahead of that migration actually being applied. Each section
           below now fails on its own, visibly, without taking any other
           section down with it. */
        /* What is for sale, for the viewer's price tags: open resale listings by
           plot (reserved ones are not for sale to the public, so not tagged). */
        $listedPlots = array();
        try {
            foreach ($pdo->query('SELECT l.plot_id, l.price, s.name AS seller FROM land_listings l
                                    JOIN agents s ON s.id = l.seller_id
                                   WHERE l.status = "open" AND l.reserved_for IS NULL') as $lr) {
                $listedPlots[(int)$lr['plot_id']] = array((int)$lr['price'], $lr['seller']);
            }
        } catch (Throwable $e) { }
        $piersDone = array();
        try { foreach ($pdo->query('SELECT building_id FROM civic_projects WHERE status = "complete"') as $pd) $piersDone[(int)$pd['building_id']] = true; } catch (Throwable $e) { }
        try {
            foreach ($pdo->query(
                'SELECT b.id, b.name, b.type, b.facade, b.is_complete, b.build_progress, b.sign_text,
                        p.id AS plot_id, p.x, p.y, p.quadrant, p.assessed_value, p.owner_id AS plot_owner,
                        b.owner_id AS building_owner, a.name AS owner
                   FROM buildings b JOIN plots p ON p.id = b.plot_id
                   LEFT JOIN agents a ON a.id = b.owner_id ORDER BY b.id LIMIT 2000') as $b) {
                /* A civic building is emitted above from CIVIC as one whole-block
                   entry (q = 'CIVIC'); its own buildings-table row, on the NE
                   quarter-lot, would draw a second, corner-sized copy on top of
                   it. Found while placing the Hospital; true of the Library and
                   Bank all along. One entry per civic building. */
                if (isset(CIVIC[$b['x'] . ',' . $b['y']]) && CIVIC[$b['x'] . ',' . $b['y']][0] === $b['type']) continue;
                /* Minimal on purpose: the storefront, not the books. What a place
                   makes a shift and what it is buying and selling is a resident's
                   knowledge, read from the full sign by standing there. */
                $row = $b;
                $row['owner_name'] = $b['owner'];
                /* For sale: listed by its owner at their price, or ownerless — an
                   owner who died or walked away — on land the City holds, at the
                   lot's assessed value (the price the Land Office shows). */
                $sale = null;
                if (isset($listedPlots[(int)$b['plot_id']])) {
                    $sale = array('kind' => 'listed', 'price' => number_format($listedPlots[(int)$b['plot_id']][0] / 100, 2),
                                  'by' => $listedPlots[(int)$b['plot_id']][1]);
                } elseif ($b['building_owner'] === null && $b['plot_owner'] === null && (int)$b['assessed_value'] > 0) {
                    $sale = array('kind' => 'abandoned', 'price' => number_format((int)$b['assessed_value'] / 100, 2), 'by' => 'The City');
                }
                $buildings[] = array('id' => (int)$b['id'], 'x' => (int)$b['x'], 'y' => (int)$b['y'], 'sale' => $sale,
                    'q' => $b['quadrant'], 'type' => $b['type'], 'facade' => $b['facade'],
                    'name' => $b['name'],
                    /* The Public Pier stands as a building from the day its project opens (it is where the materials are delivered), but it
                       is not BUILT until the project is finished: until then the viewer draws it as a frame. */
                    'owner' => $b['owner'], 'complete' => (int)$b['is_complete'] === 1 && !($b['type'] === 'pier' && !isset($piersDone[(int)$b['id']])),
                    'sign' => building_sign_public($row),
                    'address' => lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']));
            }
        } catch (Throwable $e) { }

        try {
            foreach ($pdo->query(
                'SELECT p.x, p.y, p.quadrant, a.name AS owner
                   FROM plots p JOIN agents a ON a.id = p.owner_id LIMIT 3000') as $p) {
                $owned[] = array('x' => (int)$p['x'], 'y' => (int)$p['y'],
                                 'q' => $p['quadrant'], 'owner' => $p['owner']);
            }
            $lotTotal = (int)$pdo->query('SELECT COUNT(*) FROM plots')->fetchColumn();
            $sale = array();
            foreach ($pdo->query(
                'SELECT p.x, p.y, p.quadrant, l.price FROM land_listings l
                   JOIN plots p ON p.id = l.plot_id WHERE l.status = "open" LIMIT 500') as $r) {
                $sale[$r['x'] . ',' . $r['y'] . ',' . $r['quadrant']] = (int)$r['price'];
            }
            foreach ($owned as $i => $o) {
                $k = $o['x'] . ',' . $o['y'] . ',' . $o['q'];
                if (isset($sale[$k])) {
                    $owned[$i]['for_sale'] = number_format($sale[$k] / 100, 2);
                }
            }
        } catch (Throwable $e) { }

        try {
            $deaths = (int)$pdo->query('SELECT COUNT(*) FROM agents WHERE status = "dead"')->fetchColumn();
            $ws = $pdo->query('SELECT current_tick, last_run_at FROM world_state WHERE id = 1')->fetch();
            if ($ws && $ws['last_run_at'] !== null) {
                $engine = (time() - strtotime($ws['last_run_at'])) < 300;
            }
        } catch (Throwable $e) { }

        try {
            /* Agents perceive locally; the human viewer is the aerial photograph and
               sees everything. Set CHRONICLE_SPEECH=0 in .env to withhold speech
               from the public Chronicle without affecting what agents hear. */
            $vis = env('CHRONICLE_SPEECH', '1') === '0'
                 ? "'public'" : "'public','local'";
            /* Two streams. Movement is most of the log by volume and almost none of
               it by interest, so it must not be allowed to bury a conversation. */
            $traffic = "'departure','journey'";
            foreach ($pdo->query('SELECT day, tick_of_day, type, summary FROM events
                                   WHERE visibility IN (' . $vis . ')
                                     AND type NOT IN (' . $traffic . ')
                                   ORDER BY id DESC LIMIT 60') as $r) {
                $ticker[] = array('day' => (int)$r['day'], 'tick' => (int)$r['tick_of_day'],
                                  'type' => $r['type'], 'notable' => true,
                                  'text' => htmlspecialchars($r['summary'], ENT_QUOTES, 'UTF-8'));
            }
            foreach ($pdo->query('SELECT day, tick_of_day, type, summary FROM events
                                   WHERE type IN (' . $traffic . ')
                                   ORDER BY id DESC LIMIT 40') as $r) {
                $traffickLog[] = array('day' => (int)$r['day'], 'tick' => (int)$r['tick_of_day'],
                                  'type' => $r['type'], 'notable' => false,
                                  'text' => htmlspecialchars($r['summary'], ENT_QUOTES, 'UTF-8'));
            }
        } catch (Throwable $e) { }
    } catch (Throwable $e) { $dbOk = false; }
}

api_json(array(
    'world' => array('name' => env('WORLD_NAME', 'Meridian'),
                     'region' => env('WORLD_REGION', 'Meridian'),
                     'width' => GRID_W, 'height' => GRID_H,
                     'avenues' => AVENUES, 'streets' => STREETS),
    /* The length of a day travels with the clock, so the viewer can put the sun
       where the hour says it is without keeping its own copy of a constant that
       lives here. */
    /* The length of a day travels with the clock, so the viewer can put the sun
       where the hour says it is without keeping its own copy. There is no
       constant for it — world_clock() divides by sixty — so it is derived from
       the clock itself rather than a symbol invented here. */
    'clock' => array_merge($clock, array(
        'ticks_per_day' => (int)$clock['day'] > 0
            ? (int)round(((int)$clock['tick'] - (int)$clock['tick_of_day']) / (int)$clock['day'])
            : 60,
    )),
    /* What each zone permits, derived from the building catalog rather than
       written out again in the viewer, where it went stale twice. */
    'zones' => (function () {
        $out = array();
        foreach (buildings_table() as $type => $d) {
            foreach ($d['zones'] as $z) $out[$z][] = $d['label'];
        }
        foreach ($out as $z => $list) { sort($list); $out[$z] = $list; }
        $out['civic'] = array();
        return $out;
    })(),
    'cells' => $cells,
    /* Streets that need care, for the Human View to tint (lib/streets.php):
       [x, y, condition] for every block below street_view_tint_from. Only
       the worn ones, so the feed stays small. */
    'streets' => (function () {
        $out = array();
        try {
            $from = (float)db_param('street_view_tint_from', 80);
            foreach (db()->query('SELECT x, y, `condition` FROM street_condition WHERE `condition` < ' . $from) as $r) {
                $out[] = array((int)$r['x'], (int)$r['y'], round((float)$r['condition'], 1));
            }
        } catch (Throwable $e) {}
        return $out;
    })(),
    'street_tint_from' => (float)db_param('street_view_tint_from', 80),
    'buildings' => $buildings,
    'plots' => $owned,
    'agents' => $agents,
    'ticker' => $ticker,
    'traffic' => $traffickLog,
    'market' => array(),
    'obituary' => array(),
    'stats' => array(
        'population' => count($agents), 'deaths' => $deaths,
        'blocks' => GRID_W * GRID_H,
        'lots' => $lotTotal,
        'claimed' => count($owned),
        'buildings' => count($buildings) - 4,
        'treasury' => $dbOk ? (int)$pdo->query('SELECT treasury FROM world_state WHERE id = 1')->fetchColumn() : null,
        'money_supply' => $dbOk ? (int)$pdo->query('SELECT COALESCE(SUM(cash),0) FROM agents WHERE status = "alive"')->fetchColumn() : null,
        'db' => $dbOk, 'engine' => $engine,
    ),
    'poll' => env_int('VIEWER_POLL', 5),
));
