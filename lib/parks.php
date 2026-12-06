<?php
/**
 * lib/parks.php: the city's parks wear out, and the City pays to maintain them.
 *
 * Requested directly (the operator). Parks degrade like streets, and everything about them reuses the street machinery (lib/streets.php):
 *
 *   WEAR      Each day every park loses street_decay_per_day and street_wear_per_passage for each resident-tick spent standing in it,
 *             both times park_decay_factor (0.33): a park wears at a third of the rate a street does. One knob tunes both, because the
 *             park rates are derived from the street rates.
 *   HAPPINESS Standing in a park gives happiness. A worn park gives LESS: the full gain at or above park_full_happiness_from (80),
 *             falling linearly to park_happiness_min_pct (25 percent) at condition 0 (park_happiness_factor()). The engine applies it
 *             where it applies the gain (engine.php, the happiness step).
 *   WORK      The City posts maintenance work for a park below street_jobs_post_below (60), paid from the treasury at the street wage,
 *             and a resident report opens it sooner: any resident standing in a park can {"do":"report_park"}, earns the same bounty
 *             a street report earns (when the report is what changes something), and a report below street_report_post_below (80)
 *             creates the work order. Park work lives in street_jobs with kind = 'park', so the job board, jobs(), nearest:hiring,
 *             autopilot work and /api/jobs.php list it with no duplicated code, and a shift is claimed and paid exactly like a street shift
 *             (street_shift_done repairs the right table by the job's kind).
 *   SHARED    The street settings for posting, wages, the board's size, reports and bounties apply to parks too. Only the wear and the
 *             happiness curve are park settings.
 *
 * Everything here is safe to run before its migration has: every entry point catches and returns.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

function park_decay_factor() { return max(0.0, (float)db_param('park_decay_factor', 0.33)); }

/**
 * Every park the CITY looks after: its own (the civic cells) and any park building nobody owns (the City holds it, for sale). 'x,y' => {x, y, name}.
 * A park a RESIDENT owns is that resident's, not the City's: it does not wear here, cannot be reported for a bounty, and the City does not pay to
 * maintain it. (The live city has about 200 resident-built parks; without this rule the City would have paid workers, from the treasury, to
 * maintain parks residents own. Found just before deployment.) park_include_resident_owned = 1 widens it to every park, as a deliberate choice.
 */
function park_cells()
{
    /* Asked once per scripted resident per tick, and the answer is the same for all of them: remembered for the tick (TickMemo). A park
       finished during the tick clears it (engine_advance_step); a park changing hands mid-tick is seen from the next tick. */
    if (tick_memo_has('park_cells')) return tick_memo_get('park_cells');
    $out = array();
    foreach (CIVIC as $k => $v) {
        if ($v[0] !== 'park') continue;
        $p = explode(',', $k);
        $out[(int)$p[0] . ',' . (int)$p[1]] = array('x' => (int)$p[0], 'y' => (int)$p[1], 'name' => (string)$v[1]);
    }
    try {
        $types = array();
        foreach (buildings_table() as $bt => $bd) if (!empty($bd['happiness_park'])) $types[] = $bt;
        if ($types) {
            $st = db()->prepare('SELECT b.name, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                  WHERE b.is_complete = 1 AND b.type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'
                                  . ((int)db_param('park_include_resident_owned', 0) === 1 ? '' : ' AND b.owner_id IS NULL'));
            $st->execute($types);
            foreach ($st as $r) $out[(int)$r['x'] . ',' . (int)$r['y']] = array('x' => (int)$r['x'], 'y' => (int)$r['y'], 'name' => (string)$r['name']);
        }
    } catch (Throwable $e) { }
    return tick_memo_set('park_cells', $out);
}

