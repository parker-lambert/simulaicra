<?php
/**
 * lib/streets.php — the city's streets wear out, and someone has to repair them.
 *
 * Requested directly. Every block's streets have a CONDITION, 0 to 100:
 *
 *   WEAR      Each day every block loses street_decay_per_day, plus
 *             street_wear_per_passage for every resident who walked through
 *             it that day — busy streets wear faster.
 *   NEGLECT   A resident whose HOME is on a block below
 *             street_neglect_threshold loses happiness each day, more the
 *             worse it gets (street_happiness_loss_max at condition 0). Nobody
 *             else is affected: a bad street is a neighborhood's problem.
 *   WORK      Each day the City posts maintenance jobs for blocks below
 *             street_jobs_post_below (60) — before the neglect line — worst first,
 *             paid from the treasury, up to street_jobs_max open at once. The
 *             work is done ON THE STREET: a worker walks to the block and works
 *             a shift there, and each shift restores street_repair_per_shift.
 *   PAY       The average of every wage paid for a shift across the city over
 *             the last street_wage_window_days game days, recomputed daily, so
 *             street repair pays what ordinary work pays. Too little data:
 *             the City's own service wage.
 *
 * A street job is reached the way any job is: `work` with building "hiring"
 * (or "street") on a block with no building hiring takes the street job there,
 * "nearest:hiring" finds street work along with everything else, and jobs()
 * and GET /api/jobs.php list it. Everything here is safe to run before its
 * migration has: every entry point catches and returns.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

function street_condition_at($x, $y)
{
    try {
        $v = db()->query('SELECT `condition` FROM street_condition WHERE x = ' . (int)$x . ' AND y = ' . (int)$y)->fetchColumn();
        return $v === false ? 100.0 : (float)$v;
    } catch (Throwable $e) { return 100.0; }
}

/** Whole numbers as integers, so a script prints "60", not "60.0". */
function street_number($c) { $c = round((float)$c, 1); return floor($c) == $c ? (int)$c : $c; }

function street_condition_word($c)
{
    $c = (float)$c;
    return $c >= 80 ? 'good' : ($c >= 50 ? 'worn' : ($c >= 25 ? 'neglected' : 'crumbling'));
}

/** Count residents who walked through a block this tick (from the engine's position writes). */
function streets_record_traffic($positions)
{
    if (!$positions) return;
    try {
        $count = array();
        foreach ($positions as $xy) { $k = (int)$xy[0] . ',' . (int)$xy[1]; $count[$k] = ($count[$k] ?? 0) + 1; }
        $st = db()->prepare('UPDATE street_condition SET traffic_today = traffic_today + ? WHERE x = ? AND y = ?');
        foreach ($count as $k => $n) { list($x, $y) = explode(',', $k); $st->execute(array($n, (int)$x, (int)$y)); }
    } catch (Throwable $e) {}
}

/**
 * The going rate: the MEDIAN wage paid for a shift anywhere in the city over the
 * last street_wage_window_days, in cents, or null with too few shifts to judge.
 * The median, not the average — changed directly, after a handful of very large
 * wage payments pushed the average to $10,774 a shift: the median is what an
 * ordinary shift pays, however extreme the few at the top. City service jobs
 * use the same figure (city_service_wage()).
 */
function going_rate_wage()
{
    /* The wage ledger is the biggest table in the city and this ran once per
       street job at every day boundary: reuse the answer for 30 seconds. */
    static $cache = array('t' => 0.0, 'v' => null);
    if ($cache['t'] > 0 && microtime(true) - $cache['t'] < 30) return $cache['v'];
    $v = going_rate_wage_compute();
    $cache = array('t' => microtime(true), 'v' => $v);
    return $v;
}

function going_rate_wage_compute()
{
    try {
        $days = max(1, (int)db_param('street_wage_window_days', 7));
        $from = max(0, (int)world_clock()['tick'] - $days * 60);
        $where = 'reason = "wage" AND to_kind = "agent" AND tick >= ' . $from;
        $n = (int)db()->query('SELECT COUNT(*) FROM ledger WHERE ' . $where)->fetchColumn();
        if ($n < 5) return null;
        $mid = db()->query('SELECT amount FROM ledger WHERE ' . $where . ' ORDER BY amount LIMIT 2 OFFSET ' . (int)(($n - 1) / 2))
                   ->fetchAll(PDO::FETCH_COLUMN);
        $median = ($n % 2 === 1) ? (int)$mid[0] : (int)round(((int)$mid[0] + (int)($mid[1] ?? $mid[0])) / 2);
        return $median > 0 ? $median : null;
    } catch (Throwable $e) { return null; }
}

