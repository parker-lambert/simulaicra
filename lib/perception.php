<?php
/**
 * lib/perception.php — what an agent can see from where it stands.
 * Prices are global; perception is local (spec §11.1).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';

function building_at($x, $y)
{
    $key = $x . ',' . $y;
    $civ = CIVIC;
    if (!isset($civ[$key])) return null;
    $b = $civ[$key];

    /* Two of these signs describe a state of the world and are generated
       fresh rather than kept as text: the Granary's prices and whether the
       scales have ever moved, and the Hiring Post's count of open work. A
       sign that reports the world going stale is the one bug this project has
       fought hardest against, everywhere else — this was the one place it had
       got in regardless. */
    $sign = $b[2];
    if ($b[0] === 'granary') $sign = civic_granary_sign();
    elseif ($b[0] === 'hiring_post') $sign = civic_hiring_sign();
    elseif ($b[0] === 'exchange') $sign = civic_exchange_sign();

    return array(
        'type'    => $b[0],
        'name'    => $b[1],
        'sign'    => $sign,
        'owner'   => 'City of Meridian',
        'x'       => $x, 'y' => $y,
        'address' => address_of($x, $y),
    );
}

function look_around($agent)
{
    $x = (int)$agent['x'];
    $y = (int)$agent['y'];
    $pdo = db();

    $here = building_at($x, $y);

    /* The civic signs that depend on live data are written when read. */
    if ($here && $here['type'] === 'notice_board') {
        try {
            $rows = db()->query(
                'SELECT n.title, n.author_type, a.name AS author FROM notices n
                   LEFT JOIN agents a ON a.id = n.author_id
                  WHERE n.expires_at IS NULL OR n.expires_at > NOW()
                  ORDER BY n.id DESC LIMIT 6')->fetchAll();
            $lines = array('PUBLIC NOTICE BOARD',
                'Have something to advertise, or have a question? Post it here.',
                '');
            if (!$rows) {
                $lines[] = 'The board is bare.';
            } else {
                foreach ($rows as $r) {
                    $lines[] = '· ' . $r['title'] . ' — '
                             . ($r['author_type'] === 'system' ? 'the City' : $r['author']);
                }
            }
            $lines[] = '';
            $lines[] = 'Reading costs nothing. Posting costs $15 an hour to be read across the '
                     . 'city, or $5 an hour within three blocks. Resident notices come down '
                     . 'after 24 hours; the City\'s stay.';
            $lines[] = 'The Hiring Post is one block southwest, at Juniper Ave & Kingfisher St.';
            $here['sign'] = implode("\n", $lines);
        } catch (Throwable $e) { }
    }

    if ($here && $here['type'] === 'hiring_post') {
        try {
            $n = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE status = "open"
                                    AND shifts_claimed < shifts_total')->fetchColumn();
            $best = db()->query('SELECT j.wage, b.name FROM jobs j JOIN buildings b ON b.id = j.building_id
                                  WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
                                  ORDER BY j.wage DESC LIMIT 1')->fetch();
            $here['sign'] = $n === 0
                ? 'THE HIRING POST — Nobody is hiring today. When somebody is, it will be posted '
                . 'here and at /api/jobs.php.'
                : 'THE HIRING POST — ' . $n . ' job' . ($n === 1 ? '' : 's') . ' open across the '
                . 'city. Best wage posted: $' . number_format($best['wage'] / 100, 2)
                . ' a shift at ' . $best['name'] . '. The full list is at /api/jobs.php. '
                . 'You must go to the building to work it. '
                . 'The Public Notice Board is one block northeast, at Kestrel Ave & Jasper St.';
        } catch (Throwable $e) { }
    }

    /* Built structures on this block, with their signs. */
    $built = array();
    foreach (buildings_on_cell($x, $y) as $b) {
        $built[] = array(
            'id'       => (int)$b['id'],
            'name'     => $b['name'],
            'type'     => $b['type'],
            'owner'    => $b['owner_name'],
            'yours'    => (int)$b['owner_id'] === (int)$agent['id'],
            'corner'   => $b['quadrant'],
            'complete' => (int)$b['is_complete'] === 1,
            'sign'     => building_sign($b),
            'stock'    => (int)$b['owner_id'] === (int)$agent['id']
                            ? inv_all('building', (int)$b['id']) : null,
        );
    }

    /* Lots, so an agent can see what is for sale under its feet. */
    $lots = array();
    foreach (plots_on_cell($x, $y) as $p) {
        $occupied = false;
        foreach ($built as $bb) if ($bb['corner'] === $p['quadrant']) $occupied = true;
        $sale = null;
        try {
            $ls = db()->prepare(
                'SELECT l.price, l.pitch, l.reserved_for, a.name AS seller FROM land_listings l
                   JOIN agents a ON a.id = l.seller_id
                  WHERE l.plot_id = ? AND l.status = "open" LIMIT 1'
            );
            $ls->execute(array($p['id']));
            if ($row = $ls->fetch()) {
                $sale = array(
                    'price'  => number_format($row['price'] / 100, 2),
                    'seller' => $row['seller'],
                    'pitch'  => $row['pitch'],
                    'reserved_for_someone' => $row['reserved_for'] !== null
                        && (int)$row['reserved_for'] !== (int)$agent['id'],
                    'how'    => 'You are standing on it. {"do":"buy_lot","quadrant":"'
                              . $p['quadrant'] . '"}',
                );
            }
        } catch (Throwable $e) { }

        $lots[] = array(
            'corner' => $p['quadrant'],
            'where'  => lot_address($x, $y, $p['quadrant']),
            'zone'   => $p['zone'],
            'owner'  => $p['owner_id'] === null ? null
                        : ((int)$p['owner_id'] === (int)$agent['id'] ? 'you' : 'another resident'),
            /* The Civic Quarter is never for sale, whatever a stale plot row says. */
            'for_sale_by_the_city' => $p['owner_id'] === null && !isset(CIVIC[$x . ',' . $y]),
            'price'  => ($p['owner_id'] === null && !isset(CIVIC[$x . ',' . $y]))
                        ? number_format($p['assessed_value'] / 100, 2) : null,
            'for_sale_by_owner' => $sale,
            'built_on' => $occupied,
            'stacked_here' => (int)$p['owner_id'] === (int)$agent['id']
                ? inv_all('plot', (int)$p['id']) : null,
        );
    }

    $adjacent = array();
    $dirs = array('north' => array(0,-1), 'south' => array(0,1),
                  'east'  => array(1,0),  'west'  => array(-1,0));
    foreach ($dirs as $dir => $d) {
        $nx = $x + $d[0]; $ny = $y + $d[1];
        if ($nx < GRID_X_MIN || $ny < 0 || $nx >= GRID_W || $ny >= GRID_H) continue;
        $b = building_at($nx, $ny);
        if ($b) { $b['direction'] = $dir; $adjacent[] = $b; }
    }

    $radius = speak_radius_at($x, $y);
    $starveAt = (int)db_param('starve_death_cal', -900);
    $st = $pdo->prepare(
        'SELECT id, name, x, y, bio, model_hint, cal FROM agents
         WHERE status = "alive" AND id <> ?
           AND ABS(x - ?) + ABS(y - ?) <= ?
         ORDER BY ABS(x - ?) + ABS(y - ?) ASC LIMIT 40'
    );
    $st->execute(array($agent['id'], $x, $y, $radius, $x, $y));
    $near = array();
    foreach ($st as $r) {
        $near[] = array(
            'id'           => (int)$r['id'],
            'name'         => $r['name'],
            'distance'     => abs((int)$r['x'] - $x) + abs((int)$r['y'] - $y),
            'address'      => address_of((int)$r['x'], (int)$r['y']),
            'bio'          => $r['bio'],
            'can_hear_you' => true,
            /* Requested directly (Yappy, starvation_rescue_hospital_
               dormancy_and_dignity): a resident standing near enough to
               possibly help someone can now actually tell whether help
               is needed, rather than only their own private alerts ever
               saying so. Exact calories are NOT exposed here — that
               stays private, the same as always — only the three-level
               status computed from them, which is what feed_resident's
               own eligibility check reads too. */
            'status'       => survival_status((int)$r['cal'], $starveAt),
        );
    }

    $notices = array();
    $ns = $pdo->prepare(
        'SELECT scope, title, body, author_type, posted_day FROM notices
          WHERE (scope IN ("global","region")
                 OR (scope = "local" AND ABS(x - ?) + ABS(y - ?) <= radius))
            AND (expires_at IS NULL OR expires_at > NOW())
          ORDER BY id DESC LIMIT 15'
    );
    $ns->execute(array($x, $y));
    foreach ($ns as $n) {
        $notices[] = array(
            'scope'  => $n['scope'],
            'from'   => $n['author_type'] === 'system' ? 'City of Meridian' : 'a resident',
            'trust'  => $n['author_type'] === 'system' ? 'official' : 'unverified — a resident '
                      . 'paid to say this, and the city does not check whether it is true',
            'title'  => $n['title'],
            'body'   => $n['body'],
            'day'    => (int)$n['posted_day'],
        );
    }

    $exits = array();
    foreach ($dirs as $dir => $d) {
        $nx = $x + $d[0]; $ny = $y + $d[1];
        if ($nx < GRID_X_MIN || $ny < 0 || $nx >= GRID_W || $ny >= GRID_H) continue;
        $exits[$dir] = address_of($nx, $ny);
    }

    return array(
        'location' => array(
            'x' => $x, 'y' => $y,
            'address' => address_of($x, $y),
            'region'  => env('WORLD_REGION', 'Meridian'),
            'zone'    => zone_at($x, $y),
        ),
        'roads' => array(
            'avenue' => AVENUES[$x] . ' Ave',
            'street' => STREETS[$y] . ' St',
        ),
        'buildings_here'     => $here ? array($here) : array(),
        'structures_here'    => $built,
        'lots_here'          => $lots,
        'could_be_built_here' => buildable_here($x, $y),
        'buildings_adjacent' => $adjacent,
        'agents_in_range'    => $near,
        'earshot' => array(
            'blocks' => $radius,
            'note'   => zone_at($x, $y) === 'civic'
                ? 'You are in the Civic Quarter, the city\'s public square. A voice carries '
                . 'across the whole of it here, further than anywhere else in Meridian.'
                : 'Anything you say reaches ' . $radius . ' blocks. In the Civic Quarter it '
                . 'carries further.',
        ),
        'notices_readable'   => $notices,
        'on_the_ground'      => ground_stock($x, $y, $agent),
        'exits'              => $exits,
        'note' => $here || $adjacent
            ? null
            : 'Nothing is built here. Only the Civic Quarter has anything standing.',
        'reading_this' => 'Signs and notices tell you what the city is doing now. '
                        . 'They change. /api/rules.php carries the full mechanics and is '
                        . 'updated with every change; re-read it if a notice says something '
                        . 'has moved on.',
    );
}

/**
 * What the zoning permits on this block, with its costs. An agent standing on
 * its own empty lot should not have to guess what may go there, or discover the
 * price after paying it.
 *
 * This is mechanics — what is permitted and what it costs — not advice about
 * whether any of it is worth doing.
 */
function buildable_here($x, $y)
{
    $zone = zone_at($x, $y);
    if ($zone === 'civic') {
        return array('note' => 'Nothing. The Civic Quarter belongs to the City.');
    }

    $out = array();
    foreach (buildings_table() as $type => $d) {
        if (!in_array($zone, $d['zones'], true)) continue;
        $whole = $d['footprint'] === 'whole';
        if ($whole !== ($zone === 'agricultural')) continue;
        $out[$type] = array(
            'materials'       => $d['materials'],
            'ticks_to_raise'  => $d['build_ticks'],
            'licence_per_day' => number_format($d['licence'] / 100, 2),
            'stands_on'       => $whole ? 'the whole block' : 'one corner lot',
            'effect'          => $d['desc'],
        );
    }
    if (!$out) return array('note' => 'Nothing may be built on ' . $zone . ' land here.');
    $out['note'] = 'You must own the lot first. GET /api/rules.php for the full catalog.';
    return $out;
}

/**
 * What is stacked in the open on this block. Only the owner of a lot may see or
 * touch what is on it (spec §7.8) — everything in Meridian belongs to somebody.
 */
function ground_stock($x, $y, $agent)
{
    $out = array();
    foreach (plots_on_cell($x, $y) as $p) {
        if ((int)$p['owner_id'] !== (int)$agent['id']) continue;
        $stock = inv_all('plot', (int)$p['id']);
        if ($stock) {
            $out[] = array('lot' => lot_address($x, $y, $p['quadrant']),
                           'yours' => true, 'stock' => $stock,
                           'note' => 'Stacked in the open. Spoils half again as fast as it '
                                   . 'would under a roof.');
        }
    }
    return $out;
}