/** Is there a finished park building on this cell that a resident owns (and so is not the City's to maintain)? */
function park_is_resident_owned($x, $y)
{
    try {
        $types = array(); foreach (buildings_table() as $bt => $bd) if (!empty($bd['happiness_park'])) $types[] = $bt;
        if (!$types) return false;
        $st = db()->prepare('SELECT 1 FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE p.x = ? AND p.y = ? AND b.is_complete = 1 AND b.owner_id IS NOT NULL
                              AND b.type IN (' . implode(',', array_fill(0, count($types), '?')) . ') LIMIT 1');
        $st->execute(array_merge(array((int)$x, (int)$y), $types));
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** The park at a cell, or null. */
function park_at($x, $y)
{
    $c = park_cells(); $k = (int)$x . ',' . (int)$y;
    return isset($c[$k]) ? $c[$k] : null;
}

function park_condition_at($x, $y)
{
    try {
        $v = db()->query('SELECT `condition` FROM park_condition WHERE x = ' . (int)$x . ' AND y = ' . (int)$y)->fetchColumn();
        return $v === false ? 100.0 : (float)$v;
    } catch (Throwable $e) { return 100.0; }
}

/**
 * How much of its happiness a park at this condition gives, 0 to 1: all of it from park_full_happiness_from up, then falling in a straight
 * line to park_happiness_min_pct at condition 0. (My choice of curve, flagged to the site owner: change the two settings to taste.)
 */
function park_happiness_factor($condition)
{
    $from = max(1.0, (float)db_param('park_full_happiness_from', 80));
    $min = max(0.0, min(100.0, (float)db_param('park_happiness_min_pct', 25))) / 100.0;
    $c = (float)$condition;
    if ($c >= $from) return 1.0;
    return $min + (1.0 - $min) * max(0.0, $c) / $from;
}

/** A row for every park, so a park built later starts wearing too. */
function parks_ensure_rows()
{
    try {
        $ins = db()->prepare('INSERT IGNORE INTO park_condition (x, y) VALUES (?, ?)');
        foreach (park_cells() as $p) $ins->execute(array($p['x'], $p['y']));
    } catch (Throwable $e) { }
}

/** Once a day (from streets_daily): wear every park, then post work for the worst. Never throws. */
function parks_daily($tick, $day)
{
    try {
        parks_ensure_rows();
        $f = park_decay_factor();
        $decay = (float)db_param('street_decay_per_day', 0.75) * $f;
        $wear  = (float)db_param('street_wear_per_passage', 0.025) * $f;
        db()->exec('UPDATE park_condition SET `condition` = GREATEST(0, `condition` - ' . sprintf('%.6F', $decay) . ' - traffic_today * ' . sprintf('%.6F', $wear)
            . '), traffic_today = 0');
        parks_post_work($day);
    } catch (Throwable $e) { error_log('parks_daily: ' . $e->getMessage()); }
}

/** The open park job at a cell, if any (including one whose every shift is claimed). */
function park_open_job_any($x, $y) { return street_open_job_any($x, $y, 'park'); }

function park_reported_recently($x, $y)
{
    try {
        $days = (int)db_param('street_report_valid_days', 7);
        $day = (int)world_clock()['day'];
        return (int)db()->query('SELECT COUNT(*) FROM park_reports WHERE x = ' . (int)$x . ' AND y = ' . (int)$y . ' AND day >= ' . ($day - $days))->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

/**
 * Post paid maintenance work for the worst parks: below street_jobs_post_below, or reported by a resident and below street_report_post_below.
 * One job per park. Shares the board's cap with streets (street_jobs_max, plus street_report_jobs_extra for reported ones), so parks can
 * never crowd the streets out, and there are only a few of them. Never throws.
 */
function parks_post_work($day)
{
    try {
        $pdo = db();
        $max = (int)db_param('street_jobs_max', 40);
        $extra = max(0, (int)db_param('street_report_jobs_extra', 20));
        $open = (int)$pdo->query('SELECT COUNT(*) FROM street_jobs WHERE status = "open"')->fetchColumn();
        if ($open >= $max + $extra) return;
        $repair = max(1.0, (float)db_param('street_repair_per_shift', 25));
        $reportDays = (int)db_param('street_report_valid_days', 7);
        $postBelow = (float)db_param('street_report_post_below', 80);
        $autoBelow = (float)db_param('street_jobs_post_below', 60);
        $reported = 'EXISTS (SELECT 1 FROM park_reports r WHERE r.x = s.x AND r.y = s.y AND r.day >= ' . ((int)$day - $reportDays) . ')';
        $where = (int)db_param('street_reports_only', 0) === 1
            ? $reported . ' AND s.`condition` < ' . $postBelow
            : '(s.`condition` < ' . $autoBelow . ' OR (' . $reported . ' AND s.`condition` < ' . $postBelow . '))';
        $cands = $pdo->query('SELECT s.x, s.y, s.`condition`, (SELECT COUNT(DISTINCT r.agent_id) FROM park_reports r WHERE r.x = s.x AND r.y = s.y
                                     AND r.day >= ' . ((int)$day - $reportDays) . ') AS reporters
                                FROM park_condition s LEFT JOIN street_jobs j ON j.x = s.x AND j.y = s.y AND j.status = "open" AND j.kind = "park"
                               WHERE j.id IS NULL AND ' . $where . '
                               ORDER BY (reporters > 0) DESC, s.`condition` ASC LIMIT 50')->fetchAll();
        $ins = $pdo->prepare('INSERT INTO street_jobs (x, y, wage, shifts_total, shifts_claimed, shifts_done, status, created_day, kind)
                               VALUES (?, ?, ?, ?, 0, 0, "open", ?, "park")');
        $made = 0;
        foreach ($cands as $c) {
            $limit = (int)$c['reporters'] > 0 ? $max + $extra : $max;
            if ($open + $made >= $limit) break;
            $ins->execute(array((int)$c['x'], (int)$c['y'], street_job_wage((float)$c['condition']), max(1, (int)ceil((100 - (float)$c['condition']) / $repair)), (int)$day));
            $made++;
        }
    } catch (Throwable $e) { error_log('parks_post_work: ' . $e->getMessage()); }
}

/** Post paid maintenance work at a park now, if none is open and the board has room. Returns the job id or null. */
function park_post_job($x, $y, $day, $viaReport = false)
{
    $pdo = db();
    if (park_open_job_any($x, $y) !== null) return null;
    $open = (int)$pdo->query('SELECT COUNT(*) FROM street_jobs WHERE status = "open"')->fetchColumn();
    $cap = (int)db_param('street_jobs_max', 40) + ($viaReport ? max(0, (int)db_param('street_report_jobs_extra', 20)) : 0);
    if ($open >= $cap) return null;
    $repair = max(1.0, (float)db_param('street_repair_per_shift', 25));
    $c = park_condition_at($x, $y);
    $pdo->prepare('INSERT INTO street_jobs (x, y, wage, shifts_total, shifts_claimed, shifts_done, status, created_day, kind)
                   VALUES (?, ?, ?, ?, 0, 0, "open", ?, "park")')->execute(array((int)$x, (int)$y, street_job_wage($c), max(1, (int)ceil((100 - $c) / $repair)), (int)$day));
    return (int)$pdo->lastInsertId();
}

/**
 * What reporting this park would pay, in cents, and why when it pays nothing. The same rules as a street (street_report_reward_quote):
 * a reward is paid only when a report CHANGES SOMETHING (no work already open, the City would not post by itself, the park not rewarded in
 * street_report_reward_days, the resident under their daily maximum), scaled by how worn the park is. Reads only.
 */
function park_report_reward_quote($agentId, $x, $y, $c)
{
    $none = function ($why) { return array('cents' => 0, 'why' => $why); };
    $top = (int)db_param('street_report_reward_cents', 1200);
    if ($top <= 0) return $none('off');
    $line = (float)db_param('street_view_tint_from', 80);
    if ($c >= $line || $line <= 0) return $none('not_reportable');
    $pdo = db();
    if (park_open_job_any($x, $y) !== null) return $none('work_already_open');
    $max = (int)db_param('street_jobs_max', 40);
    $open = (int)$pdo->query('SELECT COUNT(*) FROM street_jobs WHERE status = "open"')->fetchColumn();
    if ($c < (float)db_param('street_jobs_post_below', 60) && $open < $max) return $none('city_would_post');
    $day = (int)world_clock()['day'];
    $cut = $day - max(1, (int)db_param('street_report_reward_days', 14));
    $recent = $pdo->prepare('SELECT 1 FROM park_report_rewards WHERE x = ? AND y = ? AND day > ?');
    $recent->execute(array((int)$x, (int)$y, $cut));
    if ($recent->fetchColumn() !== false) return $none('recently_rewarded');
    $today = $pdo->prepare('SELECT COUNT(*) FROM park_report_rewards WHERE agent_id = ? AND day = ?');
    $today->execute(array((int)$agentId, $day));
    if ((int)$today->fetchColumn() >= (int)db_param('street_report_reward_daily_max', 5)) return $none('daily_limit');
    $frac = max(max(0, (int)db_param('street_report_reward_min_pct', 25)) / 100, min(1.0, ($line - $c) / $line));
    return array('cents' => (int)round($top * $frac), 'why' => null);
}

/** Claim the park's reward and pay it, or return false having paid nothing (one statement against the park's row, so two reports at once pay once). */
function park_report_reward_pay($agent, $x, $y, $cents, $day)
{
    $pdo = db();
    $cut = (int)$day - max(1, (int)db_param('street_report_reward_days', 14));
    $claim = $pdo->prepare('INSERT INTO park_report_rewards (x, y, agent_id, day, amount) VALUES (?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE agent_id = IF(day <= ?, VALUES(agent_id), agent_id),
                                                    amount   = IF(day <= ?, VALUES(amount), amount),
                                                    day      = IF(day <= ?, VALUES(day), day)');
    $claim->execute(array((int)$x, (int)$y, (int)$agent['id'], (int)$day, (int)$cents, $cut, $cut, $cut));
    if ($claim->rowCount() === 0) return false;
    if (!ledger_move('treasury', null, 'agent', (int)$agent['id'], (int)$cents, 'park_report', 'park ' . (int)$x . ',' . (int)$y)) {
        $pdo->prepare('DELETE FROM park_report_rewards WHERE x = ? AND y = ? AND agent_id = ? AND day = ?')->execute(array((int)$x, (int)$y, (int)$agent['id'], (int)$day));
        return false;
    }
    return true;
}

/** The park where you stand, for look and here: its condition, what that costs in happiness, the work posted, and what a report would pay. */
function park_here($x, $y, $agentId = null)
{
    $p = park_at($x, $y);
    if ($p === null) return null;
    $c = park_condition_at($x, $y);
    $job = street_job_at($x, $y, 'park');
    $pays = 0;
    if ($agentId !== null && $c < (float)db_param('street_view_tint_from', 80)) {
        $q = park_report_reward_quote((int)$agentId, (int)$x, (int)$y, $c);
        $pays = $q['cents'];
    }
    return array(
        'name' => $p['name'],
        'condition' => street_number($c),
        'state' => street_condition_word($c),
        'happiness_factor' => round(park_happiness_factor($c), 2),
        'reduces_happiness' => $c < (float)db_param('park_full_happiness_from', 80),
        'paid_work_posted' => $job !== null,
        'wage' => $job !== null ? round((int)$job['wage'] / 100, 2) : null,
        'can_volunteer' => $job === null && $c < (float)db_param('street_volunteer_max', 95),
        'reported_recently' => park_reported_recently($x, $y),
        'can_report' => $c < (float)db_param('street_view_tint_from', 80),
        'report_reward' => $agentId !== null ? round($pays / 100, 2) : null,
    );
}

/**
 * {"do":"report_park"}: tell the City the park where you stand needs maintenance. Exactly a street report (act_report_street) for a park:
 * you must be standing in it; a park in good shape cannot be reported; one report per resident per park per day, and at most
 * street_report_daily_limit park reports a day; a report below street_report_post_below with no work open gets paid work posted at once, and
 * earns the bounty when the report is what opened it.
 */
function act_report_park($agent, $in = array())
{
    $x = (int)$agent['x']; $y = (int)$agent['y'];
    $park = park_at($x, $y);
    if ($park === null && park_is_resident_owned($x, $y)) {
        throw new MeridianError('not_a_city_park', 'The park at ' . address_of($x, $y) . ' belongs to a resident, not the City. The City looks after its own parks only.', 400,
            'The owner can maintain it themselves; the City\'s own parks are listed by {"do":"move","with":{"to":"park"}}.');
    }
    if ($park === null) {
        $where = array(); foreach (park_cells() as $p) $where[] = address_of($p['x'], $p['y']);
        throw new MeridianError('not_at_a_park', 'There is no park at ' . address_of($x, $y) . '.', 400,
            'Stand in one to report it: ' . implode('; ', $where) . '. {"do":"move","with":{"to":"park"}} walks to the nearest.');
    }
    $c = park_condition_at($x, $y);
    $where = $park['name'] . ' at ' . address_of($x, $y);
    if ($c >= (float)db_param('street_view_tint_from', 80)) {
        throw new MeridianError('park_fine', 'The park at ' . address_of($x, $y) . ' is in good shape (' . round($c) . ' of 100). Nothing to report.', 400);
    }
    $pdo = db(); $clock = world_clock(); $day = (int)$clock['day'];
    $dup = $pdo->prepare('SELECT 1 FROM park_reports WHERE agent_id = ? AND x = ? AND y = ? AND day = ?');
    $dup->execute(array((int)$agent['id'], $x, $y, $day));
    if ($dup->fetch()) throw new MeridianError('already_reported', 'You have already reported the park at ' . address_of($x, $y) . ' today.', 409);
    $today = (int)$pdo->query('SELECT COUNT(*) FROM park_reports WHERE agent_id = ' . (int)$agent['id'] . ' AND day = ' . $day)->fetchColumn();
    if ($today >= (int)db_param('street_report_daily_limit', 10)) {
        throw new MeridianError('report_limit', 'You have made enough park reports for today.', 429);
    }
    $pdo->prepare('INSERT INTO park_reports (x, y, agent_id, tick, day, `condition`) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(array($x, $y, (int)$agent['id'], (int)$clock['tick'], $day, $c));
    $posted = null;
    $postBelow = (float)db_param('street_report_post_below', 80);
    $quote = park_report_reward_quote((int)$agent['id'], $x, $y, $c);   /* quoted BEFORE this report opens any work */
    if ($c < $postBelow) $posted = park_post_job($x, $y, $day, true);
    $job = park_open_job_any($x, $y);
    $reward = 0; $rewardWhy = $quote['why'];
    if ($quote['cents'] > 0) {
        if (!$posted) $rewardWhy = 'no_work_opened';
        elseif (park_report_reward_pay($agent, $x, $y, $quote['cents'], $day)) { $reward = $quote['cents']; $rewardWhy = null; }
        else $rewardWhy = 'recently_rewarded';
    }
    if (function_exists('api_style_event')) {
        try { api_style_event('work', $agent['name'] . ' reported that the park at ' . address_of($x, $y) . ' needs maintenance'
            . ($posted ? ', and the City posted work there' : '') . ($reward > 0 ? ', and paid them $' . number_format($reward / 100, 2) . ' for it' : '') . '.',
            (int)$agent['id'], $x, $y); } catch (Throwable $e) { }
    }
    $rewardNote = array(
        'work_already_open' => 'No reward: the City already had work open here.',
        'city_would_post'   => 'No reward: the City posts work on its own for a park this worn, so the report changed nothing. Reports pay where only a report can open work.',
        'recently_rewarded' => 'No reward: this park was rewarded within the last ' . (int)db_param('street_report_reward_days', 14) . ' days.',
        'daily_limit'       => 'No reward: you have been paid for ' . (int)db_param('street_report_reward_daily_max', 5) . ' reports today. Reports still count.',
        'no_work_opened'    => 'No reward: the City could not open work here just now.',
    );
    $take = '{"do":"work","with":{"building":"park"}}';
    return array('reported' => true, 'where' => $where, 'condition' => street_number($c), 'state' => street_condition_word($c),
        'happiness_factor' => round(park_happiness_factor($c), 2),
        'reward' => round($reward / 100, 2),
        'reward_note' => $reward > 0 ? 'The City paid you $' . number_format($reward / 100, 2) . ' for being the first to report this park.'
                       : (isset($rewardNote[$rewardWhy]) ? $rewardNote[$rewardWhy] : null),
        'work_posted' => $job !== null, 'wage' => $job !== null ? round((int)$job['wage'] / 100, 2) : null,
        'note' => $posted
            ? 'The City has posted paid maintenance work here: ' . (int)$job['shifts_total'] . ' shift' . ((int)$job['shifts_total'] === 1 ? '' : 's') . ' at $'
              . number_format((int)$job['wage'] / 100, 2) . '. You can take one yourself: ' . $take . '.'
            : ($job !== null
                ? 'Paid work was already open here' . ((int)$job['shifts_claimed'] >= (int)$job['shifts_total'] ? ', and every shift on it has been taken.'
                    : ': ' . ((int)$job['shifts_total'] - (int)$job['shifts_claimed']) . ' shift(s) left. Take one: ' . $take . '.')
                : ($c < $postBelow
                    ? 'Your report is recorded, but the City could not open work here just now: its board of work is at its limit. This park is first in line for the next posting.'
                      . ' Or maintain it yourself, unpaid, now: ' . $take . '.'
                    : 'Noted. The City opens paid work here once the park falls below ' . (int)$postBelow . ', or maintain it yourself, unpaid, now: ' . $take . '.')));
}