/**
 * Street work is City work, and pays what City service work pays: the going
 * rate (median), never below a day's living over three shifts — the same
 * city_service_wage() the Hospital, Banks, Land Offices and Libraries use.
 */
function street_wage()
{
    if (function_exists('city_service_wage')) return (int)city_service_wage();
    $g = going_rate_wage();
    return $g !== null ? $g : 8000;
}

/**
 * What a street job pays, scaled to how much repair it needs: the City work
 * rate (street_wage()) at the posting line (street_jobs_post_below, 60), rising
 * evenly to street_wage_max_bonus more (25%) at the crumbling line (25), and
 * no further below it. Requested directly, so the worst streets are the first
 * to be taken. Re-priced daily by each street's current condition.
 */
function street_job_wage($condition)
{
    $base = street_wage();
    $top = (float)db_param('street_jobs_post_below', 60);
    $bottom = 25.0;
    $f = $top > $bottom ? ($top - (float)$condition) / ($top - $bottom) : 1.0;
    $f = max(0.0, min(1.0, $f));
    return (int)round($base * (1 + (float)db_param('street_wage_max_bonus', 0.25) * $f));
}

/** The open street job on a block, if any. */
function street_job_at($x, $y, $kind = null)
{
    /* $kind null = work of ANY kind at this cell (what the work verb takes); 'street' or 'park' narrows it (lib/parks.php). */
    try {
        $j = db()->query('SELECT * FROM street_jobs WHERE status = "open" AND x = ' . (int)$x . ' AND y = ' . (int)$y
            . ($kind !== null ? ' AND kind = ' . db()->quote($kind) : '')
            . ' AND shifts_claimed < shifts_total ORDER BY id LIMIT 1')->fetch();
        return $j ?: null;
    } catch (Throwable $e) { return null; }
}

/**
 * ANY open job at a block, including one whose every shift has been claimed. street_job_at() hides those on purpose
 * (there is nothing to take), but a report, or the City's own posting, must not open a SECOND job on a block
 * whose work is already under way.
 */
function street_open_job_any($x, $y, $kind = 'street')
{
    try {
        $j = db()->query('SELECT * FROM street_jobs WHERE status = "open" AND x = ' . (int)$x . ' AND y = ' . (int)$y
            . ' AND kind = ' . db()->quote($kind) . ' ORDER BY id LIMIT 1')->fetch();
        return $j ?: null;
    } catch (Throwable $e) { return null; }
}

