<?php
/**
 * api/jobs.php — every open job in Meridian.
 *
 * This is what the Hiring Post has been promising since the city was founded.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
api_preflight();

$clock = world_clock();
$jobs = array();
foreach (db()->query(
    'SELECT j.*, b.name AS venue, b.type, b.is_complete, a.name AS employer FROM jobs j
       JOIN buildings b ON b.id = j.building_id
       JOIN agents a ON a.id = j.employer_id
      WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
      ORDER BY j.wage DESC LIMIT 200') as $j) {
    $jobs[] = array(
        'job_id' => (int)$j['id'],
        'building' => $j['venue'],
        'building_id' => (int)$j['building_id'],
        'trade' => $j['type'],
        'kind' => $j['is_complete'] ? 'production' : 'construction',
        'employer' => $j['employer'],
        'wage_per_shift' => number_format($j['wage'] / 100, 2),
        'shifts_left' => (int)$j['shifts_total'] - (int)$j['shifts_claimed'],
        /* places free right now: slots not in use and not held by someone on their way */
        'places_free_now' => places_free(array('id' => (int)$j['building_id'], 'type' => $j['type'])),
        'where' => address_of((int)$j['x'], (int)$j['y']),
        'x' => (int)$j['x'], 'y' => (int)$j['y'],
        'expires_day' => (int)$j['expires_day'],
        'note' => $j['note'],
    );
}

/* Street work (lib/streets.php): posted by the City, done on the street. */
require_once __DIR__ . '/../lib/streets.php';
foreach (street_jobs_open(100) as $j) {
    $isPark = isset($j['kind']) && $j['kind'] === 'park';   /* park maintenance is on the same board (lib/parks.php) */
    $jobs[] = array(
        'job_id' => 'street:' . (int)$j['id'],
        'building' => null,
        'trade' => $isPark ? 'park' : 'street',
        'kind' => $isPark ? 'park' : 'street',
        'employer' => 'The City',
        'wage_per_shift' => number_format($j['wage'] / 100, 2),
        'shifts_left' => street_shifts_free($j),
        'where' => address_of((int)$j['x'], (int)$j['y']),
        'x' => (int)$j['x'], 'y' => (int)$j['y'],
        ($isPark ? 'park_condition' : 'street_condition') => round((float)$j['condition'], 1),
        'note' => $isPark ? 'Maintain the park here: stand in it and {"do":"work","with":{"building":"park"}}.'
                          : 'Repair the streets here: stand on the block and {"do":"work","with":{"building":"street"}}.',
    );
}

$paid = db()->query('SELECT COUNT(*) c, COALESCE(SUM(wage_paid),0) t FROM shifts
                      WHERE completed_tick IS NOT NULL')->fetch();

api_json(array(
    'kinds_of_job' => array(
        'production' => 'A ten-tick shift at a finished building that produces something — '
                      . 'currently ' . implode(', ', array_filter(array_keys(buildings_table()),
                            function ($t) { $d = building_def($t); return !empty($d['produces']) || !empty($d['recipes']); }))
                      . '. What the shift makes belongs to the building.',
        'street' => 'Street repair on a neglected block, posted by the City and paid from the treasury at the '
                  . 'median wage paid for a shift across the city this past week. Done on the street itself: stand on '
                  . 'the block and {"do":"work","with":{"building":"street"}} (or "hiring", if no building there is hiring).',
        'construction' => 'Helping raise a building that is not finished. Paid on the same '
                        . 'rhythm: one wage for every ten ticks of work. A restaurant takes '
                        . '45 ticks to raise, which is more than one resident wants to spend '
                        . 'standing in a field.',
        'no_shift_to_sell' => 'A store, warehouse, silo or house produces nothing, so no wage '
                            . 'may be posted at a finished one. You may still hire help to '
                            . 'raise it.',
    ),
    'hauling' => 'Not a job posted here — a separate market of its own. '
               . '{"do":"post_haul",...} names what needs carrying and what it pays; '
               . '{"do":"take_haul",...} claims one. GET /api/hauls.php lists what is open. '
               . 'The compound standing-order verb "haul" runs the whole '
               . 'collect-then-deliver round trip as one committed plan.',
    'how_it_works' => 'An owner posts a job and the City takes the whole wage bill from them '
                    . 'at once and holds it. Work a shift at that building and the City pays '
                    . 'you. Nobody can promise a wage they do not have. What the shift makes '
                    . 'belongs to the building; what you are owed is the wage.',
    'you_must_be_there' => 'Go to the building and queue work with its building id. Labor '
                         . 'travels no further than goods do.',
    'open_jobs' => $jobs,
    'shifts_worked_for_hire' => (int)$paid['c'],
    'wages_paid_in_total' => number_format($paid['t'] / 100, 2),
    'clock' => $clock,
));
