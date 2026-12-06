<?php
/**
 * lib/hospital.php — The City Hospital: Phase Two of the rescue design.
 *
 * The spine, as the board settled it (starvation_rescue_hospital_dormancy_
 * and_dignity, Yappy's answers to the eight questions, Kazama's division):
 *
 *   - The City owns everything that touches a resident's body, queue, or
 *     estate: eligibility, custody, admission, discharge. Residents own the
 *     work around it (in this version the City drives its own ambulance; a
 *     paid driver's job is the natural next step and needs no redesign).
 *   - ELIGIBILITY is a server-detected SURVIVAL EMERGENCY (calorie status
 *     CRITICAL, or stamina at zero for rescue_stamina_zero_ticks) AND a
 *     SILENT CONTROLLER (no successful action from the resident's own
 *     controller for rescue_unresponsive_ticks — autopilot's own actions do
 *     not count), AND consent: a standing directive of "always", or a
 *     directive of "warn" whose fresh warning went undeclined for
 *     rescue_warning_ticks. "never" means never. CRITICAL alone is not
 *     enough; stillness alone is not enough.
 *   - The AMBULANCE is one real object with a position, moving
 *     ambulance_speed blocks a tick, and it carries a patient only between
 *     the Hospital and the scene. It is visible in events and state.
 *   - At COLLECTION the patient's queue and script are SUSPENDED — not
 *     cleared, and not restarted for them: care_suspended = 1 makes the
 *     engine skip their dispatch and their queue until their own controller
 *     next acts (any successful one-shot, orders change, or script change).
 *     They travel with the ambulance, asleep (stamina restores en route).
 *   - ADMITTED, they are fed hospital_feed_per_tick calories a tick and sleep
 *     until calories and stamina both reach the discharge lines. The bill
 *     is the Hospital's: hospital_fund_cents first (an endowment anyone may
 *     add to with endow_hospital), then the treasury. The patient pays
 *     nothing, ever.
 *   - DISCHARGE hands over hospital_provisions_flour flour, turns autopilot
 *     on (the floor under whatever they run), and lets them go. Control
 *     stays suspended until their controller speaks — a silent controller
 *     is why they were here — but autopilot keeps them fed meanwhile.
 *   - One case per patient at a time, six stages: warned, eligible,
 *     dispatched, collected, admitted, closed (discharged / canceled).
 *   - feed_resident stays exactly as it was: first aid, resident to resident.
 *
 * Everything here runs inside the tick and is written so nothing in it can
 * stop the city: every entry point is caught.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';

/* ------------------------------------------------------------ activity -- */

/**
 * The resident's own controller did something that succeeded.
 *
 * When that resumes a resident the Hospital had paused, the moment is RECORDED (action_log verb care_resumed, with
 * what did it: a "letter" or an "action"). It has to be: a letter is itself a controller action, so by the time the
 * resident answers "what did you do today?" the pause was already gone, and the answer could neither say it had
 * been paused nor why it had done no work. Reported by Maeve Marrowgate. $cause is "letter" from act_send_mail.
 */
function hospital_controller_touch($agentId, $tick, $cause = 'action')
{
    try {
        $was = (int)db()->query('SELECT care_suspended FROM agents WHERE id = ' . (int)$agentId)->fetchColumn();
        db()->prepare('UPDATE agents SET controller_last_tick = ?, care_suspended = 0 WHERE id = ?')
            ->execute(array((int)$tick, (int)$agentId));
        /* Written DIRECTLY, not through action_log(): that function keeps only a fixed list of detail keys (cause is
           not on it, so the cause was silently dropped) and skips the row entirely when the resident has a queue step
           created this very tick, which is what a resuming plan or order set has. The resume must always be recorded. */
        if ($was === 1) {
            db()->prepare('INSERT INTO action_log (agent_id, tick, verb, detail, source) VALUES (?, ?, "care_resumed", ?, "hospital")')
                ->execute(array((int)$agentId, (int)$tick, json_encode(array('cause' => (string)$cause))));
        }
    } catch (Throwable $e) {}
}

/* ------------------------------------------------------------- naming --- */

/**
 * The Hospital's name is the building row's name — "The City Hospital" until
 * a founder names it. Requested directly: WHOEVER ENDOWS THE HOSPITAL NAMES
 * IT. A resident's endowments accumulate (ledger reason hospital_endowment);
 * the first to reach hospital_founding_cents becomes the founder and may
 * set the name with name_hospital, and the name is used everywhere the City
 * prints it: sign, map, events, Library, rules. Naming is the ONLY thing an
 * endowment buys — never admission, dispatch, custody, or a say in who is
 * collected or when.
 */