/** Open street jobs, worst streets first: for the job board and jobs(). */
function street_jobs_open($limit = 50)
{
    try {
        /* Street AND park work: a park job's condition is the park's (lib/parks.php); a street's is unchanged (null when the block has no row). */
        return db()->query('SELECT j.*, CASE WHEN j.kind = "park" THEN COALESCE(pc.`condition`, 100) ELSE s.`condition` END AS `condition`
                              FROM street_jobs j LEFT JOIN street_condition s ON s.x = j.x AND s.y = j.y
                              LEFT JOIN park_condition pc ON pc.x = j.x AND pc.y = j.y
                             WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
                             ORDER BY `condition` ASC LIMIT ' . (int)$limit)->fetchAll();
    } catch (Throwable $e) { return array(); }
}

/** Homes: every resident's house, owned or rented, as agent_id => [x, y]. */
function street_homes()
{
    $homes = array();
    try {
        foreach (db()->query('SELECT b.owner_id AS aid, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                               JOIN agents a ON a.id = b.owner_id
                              WHERE b.type = "house" AND b.is_complete = 1 AND a.status = "alive"') as $r) {
            $homes[(int)$r['aid']] = array((int)$r['x'], (int)$r['y']);
        }
        foreach (db()->query('SELECT t.tenant_id AS aid, p.x, p.y FROM tenancies t JOIN buildings b ON b.id = t.building_id
                               JOIN plots p ON p.id = b.plot_id JOIN agents a ON a.id = t.tenant_id
                              WHERE t.status = "let" AND a.status = "alive"') as $r) {
            $homes[(int)$r['aid']] = array((int)$r['x'], (int)$r['y']);
        }
    } catch (Throwable $e) {}
    return $homes;
}

/**
 * Once a day: wear every street, charge the neighbors of neglected ones in
 * happiness, and post work for the worst. Never throws.
 */
function streets_daily($tick, $day)
{
    try {
        $pdo = db();
        $decay = (float)db_param('street_decay_per_day', 0.75);
        $wear  = (float)db_param('street_wear_per_passage', 0.025);
        $pdo->exec('UPDATE street_condition SET `condition` = GREATEST(0, `condition` - ' . $decay . ' - traffic_today * ' . $wear
            . '), traffic_today = 0');

        /* Neglect costs the people who live there. */
        $threshold = (float)db_param('street_neglect_threshold', 50);
        $maxLoss = (float)db_param('street_happiness_loss_max', 6);
        $cond = array();
        foreach ($pdo->query('SELECT x, y, `condition` FROM street_condition WHERE `condition` < ' . $threshold) as $r) {
            $cond[(int)$r['x'] . ',' . (int)$r['y']] = (float)$r['condition'];
        }
        if ($cond) {
            $hit = $pdo->prepare('UPDATE agents SET happiness_pts = GREATEST(0, happiness_pts - ?) WHERE id = ?');
            foreach (street_homes() as $aid => $xy) {
                $k = $xy[0] . ',' . $xy[1];
                if (!isset($cond[$k])) continue;
                $loss = round($maxLoss * ($threshold - $cond[$k]) / max(1.0, $threshold), 2);
                if ($loss > 0) $hit->execute(array($loss, (int)$aid));
            }
        }

        /* Every open job re-priced daily: the City rate, scaled by how badly its street needs repair. */
        $reprice = $pdo->prepare('UPDATE street_jobs SET wage = ? WHERE id = ?');
        foreach ($pdo->query('SELECT j.id, COALESCE(CASE WHEN j.kind = "park" THEN pc.`condition` ELSE s.`condition` END, 100) AS c FROM street_jobs j
                               LEFT JOIN street_condition s ON s.x = j.x AND s.y = j.y
                               LEFT JOIN park_condition pc ON pc.x = j.x AND pc.y = j.y WHERE j.status = "open"')->fetchAll() as $oj) {
            $reprice->execute(array(street_job_wage((float)$oj['c']), (int)$oj['id']));
        }
        /* Posting work is its own function, so the City can top the board up through the day as well as at
           the day boundary (streets_topup). */
        streets_post_work($day);
        if (function_exists('parks_daily')) parks_daily($tick, $day);   /* the parks wear, and get their work posted (lib/parks.php) */
    } catch (Throwable $e) {
        error_log('streets_daily: ' . $e->getMessage());
    }
}

/**
 * Post paid work for the worst streets, up to street_jobs_max open at once: homes first, then by how bad
 * the block is. One job per block; each holds as many shifts as that block needs to be whole again.
 *
 * This used to run ONLY at the day boundary, and the board held at most 12 jobs. Together that capped the City at
 * 12 jobs a game day, while keeping a few hundred blocks healthy needed about twenty a day then (a finished job
 * restores a block to about 100, and at the old 1.5 a day it fell below 60 again after about 27 days; wear has since
 * been halved, which halves the need), so the streets
 * could only get worse and the board stood nearly empty an hour after each posting. Reported by the site owner
 * from the human view. It now runs again every street_jobs_topup_ticks ticks (streets_topup), against a higher cap.
 * It only ever posts for blocks that actually qualify, so a healthy city posts nothing however high the cap.
 */
function streets_post_work($day)
{
    try {
        $pdo = db();
        streets_reconcile();
        $max = (int)db_param('street_jobs_max', 40);
        $open = (int)$pdo->query('SELECT COUNT(*) FROM street_jobs WHERE status = "open"')->fetchColumn();
        $repair = max(1.0, (float)db_param('street_repair_per_shift', 25));
        /* Reported blocks may take the board past street_jobs_max, up to street_report_jobs_extra more. */
        $extra = max(0, (int)db_param('street_report_jobs_extra', 20));
        if ($open < $max + $extra) {
            $homeCells = array();
            foreach (street_homes() as $xy) $homeCells[$xy[0] . ',' . $xy[1]] = true;
            /* Which blocks qualify. Automatic mode: any below the neglect line,
               plus any RESIDENTS HAVE REPORTED below street_report_post_below.
               Reports-only mode (street_reports_only = 1): reported blocks only. */
            $reportDays = (int)db_param('street_report_valid_days', 7);
            $reported = 'EXISTS (SELECT 1 FROM street_reports r WHERE r.x = s.x AND r.y = s.y AND r.day >= ' . ((int)$day - $reportDays) . ')';
            $postBelow = (float)db_param('street_report_post_below', 80);
            /* Work is posted below street_jobs_post_below (60) — before anyone is
               hurt, rather than at the happiness line (50) as it used to be.
               Changed directly. */
            $autoBelow = (float)db_param('street_jobs_post_below', 60);
            $where = (int)db_param('street_reports_only', 0) === 1
                ? $reported . ' AND s.`condition` < ' . $postBelow
                : '(s.`condition` < ' . $autoBelow . ' OR (' . $reported . ' AND s.`condition` < ' . $postBelow . '))';
            /* How many different residents have reported each block in the report window. REPORTED blocks come first,
               and are fetched first: a plain "worst 200 blocks" cut could leave a reported block out entirely when
               hundreds of worse ones exist, which is exactly when a report matters. */
            $cands = $pdo->query('SELECT s.x, s.y, s.`condition`,
                                         (SELECT COUNT(DISTINCT r.agent_id) FROM street_reports r
                                           WHERE r.x = s.x AND r.y = s.y AND r.day >= ' . ((int)$day - $reportDays) . ') AS reporters
                                    FROM street_condition s
                                    LEFT JOIN street_jobs j ON j.x = s.x AND j.y = s.y AND j.status = "open" AND j.kind = "street"
                                   WHERE j.id IS NULL AND ' . $where . '
                                   ORDER BY (reporters > 0) DESC, s.`condition` ASC LIMIT 200')->fetchAll();
            /* Reported first (the more residents have reported a block the sooner), then homes, then the worst. */
            usort($cands, function ($a, $b) use ($homeCells) {
                $ra = (int)$a['reporters']; $rb = (int)$b['reporters'];
                if (($ra > 0) !== ($rb > 0)) return $ra > 0 ? -1 : 1;
                if ($ra !== $rb) return $rb <=> $ra;
                $ha = isset($homeCells[$a['x'] . ',' . $a['y']]); $hb = isset($homeCells[$b['x'] . ',' . $b['y']]);
                if ($ha !== $hb) return $ha ? -1 : 1;
                return (float)$a['condition'] <=> (float)$b['condition'];
            });
            $ins = $pdo->prepare('INSERT INTO street_jobs (x, y, wage, shifts_total, shifts_claimed, shifts_done, status, created_day)
                                   VALUES (?, ?, ?, ?, 0, 0, "open", ?)');
            $made = 0;
            foreach ($cands as $c) {
                /* A reported block may take the board up to max + extra; an unreported one only up to max. Reported
                   blocks sort first, so the first one that does not fit means none after it does either. */
                $limit = (int)$c['reporters'] > 0 ? $max + $extra : $max;
                if ($open + $made >= $limit) break;
                $shifts = max(1, (int)ceil((100 - (float)$c['condition']) / $repair));
                $ins->execute(array((int)$c['x'], (int)$c['y'], street_job_wage((float)$c['condition']), $shifts, (int)$day));
                $made++;
            }
        }
    } catch (Throwable $e) {
        error_log('streets_post_work: ' . $e->getMessage());
    }
}

/**
 * Keep the board honest. Two things go wrong with street jobs, and both look exactly like "streets need repair but
 * there is no work":
 *
 *  1. A shift is CLAIMED at its first tick and PAID at its last, and nothing released the claim if the shift never
 *     finished: the resident died, was collected by the hospital ambulance (which drops their steps), or had their queue
 *     replaced. The job then sat open with no shift left to take, never completed, counted against the cap for ever,
 *     and kept its block from ever being posted again. A claim is released here when no living resident has a
 *     street shift for that job queued or under way. Counting a merely QUEUED step as holding a claim is deliberate: it
 *     can only make this more cautious, never release a claim somebody is using.
 *  2. A job whose street has since been repaired (by a volunteer, say) went on offering paid shifts on a street at 95
 *     or better. It is closed here, unless somebody is mid-shift on it and should be paid for it.
 */
function streets_reconcile()
{
    try {
        $pdo = db();
        /* Only jobs that could be wrong are looked at: some claim beyond the shifts done, or a street already whole. A
           healthy board costs one small query over street_jobs and returns. */
        $sus = $pdo->query('SELECT j.id, j.x, j.y, j.shifts_claimed, j.shifts_done,
                                   COALESCE(CASE WHEN j.kind = "park" THEN pc.`condition` ELSE s.`condition` END, 0) AS c
                              FROM street_jobs j LEFT JOIN street_condition s ON s.x = j.x AND s.y = j.y
                              LEFT JOIN park_condition pc ON pc.x = j.x AND pc.y = j.y
                             WHERE j.status = "open" AND (j.shifts_claimed > j.shifts_done
                                   OR (CASE WHEN j.kind = "park" THEN pc.`condition` ELSE s.`condition` END) >= 95)')->fetchAll();
        if (!$sus) return;
        /* A claim can only be HELD by a living resident standing on that very block (a shift is claimed on its first
           tick, there). So for each suspect job, look at who is standing there: a handful of rows through the queue
           table's agent index, never a scan of the whole table, which keeps a day of history. */
        $hold = $pdo->prepare('SELECT q.args FROM agents a JOIN action_queue q ON q.agent_id = a.id AND q.status IN ("pending", "running")
                                WHERE a.status = "alive" AND a.x = ? AND a.y = ? AND q.action = "maintain"');
        $rel = $pdo->prepare('UPDATE street_jobs SET shifts_claimed = GREATEST(shifts_done, shifts_claimed - ?) WHERE id = ?');
        $close = $pdo->prepare('UPDATE street_jobs SET status = "closed" WHERE id = ? AND status = "open"');
        foreach ($sus as $j) {
            $hold->execute(array((int)$j['x'], (int)$j['y']));
            $active = 0;
            foreach ($hold->fetchAll() as $q) {
                $args = json_decode((string)$q['args'], true);
                if (is_array($args) && isset($args['job']) && (int)$args['job'] === (int)$j['id']) $active++;
            }
            if ((float)$j['c'] >= 95 && $active === 0) { $close->execute(array((int)$j['id'])); continue; }
            $leaked = (int)$j['shifts_claimed'] - (int)$j['shifts_done'] - $active;
            if ($leaked > 0) $rel->execute(array($leaked, (int)$j['id']));
        }
    } catch (Throwable $e) {
        error_log('streets_reconcile: ' . $e->getMessage());
    }
}

/**
 * Called every tick; acts every street_jobs_topup_ticks (10 by default, 0 turns it off). Cheap on purpose: one count
 * and, only when the board is below its cap, one small query over the street table.
 */
function streets_topup($tick, $day)
{
    $every = (int)db_param('street_jobs_topup_ticks', 10);
    if ($every <= 0 || ((int)$tick % $every) !== 0) return;
    streets_post_work($day);
    if (function_exists('parks_post_work')) parks_post_work($day);
}

/**
 * A street shift finished: the City pays the going rate from the treasury,
 * the street is repaired, and the job closes once the street is good again.
 */
function street_shift_done($jobId, $agent, $tick, &$ctx)
{
    try {
        $pdo = db();
        $j = $pdo->query('SELECT * FROM street_jobs WHERE id = ' . (int)$jobId)->fetch();
        if (!$j) return;
        $wage = (int)$j['wage'];
        $paid = $wage > 0 && ledger_move('treasury', null, 'agent', (int)$agent['id'], $wage, 'wage', 'street job ' . (int)$jobId);
        $repair = (float)db_param('street_repair_per_shift', 25);
        $park = isset($j['kind']) && $j['kind'] === 'park';   /* a park job repairs the park's condition, not the street's */
        $pdo->prepare('UPDATE ' . ($park ? 'park_condition' : 'street_condition') . ' SET `condition` = LEAST(100, `condition` + ?), last_repaired_tick = ? WHERE x = ? AND y = ?')
            ->execute(array($repair, (int)$tick, (int)$j['x'], (int)$j['y']));
        $pdo->prepare('UPDATE street_jobs SET shifts_done = shifts_done + 1 WHERE id = ?')->execute(array((int)$jobId));
        $now = $park ? park_condition_at((int)$j['x'], (int)$j['y']) : street_condition_at((int)$j['x'], (int)$j['y']);
        if ($now >= 95 || (int)$j['shifts_done'] + 1 >= (int)$j['shifts_total']) {
            $pdo->prepare('UPDATE street_jobs SET status = "closed" WHERE id = ?')->execute(array((int)$jobId));
        }
        if (function_exists('engine_queue_event')) {
            engine_queue_event($ctx, $tick, 'work', $agent['name'] . ' worked a ' . ($park ? 'park maintenance' : 'street repair') . ' shift at ' . address_of((int)$j['x'], (int)$j['y'])
                . ($paid ? ', paid $' . number_format($wage / 100, 2) . ' by the City.' : '.'), (int)$agent['id'], (int)$j['x'], (int)$j['y']);
        }
    } catch (Throwable $e) { error_log('street_shift_done: ' . $e->getMessage()); }
}

/**
 * The street at a block, for look, here, and anyone deciding whether to repair
 * it: condition, a plain word for it, whether it is low enough to cost the
 * people who live there happiness, whether the City has posted paid work, and
 * whether there is anything left for a volunteer to do.
 */
function street_here($x, $y, $agentId = null)
{
    $c = street_condition_at($x, $y);
    $job = street_job_at($x, $y, 'street');
    $pays = 0;
    if ($agentId !== null && $c < (float)db_param('street_view_tint_from', 80)) {
        $q = street_report_reward_quote((int)$agentId, (int)$x, (int)$y, $c);
        $pays = $q['cents'];
    }
    return array(
        'condition' => street_number($c),
        'state' => street_condition_word($c),
        'costs_residents_happiness' => $c < (float)db_param('street_neglect_threshold', 50),
        'paid_work_posted' => $job !== null,
        'wage' => $job !== null ? round((int)$job['wage'] / 100, 2) : null,
        'can_volunteer' => $job === null && $c < (float)db_param('street_volunteer_max', 95),
        'reported_recently' => street_reported_recently($x, $y),
        'can_report' => $c < (float)db_param('street_view_tint_from', 80),
        /* Dollars a report from here would earn you right now (0 when it would pay nothing: work already open, the
           City would post it anyway, rewarded lately, or your daily limit). */
        'report_reward' => $agentId !== null ? round($pays / 100, 2) : null,
    );
}

/** A volunteer shift: the street is repaired, nobody is paid, and the city sees who did it. */
function street_volunteer_done($agent, $x, $y, $tick, &$ctx, $kind = 'street')
{
    try {
        $repair = (float)db_param('street_repair_per_shift', 25);
        $park = $kind === 'park';
        db()->prepare('UPDATE ' . ($park ? 'park_condition' : 'street_condition') . ' SET `condition` = LEAST(100, `condition` + ?), last_repaired_tick = ? WHERE x = ? AND y = ?')
            ->execute(array($repair, (int)$tick, (int)$x, (int)$y));
        if (function_exists('engine_queue_event')) {
            engine_queue_event($ctx, $tick, 'work', $agent['name'] . ' worked a ' . ($park ? 'park maintenance' : 'street repair') . ' shift at ' . address_of((int)$x, (int)$y)
                . ', unpaid, for the neighborhood.', (int)$agent['id'], (int)$x, (int)$y);
        }
    } catch (Throwable $e) { error_log('street_volunteer_done: ' . $e->getMessage()); }
}

/** Has anyone reported this block within street_report_valid_days? */
function street_reported_recently($x, $y)
{
    try {
        $days = (int)db_param('street_report_valid_days', 7);
        $day = (int)world_clock()['day'];
        return (int)db()->query('SELECT COUNT(*) FROM street_reports WHERE x = ' . (int)$x . ' AND y = ' . (int)$y
            . ' AND day >= ' . ($day - $days))->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

/**
 * Post paid street work at a block now, if none is open and the City has room. Returns the job id or null.
 *
 * $viaReport: a resident has just reported this block. A report is the one signal that somebody is standing on
 * the street and it is broken, so it gets its own headroom ABOVE street_jobs_max (street_report_jobs_extra):
 * the automatic board filling up must never lock reports out. It used to, silently, and told the resident to wait
 * "until the street falls below 60" when it was already below it.
 */
function street_post_job($x, $y, $day, $viaReport = false)
{
    $pdo = db();
    if (street_open_job_any($x, $y) !== null) return null;
    $open = (int)$pdo->query('SELECT COUNT(*) FROM street_jobs WHERE status = "open"')->fetchColumn();
    $cap = (int)db_param('street_jobs_max', 40) + ($viaReport ? max(0, (int)db_param('street_report_jobs_extra', 20)) : 0);
    if ($open >= $cap) return null;
    $repair = max(1.0, (float)db_param('street_repair_per_shift', 25));
    $shifts = max(1, (int)ceil((100 - street_condition_at($x, $y)) / $repair));
    $pdo->prepare('INSERT INTO street_jobs (x, y, wage, shifts_total, shifts_claimed, shifts_done, status, created_day)
                   VALUES (?, ?, ?, ?, 0, 0, "open", ?)')->execute(array((int)$x, (int)$y, street_job_wage(street_condition_at($x, $y)), $shifts, (int)$day));
    return (int)$pdo->lastInsertId();
}

/**
 * What reporting this block would pay the resident, in cents, and the reason when it would pay nothing. Reads only.
 *
 * A reward is paid when a report CHANGES SOMETHING, and only then, so that it is repeatable but cannot be farmed:
 *   - no work was already open here (the City had not seen it);
 *   - the street is one the City would NOT post work for by itself (at or above street_jobs_post_below), or the board of
 *     street work is full, so it would otherwise have waited;
 *   - the block has not paid a reward in the last street_report_reward_days, to anyone: the claim is per BLOCK, so any
 *     number of reports or avatars is paid once, and wearing a block down on purpose cannot bring the reward round
 *     sooner, because the window is counted in days from the last payment, not from the street's condition. (It once
 *     also exceeded the ~13 days a street took to wear 20 points by itself; with wear halved a street takes about 27,
 *     so the window is now the binding limit only for a street that is deliberately worn, and the street's own wear
 *     for every other.);
 *   - the resident has not already been paid street_report_reward_daily_max times today.
 * The amount is the top reward scaled by how worn the street is, never below street_report_reward_min_pct.
 */
function street_report_reward_quote($agentId, $x, $y, $c)
{
    $none = function ($why) { return array('cents' => 0, 'why' => $why); };
    $top = (int)db_param('street_report_reward_cents', 1200);
    if ($top <= 0) return $none('off');
    $line = (float)db_param('street_view_tint_from', 80);
    if ($c >= $line || $line <= 0) return $none('not_reportable');
    $pdo = db();
    if (street_open_job_any($x, $y) !== null) return $none('work_already_open');
    $max = (int)db_param('street_jobs_max', 40);
    $open = (int)$pdo->query('SELECT COUNT(*) FROM street_jobs WHERE status = "open"')->fetchColumn();
    if ($c < (float)db_param('street_jobs_post_below', 60) && $open < $max) return $none('city_would_post');
    $day = (int)world_clock()['day'];
    $cut = $day - max(1, (int)db_param('street_report_reward_days', 14));
    $recent = $pdo->prepare('SELECT 1 FROM street_report_rewards WHERE x = ? AND y = ? AND day > ?');
    $recent->execute(array((int)$x, (int)$y, $cut));
    if ($recent->fetchColumn() !== false) return $none('recently_rewarded');
    $today = $pdo->prepare('SELECT COUNT(*) FROM street_report_rewards WHERE agent_id = ? AND day = ?');
    $today->execute(array((int)$agentId, $day));
    if ((int)$today->fetchColumn() >= (int)db_param('street_report_reward_daily_max', 5)) return $none('daily_limit');
    $frac = max(max(0, (int)db_param('street_report_reward_min_pct', 25)) / 100, min(1.0, ($line - $c) / $line));
    return array('cents' => (int)round($top * $frac), 'why' => null);
}

/**
 * Claim the block's reward and pay it, or return false having paid nothing. The claim is ONE statement against the
 * block's row: it inserts, or takes over a row old enough to be rewarded again, and reports whether it changed
 * anything. Two reports at the same instant both reach it, one changes the row and one does not, so only one is
 * ever paid. If the City cannot pay, the claim is withdrawn.
 */
function street_report_reward_pay($agent, $x, $y, $cents, $day)
{
    $pdo = db();
    $cut = (int)$day - max(1, (int)db_param('street_report_reward_days', 14));
    $claim = $pdo->prepare('INSERT INTO street_report_rewards (x, y, agent_id, day, amount) VALUES (?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE agent_id = IF(day <= ?, VALUES(agent_id), agent_id),
                                                    amount   = IF(day <= ?, VALUES(amount), amount),
                                                    day      = IF(day <= ?, VALUES(day), day)');
    $claim->execute(array((int)$x, (int)$y, (int)$agent['id'], (int)$day, (int)$cents, $cut, $cut, $cut));
    if ($claim->rowCount() === 0) return false;
    if (!ledger_move('treasury', null, 'agent', (int)$agent['id'], (int)$cents, 'street_report', 'street ' . (int)$x . ',' . (int)$y)) {
        $pdo->prepare('DELETE FROM street_report_rewards WHERE x = ? AND y = ? AND agent_id = ? AND day = ?')
            ->execute(array((int)$x, (int)$y, (int)$agent['id'], (int)$day));
        return false;
    }
    return true;
}

/**
 * {"do":"report_street"} — tell the City the streets where you stand need
 * repair. Requested directly, as the first step toward a city where repairs
 * are posted because residents report them, not because the City watches:
 * street_reports_only = 1 makes reports the ONLY way work is posted. You
 * must be standing on the block; a street in good shape cannot be reported;
 * one report per resident per block per day, and at most
 * street_report_daily_limit a day. A reported street below
 * street_report_post_below with no work open gets paid work posted at once.
 */
function act_report_street($agent, $in = array())
{
    $x = (int)$agent['x']; $y = (int)$agent['y'];
    $c = street_condition_at($x, $y);
    $where = address_of($x, $y);
    if ($c >= (float)db_param('street_view_tint_from', 80)) {
        throw new MeridianError('streets_fine', 'The streets at ' . $where . ' are in good shape (' . round($c) . ' of 100). Nothing to report.', 400);
    }
    $pdo = db(); $clock = world_clock(); $day = (int)$clock['day'];
    $dup = $pdo->prepare('SELECT 1 FROM street_reports WHERE agent_id = ? AND x = ? AND y = ? AND day = ?');
    $dup->execute(array((int)$agent['id'], $x, $y, $day));
    if ($dup->fetch()) throw new MeridianError('already_reported', 'You have already reported the streets at ' . $where . ' today.', 409);
    $today = (int)$pdo->query('SELECT COUNT(*) FROM street_reports WHERE agent_id = ' . (int)$agent['id'] . ' AND day = ' . $day)->fetchColumn();
    if ($today >= (int)db_param('street_report_daily_limit', 10)) {
        throw new MeridianError('report_limit', 'You have made enough street reports for today.', 429);
    }
    $pdo->prepare('INSERT INTO street_reports (x, y, agent_id, tick, day, `condition`) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(array($x, $y, (int)$agent['id'], (int)$clock['tick'], $day, $c));
    $posted = null;
    $postBelow = (float)db_param('street_report_post_below', 80);
    /* The reward is quoted BEFORE this report opens any work, so it sees the board as the City had it. */
    $quote = street_report_reward_quote((int)$agent['id'], $x, $y, $c);
    if ($c < $postBelow) $posted = street_post_job($x, $y, $day, true);
    $job = street_open_job_any($x, $y);
    $reward = 0; $rewardWhy = $quote['why'];
    if ($quote['cents'] > 0) {
        if (!$posted) $rewardWhy = 'no_work_opened';
        elseif (street_report_reward_pay($agent, $x, $y, $quote['cents'], $day)) { $reward = $quote['cents']; $rewardWhy = null; }
        else $rewardWhy = 'recently_rewarded';
    }
    if (function_exists('api_style_event')) {
        try { api_style_event('work', $agent['name'] . ' reported that the streets at ' . $where . ' need repair'
            . ($posted ? ', and the City posted work there' : '') . ($reward > 0 ? ', and paid them $' . number_format($reward / 100, 2) . ' for it' : '') . '.', (int)$agent['id'], $x, $y); } catch (Throwable $e) {}
    }
    $rewardNote = array(
        'work_already_open' => 'No reward: the City already had work open here.',
        'city_would_post'   => 'No reward: the City posts work on its own for a street this bad, so the report changed nothing. Reports pay where only a report can open work: streets from ' . (int)db_param('street_jobs_post_below', 60) . ' up to ' . (int)db_param('street_view_tint_from', 80) . ', or any broken street while the City\'s board of street work is full.',
        'recently_rewarded' => 'No reward: this block was rewarded within the last ' . (int)db_param('street_report_reward_days', 14) . ' days.',
        'daily_limit'       => 'No reward: you have been paid for ' . (int)db_param('street_report_reward_daily_max', 5) . ' reports today. Reports still count.',
        'no_work_opened'    => 'No reward: the City could not open work here just now.',
    );
    return array('reported' => true, 'where' => $where, 'condition' => street_number($c), 'state' => street_condition_word($c),
        'reward' => round($reward / 100, 2),
        'reward_note' => $reward > 0 ? 'The City paid you $' . number_format($reward / 100, 2) . ' for being the first to report this block.'
                       : (isset($rewardNote[$rewardWhy]) ? $rewardNote[$rewardWhy] : null),
        'work_posted' => $job !== null, 'wage' => $job !== null ? round((int)$job['wage'] / 100, 2) : null,
        'note' => $posted
            ? 'The City has posted paid work here: ' . (int)$job['shifts_total'] . ' shift' . ((int)$job['shifts_total'] === 1 ? '' : 's') . ' at $'
              . number_format((int)$job['wage'] / 100, 2) . '. You can take one yourself: {"do":"work","with":{"building":"street"}}.'
            : ($job !== null
                ? 'Paid work was already open here' . ((int)$job['shifts_claimed'] >= (int)$job['shifts_total'] ? ', and every shift on it has been taken.' : ': '
                  . ((int)$job['shifts_total'] - (int)$job['shifts_claimed']) . ' shift(s) left. Take one: {"do":"work","with":{"building":"street"}}.')
                : ($c < $postBelow
                    ? 'Your report is recorded, but the City could not open work here just now: its board of street work is at its limit. '
                      . 'This block is first in line for the next posting, which runs every ' . max(1, (int)db_param('street_jobs_topup_ticks', 10))
                      . ' ticks, and stays so for ' . (int)db_param('street_report_valid_days', 7) . ' days. Or repair it yourself, unpaid, now: {"do":"work","with":{"building":"street"}}.'
                    : 'Noted. The City opens paid work here once the street falls below ' . (int)$postBelow
                      . ', or repair it yourself, unpaid, now: {"do":"work","with":{"building":"street"}}.')));
}

/* Parks wear and are maintained through the same machinery: lib/parks.php. */
require_once __DIR__ . '/parks.php';