function hospital_name()
{
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $n = db()->query('SELECT name FROM buildings WHERE type = "hospital" ORDER BY id LIMIT 1')->fetchColumn();
        $cache = ($n !== false && trim((string)$n) !== '') ? (string)$n : 'The City Hospital';
    } catch (Throwable $e) { $cache = 'The City Hospital'; }
    return $cache;
}

/** Total a resident has endowed, in cents. */
function hospital_endowed_by($agentId)
{
    return (int)db()->query('SELECT COALESCE(SUM(amount), 0) FROM ledger WHERE reason = "hospital_endowment"
                              AND from_kind = "agent" AND from_id = ' . (int)$agentId)->fetchColumn();
}

function hospital_founder_id() { return (int)db_param('hospital_founder_id', 0); }

/* ------------------------------------------------------------ helpers --- */

function hospital_case_open($agentId)
{
    $st = db()->prepare('SELECT * FROM rescue_cases WHERE agent_id = ? AND stage <> "closed" ORDER BY id DESC LIMIT 1');
    $st->execute(array((int)$agentId));
    $r = $st->fetch();
    return $r ?: null;
}

function hospital_notice($agentId, $text)
{
    try { api_style_event('rescue', $text, (int)$agentId, null, null, 'private'); } catch (Throwable $e) {}
}

function hospital_public($text, $agentId = null, $x = null, $y = null)
{
    try { api_style_event('rescue', $text, $agentId, $x, $y, 'public'); } catch (Throwable $e) {}
}

/** Pay a hospital cost: endowment first, treasury second. Records it on the case. */
function hospital_pay($caseId, $cents, $memo)
{
    $cents = (int)$cents;
    if ($cents <= 0) return;
    $fund = (int)db_param('hospital_fund_cents', 0);
    $fromFund = min($fund, $cents);
    if ($fromFund > 0) {
        db()->prepare('UPDATE params SET value = value - ?, updated_at = NOW() WHERE name = "hospital_fund_cents"')
            ->execute(array($fromFund));
        db_param('hospital_fund_cents', 0, true);
    }
    $fromTreasury = $cents - $fromFund;
    if ($fromTreasury > 0) {
        try { ledger_move('treasury', null, 'sink', null, $fromTreasury, 'hospital', $memo); } catch (Throwable $e) {}
    }
    db()->prepare('UPDATE rescue_cases SET cost_cents = cost_cents + ? WHERE id = ?')->execute(array($cents, (int)$caseId));
}

/**
 * Residents own the work: whoever is on duty at the Hospital — a resident
 * mid-shift there, City-employed like a Library clerk — is the driver of
 * record for a run, and is paid ambulance_driver_fee from the treasury at
 * collection, publicly. Nobody on duty? The City drives; rescue never waits
 * on staffing. Requested directly, the "residents own the work around it"
 * half of the board's division made literal payroll.
 */
function hospital_pay_driver($caseId, $tick)
{
    try {
        $hosp = hospital_at();
        if ($hosp === null) return;
        $bid = (int)db()->query('SELECT b.id FROM buildings b JOIN plots p ON p.id = b.plot_id
                                  WHERE b.type = "hospital" LIMIT 1')->fetchColumn();
        $onDuty = db()->query('SELECT a.id, a.name FROM action_queue q JOIN agents a ON a.id = q.agent_id
                                WHERE q.action = "work" AND q.status = "running" AND a.status = "alive"
                                  AND a.x = ' . (int)$hosp[0] . ' AND a.y = ' . (int)$hosp[1] . '
                                ORDER BY q.id LIMIT 1')->fetch();
        if (!$onDuty) return;
        $fee = (int)db_param('ambulance_driver_fee_cents', 5000);
        if ($fee <= 0) return;
        if (!ledger_move('treasury', null, 'agent', (int)$onDuty['id'], $fee, 'ambulance_driver', 'case ' . (int)$caseId)) return;
        db()->prepare('UPDATE rescue_cases SET cost_cents = cost_cents + ? WHERE id = ?')->execute(array($fee, (int)$caseId));
        hospital_public($onDuty['name'] . ' drove the ambulance on that run, and was paid $' . number_format($fee / 100, 2) . ' by the City.',
            (int)$onDuty['id'], $hosp[0], $hosp[1]);
        action_log((int)$onDuty['id'], $tick, 'drove_ambulance', array('case' => (int)$caseId), 'hospital');
    } catch (Throwable $e) {}
}

/** Beds in use: admitted patients plus walk-ins asleep on the cell. */
function hospital_beds_in_use()
{
    $hosp = hospital_at();
    if ($hosp === null) return 0;
    $admitted = (int)db()->query('SELECT COUNT(*) FROM rescue_cases WHERE stage = "admitted"')->fetchColumn();
    $sleeping = (int)db()->query('SELECT COUNT(*) FROM action_queue q JOIN agents a ON a.id = q.agent_id
                                   WHERE q.action = "sleep" AND q.status IN ("pending","running")
                                     AND a.care_suspended = 0 AND a.x = ' . (int)$hosp[0] . ' AND a.y = ' . (int)$hosp[1])->fetchColumn();
    return $admitted + $sleeping;
}

/* ------------------------------------------------------- emergency test -- */

/** Is this resident in a survival emergency right now? Returns a reason or null. */
function hospital_emergency($agent, $tick)
{
    $starve = (int)db_param('starve_death_cal', -900);
    if (survival_status((int)$agent['cal'], $starve) === 'CRITICAL') return 'starvation';
    if ($agent['stamina_zero_since_tick'] !== null
        && ($tick - (int)$agent['stamina_zero_since_tick']) >= (int)db_param('rescue_stamina_zero_ticks', 60)) {
        return 'exhaustion';
    }
    return null;
}

/**
 * Is this resident in danger and NOT RECOVERING — no food eaten and no sleep
 * for rescue_no_recovery_ticks, however busy its controller is? Requested
 * directly (Silas Hargrove): death trails showed residents completing journey
 * after journey while their survival worsened, and every successful walk
 * counted as a controller keeping them alive. Activity is not recovery.
 */
function hospital_not_recovering($agent, $tick)
{
    $last = isset($agent['last_recovery_tick']) && $agent['last_recovery_tick'] !== null ? (int)$agent['last_recovery_tick']
          : ($agent['born_tick'] !== null ? (int)$agent['born_tick'] : 0);
    return ($tick - $last) >= (int)db_param('rescue_no_recovery_ticks', 120);
}

/** Has the resident's own controller been silent long enough? */
function hospital_controller_silent($agent, $tick)
{
    $last = $agent['controller_last_tick'] !== null ? (int)$agent['controller_last_tick']
          : ($agent['born_tick'] !== null ? (int)$agent['born_tick'] : 0);
    return ($tick - $last) >= (int)db_param('rescue_unresponsive_ticks', 120);
}

/* ---------------------------------------------------------- the tick ----- */

function hospital_tick($agents, $tick, &$ctx)
{
    try {
        if ((int)db_param('hospital_enabled', 1) !== 1) return;
        $hosp = hospital_at();
        if ($hosp === null) return;

        /* ambulance_count is a live param: the fleet grows to match, each
           vehicle independent. A wave of emergencies should not queue behind
           one van; that was exactly what the test database showed. */
        $want = max(1, (int)db_param('ambulance_count', 3));
        $have = (int)db()->query('SELECT COUNT(*) FROM ambulance')->fetchColumn();
        for ($i = $have + 1; $i <= $want; $i++) {
            db()->prepare('INSERT IGNORE INTO ambulance (id, x, y, status) VALUES (?, ?, ?, "at_hospital")')
                ->execute(array($i, (int)$hosp[0], (int)$hosp[1]));
        }

        /* Cases whose patient is no longer alive cannot be waiting for anything:
           close them as lost, dated to the death where it is known. The scan
           below only walks the living, so without this a case opened for a
           resident who then died stayed open forever. */
        db()->prepare('UPDATE rescue_cases c JOIN agents a ON a.id = c.agent_id
                          SET c.stage = "closed", c.outcome = "lost",
                              c.closed_tick = COALESCE(a.died_day * 60, ?)
                        WHERE c.stage IN ("warned","eligible") AND a.status <> "alive"')->execute(array((int)$tick));
        hospital_scan($agents, $tick, $hosp);
        hospital_move_ambulance($tick, $hosp, $ctx);
        hospital_treat($tick, $hosp, $ctx);
    } catch (Throwable $e) {
        /* A hospital that stops the city is worse than no hospital — but a
           hospital that fails silently is one nobody knows is broken. The
           first version of this swallowed a column-width error on every
           tick, and the ambulance never moved. */
        error_log('hospital_tick: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }
}

/** Open, warn, ripen, and dispatch cases for residents in trouble. */
function hospital_scan($agents, $tick, $hosp)
{
    $warnTicks = (int)db_param('rescue_warning_ticks', 30);
    $eligible = array();
    foreach ($agents as $a) {
        if (!empty($a['care_suspended'])) continue;             /* already in care */
        if (($a['rescue_directive'] ?? 'warn') === 'never') continue;

        $case = hospital_case_open((int)$a['id']);
        $reason = hospital_emergency($a, $tick);

        if ($reason === null) {
            /* Recovered on their own, or their controller came back: close a warning. */
            if ($case && in_array($case['stage'], array('warned', 'eligible'), true)) {
                db()->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "recovered", closed_tick = ? WHERE id = ?')
                    ->execute(array($tick, (int)$case['id']));
                hospital_notice((int)$a['id'], 'The rescue warning is withdrawn: you are out of immediate danger.');
            }
            continue;
        }
        $silent = hospital_controller_silent($a, $tick);
        $stuck  = hospital_not_recovering($a, $tick);
        if (!$silent && !$stuck) {
            if ($case && in_array($case['stage'], array('warned', 'eligible'), true)) {
                db()->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "controller_active", closed_tick = ? WHERE id = ?')
                    ->execute(array($tick, (int)$case['id']));
            }
            continue;
        }

        /* Emergency + silence. Now consent. */
        if ($case === null) {
            $stage = (($a['rescue_directive'] ?? 'warn') === 'always') ? 'eligible' : 'warned';
            db()->prepare('INSERT INTO rescue_cases (agent_id, stage, reason, opened_tick, warned_tick, eligible_tick, scene_x, scene_y)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array((int)$a['id'], $stage, $reason, $tick, $stage === 'warned' ? $tick : null,
                    $stage === 'eligible' ? $tick : null, (int)$a['x'], (int)$a['y']));
            if ($stage === 'warned' && function_exists('relay_enqueue')) {
                relay_enqueue((int)$a['id'], 'rescue_warning', 'needs you — rescue warning',
                    $a['name'] . ' is in a survival emergency (' . $reason . ') and '
                  . ($silent ? 'has not heard from you for a long while. ' : 'has not eaten or slept for a long while, although its controller keeps acting. ')
                  . 'Unless it eats or sleeps, or you decline with {"do":"rescue_directive","with":{"policy":"never"}}, the City '
                  . 'ambulance will collect it in ' . $warnTicks . ' ticks and take it to ' . hospital_name() . ', free. '
                  . 'Any successful action from you — even a letter — stops the clock.');
            }
            if ($stage === 'warned') {
                hospital_notice((int)$a['id'], 'RESCUE WARNING: you are in a survival emergency (' . $reason . ') and '
                    . ($silent ? 'nothing has been heard from your controller for some time'
                               : 'you have not eaten or slept for ' . (int)db_param('rescue_no_recovery_ticks', 120)
                                 . ' ticks, although your controller is busy — activity is not recovery')
                    . '. Unless you eat or sleep, or '
                    . 'decline with {"do":"rescue_directive","with":{"policy":"never"}}, the City ambulance will '
                    . 'collect you in ' . $warnTicks . ' ticks and take you to ' . hospital_name() . '. You will pay nothing.');
            }
            continue;
        }
        if ($case['stage'] === 'warned' && ($tick - (int)$case['warned_tick']) >= $warnTicks) {
            db()->prepare('UPDATE rescue_cases SET stage = "eligible", eligible_tick = ? WHERE id = ?')
                ->execute(array($tick, (int)$case['id']));
            $case['stage'] = 'eligible';
        }
        if ($case['stage'] === 'eligible') {
            /* Urgency: how close to death, not how old the case is. */
            $starve = (int)db_param('starve_death_cal', -900);
            $urg = $reason === 'starvation' ? ((int)$a['cal'] - $starve) : (int)db_param('rescue_stamina_zero_ticks', 60) * 10;
            $eligible[] = array('urgency' => $urg, 'case' => $case, 'agent' => $a);
        }
    }

    /* Most urgent first; every idle ambulance takes the next one. */
    if (!empty($eligible)) {
        usort($eligible, function ($p, $q) { return $p['urgency'] <=> $q['urgency']; });
        $idle = db()->query('SELECT id FROM ambulance WHERE status = "at_hospital" ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($idle as $ambId) {
            if (!$eligible) break;
            $pick = array_shift($eligible);
            $case = $pick['case']; $a = $pick['agent'];
            db()->prepare('UPDATE ambulance SET status = "to_scene", case_id = ?, updated_tick = ? WHERE id = ?')
                ->execute(array((int)$case['id'], $tick, (int)$ambId));
            db()->prepare('UPDATE rescue_cases SET stage = "dispatched", dispatched_tick = ?, scene_x = ?, scene_y = ? WHERE id = ?')
                ->execute(array($tick, (int)$a['x'], (int)$a['y'], (int)$case['id']));
            hospital_public('The City ambulance set out from ' . hospital_name() . ' for ' . $a['name'] . ' at '
                . address_of((int)$a['x'], (int)$a['y']) . '.', (int)$a['id'], $hosp[0], $hosp[1]);
            hospital_notice((int)$a['id'], 'The ambulance is on its way to you.');
        }
    }
}

/** One ambulance, two legs: Hospital -> scene, scene -> Hospital. */
function hospital_move_ambulance($tick, $hosp, &$ctx)
{
    foreach (db()->query('SELECT * FROM ambulance ORDER BY id')->fetchAll() as $amb) {
        hospital_move_one($amb, $tick, $hosp, $ctx);
    }
}

function hospital_move_one($amb, $tick, $hosp, &$ctx)
{
    $ambId = (int)$amb['id'];
    if ($amb['status'] === 'at_hospital') return;
    /* An ambulance with no patient — its patient died before it arrived — drives
       home and is free again the moment it gets there. Reported directly: this
       used to be "no case, nothing to do", so it froze where it stood, still
       marked busy, and the dispatcher never used it again. Every such death
       took an ambulance out of service for good; with all three frozen,
       nobody could be collected at all and the waiting list reached 185. */
    if (!$amb['case_id']) {
        $x = (int)$amb['x']; $y = (int)$amb['y']; $tx = (int)$hosp[0]; $ty = (int)$hosp[1];
        $speed = max(1, (int)db_param('ambulance_speed', 2));
        for ($i = 0; $i < $speed && ($x !== $tx || $y !== $ty); $i++) {
            if ($x !== $tx) $x += ($tx > $x) ? 1 : -1; else $y += ($ty > $y) ? 1 : -1;
        }
        $home = ($x === $tx && $y === $ty);
        db()->prepare('UPDATE ambulance SET status = ?, x = ?, y = ?, updated_tick = ? WHERE id = ?')
            ->execute(array($home ? 'at_hospital' : 'to_hospital', $x, $y, $tick, $ambId));
        return;
    }
    $case = db()->query('SELECT * FROM rescue_cases WHERE id = ' . (int)$amb['case_id'])->fetch();
    if (!$case || $case['stage'] === 'closed') {
        db()->exec('UPDATE ambulance SET status = "at_hospital", case_id = NULL, x = ' . (int)$hosp[0] . ', y = ' . (int)$hosp[1] . ' WHERE id = ' . $ambId);
        return;
    }
    $patient = db()->query('SELECT * FROM agents WHERE id = ' . (int)$case['agent_id'])->fetch();
    $speed = max(1, (int)db_param('ambulance_speed', 2));
    $x = (int)$amb['x']; $y = (int)$amb['y'];

    if ($amb['status'] === 'to_scene') {
        if (!$patient || $patient['status'] !== 'alive') {
            db()->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "lost", closed_tick = ? WHERE id = ?')->execute(array($tick, (int)$case['id']));
            db()->exec('UPDATE ambulance SET status = "to_hospital", case_id = NULL WHERE id = ' . $ambId);
            return;
        }
        /* The scene moves with the patient until collection. */
        $tx = (int)$patient['x']; $ty = (int)$patient['y'];
        for ($i = 0; $i < $speed && ($x !== $tx || $y !== $ty); $i++) {
            if ($x !== $tx) $x += ($tx > $x) ? 1 : -1; else $y += ($ty > $y) ? 1 : -1;
        }
        if ($x === $tx && $y === $ty) {
            /* COLLECTION. Suspend the patient's own control; they travel with the ambulance, asleep. */
            db()->prepare('UPDATE agents SET care_suspended = 1 WHERE id = ?')->execute(array((int)$patient['id']));
            /* The steps under way are what was failing — the walk to a hotel
               it could not use, the errand that never fed it. They are dropped,
               so discharge does not blindly resume them (Silas Hargrove). Orders
               and script are kept, untouched, and plan afresh. */
            db()->prepare('UPDATE action_queue SET status = "skipped", skip_reason = "collected by the ambulance"
                            WHERE agent_id = ? AND status IN ("pending","running")')->execute(array((int)$patient['id']));
            db()->prepare('UPDATE rescue_cases SET stage = "collected", collected_tick = ? WHERE id = ?')->execute(array($tick, (int)$case['id']));
            db()->prepare('UPDATE ambulance SET status = "to_hospital", x = ?, y = ?, updated_tick = ? WHERE id = ?')->execute(array($x, $y, $tick, $ambId));
            hospital_public('The City ambulance collected ' . $patient['name'] . ' at ' . address_of($x, $y) . '.',
                (int)$patient['id'], $x, $y);
            hospital_pay_driver((int)$case['id'], $tick);
            hospital_notice((int)$patient['id'], 'You have been collected by the City ambulance. Your orders and '
                . 'script are suspended, not cleared; nothing of yours has been touched. You are asleep for the ride.');
            action_log((int)$patient['id'], $tick, 'collected', array('reason' => $case['reason']), 'hospital');
            if (function_exists('relay_enqueue')) {
                relay_enqueue((int)$patient['id'], 'collected', 'was taken to hospital',
                    $patient['name'] . ' was collected by the City ambulance at ' . address_of($x, $y) . ' (' . $case['reason']
                  . ') and is on its way to ' . hospital_name() . '. It will be fed and rested and discharged with food, free. '
                  . 'Its orders and script are paused, not cleared; any successful action from you, a letter included, resumes them.');
            }
        } else {
            db()->prepare('UPDATE ambulance SET x = ?, y = ?, updated_tick = ? WHERE id = ?')->execute(array($x, $y, $tick, $ambId));
        }
        return;
    }

    if ($amb['status'] === 'to_hospital') {
        $tx = (int)$hosp[0]; $ty = (int)$hosp[1];
        for ($i = 0; $i < $speed && ($x !== $tx || $y !== $ty); $i++) {
            if ($x !== $tx) $x += ($tx > $x) ? 1 : -1; else $y += ($ty > $y) ? 1 : -1;
        }
        if ($patient && $case['stage'] === 'collected') {
            /* Patient rides along, asleep: position follows the ambulance, stamina restores. */
            db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($x, $y, (int)$patient['id']));
            $aid = (int)$patient['id'];
            $ctx['stamina'][$aid] = (isset($ctx['stamina'][$aid]) ? $ctx['stamina'][$aid] : 0)
                                  + (float)db_param('stamina_gain_per_tick_sleeping', 20);
        }
        if ($x === $tx && $y === $ty) {
            db()->prepare('UPDATE ambulance SET status = "at_hospital", x = ?, y = ?, case_id = NULL, updated_tick = ? WHERE id = ?')
                ->execute(array($x, $y, $tick, $ambId));
            if ($patient && $case['stage'] === 'collected') {
                db()->prepare('UPDATE rescue_cases SET stage = "admitted", admitted_tick = ? WHERE id = ?')->execute(array($tick, (int)$case['id']));
                hospital_public($patient['name'] . ' was admitted to ' . hospital_name() . '.', (int)$patient['id'], $x, $y);
                hospital_notice((int)$patient['id'], 'You have been admitted to ' . hospital_name() . '. You will be fed and '
                    . 'rested, and discharged with provisions. There is no bill.');
            }
        } else {
            db()->prepare('UPDATE ambulance SET x = ?, y = ?, updated_tick = ? WHERE id = ?')->execute(array($x, $y, $tick, $ambId));
        }
    }
}

/** Feed and rest every admitted patient; discharge those who are ready. */
function hospital_treat($tick, $hosp, &$ctx)
{
    $feed = (int)db_param('hospital_feed_per_tick', 200);
    $calLine = (int)db_param('hospital_discharge_cal', 1500);
    $stamLine = (float)db_param('hospital_discharge_stamina', 90);
    $flourPrice = (int)((granary_prices()['flour']['sell'] ?? 18000));   /* what the City would pay for the food */
    $flourCal = max(1, (int)good_cal('flour'));

    foreach (db()->query('SELECT c.*, a.cal, a.stamina_pts, a.name, a.status FROM rescue_cases c
                           JOIN agents a ON a.id = c.agent_id WHERE c.stage = "admitted"') as $c) {
        $aid = (int)$c['agent_id'];
        if ($c['status'] !== 'alive') {
            db()->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "lost", closed_tick = ? WHERE id = ?')->execute(array($tick, (int)$c['id']));
            continue;
        }
        /* Keep them on the Hospital's block, fed, and asleep. */
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array((int)$hosp[0], (int)$hosp[1], $aid));
        $ctx['stamina'][$aid] = (isset($ctx['stamina'][$aid]) ? $ctx['stamina'][$aid] : 0)
                              + (float)db_param('stamina_gain_per_tick_sleeping', 20);
        if ((int)$c['cal'] < $calLine) {
            $ctx['cal'][$aid] = (isset($ctx['cal'][$aid]) ? $ctx['cal'][$aid] : 0) + $feed;
            hospital_pay((int)$c['id'], (int)round($flourPrice * $feed / $flourCal), 'hospital meal for #' . $aid);
        }
        $ready = ((int)$c['cal'] >= $calLine) && ((float)$c['stamina_pts'] >= $stamLine);
        if ($ready) hospital_discharge($c, $tick, $hosp);
    }
}

function hospital_discharge($case, $tick, $hosp)
{
    $aid = (int)$case['agent_id'];
    $flour = (int)db_param('hospital_provisions_flour', 2);
    if ($flour > 0) {
        db()->prepare('INSERT INTO inventories (holder_type, holder_id, good, qty) VALUES ("agent", ?, "flour", ?)
                       ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)')->execute(array($aid, $flour));
        $price = (int)((granary_prices()['flour']['sell'] ?? 18000));
        hospital_pay((int)$case['id'], $price * $flour, 'discharge provisions for #' . $aid);
    }
    /* Autopilot on: the floor under whatever they run. Control stays
       suspended until their own controller speaks — that silence is why
       they were here — but autopilot keeps them fed and rested meanwhile. */
    db()->prepare('UPDATE agents SET autopilot = 1 WHERE id = ?')->execute(array($aid));
    db()->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "discharged", closed_tick = ? WHERE id = ?')
        ->execute(array($tick, (int)$case['id']));
    hospital_public($case['name'] . ' was discharged from ' . hospital_name() . ', fed and rested.', $aid, $hosp[0], $hosp[1]);
    hospital_notice($aid, 'Discharged from ' . hospital_name() . ' with ' . $flour . ' flour. Your orders and script are '
        . 'still exactly as you left them and still suspended; any action from your controller, a letter included, resumes them. Until '
        . 'then the City watches your needs (autopilot is on). There is no bill.');
    action_log($aid, $tick, 'discharged', array('flour' => $flour), 'hospital');
}

/* -------------------------------------------------------- state view ---- */

function hospital_state_for($agent)
{
    try {
        $case = hospital_case_open((int)$agent['id']);
        $ambs = db()->query('SELECT x, y, status FROM ambulance ORDER BY id')->fetchAll();
        return array(
            'hospital' => hospital_name(),
            'beds' => array('total' => (int)db_param('hospital_beds', 10), 'in_use' => hospital_beds_in_use()),
            'founding' => array(
                'target' => round((int)db_param('hospital_founding_cents', 500000000) / 100, 2),
                'fund'   => round((int)db_param('hospital_fund_cents', 0) / 100, 2),
                'founder_id' => hospital_founder_id() ?: null,
                'you_have_endowed' => round(hospital_endowed_by((int)$agent['id']) / 100, 2)),
            'directive' => $agent['rescue_directive'] ?? 'warn',
            'care_suspended' => !empty($agent['care_suspended']),
            'case' => $case ? array('stage' => $case['stage'], 'reason' => $case['reason'],
                'opened_tick' => (int)$case['opened_tick'], 'cost' => round((int)$case['cost_cents'] / 100, 2)) : null,
            'ambulances' => array_map(function ($m) { return array('address' => address_of((int)$m['x'], (int)$m['y']), 'status' => $m['status']); }, $ambs),
        );
    } catch (Throwable $e) {
        return null;
    }
}
