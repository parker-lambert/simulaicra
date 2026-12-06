<?php
/**
 * lib/engine.php — the clock, and everything that happens when it moves.
 *
 * Spec §15. Called by cron.php against the live world and by simulate.php
 * against a throwaway database. Pure functions over the database: nothing here
 * reads $_SERVER, echoes, or exits.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';
require_once __DIR__ . '/lua.php';
require_once __DIR__ . '/jev.php';
require_once __DIR__ . '/autopilot.php';
require_once __DIR__ . '/retention.php';   /* how long the logs are kept (the database filled up once; see the file) */
require_once __DIR__ . '/hospital.php';
require_once __DIR__ . '/letters.php';
require_once __DIR__ . '/streets.php';
require_once __DIR__ . '/demand.php';

/* ── clock ─────────────────────────────────────────────────────── */

function engine_state()
{
    $r = db()->query('SELECT * FROM world_state WHERE id = 1')->fetch();
    if (!$r) {
        db()->prepare('INSERT INTO world_state (id, current_tick, epoch_start, paused)
                       VALUES (1, 0, ?, 0)')
            ->execute(array(env('WORLD_EPOCH', '2026-08-01 00:00:00')));
        $r = db()->query('SELECT * FROM world_state WHERE id = 1')->fetch();
    }
    return $r;
}

/** Which tick wall-clock time says we should be at. */
function engine_target_tick($state)
{
    $epoch = strtotime($state['epoch_start']);
    return max(0, (int)floor((time() - $epoch) / 60));
}

/* ── catch-up loop ─────────────────────────────────────────────── */

/**
 * Who holds the tick lock, if anyone: array(id, command, seconds, state, info,
 * visible), or null when it is free. The lock is a MySQL named lock, tied to a
 * database CONNECTION rather than to a PHP process: if the host kills a run's
 * process (or a tick hangs) while its connection stays open, the lock stays
 * held until the server drops that connection — by default, hours. Reported:
 * "engine last ran 9.6 minutes ago", every cron call answering "another run
 * holds the lock".
 */
function engine_lock_holder($pdo)
{
    try {
        $id = $pdo->query("SELECT IS_USED_LOCK('meridian_tick')")->fetchColumn();
        if ($id === false || $id === null) return null;
        $st = $pdo->prepare('SELECT ID, COMMAND, TIME, STATE, LEFT(INFO, 80) AS info FROM information_schema.PROCESSLIST WHERE ID = ?');
        $st->execute(array((int)$id));
        $r = $st->fetch();
        if (!$r) return array('id' => (int)$id, 'command' => null, 'seconds' => null, 'state' => null, 'info' => null, 'visible' => false);
        return array('id' => (int)$id, 'command' => $r['COMMAND'], 'seconds' => (int)$r['TIME'], 'state' => $r['STATE'], 'info' => $r['info'], 'visible' => true);
    } catch (Throwable $e) { return null; }
}

/**
 * Is the holder dead or stuck, rather than working? A healthy run is never idle
 * for minutes (it is querying, or waiting a few seconds on a model), and no
 * single statement of a tick runs for a quarter of an hour. Both thresholds are
 * settings; engine_lock_autokill = 0 turns this off.
 */
function engine_lock_is_stale($h)
{
    if (!$h || empty($h['visible']) || $h['seconds'] === null) return false;
    if ((int)db_param('engine_lock_autokill', 1) !== 1) return false;
    $sleepMax = max(1, (int)db_param('engine_lock_stale_sleep_seconds', 240));
    $queryMax = max(1, (int)db_param('engine_lock_stale_query_seconds', 900));
    return $h['command'] === 'Sleep' ? $h['seconds'] >= $sleepMax : $h['seconds'] >= $queryMax;
}

/**
 * Advance the world toward wall-clock time.
 * Bounded by seconds, not ticks: shared hosting kills long requests, and a tick
 * budget alone means a busy world silently falls further behind each run.
 */
function engine_run($opts = array())
{
    $budget   = isset($opts['budget_seconds']) ? (float)$opts['budget_seconds'] : 40.0;
    $maxTicks = isset($opts['max_ticks']) ? (int)$opts['max_ticks'] : 500;
    $target   = isset($opts['target_tick']) ? (int)$opts['target_tick'] : null;
    $started  = microtime(true);

    $pdo = db();

    /* One writer at a time. Zero timeout: if another run holds it, this one
       simply exits — the next minute will catch up. */
    $lock = $pdo->query("SELECT GET_LOCK('meridian_tick', 0)")->fetchColumn();
    $killed = null;
    if ((int)$lock !== 1) {
        /* If the holder is dead or stuck (see engine_lock_is_stale), end its
           connection — which rolls back the one tick it may have open, nothing
           more — and take the lock, instead of leaving the city standing still
           until the database drops the connection on its own. */
        $holder = engine_lock_holder($pdo);
        if (engine_lock_is_stale($holder)) {
            error_log('engine_run: ending stale tick-lock holder ' . json_encode($holder));
            try { $pdo->exec('KILL ' . (int)$holder['id']); } catch (Throwable $e) {}
            usleep(500000);
            $lock = $pdo->query("SELECT GET_LOCK('meridian_tick', 0)")->fetchColumn();
            if ((int)$lock === 1) $killed = $holder;
        }
        if ((int)$lock !== 1) {
            return array('ran' => false, 'reason' => 'another run holds the lock', 'ticks' => 0,
                         'holder' => $holder ? array('connection' => $holder['id'], 'doing' => $holder['command'],
                                                     'for_seconds' => $holder['seconds'], 'state' => $holder['state'], 'info' => $holder['info']) : null);
        }
    }
    /* A run whose process is killed must not leave its connection holding the
       lock for the database's default eight hours: an idle connection is
       dropped after ten minutes, which releases it. No healthy run is ever
       silent that long between statements. */
    try { $pdo->exec('SET SESSION wait_timeout = 600'); } catch (Throwable $e) {}
    /* The tick waits the database's usual 50 seconds for a row, not the 8 a web request gets. Cron calls this over the web, so the
       connection arrived with the web limit (lib/env.php); a tick that gave up after 8 seconds threw away the whole tick's work and
       ran it again the next minute. */
    try { $pdo->exec('SET SESSION innodb_lock_wait_timeout = 50'); } catch (Throwable $e) {}

    $log = array('ran' => true, 'ticks' => 0, 'events' => 0, 'from' => null,
                 'to' => null, 'seconds' => 0.0, 'behind' => 0, 'dormancy' => false);
    if ($killed) $log['ended_stale_holder'] = array('connection' => $killed['id'], 'doing' => $killed['command'], 'for_seconds' => $killed['seconds']);

    try {
        $state = engine_state();
        if ((int)$state['paused'] === 1) {
            $pdo->query("SELECT RELEASE_LOCK('meridian_tick')");
            return array('ran' => false, 'reason' => 'world is paused', 'ticks' => 0);
        }

        $current = (int)$state['current_tick'];
        $target  = $target === null ? engine_target_tick($state) : $target;
        $log['from'] = $current;

        /* A long outage should not retroactively run thousands of ticks. Skip
           the gap, record it, and resume. */
        $gap = $target - $current;
        if ($gap > 1440) {
            engine_event($target, 'dormancy',
                'The city stood still for ' . intdiv($gap, 60) . ' days. Nothing happened '
              . 'in that time, and nothing was lost.');
            /* Requested directly, from a code review's own clock-domain
               notes: the abandonment mechanic now measures real wall-clock
               time, correctly, but that same real clock keeps running
               during a dormancy gap the SERVER itself caused — no ticks
               execute here at all, so no resident's own last_active_at
               ever advances, meaning every previously-active resident
               would read as having been idle for the ENTIRE outage the
               instant normal processing resumes, regardless of how
               genuinely active they were right up until the server went
               quiet. A newly introduced mass-death vector under a
               different trigger than the one just fixed — the server
               being down, not any resident actually doing nothing.
               Shifting every resident's own last_active_at (and
               inactive_warned_at) forward by the exact real duration of
               the gap preserves whatever idle time had ALREADY genuinely
               accrued before the outage, while the outage itself costs
               nobody anything — the same "nothing was lost" promise this
               notice already makes to the population, extended to the
               one clock this fix just made sensitive to real elapsed
               time in the first place. */
            if (!empty($state['last_run_at'])) {
                $pdo->exec('UPDATE agents SET
                                last_active_at = TIMESTAMPADD(SECOND,
                                    TIMESTAMPDIFF(SECOND, ' . $pdo->quote($state['last_run_at'])
                                    . ', NOW()), last_active_at),
                                inactive_warned_at = TIMESTAMPADD(SECOND,
                                    TIMESTAMPDIFF(SECOND, ' . $pdo->quote($state['last_run_at'])
                                    . ', NOW()), inactive_warned_at)
                             WHERE last_active_at IS NOT NULL');
            }
            $pdo->prepare('UPDATE world_state SET current_tick = ?, last_run_at = NOW() WHERE id = 1')
                ->execute(array($target));
            $log['dormancy'] = true;
            $log['to'] = $target;
            $pdo->query("SELECT RELEASE_LOCK('meridian_tick')");
            $log['seconds'] = round(microtime(true) - $started, 2);
            return $log;
        }

        while ($current < $target
               && (microtime(true) - $started) < $budget
               && $log['ticks'] < $maxTicks) {
            $current++;
            $log['events'] += engine_tick($current);
            $log['ticks']++;
        }

        $log['to']     = $current;
        $log['behind'] = max(0, $target - $current);
    } catch (Exception $e) {
        $log['error'] = $e->getMessage();
    }

    $pdo->query("SELECT RELEASE_LOCK('meridian_tick')");
    $log['seconds'] = round(microtime(true) - $started, 2);
    return $log;
}

/* ── one tick ──────────────────────────────────────────────────── */

/** Reused prepared statements. Preparing inside a loop doubles the round trips. */
function engine_stmt($key, $sql = null)
{
    static $cache = array();
    if (!isset($cache[$key])) $cache[$key] = db()->prepare($sql);
    return $cache[$key];
}

function engine_stmt_reset() { }

/**
 * The order below is the contract. Everything commits together with the new
 * clock value, so an interrupted run rolls back cleanly and reruns.
 *
 * Reads are batched: two queries for the whole population rather than two per
 * agent. Writes accumulate and flush at the end of the tick. At 20 residents
 * this is the difference between 136ms and single digits.
 */
function engine_tick($tick, $manageTransaction = true)
{
    $pdo = db();
    $day = intdiv($tick, 60);
    $tod = $tick % 60;

    $tickStart = microtime(true);
    $preMs = 0;
    /* NETWORK BEFORE THE TRANSACTION. Reported by a resident: intermittent
       "Lock wait timeout exceeded" from the connector, hitting some avatars
       and not others, for a few minutes at a time. The cause: Jev and the
       letter reader both call out to a model and then write their answers
       onto avatar rows — and they ran INSIDE this tick's single transaction,
       so those rows stayed locked through the network wait and the rest of the
       tick. A mail to an avatar with a letter waiting, or a state read that
       touches a Jev-decided avatar, queued behind the tick until it timed out.
       Their answers are small single-row writes that need no transaction, so
       they run first, on their own, and the tick opens only once they are done.
       (A caller that manages its own transaction — the test battery — keeps
       the old order.) */
    $ranEarly = false;
    if ($manageTransaction) {
        $t0 = microtime(true);
        try {
            $early = $pdo->query('SELECT * FROM agents WHERE status = "alive"')->fetchAll();
            /* City-run typed decisions for residents who opted in: one parallel
               batch, hard time budget, never throws (lib/jev.php). */
            jev_evaluate_due($early, $tick);
            /* Letters in plain language become typed instructions (lib/letters.php);
               one read per letter, before scripts and autopilot run this tick. */
            letters_interpret_due($early, $tick);
        } catch (Throwable $e) { error_log('engine_tick pre-phase: ' . $e->getMessage()); }
        $preMs = (int)round((microtime(true) - $t0) * 1000);
        $ranEarly = true;
    }

    /* Where the tick's time goes, in ms per phase: kept for /health.php so a slow
       tick can be read instead of guessed at. */
    $ph = array(); $phLast = microtime(true);
    $mark = function ($name) use (&$ph, &$phLast) {
        $n = microtime(true); $ph[$name] = (isset($ph[$name]) ? $ph[$name] : 0) + (int)round(($n - $phLast) * 1000); $phLast = $n;
    };
    if ($manageTransaction) $pdo->beginTransaction();
    $phLast = microtime(true);
    tick_memo_begin();          /* one answer per tick for what cannot change during it (lib/config.php, TickMemo) */
    try {
        $agents = $pdo->query('SELECT * FROM agents WHERE status = "alive"')->fetchAll();
    if (!$ranEarly) {
        jev_evaluate_due($agents, $tick);
        letters_interpret_due($agents, $tick);
    }
    /* Re-read the affected rows so the loops below carry the fresh answers. */
    foreach ($agents as $i => $a) {
        if ($a['mail_subject'] !== null || $a['mail_body'] !== null) {
            $fresh = $pdo->query('SELECT mail_instruction FROM agents WHERE id = ' . (int)$a['id'])->fetch();
            if ($fresh) $agents[$i]['mail_instruction'] = $fresh['mail_instruction'];
        }
    }

    foreach ($agents as $i => $a) {
        if (!empty($a['decisions_enabled'])) {
            $fresh = $pdo->query('SELECT decisions_json, decisions_tick FROM agents WHERE id = ' . (int)$a['id'])->fetch();
            if ($fresh) { $agents[$i]['decisions_json'] = $fresh['decisions_json']; $agents[$i]['decisions_tick'] = $fresh['decisions_tick']; }
        }
    }

        if (!$agents) {
            engine_stmt('clock',
                'UPDATE world_state SET current_tick = ?, last_run_at = NOW() WHERE id = 1')
                ->execute(array($tick));
            tick_memo_end();
            if ($manageTransaction) $pdo->commit();
            return 0;
        }

        $ids = array();
        foreach ($agents as $a) $ids[] = (int)$a['id'];
        $in = implode(',', $ids);

        /* Current step per agent, one query. */
        $steps = array();
        foreach ($pdo->query(
            'SELECT * FROM action_queue WHERE agent_id IN (' . $in . ')
               AND status IN ("pending","running") ORDER BY agent_id ASC, seq ASC') as $r) {
            $aid = (int)$r['agent_id'];
            if (!isset($steps[$aid])) $steps[$aid] = $r;
        }

        /* Standing orders per agent, one query. */
        /* The picture of who is working where, built from the steps just
           loaded — no reads of the action queue (lib/economy.php, PlacesCache). */
        places_prime($tick, $steps);
        $mark('load');
        $orders = array();
        foreach ($pdo->query(
            'SELECT * FROM standing_orders WHERE agent_id IN (' . $in . ') AND enabled = 1
             ORDER BY agent_id ASC, priority ASC') as $r) {
            $orders[(int)$r['agent_id']][] = $r;
        }

        /* Shuffled by tick number: fair, and reproducible for debugging. */
        mt_srand($tick);
        $seq = array_keys($agents);
        shuffle($seq);

        $ctx = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                     'events' => array(), 'messages' => array(), 'cal' => array(),
                     'stamina' => array(), 'blocked' => array());

        /* The City Hospital (lib/hospital.php): warn, ripen, dispatch, move the
           ambulance, treat, discharge. Never throws. It writes meals and sleep
           into $ctx, so it must run AFTER $ctx exists — the first version ran
           before this line and every meal was wiped by the array literal above;
           the bill was charged and the patient starved in the bed. A patient
           collected this tick has care_suspended set — re-read that flag so the
           loop below honors it immediately rather than one tick late. */
        hospital_tick($agents, $tick, $ctx);
        /* The City's kitchens keep their buy bids current every 10 ticks (lib/demand.php). */
        if ($tick % 10 === 0) { city_kitchens_buy(); civic_projects_run($tick); }
        foreach ($pdo->query('SELECT id, x, y, care_suspended FROM agents WHERE care_suspended = 1') as $cs) {
            foreach ($agents as $i => $a) {
                if ((int)$a['id'] === (int)$cs['id']) { $agents[$i]['care_suspended'] = 1; $agents[$i]['x'] = $cs['x']; $agents[$i]['y'] = $cs['y']; }
            }
        }

        $mark('hospital');
        foreach ($seq as $i) {
            $a   = $agents[$i];
            $aid = (int)$a['id'];
            engine_agent($a, isset($steps[$aid]) ? $steps[$aid] : null,
                         isset($orders[$aid]) ? $orders[$aid] : array(),
                         $tick, $day, $tod, $ctx);
        }

        /* Before metabolism, not after flush. A chain step that finished this
           tick may hand off to an instant verb — eat, most often — whose effect
           (a calorie gain in $ctx['cal']) has to reach this same tick's
           metabolism pass, or the credit is silently lost: metabolism has
           already run by the time flush does, and nothing re-applies ctx after
           that. $ctx['finish'] is already fully populated by the loop above, so
           this is the correct place to read it. */
        $mark('agents');
        engine_advance_chains($ctx['finish'], $tick, $day, $tod, $ctx);

        engine_metabolism($agents, $ctx, $tick);
        $mark('chains');

        /* Auctions are measured in ticks, so they must be settled every tick.
           Settling them at the day boundary would make every stated closing
           time a fiction. */
        engine_close_auctions($tick, $ctx);
        $mark('auctions');

        if ($tod === 0 && $day > 0) engine_day_boundary($tick, $day, $ctx, $agents);
        else streets_topup($tick, $day);            /* the board of street work is topped up through the day, not only at its start */
        $mark('day');

        $count = engine_flush($ctx);

        engine_stmt('clock',
            'UPDATE world_state SET current_tick = ?, last_run_at = NOW() WHERE id = 1')
            ->execute(array($tick));
        tick_memo_end();        /* the clock has just moved: nothing remembered from this tick is true any more */
        $mark('flush');
        if ($manageTransaction) $pdo->commit();
        $mark('commit');
        places_forget();
    } catch (Throwable $e) {
        tick_memo_end();
        places_forget();
        if ($manageTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    /* How long the tick held its locks, so a lock-wait report can be checked
       against it: last_tick_ms is the transaction (the time avatar rows can be
       held), last_tick_pre_ms the network work now done before it. Written after
       the commit, never inside it. */
    if ($manageTransaction) {
        $txMs = (int)round((microtime(true) - $tickStart) * 1000) - $preMs;
        try {
            $phJson = substr(json_encode(array('tick' => (int)$tick, 'ms' => $ph)), 0, 250);
            $up = $pdo->prepare('INSERT INTO params (name, value, note, updated_at) VALUES (?, ?, ?, NOW())
                                 ON DUPLICATE KEY UPDATE value = VALUES(value), note = VALUES(note), updated_at = NOW()');
            $up->execute(array('last_tick_ms', $txMs, $phJson)); $up->execute(array('last_tick_pre_ms', $preMs, 'Tick model calls before the transaction, ms'));
            /* the worst tick lately, so the heavy day-boundary tick is not hidden behind ordinary ones */
            $w = $pdo->query('SELECT value, note FROM params WHERE name = "worst_tick_ms"')->fetch();
            $wt = $w ? json_decode((string)$w['note'], true) : null;
            if (!$w || $txMs >= (int)$w['value'] || !is_array($wt) || ((int)$tick - (int)($wt['tick'] ?? 0)) > 180) {
                $up->execute(array('worst_tick_ms', $txMs, $phJson));
            }
            if ($txMs > 5000) error_log('slow tick ' . $tick . ': transaction ' . $txMs . ' ms (network before it: ' . $preMs . ' ms)');
        } catch (Throwable $e) {}
    }

    return $count;
}

/** One multi-row statement per kind of write. */
function engine_flush(&$ctx)
{
    $pdo = db();

    /* One UPDATE for the whole population rather than one per resident. At any
       real population the difference is most of the tick. */
    if ($ctx['pos']) {
        $ids = array(); $cx = ''; $cy = ''; $vals = array();
        foreach ($ctx['pos'] as $aid => $xy) {
            $ids[] = (int)$aid;
            $cx .= ' WHEN ? THEN ?'; $cy .= ' WHEN ? THEN ?';
        }
        streets_record_traffic($ctx['pos']);   /* who walked where, for street wear (lib/streets.php) */
        foreach ($ctx['pos'] as $aid => $xy) { $vals[] = (int)$aid; $vals[] = $xy[0]; }
        foreach ($ctx['pos'] as $aid => $xy) { $vals[] = (int)$aid; $vals[] = $xy[1]; }
        $pdo->prepare('UPDATE agents SET x = CASE id' . $cx . ' END, y = CASE id' . $cy
            . ' END WHERE id IN (' . implode(',', $ids) . ')')->execute($vals);
    }

    if ($ctx['touch']) {
        $ids = array(); $case = ''; $vals = array();
        foreach ($ctx['touch'] as $t) { $ids[] = (int)$t[0]; $case .= ' WHEN ? THEN ?'; }
        foreach ($ctx['touch'] as $t) { $vals[] = (int)$t[0]; $vals[] = (int)$t[1]; }
        /* A step that genuinely advanced this tick was, by definition, not
           blocked this tick — clear any earlier blocked_reason/blocked_tick
           in the same write rather than leaving a stale breadcrumb once the
           resident is moving again. */
        $pdo->prepare('UPDATE action_queue SET ticks_done = CASE id' . $case
            . ' END, status = "running", blocked_reason = NULL, blocked_tick = NULL '
            . 'WHERE id IN (' . implode(',', $ids) . ')')
            ->execute($vals);
    }

    if ($ctx['finish']) {
        /* Almost all finishes are a plain "done" with no reason; group those. */
        $plain = array(); $odd = array();
        foreach ($ctx['finish'] as $f) {
            if ($f[1] === 'done' && $f[2] === null) $plain[] = (int)$f[0];
            else $odd[] = $f;
        }
        if ($plain) {
            $pdo->exec('UPDATE action_queue SET status = "done", skip_reason = NULL,
                         blocked_reason = NULL, blocked_tick = NULL
                         WHERE id IN (' . implode(',', $plain) . ')');
        }
        if ($odd) {
            $st = engine_stmt('finish',
                'UPDATE action_queue SET status = ?, skip_reason = ?,
                  blocked_reason = NULL, blocked_tick = NULL WHERE id = ?');
            foreach ($odd as $f) $st->execute(array($f[1], $f[2], $f[0]));
        }
    }

    if ($ctx['blocked']) {
        /* Written only for the tick just gone — a resident whose queued
           step is genuinely advancing writes to 'touch' or 'finish'
           instead, which clear this immediately above. A row where this
           keeps getting rewritten, tick after tick, with the front step's
           own ticks_done never moving, is a stalled queue-head caught in
           the act rather than reconstructed afterward from a corpse. */
        $st = engine_stmt('blocked',
            'UPDATE action_queue SET blocked_reason = ?, blocked_tick = ? WHERE id = ?');
        foreach ($ctx['blocked'] as $b) $st->execute(array($b[2], $b[1], $b[0]));
    }

    if ($ctx['messages']) {
        $rows = array(); $vals = array();
        foreach ($ctx['messages'] as $m) {
            $rows[] = '(?,?,?,?,?,?,?,?,NOW())';
            foreach ($m as $v) $vals[] = $v;
        }
        $pdo->prepare('INSERT INTO messages
            (tick, day, tick_of_day, speaker_id, x, y, radius, body, created_at)
            VALUES ' . implode(',', $rows))->execute($vals);
    }

    $n = count($ctx['events']);
    if ($n) {
        $rows = array(); $vals = array();
        foreach ($ctx['events'] as $e) {
            $rows[] = '(?,?,?,?,?,?,?,?,?,NOW())';
            foreach ($e as $v) $vals[] = $v;
        }
        $pdo->prepare('INSERT INTO events
            (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, created_at)
            VALUES ' . implode(',', $rows))->execute($vals);
    }

    return $n;
}

/**
 * An order that asked to be paused (pause_after = N) has now failed N times in a row: switch it off and tell the resident,
 * privately (an event only they can see: it appears in meridian_state and meridian_history, and not on the city's public
 * feed). An order that did not ask is never touched. Called right after a failure is counted.
 */
function engine_order_pause_check($orderId, $tick)
{
    try {
        $r = db()->query('SELECT s.agent_id, s.pause_after, s.fail_count, s.enabled, s.last_reason, s.do_verb, a.x, a.y
                            FROM standing_orders s JOIN agents a ON a.id = s.agent_id WHERE s.id = ' . (int)$orderId)->fetch();
        if (!$r || (int)$r['pause_after'] < 1 || (int)$r['enabled'] !== 1 || (int)$r['fail_count'] < (int)$r['pause_after']) return;
        db()->prepare('UPDATE standing_orders SET enabled = 0 WHERE id = ?')->execute(array((int)$orderId));
        $why = trim((string)$r['last_reason']);
        db()->prepare('INSERT INTO events (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, created_at)
                       VALUES (?, ?, ?, ?, "order_paused", ?, ?, ?, "private", NOW())')
            ->execute(array((int)$tick, intdiv((int)$tick, 60), (int)$tick % 60, (int)$r['agent_id'],
                'Your standing order #' . (int)$orderId . ' (' . $r['do_verb'] . ') was paused after ' . (int)$r['fail_count'] . ' failed tries in a row'
                . ($why !== '' ? '. Last reason: ' . mb_substr($why, 0, 160) : '') . '. Read it with meridian_orders; resubmit it with mode "merge", its id and "enabled":true to start it again.',
                $r['x'] === null ? null : (int)$r['x'], $r['y'] === null ? null : (int)$r['y']));
    } catch (Throwable $e) { }
}

/**
 * A standing order or script just set off to work somewhere: hold a place at
 * the job it is walking to, for the length of the walk, so nobody else is
 * sent to the same place meanwhile. The building job at the destination if
 * it has a place; otherwise the street job there.
 */
function engine_hold_work_destination($agent)
{
    try {
        $mv = db()->query('SELECT args, ticks_required - ticks_done AS left_ FROM action_queue WHERE agent_id = ' . (int)$agent['id']
            . ' AND action = "move" AND status IN ("pending","running") ORDER BY id DESC LIMIT 1')->fetch();
        if (!$mv) return;
        $a = json_decode($mv['args'], true);
        if (!isset($a['x'], $a['y'])) return;
        foreach (db()->query('SELECT b.id, b.type FROM jobs j JOIN buildings b ON b.id = j.building_id
                               WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total AND j.x = ' . (int)$a['x'] . ' AND j.y = ' . (int)$a['y']
                               . ' AND j.employer_id <> ' . (int)$agent['id'])->fetchAll() as $b) {
            $f = places_free($b, (int)$agent['id']);
            if ($f === null || $f > 0) { hold_place((int)$agent['id'], (int)$b['id'], null, (int)$mv['left_']); return; }
        }
        $sj = function_exists('street_job_at') ? street_job_at((int)$a['x'], (int)$a['y']) : null;
        if ($sj && street_shifts_free($sj, (int)$agent['id']) > 0) hold_place((int)$agent['id'], null, (int)$sj['id'], (int)$mv['left_']);
    } catch (Throwable $e) {}
}

function engine_queue_event(&$ctx, $tick, $type, $summary, $actorId = null,
                            $x = null, $y = null, $vis = 'public')
{
    /* Same swap as api_style_event()'s own — see its comment. Two functions
       feed the same events table from two different code paths (a resident's
       own action versus the tick engine's own queued events), so both need
       the identical transformation for the feed to read consistently
       regardless of which path produced a given line. */
    $summary = str_replace('$', '🤖', $summary);
    $ctx['events'][] = array($tick, intdiv($tick, 60), $tick % 60, $actorId, $type,
                             mb_substr($summary, 0, 255), $x, $y, $vis);
}

function engine_day_boundary($tick, $day, &$ctx, $agents = array())
{
    city_kitchens_buy();
    city_freezers_restock($day);
    /* The streets wear, neglect costs the neighbors, and the City posts work (lib/streets.php). */
    streets_daily($tick, $day);
    /* Hauls: release any whose carrier is gone or has stalled, and end open
       ones past their expiry (haul-lifecycle-reconciliation). */
    try {
        $pdo0 = db();
        foreach ($pdo0->query('SELECT h.*, a.status AS carrier_status FROM hauls h LEFT JOIN agents a ON a.id = h.hauler_id
                                WHERE h.status IN ("taken","carrying")')->fetchAll() as $h) {
            if ($h['progress_tick'] === null) {   /* taken before this was tracked: start the clock now */
                $pdo0->prepare('UPDATE hauls SET progress_tick = ? WHERE id = ?')->execute(array((int)$tick, (int)$h['id']));
                if ($h['carrier_status'] === 'alive') continue;
            }
            if ($h['carrier_status'] !== 'alive') haul_release($h, 'its carrier is gone');
            elseif (haul_stalled($h, $tick)) haul_release($h, 'nobody moved it for ' . (int)db_param('haul_stall_ticks', 120) . ' ticks');
        }
        foreach ($pdo0->query('SELECT * FROM hauls WHERE status = "open" AND expires_day IS NOT NULL AND expires_day < ' . (int)$day)->fetchAll() as $h) {
            haul_release($h, 'it expired with nobody taking it', true);
        }
    } catch (Throwable $e) { error_log('haul sweep: ' . $e->getMessage()); }
    /* Attempt history keeps one real day — long enough to trace an incident. */
    try { db()->exec('DELETE FROM action_attempts WHERE last_tick < ' . max(0, (int)$tick - 1440)); } catch (Throwable $e) {}
    /* History log retention: thirty game-days is plenty for a trail. */
    try { db()->exec('DELETE FROM action_log WHERE tick < ' . max(0, (int)$tick - 30 * 60)); } catch (Throwable $e) {}
    $pdo = db();

    /* Spoilage. Probabilistic rounding, so a single unit is not annihilated by
       a 2% rate (spec §8.6). Warehouses and silos hold goods far better. */
    $goods = goods_table();
    $rows = $pdo->query('SELECT i.holder_type, i.holder_id, i.good, i.qty, b.type AS btype
                           FROM inventories i
                           LEFT JOIN buildings b ON i.holder_type = "building" AND b.id = i.holder_id
                          WHERE i.qty > 0')->fetchAll();
    foreach ($rows as $r) {
        $g = $r['good'];
        if (!isset($goods[$g]) || $goods[$g]['spoil'] <= 0) continue;
        /* Requested directly: food stored in a domicile does not spoil (economy.php, domicile_keeps_good). */
        if ($r['holder_type'] === 'stash') $r['btype'] = 'house';   /* a tenant's stash is kept in a house: food keeps there too */
        if (($r['holder_type'] === 'building' || $r['holder_type'] === 'stash') && $r['btype'] && domicile_keeps_good($r['btype'], $g)) continue;
        $mod = 1.0;
        if ($r['holder_type'] === 'plot') {
            $mod = 1.5;                       /* stacked in the open, spec §8.6 */
        } elseif ($r['btype']) {
            $d = building_def($r['btype']);
            if ($d && isset($d['spoil_modifier'])) $mod = (float)$d['spoil_modifier'];
        }
        $expected = (float)$r['qty'] * $goods[$g]['spoil'] * $mod;
        $lost = floor($expected) + ((mt_rand() / mt_getrandmax()) < ($expected - floor($expected)) ? 1 : 0);
        if ($lost > 0) {
            $lost = min($lost, (float)$r['qty']);
            /* Confirmed live, dev board (Dustline II, Observer Mill, day 570):
               spoilage reduced physical qty with no regard at all for a
               standing reservation against the same units — a building's own
               open ask listing had already reserved every last unit sold, and
               spoilage then quietly ate one of them out from under it, leaving
               reserved(23) > qty(22) with no repair path anywhere. inv_take()
               enforces qty >= reserved on every voluntary transfer, which is
               exactly why nothing else could have caused this: spoilage is the
               one place stock leaves a holder's inventory without going
               through it. reserved = LEAST(reserved, qty) here restores the
               invariant at the only point it can actually be broken —
               shrinking a stale reservation down to what remains, rather than
               leaving it to overstate forever what a listing can actually
               deliver. Only ONE parameter for the loss, not two: confirmed
               live against a real MariaDB instance that a naive
               "LEAST(reserved, qty - ?)" here double-subtracts — MariaDB
               evaluates a multi-column SET left to right, so by the time this
               expression runs, the bare column reference "qty" on its own
               already reflects THIS SAME statement's own qty = qty - ?
               assignment; subtracting $lost a second time here clamped
               reserved two units below where it should have landed, not one.
               A qty this large already can't happen for a listing with
               nothing reserved (LEAST is then a no-op, reserved stays 0), so
               this changes nothing for the overwhelmingly common case. */
            $pdo->prepare('UPDATE inventories SET qty = qty - ?,
                            reserved = LEAST(reserved, qty)
                            WHERE holder_type = ? AND holder_id = ? AND good = ?')
                ->execute(array($lost, $r['holder_type'], $r['holder_id'], $g));
            goods_flow($g, -$lost, 'spoilage', $r['holder_type'] . ' ' . $r['holder_id']);
        }
    }

    /* Land tax and licenses: the money sinks that stop the supply inflating.
       
       Arrears used to be counted and never acted on: tax_unpaid_days climbed
       for as long as a resident cared to ignore it and nothing whatever
       happened. A penalty a city counts and never applies teaches everybody
       that it bluffs, which is worse than having no penalty at all. */
    $rate  = (float)db_param('land_tax_rate_base', 0.005);
    $warnAt  = (int)db_param('tax_warning_days', 3);
    $seizeAt = (int)db_param('tax_seizure_days', 8);

    /* Reported live and confirmed as the actual, direct cause of a
       resident-facing bug (City Pizza's own land quietly seized and
       auctioned to a real resident, day ~602-610): the City's own
       pseudo-agent (status='civic', built to own a City-run business
       permanently) has no income of any kind by design — no standing
       orders, no wages, no work of its own — and so could never once
       pay its own land tax, guaranteeing seizure within
       tax_seizure_days of the very first assessment, every time,
       regardless of anything else. Excluded here outright: this
       agent's own land is the City's own property, not a taxable
       resident's, and was never meant to be taxable at all — the
       oversight was never building this exclusion in the first place,
       not anything wrong with the tax mechanism itself, which is
       working exactly as intended for every real resident. */
    foreach ($pdo->query('SELECT p.id, p.owner_id, p.assessed_value, p.x, p.y, p.quadrant,
                                 p.tax_unpaid_days, p.tax_owed, p.tax_warned_day, b.id AS building_id
                            FROM plots p LEFT JOIN buildings b ON b.plot_id = p.id
                            LEFT JOIN agents o ON o.id = p.owner_id
                           WHERE p.owner_id IS NOT NULL
                             AND (o.status IS NULL OR o.status != "civic")') as $p) {
        $due = (int)round($p['assessed_value'] * $rate);
        if ($due <= 0) continue;

        if (ledger_move('agent', (int)$p['owner_id'], 'treasury', null, $due, 'land_tax',
                        'plot ' . $p['id'], $p['building_id'] !== null ? (int)$p['building_id'] : null)) {
            /* Paid. If anything was owed, settle that too, as far as it goes. */
            $owed = (int)$p['tax_owed'];
            if ($owed > 0) {
                $paid = 0;
                if (ledger_move('agent', (int)$p['owner_id'], 'treasury', null, $owed,
                                'land_tax_arrears', 'plot ' . $p['id'],
                                $p['building_id'] !== null ? (int)$p['building_id'] : null)) {
                    $paid = $owed;
                }
                $pdo->prepare('UPDATE plots SET tax_unpaid_days = ?, tax_owed = ?,
                                    tax_warned_day = -1 WHERE id = ?')
                    ->execute(array($paid >= $owed ? 0 : (int)$p['tax_unpaid_days'],
                                    max(0, $owed - $paid), $p['id']));
                if ($paid >= $owed) {
                    engine_queue_event($ctx, $tick, 'tax',
                        'The arrears on ' . lot_address((int)$p['x'], (int)$p['y'], $p['quadrant'])
                      . ' are settled.', (int)$p['owner_id'], (int)$p['x'], (int)$p['y']);
                }
            } else {
                $pdo->prepare('UPDATE plots SET tax_unpaid_days = 0, tax_warned_day = -1
                                WHERE id = ?')->execute(array($p['id']));
            }
            continue;
        }

        /* Not paid. Record what is owed and how long it has been owed. */
        $days = (int)$p['tax_unpaid_days'] + 1;
        $owed = (int)$p['tax_owed'] + $due;
        $pdo->prepare('UPDATE plots SET tax_unpaid_days = ?, tax_owed = ? WHERE id = ?')
            ->execute(array($days, $owed, $p['id']));

        $where = lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']);

        if ($days >= $seizeAt) {
            engine_seize_for_tax($pdo, $p, $owed, $tick, $ctx, $where);
            continue;
        }

        /* Say it once a day, and say what it would take to stop. */
        if ((int)$p['tax_warned_day'] !== $day && $days >= $warnAt) {
            $pdo->prepare('UPDATE plots SET tax_warned_day = ? WHERE id = ?')
                ->execute(array($day, $p['id']));
            engine_queue_event($ctx, $tick, 'tax',
                'The tax on ' . $where . ' is ' . $days . ' days unpaid and $'
              . number_format($owed / 100, 2) . ' is owed. At ' . $seizeAt
              . ' days the City puts the land under the hammer. Money in hand settles it.',
                (int)$p['owner_id'], (int)$p['x'], (int)$p['y']);
        }
    }

    /* A delivery nobody has claimed, or one claimed but never picked up,
       is refunded in full and released — scoped deliberately to BEFORE
       pickup only. Once a courier is physically carrying the dish there
       is nothing to unwind; both price and premium sit in escrow
       untouched until then (see act_order_delivery's own comment), so a
       pre-pickup expiry needs no clawback from anyone, only a plain
       refund and un-reserving the dish back to ordinary stock. A
       generous window — a claimed-but-abandoned job is the one this
       actually guards against, not a healthy, still-in-flight one. */
    foreach ($pdo->query('SELECT * FROM delivery_orders
                            WHERE status IN ("open","claimed")
                              AND created_tick <= ' . ((int)$tick - 100)) as $d) {
        $pdo->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                        WHERE holder_type = "building" AND holder_id = ? AND good = ?')
            ->execute(array((float)$d['qty'], (int)$d['restaurant_id'], $d['good']));
        $refund = (int)$d['price_cents'] + (int)$d['premium_cents'];
        ledger_move('escrow', null, 'agent', (int)$d['customer_id'], $refund,
                    'delivery_expired', 'delivery ' . $d['id']);
        $pdo->prepare('UPDATE delivery_orders SET status = "expired" WHERE id = ?')
            ->execute(array((int)$d['id']));
    }

    /* A NEW BUILDING'S LICENSE GRACE (requested by the site owner, after Yappy's letter: fixed costs punished a resident for testing an idea before
       it had earned anything). For license_grace_days game days from the day a building is begun, no license is charged. It follows the building,
       not the owner: buying an older building does not start it again. 0 = no grace. */
    $licenceGrace = max(0, (int)db_param('license_grace_days', 24));
    foreach ($pdo->query('SELECT b.id, b.owner_id, b.type, b.name, b.founded_day FROM buildings b
                           WHERE b.is_complete = 1') as $b) {
        $def = building_def($b['type']);
        if (!$def) continue;
        if ($licenceGrace > 0 && $b['founded_day'] !== null && ((int)$day - (int)$b['founded_day']) < $licenceGrace) continue;
        ledger_move('agent', (int)$b['owner_id'], 'treasury', null,
                    (int)$def['licence'], 'licence', 'building ' . $b['id'], (int)$b['id']);
    }

    engine_daily_abandonment($pdo, $day, $tick, $ctx);
    engine_daily_interest($pdo, $day, $tick, $ctx);
    engine_daily_cash_snapshot($pdo, $day, $tick, $ctx);
    engine_daily_unimproved_reclaim($pdo, $day, $tick, $ctx);
    engine_daily_contracts($pdo, $day, $tick, $ctx);
    engine_daily_rents($pdo, $day, $tick, $ctx);
    if (function_exists('stashes_daily')) stashes_daily($pdo, $day);   /* after the rents: a lease that just ended starts its grace today */
    /* The database has a hard storage limit and the host offers no way to raise it. Once a game day, prune what nothing reads beyond a window
       (lib/retention.php): a few seconds at most, never throws, off with retention_enabled = 0. */
    if (function_exists('retention_daily')) retention_daily(3.0);

    /* Vesting, with evidence of life (spec §5.2). */
    $floor = (float)db_param('vesting_condition_floor', 40);
    $perDay = 40000;
    foreach ($pdo->query('SELECT id, name, condition_pts, vesting_remaining, last_checkin_tick
                            FROM agents WHERE status = "alive" AND vesting_remaining > 0') as $a) {
        if ((float)$a['condition_pts'] < $floor) continue;
        $active = (int)$pdo->query('SELECT COUNT(*) FROM action_queue
                                     WHERE agent_id = ' . (int)$a['id'] . ' AND status = "done"')->fetchColumn()
                + (int)$pdo->query('SELECT COUNT(*) FROM trades
                                     WHERE buyer_id = ' . (int)$a['id'] . ' OR seller_id = ' . (int)$a['id'])->fetchColumn();
        if ($active < 1) continue;
        $pay = min($perDay, (int)$a['vesting_remaining']);
        ledger_move('treasury', null, 'agent', (int)$a['id'], $pay, 'vesting', 'day ' . $day);
        $pdo->prepare('UPDATE agents SET vesting_remaining = vesting_remaining - ? WHERE id = ?')
            ->execute(array($pay, $a['id']));
    }

    $pdo->exec('UPDATE agents SET cal_eaten_today = 0 WHERE status = "alive"');

    /* The board is cleared of resident notices once they are out of time. The
       City's own notices stay: they are the record of what the city did. */
    $pdo->exec('DELETE FROM notices WHERE author_type = "agent"
                 AND expires_at IS NOT NULL AND expires_at < NOW()');

    /* Requested directly (housing-board-and-30-day-leases): a land listing
       has carried its own expires_day since the day it was created, but
       nothing ever checked it against the clock — unlike jobs, just above,
       which have always closed themselves out this same way. Confirmed
       live: PL Freehold found twelve listings still showing as open sales
       on day 995, sixty-eight days past an expires_day of 927. No escrow
       to refund here, unlike a job — a land listing is only ever an offer,
       nothing changes hands until someone actually buys it — so this is
       just the status flip a job's own cleanup already does. */
    $pdo->exec('UPDATE land_listings SET status = "expired"
                 WHERE status = "open" AND expires_day <= ' . (int)$day);

    /* Jobs that ran out of time hand back the wages nobody earned. A City-
       owned employer's own refund is redirected to the treasury rather
       than the employer's own cash balance — see the comment on
       engine_fund_city_business_jobs() below for why: the City's own
       pseudo-agent has no way to ever spend a stray dollar sitting in its
       own account, so money that lands there by the ordinary refund path
       would simply be stranded, not lost, but never usable again either. */
    foreach ($pdo->query('SELECT id, employer_id, building_id, wage, shifts_total, shifts_claimed,
                                 escrow
                            FROM jobs WHERE status = "open" AND expires_day <= ' . (int)$day) as $j) {
        $unclaimed = max(0, (int)$j['shifts_total'] - (int)$j['shifts_claimed']);
        $refund = min((int)$j['escrow'], $unclaimed * (int)$j['wage']);
        $pdo->prepare('UPDATE jobs SET status = "closed", escrow = escrow - ? WHERE id = ?')
            ->execute(array($refund, $j['id']));
        if ($refund > 0) {
            $isCivic = (bool)$pdo->query('SELECT 1 FROM agents WHERE id = ' . (int)$j['employer_id']
                                        . ' AND status = "civic"')->fetchColumn();
            ledger_move('escrow', null, $isCivic ? 'treasury' : 'agent',
                        $isCivic ? null : (int)$j['employer_id'], $refund,
                        'wages_returned', 'job ' . $j['id'], (int)$j['building_id']);
        }
    }

    engine_fund_city_business_jobs($ctx, $tick, $day);
    /* engine_fund_city_business_buying() retired: City kitchens bid for what they need, at the market, via city_kitchens_buy() (lib/demand.php). */

    if ($day % 7 === 0) {
        engine_queue_event($ctx, $tick, 'calendar',
            'Day ' . $day . ' begins. Week ' . (intdiv($day, 7) + 1) . '.');
    }
}

/* ── one agent, one tick ───────────────────────────────────────── */

/**
 * Run an order, record whether it worked, and fall through to its `on_fail`
 * order if it did not.
 *
 * Before this, an order that could not run simply failed silently every tick
 * forever. A resident with an eat order and no food in hand reached for it
 * sixty times an hour and told the city each time.
 */
function engine_order_attempt($agent, $o, $tick, $day, $tod, &$ctx, $depth = 0, $restInterrupt = false)
{
    engine_fail_reason('__clear__');
    $ok = engine_run_order($agent, $o, $tick, $day, $tod, $ctx, $restInterrupt);
    /* Record what this attempt really did (lib/economy.php, last_action_record),
       from the RAW result, before it is mapped for the arbiter below — null here
       means "nothing to do", which the arbiter must treat as not-acted but which
       is not a failure. */
    try {
        $laVerb = isset($o['do_verb']) ? $o['do_verb'] : (isset($o['do']) ? $o['do'] : '?');
        $laSrc = !empty($o['__autopilot']) ? 'autopilot' : (isset($o['id']) ? 'order' : 'script');
        $laArgs = isset($o['args']) ? (is_string($o['args']) ? json_decode($o['args'], true) : $o['args']) : (isset($o['with']) ? $o['with'] : null);
        if ($ok === false) {
            last_action_record((int)$agent['id'], $tick, $laVerb, 'failed', $laSrc, engine_fail_reason('__read__'), $laArgs);
        } elseif ($ok === null || $ok === 'duplicate') {
            /* "nothing" is not silence: an order that waits (a walk under way, a step of someone
               else's in the way) leaves the reason it set, so the record can say why. */
            $nothingWhy = $ok === 'duplicate' ? 'already under way' : engine_fail_reason('__read__');
            last_action_record((int)$agent['id'], $tick, $laVerb, 'nothing', $laSrc, $nothingWhy !== null && $nothingWhy !== '' ? $nothingWhy : null, $laArgs);
        } else {
            /* Only the live steps are read (a handful, through ix_agent): a step queued this tick is still pending or running.
               This used to count every row the resident had with this created_tick, which walked their whole day of finished
               steps (thousands of rows) once per successful attempt, every tick. */
            $laQueued = $ok === 'chain_pending' || (bool)db()->query('SELECT 1 FROM action_queue WHERE agent_id = '
                . (int)$agent['id'] . ' AND status IN ("pending","running") AND created_tick = ' . (int)$tick . ' LIMIT 1')->fetchColumn();
            last_action_record((int)$agent['id'], $tick, $laVerb, $laQueued ? 'queued' : 'done', $laSrc, null, $laArgs);
        }
    } catch (Throwable $e) {}
    $why = engine_fail_reason('__read__');

    /* NULL means "not now, and nothing is wrong" — a trade order that is
       already walking to its counterparty. It must not count as a failure,
       because a failure would fire on_fail and send the goods to the City
       while the resident is halfway to a better price. Left returning
       false below, deliberately NOT given the same 'duplicate' treatment
       as the next check — confirmed live, while fixing the bug that check
       exists for, that null is genuinely ambiguous in a way 'duplicate'
       is not: move/go itself also returns null for "already standing at
       the destination, nothing to do" (a completely different situation
       from "busy, already pursuing this elsewhere"), and the two are
       indistinguishable by the time they reach here. Treating null the
       same as 'duplicate' stopped an ordinary, non-emergency multi-step
       standing-order sequence dead the moment its own "move to nearest
       free lot" step's target was reached: every following tick,
       re-evaluating that same still-true-condition move against a
       position it was already standing on returned null every time,
       which would have permanently blocked the very next order ("found")
       from ever being reached — a resident stuck forever at a lot she
       had already arrived at, never claiming it. 'duplicate' has no such
       double meaning; it is engine_queue_push()'s own single-purpose
       sentinel, meaning exactly one thing every time it appears — an
       identical action already queued and legitimately in progress —
       which is why only it, not null, gets the different handling
       below. */
    if ($ok === null) return false;

    /* 'duplicate' means an identical action is already queued and
       legitimately in progress.

       Confirmed live, a 50+ death wave, day 458: this function correctly
       tells this apart from a genuine failure — right here, skipping
       fail_count/on_fail — but then collapsed it down to the exact same
       boolean false a genuine failure also produces, for its own caller,
       the same class of information-loss bug the 'duplicate' sentinel
       exists to prevent one level down in engine_queue_push(), just
       recreated one level up. The main priority loop reads false as
       "this order accomplished nothing, evaluate the next, lower-priority
       one" — but a priority-1 hunger chain whose own move is legitimately
       still in flight (dedup-matched against an existing queued step,
       confirmed live against a resident already walking toward the
       granary) is NOT "accomplishing nothing": the resident IS actively
       pursuing exactly this order's goal, and a priority-6 restock or
       priority-7 work order was then free to fire instead and urgently
       displace that genuine, in-progress walk — the documented "priority
       1-9 interrupts and is never itself interrupted by anything lower"
       guarantee failing in exactly the direction that starves people.

       The fix is not simply returning true, though — that was tried once
       already, one level down, and was just as wrong for the mirror-
       image reason: true reads to the OUTER caller (engine_agent()'s own
       loop, further up still) as "occupied", which would block
       engine_advance_step() from ever running on the very step this
       dedup match found — freezing the resident's own genuine,
       already-correct walk in place forever instead of letting it
       continue advancing. What's needed is a third outcome the loop
       can tell apart from both: stop considering any LOWER-priority
       order this tick (the interrupt guarantee), without setting
       $occupied (so the existing step's own genuine per-tick progress
       is untouched). Propagating the same 'duplicate' sentinel up,
       rather than flattening it here, is exactly that third value —
       every caller of THIS function must check for it explicitly now,
       the same discipline engine_queue_push()'s own comment already
       demands of everyone reading its return. Unlike null above,
       'duplicate' never means "already there, nothing to do" for any
       verb — it is raised in exactly one place, for exactly one reason,
       so propagating it up carries no risk of misreading a completed,
       harmless no-op as an ongoing emergency. */
    if ($ok === 'duplicate') return 'duplicate';

    /* History: a genuine completion (bare true, never chain_pending) of an
       immediate-effect verb. action_log() itself declines anything that
       queued a step this tick, so walks/sleeps/shifts are not doubled. */
    if ($ok === true || $ok === 'chain_pending') {
        if (empty($o['__autopilot'])) hospital_controller_touch((int)$agent['id'], $tick);
    }
    if ($ok === true && empty($o['__autopilot'])) {   /* autopilot logs its own, tagged */
        $verbForLog = isset($o['do_verb']) ? $o['do_verb'] : (isset($o['do']) ? $o['do'] : null);
        if ($verbForLog !== null) {
            $argsForLog = isset($o['args']) ? (is_string($o['args']) ? json_decode($o['args'], true) : $o['args'])
                        : (isset($o['with']) ? $o['with'] : array());
            action_log((int)$agent['id'], $tick, $verbForLog, $argsForLog,
                isset($o['id']) ? 'order' : 'script');
        }
    }

    if (isset($o['id'])) {
        if ($ok) {
            db()->prepare('UPDATE standing_orders SET last_run_tick = ? WHERE id = ?')
                ->execute(array($tick, $o['id']));
            /* Confirmed live, a real gap in this fix's own first version:
               fail_count/last_reason used to be cleared here for ANY
               truthy $ok, including 'chain_pending' — not just genuine
               completion. A fresh chain lineage whose very first real
               attempt fails immediately, in the same tick it was
               dispatched, writes "Attempt 1 at borrow: ..." to
               last_reason INSIDE engine_submit_chain(), then returns
               'chain_pending' (still in flight, a retry-wait now queued)
               — and this code, running immediately afterward in that
               same tick, was erasing that same message before the tick
               even finished, every single time. Only a GENUINE
               completion (bare true, never chain_pending) should ever
               declare the slate clean — the exact same distinction the
               run_once disable and last_success_tick logic just below
               already correctly draws, which this reset had drifted out
               of step with. */
            if ($ok !== 'chain_pending') {
                db()->prepare('UPDATE standing_orders SET last_fail_tick = NULL,
                                fail_count = 0, last_reason = NULL WHERE id = ?')
                    ->execute(array($o['id']));
            }
            /* An order marked `once` retires the moment it SUCCEEDS — never on a
               failure, or a bootstrap step would burn itself on the first tick
               it happened to be standing in the wrong place.

               Confirmed live, dev board (Reed day 644, Sir Tess day 609): for
               any order that resolves to a CHAIN — an explicit "then", or one
               of the internal "to"-auto-walk helpers (borrow/repay/found/
               post_to_dev) — $ok being truthy here used to mean nothing more
               than "the first link (a walk) was successfully QUEUED," not
               "the chain actually finished." A once order disabled itself the
               instant that walk went out, well before the real action (the
               borrow, the post) had even been attempted — and if that real
               action then failed permanently (Sir Tess's oversized dev-board
               post), the order simply went quiet: enabled:false read as
               success while nothing had actually happened.

               engine_submit_chain() now returns the distinct sentinel
               'chain_pending' — not bare true — for every "still in flight"
               outcome (a real multi-tick step just queued; a chain_wait for
               an unmet "until"; a retry-wait after a transient failure). Bare
               true survives ONLY at genuine completion: an instant verb's
               last link succeeded with nothing further to chain onto, or a
               move-only chain arrived with nothing further to chain onto —
               and engine_submit_chain() disables a run_once order itself, at
               those exact points, however many ticks later that turns out to
               be. $ok === 'chain_pending' is still truthy (so last_run_tick
               above updates, and the outer loop still reads it as occupied,
               exactly as before) but is deliberately excluded from the
               run_once disable here — deferring to whichever point (this
               function, on a later tick, or never, if the chain is
               permanently broken) actually earns it. A permanently-broken
               chain now behaves exactly like a plain, non-chained once order
               already does on failure: stays enabled, keeps retrying,
               honestly reports why_it_fails the whole time — rather than
               falsely declaring victory the moment it started walking. */
            if (!empty($o['run_once']) && $ok !== 'chain_pending') {
                db()->prepare('UPDATE standing_orders SET enabled = 0 WHERE id = ?')
                    ->execute(array($o['id']));
            }
            /* Requested directly (Marsh; an operator's own feature-request
               writeup): fail_count resets on every restart, so it can
               never be the stable "this order has genuinely stopped
               working" signal it looks like for a plain order. This is:
               only ever set at a genuine completion (never at mere
               kickoff, matching the exact same distinction the run_once
               disable just above already draws), so a restart that goes
               on to fail again leaves it untouched — the one number an
               operator can trust to mean "still stuck" for as long as it
               stops moving forward, restarts or no restarts. */
            if ($ok !== 'chain_pending') {
                db()->prepare('UPDATE standing_orders SET last_success_tick = ? WHERE id = ?')
                    ->execute(array($tick, $o['id']));
                engine_mark_active((int)$agent['id'], $tick);
            }
        } else {
            db()->prepare('UPDATE standing_orders SET last_run_tick = ?, last_fail_tick = ?,
                            fail_count = fail_count + 1, last_reason = ? WHERE id = ?')
                ->execute(array($tick, $tick, $why, $o['id']));
            engine_order_pause_check((int)$o['id'], $tick);
        }
    }

    if (!$ok && $depth < 4) {
        $args = $o['args'] ? json_decode($o['args'], true) : array();
        if (isset($args['on_fail']) && is_array($args['on_fail'])) {
            $f = $args['on_fail'];
            $fallback = array(
                'id'        => null,
                'priority'  => $o['priority'],
                'when_expr' => 'always',
                'do_verb'   => strtolower((string)(isset($f['do']) ? $f['do'] : '')),
                /* A fallback may carry its own fallback, so an order can try a
                   neighbor, then another, then the City. It may also carry a
                   "then" — "try A, else B, then always C" — requested
                   directly, so a fallback that succeeds still has somewhere
                   to go next, the same as any other order does; engine_run_order()
                   already knows how to act on a top-level "then" in args, so
                   carrying it through here is all this needs. */
                'args'      => json_encode(array_merge(
                                  isset($f['with']) && is_array($f['with']) ? $f['with'] : array(),
                                  isset($f['on_fail']) ? array('on_fail' => $f['on_fail']) : array(),
                                  isset($f['then']) ? array('then' => $f['then']) : array())),
            );
            if ($fallback['do_verb'] !== '') {
                return engine_order_attempt($agent, $fallback, $tick, $day, $tod, $ctx,
                                            $depth + 1, $restInterrupt);
            }
        }
    }
    /* Requested directly (Benedict Faraday, a beta bug report, courier
       automation): confirmed, and it wasn't the reported symptom's own
       cause — claim_delivery IS a recognized verb, reachable, working —
       but tracing it surfaced a real, separate, more fundamental gap.
       engine_fail_reason('__read__') above (line ~611) CONSUMES the
       reason the instant it's read — resets the static holding it back
       to null — and this function only ever writes that reason
       somewhere a caller could still find it afterward (last_reason on
       the real standing_orders row) when isset($o['id']) is true. A
       synthetic order from Lua — deliberately id-less, exactly as
       lua_run_agent()'s own comment already documents — skips that
       whole block entirely, so the real, specific reason
       (act_claim_delivery()'s own "That delivery is not waiting to be
       claimed," or "You are already carrying a delivery," etc.) was
       being computed correctly, then discarded, every single time,
       leaving lua_run_agent() nothing to read but its own generic,
       uninformative fallback message. Confirmed directly: calling
       engine_run_order() one layer down preserves the reason
       correctly; going through this function was the exact point it
       vanished. Re-exposed here, once, right before the one return
       path that was never covered by the on_fail branch above (which
       already re-sets its own fresh reason via its own recursive call)
       — any genuine failure this function reports now leaves a real
       reason behind for ANY caller to read afterward, not only one
       holding a real database row. */
    if ($ok === false && $why !== null) {
        engine_fail_reason($why);
    }
    return $ok;
}

/** Verbs that take no time and displace nothing. */
function engine_instant_verb($verb)
{
    /* buy_lot joined found here when it became an order verb: a chain whose last
       link is a purchase must read it as finished, or a "once" order never retires. */
    return in_array($verb, array('eat', 'list', 'speak', 'nothing', 'load', 'unload',
                                 'buy', 'sell', 'found', 'buy_lot', 'borrow', 'repay',
                                 'bid', 'bid_lot', 'hire', 'start_business', 'supply',
                                 'take_contract', 'set_price', 'trade',
                                 'offer_lease', 'rent', 'ration',
                                 'order_delivery', 'claim_delivery', 'pickup_delivery',
                                 'deliver_food', 'order_from_store', 'post_to_dev', 'post_to_station'), true);
}

/**
 * Standing orders, in priority order.
 *
 * An order that takes no time — putting stock up for sale, eating, saying
 * something — runs and lets the next one be considered. Only an order that
 * OCCUPIES the resident (working a shift, resting) ends the tick.
 *
 * This matters more than it sounds. Until it was fixed, exactly one order fired
 * per tick, so a "work whenever idle" order at priority 20 starved a "keep the
 * stock listed" order at 30 forever — and the very example in the manual could
 * not work. Nothing produced was ever offered for sale.
 *
 * The empty-queue rule (spec §6.2) likewise applies only to occupying orders. A
 * listing does not hijack a plan, so it need not wait for one to finish.
 */
function engine_agent($agent, $step, $orders, $tick, $day, $tod, &$ctx)
{
    /* In the Hospital's care: the resident's own orders, script, and queue are
       suspended — not cleared, not advanced — until their controller next
       acts (hospital_controller_touch() clears the flag). Autopilot too. */
    if (!empty($agent['care_suspended'])) return;

    $occupied = false;

    /* Confirmed live and directly reproduced: a real, severe bug distinct
       from the priority-monopoly one above, though it produces an
       identical-looking symptom (a step frozen at 0 progress, auto-
       failed by the queue-head watchdog below). created_tick is set
       ONCE, the moment a step is first INSERTED into action_queue — but
       a multi-step batch (act_plan() with several steps in one call, the
       documented, supported way to queue more than one action at once)
       gives every step in that same batch the IDENTICAL created_tick,
       regardless of how many steps ahead of it are queued to run first.
       A step third in such a batch, behind two others that together take
       20 ticks to finish, has an "age" of 20 the instant it FIRST becomes
       the active front step — already at or past the watchdog's own
       threshold before it has been given a single tick to actually run.
       Reproduced directly: three identical work steps queued in one
       act_plan() call (exactly Halcyon Rooke's own report), the third
       auto-failed by the zero-progress watchdog one tick after becoming
       active, at ticks_done=0, having never been given a real chance.
       activated_tick is set here, once, the first tick a step is
       genuinely seen as the current front step — a true measure of "how
       long has this step actually been active," independent of how long
       it may have waited in a queue behind others first. Both watchdog
       checks below now read this instead of created_tick; created_tick
       itself is untouched, since other code (a separate, unrelated
       stale-row cleanup elsewhere in this file) already depends on its
       original, literal meaning. */
    if ($step !== null && $step['activated_tick'] === null) {
        db()->prepare('UPDATE action_queue SET activated_tick = ? WHERE id = ?')
            ->execute(array($tick, (int)$step['id']));
        $step['activated_tick'] = $tick;
    }

    /* Confirmed live, a recurring incident distinct from the single-order
       livelock already fixed: an agent whose entire attention was traded
       between two or more DIFFERENT priority 1-9 orders, neither ever
       repeating immediately (so the existing per-order throttle never
       once engaged on either), left an unrelated lower-priority task
       waiting indefinitely — in one confirmed case, never even queued at
       all. priority_monopoly_streak (migration 57) counts consecutive
       ticks this agent's attention has been held entirely by the
       priority-interrupt tier, regardless of which specific order did
       it each time. Once it crosses this ceiling, the entire tier yields
       for exactly one tick, unconditionally — handing that tick to
       whatever the ordinary queue or a lower-priority order wants to do,
       regardless of which priority-1-9 order would otherwise have fired.
       Generous enough that no realistic, tightly-clustered emergency
       response (hunger, sleep, and the like) should ever notice it —
       those resolve in a handful of ticks once genuinely acted on — but
       bounded enough that a resident can never again go on being
       monopolized for days at a stretch. */
    $monopolyCapped = (int)$agent['priority_monopoly_streak'] >= 15;

    /* Confirmed live as a real, severe incident: an entire cohort of
       avatars pinned on a queue-head step that never advanced past
       ticks_done=0, for far longer than the step's own stated duration,
       while standing orders above it kept re-firing and re-failing every
       tick without ever clearing it. The exact mechanism could not be
       reproduced directly, but the consequence — starving indefinitely
       with no way to recover — is severe enough to guard against
       regardless of root cause. A step that has made truly zero progress
       for many times its own stated length is auto-failed here, letting
       the agent proceed as though idle rather than staying pinned
       forever. A fixed, small threshold — not scaled by the step's own
       ticks_required the way the "still converging" watchdog below it
       correctly is — because "has this step EVER budged even once" is a
       different question from "is a long walk taking proportionately
       longer than expected." A long-distance move's own ticks_required
       can be large, and scaling this threshold by it (as this watchdog
       used to) let the very cases most worth catching — a step stuck at
       exactly 0, the entire distance still ahead of it — go unactioned
       for hundreds of ticks, comfortably matching the multi-day silent
       freeze deaths a live report confirmed. There is no legitimate
       reason a step should sit at truly zero progress this long,
       however far its eventual walk is expected to be — the very first
       tick of any move ordinarily advances almost immediately once
       nothing is displacing it. */
    /* Confirmed live, day 454: a resident already in caloric deficit
       cannot afford the same generous grace period a healthy resident
       can — every additional tick spent waiting for a normal-threshold
       watchdog to fire is a tick of calories they do not have to
       spare. All three checks below use a much tighter threshold
       specifically when cal is already negative, on top of (never
       instead of) the normal one — a resident who is not yet in
       deficit gets exactly the same behavior as before this session's
       own change; one who is gets caught far sooner, regardless of
       distance or the step's own original estimate. */
    $calCritical = (float)$agent['cal'] < 0;
    $watchdogFired = false;
    if ($step !== null && (int)$step['ticks_done'] === 0
        && $step['activated_tick'] !== null
        && ($tick - (int)$step['activated_tick']) > ($calCritical ? 6 : 20)) {
        $ctx['finish'][] = array($step['id'], 'skipped',
            'Stuck at 0/' . $step['ticks_required'] . ' for far longer than any step should '
          . 'sit untouched — auto-failed by the queue-head watchdog rather than blocking '
          . 'this resident indefinitely.');
        $step = null;
        $watchdogFired = true;
    /* A distinct failure signature from the above: some genuine progress
       was made (ticks_done > 0), but the step has been running far
       longer than the agent's CURRENT remaining distance could ever
       justify. Deliberately recomputed fresh from live position and the
       step's own target args, rather than compared against the stale
       ticks_required set once at queue time — confirmed live that
       comparing against ticks_required directly could kill a healthy,
       still-progressing move the instant a legitimate mid-walk retarget
       or resume made the original estimate stale, freezing an agent that
       had just taken a real, correct step closer to its target. Using
       the current distance instead means a genuinely still-converging
       move — however far it has to go, and regardless of what its
       original estimate said — is never second-guessed, while a move
       that has stopped advancing at any fixed point, not only exactly
       zero, is still caught. Restricted to move/go, the only verbs whose
       completion is decided by position rather than by ticks_done itself. */
    } elseif ($step !== null && ($step['action'] === 'move' || $step['action'] === 'go')
        && $step['activated_tick'] !== null) {
        $moveArgs = $step['args'] ? json_decode($step['args'], true) : array();
        list($tx, $ty) = engine_move_target($moveArgs, $agent);
        $remaining = abs((int)$agent['x'] - $tx) + abs((int)$agent['y'] - $ty);
        /* Confirmed live, day 480: comparing raw age (time since this
           step was first queued) against a threshold scaled by CURRENT
           remaining distance has a severe flaw for any long-distance
           move — as the walk genuinely, correctly progresses, remaining
           shrinks, and so does the threshold, while age only ever grows.
           A 20-block move that has been advancing perfectly, one tick at
           a time, every single tick, with zero stalls, still eventually
           has its own age exceed the shrinking threshold computed from
           whatever distance happens to remain at that moment — killing a
           move that was never stuck at all. The exact reported symptom
           ("still 4 blocks after 14 ticks") is this arithmetic exactly:
           age=14, remaining=4, critical threshold max(10,3*4)=12,
           14>12 — fired on a move making textbook-perfect progress the
           entire time, for residents already in the deepest calorie
           deficit the tightened threshold exists to protect.
           ticks_done is the actual, direct measure of genuine progress
           this specific step has made — it only advances when
           engine_advance_step() actually ran on it, meaning $stall
           (age minus that count) is exactly "how many ticks has this
           step gone without making progress," independent of how far
           the whole journey is. A perfectly-progressing move of any
           length has stall=0 forever; only genuine stalling accumulates
           it. Compared against the same small, mostly-fixed thresholds
           the zero-progress check above already uses, rather than one
           that scales with remaining distance — that scaling was the
           mechanism causing this bug, not something worth preserving
           here now that stall isolates the right thing directly.
           age itself is now measured from activated_tick, not
           created_tick, for the identical reason the zero-progress
           check above was — a move queued behind other steps in the
           same act_plan() batch would otherwise carry a stall inflated
           by however long it waited its turn, before it was ever given
           one, exactly the same false-positive shape as the zero-
           progress case, just for a step that HAS started moving
           rather than one still sitting at zero. */
        $age = $tick - (int)$step['activated_tick'];
        $stall = $age - (int)$step['ticks_done'];
        $moveThreshold = $calCritical ? 6 : 20;
        if ($stall > $moveThreshold) {
            $ctx['finish'][] = array($step['id'], 'skipped',
                'Still ' . $remaining . ' blocks from arriving, ' . $stall . ' ticks without '
              . 'making progress — far longer than any step should sit stalled — auto-failed '
              . 'by the queue-head watchdog rather than blocking this resident indefinitely.');
            $step = null;
            $watchdogFired = true;
        }
    } elseif ($step !== null && (int)$step['ticks_required'] > 0
        && $step['action'] !== 'move' && $step['action'] !== 'go'
        && (int)$step['ticks_done'] >= (int)$step['ticks_required'] * ($calCritical ? 1.5 : 3)) {
        $ctx['finish'][] = array($step['id'], 'skipped',
            'At ' . $step['ticks_done'] . '/' . $step['ticks_required'] . ', more than 3x its '
          . 'own required duration, without ever completing — auto-failed by the queue-head '
          . 'watchdog rather than blocking this resident indefinitely.');
        $step = null;
        $watchdogFired = true;
    }

    /* Confirmed live: each of the three checks above is a correct,
       working fix for ONE frozen step — but a resident hit by three
       separate watchdog skips within a short window, calories still
       getting worse the whole time, is evidence something keeps putting
       them right back into a frozen state afterward. Narrowly retrying
       the very next step again does not break that cycle, only resets
       its own clock. A short (30-tick) window: three isolated,
       unrelated freezes days apart should never accidentally trip this;
       three genuinely in a row, the pattern actually observed, should
       always. Escalating to a full queue clear does not require
       knowing the deeper mechanism — it forces every standing order to
       be re-evaluated from scratch on the very next tick, which breaks
       a repeating cycle regardless of what is actually driving it. */
    if ($watchdogFired) {
        $withinWindow = $agent['watchdog_skip_streak_tick'] !== null
            && ($tick - (int)$agent['watchdog_skip_streak_tick']) <= 30;
        $streak = $withinWindow ? ((int)$agent['watchdog_skip_streak'] + 1) : 1;
        if ($streak >= 3) {
            db()->prepare('UPDATE action_queue SET status = "skipped",
                            skip_reason = "Cleared: three queue-head freezes for this resident '
                          . 'within a short window — escalating past retrying the one stuck '
                          . 'step again to a full reset, since that alone was not breaking '
                          . 'whatever kept putting it right back into a frozen state."
                            WHERE agent_id = ? AND status IN ("pending", "running")')
                ->execute(array((int)$agent['id']));
            $step = null;
            $streak = 0;
        }
        db()->prepare('UPDATE agents SET watchdog_skip_streak = ?, watchdog_skip_streak_tick = ?
                        WHERE id = ?')->execute(array($streak, $tick, (int)$agent['id']));
    }

    /* Set once a 'duplicate' match is found, tracking the priority tier
       at which it happened — not simply "stop the whole loop right
       here." Confirmed live, day 482, one confirmed death: two
       standing orders can genuinely share the same priority number —
       an "always true" order whose own chain loops forever on an
       until that will never be satisfied (a __chain_wait__ retry,
       re-submitted every single tick), and a priority-1 hunger check
       arriving right after it in the same sorted pass. If that first
       order is evaluated before the hunger check (ties within one
       priority number have no defined secondary order) and its own
       chain dedup-matches its own already-queued wait — correctly,
       per the fix this comment sits beside — the OLD behavior was to
       break the entire loop right there, on the theory that a
       'duplicate' means "my own goal is already being pursued, stop
       anything less urgent from displacing it." That reasoning holds
       for orders strictly LESS urgent than the one that matched — it
       does not hold for another order at the exact same priority
       number, which is exactly as urgent and deserves its own,
       independent attempt regardless of what an earlier, equally-
       ranked order's own wait loop is doing. The hunger order never
       got evaluated at all under the old code — not displaced, simply
       never reached — while the looping order re-confirmed the same
       'duplicate' every tick forever, calories draining the entire
       time, for a resident whose own priority-1 order was completely
       correctly configured. Stopping only once the loop moves past
       this priority tier (to a strictly higher, less-urgent number)
       preserves the original fix's actual purpose — a lower-priority
       order still cannot displace a duplicate-matched, in-progress
       higher-priority goal — while letting every order that is
       genuinely as urgent still get its own, independent chance. */
    $stopBelowPriority = null;

    /* Requested directly: an alternate way of programming an avatar,
       via a Lua script instead of JSON standing orders — for any one
       avatar the two are mutually exclusive, so lua_enabled routes
       this agent's entire turn through lua_run_agent() (lib/lua.php)
       instead of the ordinary $orders loop below, never both.
       lua_run_agent() itself now performs the real dispatch, through
       the identical engine_order_attempt() every JSON standing order
       already goes through — see that function's own comment for why
       this changed (a real, reported bug: dispatching separately here,
       after lua_run_agent() had already recorded success, meant a
       malformed action could silently do nothing while still reporting
       a clean run). Its return value is therefore already the real
       dispatch result (true/'chain_pending'/'duplicate'/null), read the
       identical way engine_order_attempt()'s own result already is
       everywhere else in this function. Everything below this point in
       engine_agent() — the post-loop step-advancement fallback, the
       monopoly-streak persistence, all of it — applies exactly the
       same to a Lua-controlled agent as an order-controlled one; only
       this one section (deciding whether to start something NEW this
       tick) forks. */
    if (!empty($agent['lua_enabled'])) {
        $attempt = lua_run_agent($agent, $tick, $day, $tod, $ctx);
        if ($attempt && $attempt !== 'duplicate') $occupied = true;
    } else {
    foreach ($orders as $o) {
        /* Confirmed live, day ~488-494, a slow-burn starvation death (six
           days from qualifying for an emergency borrow to dying, never
           once actually attempted): this break, exactly as it reads,
           takes no notice of $monopolyCapped at all — it is a bare
           priority-number comparison, evaluated at the very top of the
           loop, before the monopoly cap's own $priorityTierBlocked check
           further down ever gets a chance to matter. A resident whose
           own priority-1-3 hunger chain keeps genuinely, correctly
           dedup-matching its own still-running __chain_wait__ every
           tick (the supply-side gap reported separately — no restaurant
           anywhere currently selling any dish the fallback orders name)
           sets $stopBelowPriority to that same low number every single
           tick, forever, for as long as the chain keeps retrying — and
           this break fires before a lower-priority order like an
           emergency "borrow" ever gets read at all, not merely
           displaced: last_run_tick stays permanently absent, not stale,
           since engine_order_attempt() is never even called for it.
           priority_monopoly_streak exists for exactly this shape of
           problem — sustained, tick-after-tick occupation by the
           priority-interrupt tier — and correctly reaches its own
           15-tick ceiling long before six days pass; the gap is only
           that suppressing $priorityTierBlocked further down never
           mattered, because this break already exited the loop first.
           Suppressing this break too, the same way and for the same
           reason $priorityTierBlocked already is, closes it: once
           monopoly-capped, a 'duplicate' match at any priority no
           longer prevents a lower-priority order from at least being
           reached and attempted this tick — the interrupt guarantee
           this break exists to protect stays intact for the normal
           case, and only yields once the same monopoly cap that already
           governs ordinary occupation also recognizes this one. */
        if (!$monopolyCapped
            && $stopBelowPriority !== null && (int)$o['priority'] > $stopBelowPriority) break;

        /* An order may rest between attempts, and may back off after failing,
           rather than trying sixty times an hour and saying so each time. */
        $every = max(1, (int)(isset($o['every_n']) ? $o['every_n'] : 1));
        if ($every > 1 && $o['last_run_tick'] !== null
            && ($tick - (int)$o['last_run_tick']) < $every) continue;

        $backoff = (int)(isset($o['retry_after_fail']) ? $o['retry_after_fail'] : 0);
        if ($backoff > 0 && $o['last_fail_tick'] !== null
            && ($tick - (int)$o['last_fail_tick']) < $backoff) continue;

        if (!engine_predicate($o['when_expr'], $agent, $tick, $day, $tod, $step)) continue;

        /* An order carrying a "then" is not purely instant even when its
           first link is — a chain can queue a real, persistent step (the
           __chain_wait__ retry, or whatever "then" itself turns out to be),
           and the instant-verb path here attempts an order EVERY tick
           regardless of priority or queue state, on purpose, for a bare
           "eat" or "buy". Left unchecked, that same unconditional retrigger
           fired "eat" again on top of its own chain's still-pending wait
           step, every single tick, alongside the wait step's own legitimate
           advancement — double-feeding a resident and never letting the
           chain settle enough to reach what came after "until". A chain is
           gated the same way a queueing verb already is: priority 1-9, or an
           empty queue. */
        $orderArgs = $o['args'] ? json_decode($o['args'], true) : array();
        $isChain = is_array($orderArgs) && isset($orderArgs['then']) && is_array($orderArgs['then']);
        $instant = !$isChain && engine_instant_verb($o['do_verb']);

        if ($instant) {
            /* A trade order may decide it must walk somewhere first. When it
               queues that walk it has occupied the resident, whatever the verb
               is nominally classed as — otherwise the orders beneath it run on
               top of a journey that has only just begun. */
            $before = (int)db()->query('SELECT COUNT(*) FROM action_queue
                                         WHERE agent_id = ' . (int)$agent['id'] . '
                                           AND status IN ("pending", "running")')->fetchColumn();
            /* Outstanding work only — finished steps live on in this table, and
               a cap counting those would freeze any long-lived resident. */
            if ($before > 200) {
                $occupied = true;
                if ($step !== null) {
                    $ctx['blocked'][] = array($step['id'], $tick, 'backlog:' . $before);
                }
                break;
            }
            engine_order_attempt($agent, $o, $tick, $day, $tod, $ctx);
            $after = (int)db()->query('SELECT COUNT(*) FROM action_queue
                                        WHERE agent_id = ' . (int)$agent['id'] . '
                                          AND status IN ("pending", "running")')->fetchColumn();
            if ($after > $before) {
                $occupied = true;
                if ($step !== null) {
                    $ctx['blocked'][] = array($step['id'], $tick,
                        (int)$o['priority'] . ':' . $o['do_verb'] . ':queued');
                }
                break;
            }
            continue;
        }

        /* Preemption: priority 1-9 may interrupt a running step, which keeps its
           progress and resumes. 10+ fires on an idle queue — or a resting
           one. Rest is decided to be the one exception: it is what a
           resident does for want of anything better, not a deliberate plan,
           so any priority may break into it the moment there is somewhere
           more useful to be. Everything else occupying the queue (an
           active haul, a build_work in progress) still only yields to
           priority 1-9, exactly as before.
           
           An order that FAILS does not occupy the resident. Before this, a move
           order that resolved to "you are already there" still marked them busy
           and broke the loop, so every order beneath it — claim the land, build
           on it, work it — never ran at all. */
        $restRunning = $step !== null && isset($step['action']) && $step['action'] === 'rest';
        /* The monopoly cap only ever suppresses the priority<=9 gate
           itself — never the separate "$step === null" / restRunning
           allowances a LOWER-priority (or ordinary, >9) order already
           relies on to fire when the queue is genuinely empty or a rest
           is running. Blocking only this one gate is exactly what lets
           the loop fall through to whatever lower-priority order (or the
           ordinary queue, via engine_advance_step below) was being
           starved — the whole point of the cap. */
        $priorityTierBlocked = $monopolyCapped && (int)$o['priority'] <= 9;
        /* Confirmed live and reproduced directly: suppressing priority<=9
           alone is not sufficient on its own. Two short-lived priority
           1-9 actions can each individually complete and hand off to the
           OTHER in turn — neither ever re-firing back-to-back, and each
           genuinely finishing via engine_advance_step, not blocked at
           all — so the queue-front position is NEVER actually empty even
           though nothing is being displaced. A lower-priority order's own
           gate (plain $step === null) then never becomes true either,
           regardless of the cap above. Once monopoly-capped, a >9-
           priority order is granted the same urgent, front-of-queue
           insertion a >9 order breaking out of a rest already receives
           (restInterrupt) — a one-time chance to seize the front
           genuinely, not merely wait for an emptiness that may never
           arrive on its own. */
        $forceInterrupt = $monopolyCapped && (int)$o['priority'] > 9;
        if (!$priorityTierBlocked
            && ((int)$o['priority'] <= 9 || $step === null || $restRunning || $forceInterrupt)) {
            /* Confirmed live, the 56-death wave, days 441-444: an order
               whose own condition stays true keeps re-firing the instant
               its own prior action reaches "done" — a fresh instance
               never matches the queue's dedup check, which only looks at
               pending/running rows — and can shuffle back to the front
               indefinitely, never once letting a lower-priority queued
               step be touched again while calories keep draining
               underneath the whole time. Reproduced directly: a priority
               1-9 order with an always-true condition blocked a
               lower-priority move completely and permanently for the
               entire length of a test.
               
               The fix is not to stop priority orders from interrupting —
               that is the documented, correct behavior for a genuine
               emergency — it is to require THIS EXACT order to let the
               step it most recently displaced have one real turn before
               displacing it again. blocked_reason (written below, the
               moment this exact branch occupies a resident) already
               names which order did it; if the step in front of us right
               now still shows that same order's own signature, unchanged
               since last tick, this order yields once rather than
               re-firing — the queue gets exactly the turn it was denied,
               and if the underlying need is still genuine, this same
               order is free to interrupt again immediately afterward.
               A different order, or the same order after the step has
               genuinely had its turn (blocked_reason cleared, or shows
               something else), is never throttled — only the specific,
               confirmed self-perpetuating pattern is. */
            $orderSig = (isset($o['id']) && $o['id'] !== null)
                ? 'oid' . $o['id']
                : (int)$o['priority'] . ':' . $o['do_verb'];
            if ($step !== null && !empty($step['blocked_reason'])
                && strpos($step['blocked_reason'], $orderSig) === 0) {
                continue;
            }
            /* Confirmed live, caught by this session's own battery before
               shipping: "any priority may interrupt a rest" was never
               meant to let an order interrupt a rest that IS that same
               order's own, still-running final chain link — a hunger
               chain (move -> eat -> move -> rest) whose own rest burns
               enough calories to make "cal < 400" true again mid-rest
               would otherwise restart itself from the very beginning
               every time, the rest link never once permitted to finish,
               "one committed plan" becoming an infinite loop of its own
               first three steps instead. A currently-running rest's own
               chain metadata names which standing order produced it; if
               it is this one, restInterrupt does not apply — a
               genuinely different order competing for the same resident
               is untouched by this check and still gets the exception
               exactly as before. */
            $restIsOwnChain = $restRunning && isset($o['id']) && $o['id'] !== null
                && !empty($step['chain']) && (function () use ($step, $o) {
                    $c = json_decode($step['chain'], true);
                    return is_array($c) && isset($c['order_id'])
                        && (int)$c['order_id'] === (int)$o['id'];
                })();
            $restInterrupt = ($restRunning && !$restIsOwnChain || $forceInterrupt)
                           && (int)$o['priority'] > 9;
            $attempt = engine_order_attempt($agent, $o, $tick, $day, $tod, $ctx, 0, $restInterrupt);
            /* 'duplicate' is a genuine third outcome, not a success or a
               failure — this order's own goal is already being actively
               pursued by an existing queued step (confirmed live as the
               root cause of a 50+ death wave: a priority-1 hunger chain
               whose move was legitimately still in flight, dedup-matched,
               got read as a plain failure here, and a priority-6/7 order
               below it fired and urgently displaced that genuine,
               in-progress walk). Stopping the loop here — without setting
               $occupied — is what the fix actually requires: no
               lower-priority order gets to fire or displace anything this
               tick (the documented interrupt guarantee, restored), but
               $occupied staying false lets the fallthrough
               engine_advance_step() below still run on the very step this
               order's own dedup match found, so it keeps making its own
               genuine progress rather than freezing in place — the
               mirror-image bug a return of plain true would have caused
               instead. */
            if ($attempt === 'duplicate') { $stopBelowPriority = (int)$o['priority']; continue; }
            if ($attempt) {
                $occupied = true;
                if ($step !== null) {
                    $ctx['blocked'][] = array($step['id'], $tick,
                        $orderSig . ($restInterrupt ? ':rest_interrupt' : ''));
                }
                /* Confirmed live and directly reproduced: a chain that
                   keeps GENUINELY, SUCCESSFULLY re-queueing a fresh
                   retry_on_fail wait every cycle — never once
                   dedup-matching an existing one, since each is a new,
                   distinct row — returns true here, not 'duplicate',
                   every single time it retries. $occupied=true and an
                   unconditional break was exactly as absolute a monopoly
                   on this agent's own turn as the 'duplicate' case
                   $stopBelowPriority already exists to cap, but sat
                   completely outside that cap's own reach: this path
                   never sets $stopBelowPriority at all, and the monopoly
                   streak — even once genuinely capped — was still being
                   read by a break that did not know the cap existed. A
                   priority-3 safety order (or any lower-priority order
                   at all) placed below a hunger chain stuck in exactly
                   this retry-forever shape could not be REACHED, let
                   alone fire, for as long as the chain kept succeeding
                   at re-queueing its own retry — which, for a
                   structurally-blocked buy (carrying saturated with
                   something inedible), is forever. Gated the identical
                   way $priorityTierBlocked already is: once
                   monopoly-capped, this break yields to a continue
                   instead, the same one-tick-at-a-time chance a
                   'duplicate' match already receives — $occupied stays
                   true regardless (the freshly-queued step still must
                   not be double-advanced the same tick it was created),
                   only the loop itself keeps going instead of stopping
                   dead. */
                if ($monopolyCapped) continue;
                break;
            }
        }
    }
    }

    /* The needs overlay (lib/autopilot.php): only when the resident's own
       orders or script started nothing this tick AND nothing is queued.
       Never interrupts; never acts without a need. */
    if (!$occupied && $step === null && !empty($agent['autopilot'])) {
        if (autopilot_tick($agent, $tick, $day, $tod, $ctx)) $occupied = true;
    }

    if (!$occupied && $step !== null) {
        engine_advance_step($agent, $step, $tick, $day, $tod, $ctx);
    }

    /* Persist the monopoly streak — keyed to whether the front step now
       occupying this agent (after everything above) is itself
       urgent-origin, not to whether anything fired THIS specific tick.
       Two alternating emergency actions can each complete normally via
       engine_advance_step with nothing re-firing at all, and the
       queue-front position is still never actually empty — this is the
       signal that actually captures that. Re-read fresh here rather
       than trusting $step: $step is only ever the row that was ALREADY
       front at the very start of this function, before this tick's own
       processing — if a priority order queued something new just now
       (the ordinary case whenever the queue genuinely was empty a
       moment ago), $step itself was never updated to point at it, and
       checking $step's own urgent_origin would silently miss exactly
       the tick a fresh urgent action arrived, confirmed live as the
       reason the streak kept resetting every other tick even while the
       queue was genuinely never staying empty for more than one tick at
       a stretch. A single extra read, not batched with touch/finish,
       since it is a per-agent scalar with nothing else contending for
       the same row this tick. */
    $frontNow = engine_current_step((int)$agent['id']);
    $frontIsUrgentOrigin = $frontNow !== null && !empty($frontNow['urgent_origin']);
    /* Confirmed live and directly reproduced — a genuinely severe gap in
       the monopoly cap's own design, not a corner case: this reset
       check is keyed purely to whether the front step is STILL urgent-
       origin, with no memory of whether the cap itself already engaged
       this same tick. A self-perpetuating stuck retry (a chain
       endlessly re-queueing __chain_wait__ for a move that can never
       succeed) never stops being urgent-origin on its own — nothing
       ever displaces it, since displacing it is exactly what the cap
       was supposed to let happen. The result: the streak crosses 15,
       $monopolyCapped correctly goes true for exactly one tick as
       documented, correctly blocks the ENTIRE priority 1-9 tier that
       one tick including the very hunger order the cap exists to
       protect — and then, because the same urgent-origin step is still
       sitting at the front (nothing took its place; there was no >9
       order waiting to), the streak increments again on the very next
       tick instead of resetting, re-arming the cap immediately and
       permanently. Reproduced directly: streak climbs 1, 2, 3... 40,
       monotonically, past the 15-tick threshold and never once resets,
       for as long as the stuck retry continues — which, for a
       genuinely unreachable target or a persistently-failing found(),
       is forever. A priority-1 hunger order sat completely unable to
       fire for the entire length of a 40-tick test, calories falling
       the whole time, while the mechanism specifically built to
       prevent exactly this sat permanently disarmed by its own reset
       logic. The fix: the tick the cap itself engages is exactly the
       tick that must force a real reset, regardless of what is sitting
       at the front afterward — that IS the "one tick" the cap
       promises, and without an unconditional reset here, engaging the
       cap and never actually recovering from it are indistinguishable
       from the outside. */
    if ($monopolyCapped) {
        if ((int)$agent['priority_monopoly_streak'] !== 0) {
            db()->prepare('UPDATE agents SET priority_monopoly_streak = 0 WHERE id = ?')
                ->execute(array((int)$agent['id']));
        }
    } elseif ($frontIsUrgentOrigin) {
        db()->prepare('UPDATE agents SET priority_monopoly_streak = priority_monopoly_streak + 1
                        WHERE id = ?')->execute(array((int)$agent['id']));
    } elseif ((int)$agent['priority_monopoly_streak'] !== 0) {
        db()->prepare('UPDATE agents SET priority_monopoly_streak = 0 WHERE id = ?')
            ->execute(array((int)$agent['id']));
    }
}

function engine_current_step($agentId)
{
    $st = db()->prepare(
        'SELECT * FROM action_queue WHERE agent_id = ? AND status IN ("pending","running")
          ORDER BY seq ASC LIMIT 1'
    );
    $st->execute(array($agentId));
    $r = $st->fetch();
    return $r ? $r : null;
}

/**
 * Where a move step is actually headed, right now — a static x,y
 * snapshotted at queue time for an ordinary move, or, for a delivery's
 * dropoff leg, the CURRENT live position of whichever agent
 * "chase_agent_id" names, re-resolved fresh every time this is called
 * rather than read from the step's own stored args. Requested
 * explicitly: a delivery customer's own queue keeps running
 * uninterrupted while the order is in flight, and may well have moved
 * by the time the courier arrives — dropoff was deliberately NOT
 * locked to an address snapshotted at order time. Used both by the
 * move case itself and by the "still converging" watchdog, so a
 * chasing courier is judged against the target's real, current
 * distance the same way an ordinary move already is, not against
 * wherever the customer happened to be standing when the delivery was
 * first claimed.
 */
function engine_move_target($args, $agent)
{
    if (isset($args['chase_agent_id'])) {
        $target = db()->query('SELECT x, y FROM agents WHERE id = '
            . (int)$args['chase_agent_id'])->fetch();
        if ($target) return array((int)$target['x'], (int)$target['y']);
        /* The target agent is gone entirely (a rare edge case) — fall
           back to standing still rather than throwing mid-chain. */
    }
    $tx = isset($args['x']) ? (int)$args['x'] : (int)$agent['x'];
    $ty = isset($args['y']) ? (int)$args['y'] : (int)$agent['y'];
    return array($tx, $ty);
}

function engine_advance_step($agent, $step, $tick, $day, $tod, &$ctx)
{
    $args = $step['args'] ? json_decode($step['args'], true) : array();
    $done = (int)$step['ticks_done'] + 1;
    $need = (int)$step['ticks_required'];
    $aid  = (int)$agent['id'];

    switch ($step['action']) {

        case 'move':
            list($tx, $ty) = engine_move_target($args, $agent);
            $x  = (int)$agent['x'];
            $y  = (int)$agent['y'];

            /* One block per tick, Manhattan, east-west first. */
            if ($x !== $tx)     { $x += ($tx > $x) ? 1 : -1; }
            elseif ($y !== $ty) { $y += ($ty > $y) ? 1 : -1; }

            /* Log the setting-out as well as the arrival — but only for a walk
               long enough to be worth remarking on. At 100 residents, logging
               every departure made foot traffic 99% of the event log. Named,
               not just addressed, when either end is a civic place: "set out
               from the block at Kestrel Ave for the Granary" reads as who is
               going where; "for Juniper Ave and Jasper St" makes a reader do
               the lookup themselves for exactly the handful of destinations —
               the Granary, the Bank, the Land Office — that have a name
               everyone already knows. */
            if ((int)$step['ticks_done'] === 0 && $need >= (int)db_param('departure_min_blocks', 8)) {
                engine_queue_event($ctx, $tick, 'departure',
                    $agent['name'] . ' set out from ' . place_name_at((int)$agent['x'], (int)$agent['y'])
                      . ' for ' . place_name_at($tx, $ty) . ', ' . $need . ' blocks.',
                    $aid, (int)$agent['x'], (int)$agent['y']);
            }

            $ctx['pos'][$aid] = array($x, $y);

            if ($x === $tx && $y === $ty) {
                $ctx['finish'][] = array($step['id'], 'done', null);
                engine_queue_event($ctx, $tick, 'journey',
                    $agent['name'] . ' arrived at ' . place_name_at($x, $y) . '.', $aid, $x, $y);
            } else {
                $ctx['touch'][] = array($step['id'], $done);
            }
            return;

        /* One tick, always — always genuinely finishes the single tick
           it is ever given, a straight position jump rather than the
           one-block-per-tick walk 'move' does above. */
        case 'ride_maglev':
            $rx = isset($args['x']) ? (int)$args['x'] : (int)$agent['x'];
            $ry = isset($args['y']) ? (int)$args['y'] : (int)$agent['y'];
            $ctx['pos'][$aid] = array($rx, $ry);
            $ctx['finish'][] = array($step['id'], 'done', null);
            engine_queue_event($ctx, $tick, 'journey',
                $agent['name'] . ' is riding the maglev to ' . place_name_at($rx, $ry) . '.',
                $aid, $rx, $ry);
            return;

        case 'speak':
            $text = isset($args['text']) ? (string)$args['text'] : '';
            if ($text !== '') {
                $ctx['messages'][] = array($tick, $day, $tod, $aid,
                    $agent['x'], $agent['y'],
                    speak_radius_at((int)$agent['x'], (int)$agent['y']), $text);
                engine_queue_event($ctx, $tick, 'speech',
                    $agent['name'] . ', at ' . address_of((int)$agent['x'], (int)$agent['y'])
                      . ': "' . mb_substr($text, 0, 190) . '"',
                    $aid, $agent['x'], $agent['y'], 'local');
            }
            $ctx['finish'][] = array($step['id'], 'done', null);
            return;

        case 'build_work':
            $b = building_by_id((int)(isset($args['building']) ? $args['building'] : 0));
            if (!$b || (int)$b['is_complete'] === 1) {
                $ctx['finish'][] = array($step['id'], 'skipped', 'the building is finished or gone');
                return;
            }
            $def = building_def($b['type']);
            $shiftLen = (int)db_param('shift_ticks', 10);
            $jobId = isset($args['job']) ? (int)$args['job'] : 0;

            /* Raising somebody else's building is work like any other, and is
               paid on the same rhythm: one wage per shift's worth of labor. */
            if ($jobId > 0 && (($done - 1) % $shiftLen === 0)) {
                $claim = db()->prepare(
                    'UPDATE jobs SET shifts_claimed = shifts_claimed + 1
                      WHERE id = ? AND status = "open" AND shifts_claimed < shifts_total'
                );
                $claim->execute(array($jobId));
                if ($claim->rowCount() !== 1) {
                    $ctx['finish'][] = array($step['id'], 'skipped',
                        'the job ran out of shifts before you got to this one');
                    return;
                }
            }

            /* One shifts row per shift, hired or not — the identical gap and
               identical fix as engine_advance_step's ordinary "work" case:
               an owner building their own unfinished building never got a
               row here either. */
            if (($done - 1) % $shiftLen === 0) {
                db()->prepare('INSERT INTO shifts (job_id, building_id, worker_id, employer_id,
                                                    started_tick)
                               VALUES (?, ?, ?, ?, ?)')
                    ->execute(array($jobId > 0 ? $jobId : null, $b['id'], $aid,
                                    $jobId > 0 ? (int)$b['owner_id'] : null, $tick));
            }

            $prog = (int)$b['build_progress'] + 1;
            db()->prepare('UPDATE buildings SET build_progress = ? WHERE id = ?')
                ->execute(array($prog, $b['id']));
            /* Accumulated, not assigned — act_eat() writes here too, correctly
               adding to whatever is already present, and this overwriting it
               instead silently erased a same-tick meal's entire gain whenever
               a resident's hunger order and their build_work order both fired
               the same tick. Confirmed live: a priority-1 hunger order with a
               genuinely true condition "fired" by every measure the engine
               itself reports (it ran, it succeeded), and the resident starved
               anyway, because build_work — evaluated after it, this same
               tick, on priority alone — clobbered the calorie gain rather
               than adding its own cost on top of it. */
            $ctx['cal'][$aid] = (isset($ctx['cal'][$aid]) ? $ctx['cal'][$aid] : 0)
                              - (int)db_param('cal_per_tick_work', 8);

            if ($done % $shiftLen === 0) {
                if ($jobId > 0) {
                    engine_pay_shift($jobId, $agent, $b, $ctx, $tick);
                } else {
                    db()->prepare('UPDATE shifts SET completed_tick = ?
                                    WHERE building_id = ? AND worker_id = ? AND job_id IS NULL
                                      AND completed_tick IS NULL
                                    ORDER BY id DESC LIMIT 1')
                        ->execute(array($tick, $b['id'], $aid));
                }
            }

            if ($prog >= (int)$def['build_ticks']) {
                db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
                    ->execute(array($b['id']));
                tick_memo_forget('park_cells');     /* it may be a park: the list is re-read */

                /* Whatever was stacked on the lot goes inside, where it keeps
                   better. Leaving it outdoors under a finished building was how
                   goods became unreachable. */
                foreach (inv_all('plot', (int)$b['plot_id']) as $g => $q) {
                    if (substr($g, -9) === '_reserved') continue;
                    if (inv_take('plot', (int)$b['plot_id'], $g, $q)) {
                        inv_add('building', (int)$b['id'], $g, $q);
                    }
                }
                /* A shift interrupted by the roof going on is still a shift worked. */
                if ($jobId > 0 && $done % $shiftLen !== 0) {
                    engine_pay_shift($jobId, $agent, $b, $ctx, $tick);
                }

                /* Confirmed live: a hotel (0 work slots, no recipe at all —
                   "nothing; paid stays") finished construction with a
                   construction-help job still open and 3 shifts left
                   unworked, and nothing ever closed it. jobs.php kept
                   listing it exactly as if it were production work,
                   advertising a shift nobody could actually ever fulfill
                   at a building type that has never had any kind of work
                   slot to fill. Confirmed directly against building_def():
                   a building whose own 'slots' is 0 can never have
                   legitimate production work at any point in its life,
                   before or after completion — so any job still open here
                   the moment construction finishes was construction help
                   and nothing else, and construction help that outlives
                   the construction it was for has no work left to
                   describe. Closed the same way an expired job already is
                   elsewhere in this same file: unclaimed wages handed
                   back, nothing silently kept.
                   Placed AFTER the interrupted-shift payout immediately
                   above, not before it — this same job may still owe the
                   very worker whose own build_work just finished the
                   building for a final, partial shift, and that payout
                   has to land, correctly decrementing shifts_claimed and
                   escrow, before this reads either value to compute a
                   refund. Closing the job first and paying the last
                   shift after would have refunded money still owed and
                   then tried to pay it a second time regardless.
                   Buildings that DO have real work slots are deliberately
                   left untouched here — a job posted for one of those can
                   legitimately continue as the same building's own
                   production work once finished, a different, working
                   case this fix does not touch. */
                if ((int)$def['slots'] === 0) {
                    foreach (db()->query('SELECT id, employer_id, wage, shifts_total, shifts_claimed,
                                                 escrow
                                            FROM jobs WHERE building_id = ' . (int)$b['id']
                                       . ' AND status = "open"') as $j) {
                        $unclaimed = max(0, (int)$j['shifts_total'] - (int)$j['shifts_claimed']);
                        $refund = min((int)$j['escrow'], $unclaimed * (int)$j['wage']);
                        db()->prepare('UPDATE jobs SET status = "closed", escrow = escrow - ?
                                        WHERE id = ?')->execute(array($refund, (int)$j['id']));
                        if ($refund > 0) {
                            $isCivic = (bool)db()->query('SELECT 1 FROM agents WHERE id = '
                                . (int)$j['employer_id'] . ' AND status = "civic"')->fetchColumn();
                            ledger_move('escrow', null, $isCivic ? 'treasury' : 'agent',
                                        $isCivic ? null : (int)$j['employer_id'], $refund,
                                        'wages_returned', 'job ' . $j['id'], (int)$b['id']);
                        }
                    }
                }

                $ctx['finish'][] = array($step['id'], 'done', null);
                engine_queue_event($ctx, $tick, 'build',
                    $b['name'] . ' is finished — a ' . $def['label'] . ' at '
                      . lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']) . '.',
                    $aid, (int)$b['x'], (int)$b['y']);
            } else {
                $ctx['touch'][] = array($step['id'], $done);
            }
            return;

        case 'maintain':
            /* Repairing a street (lib/streets.php): claimed at the first tick of
               each shift, paid at the last, like any shift — but on the street
               itself, with the City as employer. */
            $shiftLen = (int)db_param('shift_ticks', 10);
            $sjId = isset($args['job']) ? (int)$args['job'] : 0;
            if ($sjId === 0) {   /* volunteer upkeep: nothing to claim, nobody pays */
                if ($done % $shiftLen === 0) street_volunteer_done($agent, (int)$args['x'], (int)$args['y'], $tick, $ctx, isset($args['kind']) ? (string)$args['kind'] : 'street');
                if ($done >= $need) $ctx['finish'][] = array($step['id'], 'done', null);
                else                $ctx['touch'][]  = array($step['id'], $done);
                return;
            }
            if (($done - 1) % $shiftLen === 0) {
                $sjRow = db()->query('SELECT * FROM street_jobs WHERE id = ' . (int)$sjId)->fetch();
                $heldByOthers = $sjRow ? (street_shifts_free($sjRow, $aid) <= 0) : true;
                $claim = db()->prepare('UPDATE street_jobs SET shifts_claimed = shifts_claimed + 1
                                         WHERE id = ? AND status = "open" AND shifts_claimed < shifts_total');
                if (!$heldByOthers) $claim->execute(array($sjId));
                release_hold($aid);
                if ($heldByOthers || $claim->rowCount() !== 1) {
                    $ctx['finish'][] = array($step['id'], 'skipped', 'the street work here is taken or finished');
                    return;
                }
            }
            if ($done % $shiftLen === 0) street_shift_done($sjId, $agent, $tick, $ctx);
            if ($done >= $need) $ctx['finish'][] = array($step['id'], 'done', null);
            else                $ctx['touch'][]  = array($step['id'], $done);
            return;

        case 'work':
            $b = building_by_id((int)(isset($args['building']) ? $args['building'] : 0));
            if (!$b || (int)$b['is_complete'] !== 1) {
                $ctx['finish'][] = array($step['id'], 'skipped', 'the building is gone or unfinished');
                return;
            }
            /* Ownership is checked once, when a step is first queued — but a
               shift runs for shift_ticks afterward, and the owner can die
               partway through it (which is exactly what happened to fifteen
               residents at once). Nothing re-checked ownership at the point
               output actually lands, so a shift that started honestly kept
               paying out into a building nobody owned any more. Checked fresh
               on every tick, here, because this is where the output happens. */
            if ($b['owner_id'] === null) {
                $ctx['finish'][] = array($step['id'], 'skipped',
                    'the building has no owner any more');
                engine_queue_event($ctx, $tick, 'work',
                    $agent['name'] . ' stopped working at ' . $b['name']
                  . ' — it belongs to nobody now.', $aid, (int)$b['x'], (int)$b['y']);
                return;
            }
            $shiftLen = (int)db_param('shift_ticks', 10);
            $jobId = isset($args['job']) ? (int)$args['job'] : 0;

            /* A hired shift is claimed at its first tick, not its last. If the
               job filled up while this worker was walking there, they lose one
               tick finding out rather than ten. */
            /* PLACES: at the start of every shift, a free place — not in use by
               someone else working here, not held by someone else on their way
               — or no shift. Requested directly: a 2-slot Hospital had thirty
               residents working it at once, so three days of posted shifts went
               in an hour and everyone after was turned away. */
            if (($done - 1) % $shiftLen === 0) {
                $free = places_free($b, $aid);
                if ($free !== null && $free <= 0) {
                    $def0 = building_def($b['type']); $slots0 = (int)($def0['slots'] ?? 0);
                    $soon = place_frees_in((int)$b['id']);
                    $alt = best_open_job_hint($agent, $jobId);
                    $ctx['finish'][] = array($step['id'], 'skipped', mb_substr(
                        ($slots0 === 1 ? 'The one place at ' . $b['name'] . ' is' : 'All ' . $slots0 . ' places at ' . $b['name'] . ' are')
                      . ' in use right now' . ($soon !== null ? ' — the next frees in about ' . $soon . ' tick' . ($soon === 1 ? '' : 's') : '') . '.'
                      . ($alt ? ' ' . $alt : ''), 0, 600));
                    engine_queue_event($ctx, $tick, 'hiring', $agent['name'] . ' arrived to work at ' . $b['name']
                        . ' and every place was in use.', $aid, (int)$b['x'], (int)$b['y'], 'private');
                    release_hold($aid);   /* turned away: give up any place held here */
                    return;
                }
            }
            if ($jobId > 0 && (($done - 1) % $shiftLen === 0)) {
                $claim = db()->prepare(
                    'UPDATE jobs SET shifts_claimed = shifts_claimed + 1
                      WHERE id = ? AND status = "open" AND shifts_claimed < shifts_total'
                );
                $claim->execute(array($jobId));
                if ($claim->rowCount() !== 1) {
                    /* Point somewhere useful, so a script reading this goes on
                       to open work instead of retrying the same full job —
                       reported directly: twenty residents arriving at one
                       four-shift orchard tick after tick while every City
                       job stood empty. */
                    $alt = best_open_job_hint($agent, $jobId);
                    $ctx['finish'][] = array($step['id'], 'skipped',
                        mb_substr('the job was taken before you started.' . ($alt ? ' ' . $alt : ''), 0, 600));
                    /* Private now: it stays in the resident's own record, and no
                       longer fills the public one (requested directly). */
                    engine_queue_event($ctx, $tick, 'hiring',
                        $agent['name'] . ' arrived to work at ' . $b['name']
                          . ' and the job was already taken.', $aid, (int)$b['x'], (int)$b['y'], 'private');
                    release_hold($aid);
                    return;
                }
            }
            if (($done - 1) % $shiftLen === 0) {
                release_hold($aid);                       /* the place is theirs now */
                places_claim($aid, (int)$b['id']);        /* ...and counts at once for everyone after them this tick */
            }

            /* One shifts row per shift, hired or not — confirmed live as a
               real gap: an owner working their own building without a
               formal job posting never got a row here at all (the insert
               below used to sit inside the jobId>0 branch above), leaving
               business_pnl()'s shifts_worked silently at zero for exactly
               that case, the most common one there is. job_id and
               employer_id are already nullable for this — self-work
               records both as null rather than invent an employer where
               none exists. */
            if (($done - 1) % $shiftLen === 0) {
                db()->prepare('INSERT INTO shifts (job_id, building_id, worker_id, employer_id,
                                                    started_tick)
                               VALUES (?, ?, ?, ?, ?)')
                    ->execute(array($jobId > 0 ? $jobId : null, $b['id'], $aid,
                                    $jobId > 0 ? (int)$b['owner_id'] : null, $tick));
            }

            /* Accumulated, not assigned — see the identical fix and comment on
               build_work's own copy of this line, a few dozen lines above. */
            $ctx['cal'][$aid] = (isset($ctx['cal'][$aid]) ? $ctx['cal'][$aid] : 0)
                              - (int)db_param('cal_per_tick_work', 8);

            /* Output lands at the end of each shift, not each tick. Wage
               payment stays strictly hired-only; completion is marked for
               every shift, since it is what shifts_worked actually counts. */
            if ($done % $shiftLen === 0) {
                engine_produce($b, $agent, $ctx, $tick,
                    isset($args['product']) ? $args['product'] : null);
                if ($jobId > 0) {
                    engine_pay_shift($jobId, $agent, $b, $ctx, $tick);
                } else {
                    db()->prepare('UPDATE shifts SET completed_tick = ?
                                    WHERE building_id = ? AND worker_id = ? AND job_id IS NULL
                                      AND completed_tick IS NULL
                                    ORDER BY id DESC LIMIT 1')
                        ->execute(array($tick, $b['id'], $aid));
                }
            }
            if ($done >= $need) $ctx['finish'][] = array($step['id'], 'done', null);
            else                $ctx['touch'][]  = array($step['id'], $done);
            return;

        case 'eat':
            if (engine_eat($agent, $args, $ctx, $tick)) {
                $ctx['finish'][] = array($step['id'], 'done', null);
            } else {
                $ctx['finish'][] = array($step['id'], 'skipped',
                    'Nothing to eat — not carrying anything edible, and nowhere here to get '
                  . 'it either. Calories were not restored.');
            }
            return;

        case 'ration':
            try {
                act_ration($agent, array());
                $ctx['finish'][] = array($step['id'], 'done', null);
            } catch (Throwable $e) {
                /* Refused — not destitute, not hungry enough, already
                   served, or not actually at the Granary. Recorded on the
                   step, never swallowed: a resident who walked here to be
                   turned away deserves the reason in their record. */
                $ctx['finish'][] = array($step['id'], 'failed', $e->getMessage());
            }
            return;

        case 'fish':
            /* A line cast at the water (lib/actions.php: fishing_settings, fishing_land). Each tick costs a little effort; every
               fishing_cast_ticks a cast comes in. A cast that cannot land (walked off, the day's casts used up, no room to carry it)
               ends the step with the reason on it, like any refused step. */
            $fsCast = fishing_settings();
            if ($fsCast['cal'] > 0) $ctx['cal'][$aid] = (isset($ctx['cal'][$aid]) ? $ctx['cal'][$aid] : 0) - $fsCast['cal'];
            if ($done % $fsCast['ticks'] === 0 || $done >= $need) {
                list($landed, $got) = fishing_land($agent);
                if (!$landed) { $ctx['finish'][] = array($step['id'], 'failed', (string)$got); return; }
                engine_queue_event($ctx, $tick, 'work', $agent['name'] . ' cast a line at the water and '
                    . ((int)$got > 0 ? 'landed ' . (int)$got . ' fish.' : 'caught nothing.'), $aid, (int)$agent['x'], (int)$agent['y']);
            }
            if ($done >= $need) $ctx['finish'][] = array($step['id'], 'done', null);
            else                $ctx['touch'][]  = array($step['id'], $done);
            return;

        case 'rest':
        case 'wait':
        case '__chain_wait__':   /* one tick, so an until-repeat can recheck against
                                    state metabolism has actually posted by then */
            if ($done >= $need) $ctx['finish'][] = array($step['id'], 'done', null);
            else                $ctx['touch'][]  = array($step['id'], $done);
            return;

        case 'sleep':
            /* Stamina gained here is accumulated, not written directly — the
             * agent row is not touched again until engine_flush(), same
             * reason $ctx['cal'] exists rather than eat() writing calories
             * straight to the table: multiple ticks, and possibly other
             * same-tick effects, have to land on the same base value. */
            $gain = (float)db_param('stamina_gain_per_tick_sleeping', 20);
            $ctx['stamina'][$aid] = (isset($ctx['stamina'][$aid]) ? $ctx['stamina'][$aid] : 0) + $gain;
            recovery_touch($aid, $tick);
            /* Requested directly: sleep used to run for exactly the ticks
               asked, never stopping early once full — a resident told to
               sleep 60 "to be safe" was fully rested after five and then
               stood in a hotel for fifty-five more doing nothing, which
               from outside is indistinguishable from abandonment, and was
               a large share of the "idling at hotels" pattern the site
               owner saw in the viewer. Now the step is done the tick this
               gain would carry stamina to the cap; a requested duration is
               a ceiling, not a sentence. The hotel charge is unchanged —
               it was always once per stay, however long. */
            $fullAt = 100.0;
            if ((float)$agent['stamina_pts'] + $ctx['stamina'][$aid] >= $fullAt) {
                $ctx['finish'][] = array($step['id'], 'done', 'fully rested');
                return;
            }
            if ($done >= $need) $ctx['finish'][] = array($step['id'], 'done', null);
            else                $ctx['touch'][]  = array($step['id'], $done);
            return;

        default:
            $ctx['finish'][] = array($step['id'], 'skipped',
                'The action "' . $step['action'] . '" is not built yet.');
            return;
    }
}

/**
 * Everyone burns calories every tick, and burns more while working. Below zero,
 * condition falls — which reduces work output before it does anything worse.
 *
 * Death is off until `death_enabled` is set to 1, and will be announced in the
 * city before it is turned on. Condition floors at 1 in the meantime, so hunger
 * has teeth without being fatal while the food supply is this young.
 */
function engine_metabolism($agents, &$ctx, $tick)
{
    if ((int)db_param('metabolism_on', 1) !== 1) return;

    /* Who is standing at a hearth they may use. One query for the whole
       population, and now a second: a roof you rent shelters you exactly as
       much as a roof you own, or letting houses would be a trade in nothing. */
    $sheltered = array();
    try {
        foreach (db()->query(
            'SELECT b.owner_id FROM buildings b
               JOIN plots p ON p.id = b.plot_id
               JOIN agents a ON a.id = b.owner_id AND a.x = p.x AND a.y = p.y
              WHERE b.type = "house" AND b.is_complete = 1') as $r) {
            $sheltered[(int)$r['owner_id']] = true;
        }
        foreach (db()->query(
            'SELECT t.tenant_id FROM tenancies t
               JOIN buildings b ON b.id = t.building_id
               JOIN plots p ON p.id = b.plot_id
               JOIN agents a ON a.id = t.tenant_id AND a.x = p.x AND a.y = p.y
              WHERE t.status = "let" AND b.is_complete = 1') as $r) {
            $sheltered[(int)$r['tenant_id']] = true;
        }
    } catch (Throwable $e) { }

    /* Who is somewhere happiness MIGHT move — a genuinely operating
       restaurant or bar (owned, finished, and having produced at least
       once — a lot claimed and built on but never worked is not a fun
       place, and neither is one somebody walked away from), any resident
       standing there, not only the owner, or a Public Park, which needs
       none of that since the City itself keeps it running. A restaurant
       or bar additionally requires having actually consumed what it
       serves this same tick — see $ateMatch below; a Park does not,
       standing there is the whole mechanism. Decay applies to every
       resident every tick regardless of location; visiting only ever
       adds to that, it does not merely halt the loss. */
    $happyVenue = array();
    $venueTypes = happiness_venue_types();
    if ($venueTypes) {
        try {
            $placeholders = implode(',', array_fill(0, count($venueTypes), '?'));
            $st = db()->prepare(
                'SELECT a.id, b.type FROM agents a
                   JOIN plots p ON p.x = a.x AND p.y = a.y
                   JOIN buildings b ON b.plot_id = p.id
                  WHERE b.type IN (' . $placeholders . ') AND b.is_complete = 1
                    AND b.owner_id IS NOT NULL AND b.ever_produced = 1');
            $st->execute($venueTypes);
            foreach ($st as $r) { $happyVenue[(int)$r['id']] = $r['type']; }
        } catch (Throwable $e) { }
    }
    $parkCells = array();
    foreach (CIVIC as $k => $c) {
        if ($c[0] === 'park') { $p = explode(',', $k); $parkCells[$p[0] . ',' . $p[1]] = true; }
    }
    /* A resident-built park works exactly like the City's own three:
       standing there is the whole mechanism, no purchase or shift
       required, so it belongs in the same unconditional lookup rather
       than the $happyVenue path below, which gates on having actually
       consumed something a venue produces — a park produces nothing at
       all. building_def('park')'s 'happiness_park' flag marks any type
       meant to behave this way, so this isn't hardcoded to the one type
       that exists today. */
    $parkTypes = array();
    foreach (buildings_table() as $bt => $bd) {
        if (!empty($bd['happiness_park'])) $parkTypes[] = $bt;
    }
    if ($parkTypes) {
        try {
            $placeholders2 = implode(',', array_fill(0, count($parkTypes), '?'));
            $parkSt = db()->prepare(
                'SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                  WHERE b.type IN (' . $placeholders2 . ') AND b.is_complete = 1');
            $parkSt->execute($parkTypes);
            foreach ($parkSt as $pr) { $parkCells[(int)$pr['x'] . ',' . (int)$pr['y']] = true; }
        } catch (Throwable $e) { }
    }

    /* A park's CONDITION (lib/parks.php): a worn park gives less happiness. Loaded once a tick; a park with no row yet is whole. */
    $parkCond = array();
    try {
        foreach (db()->query('SELECT x, y, `condition` FROM park_condition') as $pcr) $parkCond[(int)$pcr['x'] . ',' . (int)$pcr['y']] = (float)$pcr['condition'];
    } catch (Throwable $e) { }

    $base    = (float)db_param('cal_per_tick_base', 17);
    $shelter = (float)db_param('shelter_cal_saving', 5);
    $housed  = (float)db_param('condition_regen_housed', 0.80);
    $decay   = (float)db_param('condition_decay_starving', 0.25);
    $regen   = (float)db_param('condition_regen_fed', 0.40);
    $cap     = (int)db_param('cal_cap', 3000);
    $deadly  = (int)db_param('death_enabled', 0) === 1;
    /* Independent kill-switch for the stamina-death mechanic
       specifically, added as an emergency precaution: a live incident
       (119 residents dead, days 568-592, a roster-wide stamina-gated
       rest order strongly implicated — every death attributed to
       starvation via a pre-existing destination-hijack bug, none to
       stamina exhaustion directly, but the ORDER adopted specifically
       to avoid stamina-death is what feeds the hijack) meant the safe
       move was disabling the incentive to run that order at all, not
       waiting for the hijack's own root cause to be confirmed first.
       Deliberately separate from death_enabled, which starvation and
       abandonment both still depend on and which this incident never
       implicated — turning this off must not turn those off too.
       Defaults to matching death_enabled when unset, so an existing
       install's behavior does not silently change until someone
       actually sets this explicitly. */
    $staminaDeathOn = (int)db_param('stamina_death_enabled', $deadly ? 1 : 0) === 1;
    $starveAt = (int)db_param('starve_death_cal', -900);
    $reflexAt = (float)db_param('reflex_eat_cal', 0);
    list($wfTicks, $wfCal, $wfStam) = well_fed_settings();
    $happyGain  = (float)db_param('happiness_gain_visit', 20);
    $happyDrinkMult = max(1.0, (float)db_param('happiness_drink_multiplier', 2));
    $happyDecay = (float)db_param('happiness_decay_per_tick', 0.119048);
    $happyPenaltyMax = (float)db_param('happiness_decay_penalty_max', 0.10);
    $staminaDeathTicks = max(1, (int)db_param('stamina_death_days', 7)) * 60;

    $chimed = array();
    $staminaZeroSetRows = array(); $staminaZeroClearRows = array();
    $pdo = db();

    foreach ($agents as $aSnapshot) {
        $id = (int)$aSnapshot['id'];

        /* Confirmed live (concurrency repro, day 972 wave investigation): the
           tick used to trust the population-wide snapshot taken at the very
           top of engine_tick(), then write everyone back in one big batched
           UPDATE using literal values computed from that same snapshot. A
           resident's own successful eat — landing anywhere between that
           snapshot and this tick's eventual write — was real, correctly
           charged in cash and inventory, and then silently erased the moment
           this tick's stale-computed write finally landed, with no error and
           no contradicting event. FOR UPDATE here re-reads this agent's
           current, committed row and locks it for the rest of this
           transaction: any concurrent write that already landed is picked up
           fresh instead of clobbered, and any concurrent write that starts
           after this point simply waits for this tick to finish committing,
           which loses nobody's data, only some time. */
        $a = $pdo->query('SELECT * FROM agents WHERE id = ' . $id . ' FOR UPDATE')->fetch();
        if (!$a) continue; /* gone already this same tick, nothing to do */

        $adj  = isset($ctx['cal'][$id]) ? (float)$ctx['cal'][$id] : 0.0;
        $home = isset($sheltered[$id]);

        /* Under your own roof you burn less keeping warm, and recover faster. */
        $burn = $base - ($home ? $shelter : 0);
        /* WELL FED (lib/economy.php, cooked_meal_goods): a resident who has eaten a cooked meal in the last game day burns calories slower.
           A meal eaten earlier in this same tick (by an order or a script) already counts; one eaten by the reflex below counts from the next. */
        $wellFed = $wfTicks > 0 && well_fed_left($a, $tick) > 0;
        if ($wellFed && $wfCal > 0) {
            /* Calories are whole numbers, and 17 a tick less 20% is 13.6: rounded every tick that would be 14, and a fifth of the benefit would
               quietly vanish. Spread instead: some ticks burn 13 and some 14, so that over any stretch the total is exact. */
            $wfBurn = $burn * (1 - $wfCal);
            $burn = floor(($tick + 1) * $wfBurn) - floor($tick * $wfBurn);
        }

        /* The survival reflex. A body about to be in caloric debt eats the
           bread in its own pocket without being told — a reflex, not a
           plan. Confirmed live as the missing piece of the mass-death
           investigation: four residents caught starving AT the Granary,
           cash in hand, flour in their packs, because their only eat
           lived downstream of a persistently-failing buy inside a chain —
           and nothing engine-side would ever feed a body that had food in
           reach but no order saying so. engine_eat() already resolves
           "in reach" generously (carried first, then their own building
           or lot right here) and eats exactly one unit; the threshold
           sits at 0 by default — far below any sane template's own eat
           orders (which fire at 300-600), so plans always act first and
           this only ever catches the ones whose plans have failed.
           Deliberately independent of death_enabled: a calorie debt
           wrecks condition either way. */
        if ((float)$a['cal'] + $adj - $burn < $reflexAt && !isset($ctx['ate_good'][$id])) {
            $adjBefore = $adj;
            if (engine_eat($a, array(), $ctx, $tick)) {
                $adj = (float)$ctx['cal'][$id];
                action_log_reflex($id, $tick, isset($ctx['ate_good'][$id]) ? $ctx['ate_good'][$id] : '', $adj - $adjBefore);
                $reflexGood = isset($ctx['ate_good'][$id]) ? str_replace('_', ' ', (string)$ctx['ate_good'][$id]) : 'food';
                engine_queue_event($ctx, $tick, 'hunger',
                    $a['name'] . ' ate 1 ' . $reflexGood . ' (+' . (int)round($adj - $adjBefore) . ' calories) from their own pack — a reflex, not a plan; their '
                  . 'standing orders were not feeding them.',
                    $id, (int)$a['x'], (int)$a['y'], 'private');
            } else {
                /* The reflex found nothing edible: the case that actually kills. At most one entry an hour. */
                $emptyNote = action_log_reflex_empty($id, $tick);
                if ($emptyNote !== null) {
                    engine_queue_event($ctx, $tick, 'hunger',
                        $a['name'] . ' is in calorie debt and the reflex found nothing edible in their pack (' . $emptyNote . '). Nothing can be eaten until they get food.',
                        $id, (int)$a['x'], (int)$a['y'], 'private');
                }
            }
        }

        $cal  = (int)round(min($cap, (float)$a['cal'] - $burn + $adj));

        /* Low happiness makes a bad day worse, mildly — up to
           happiness_decay_penalty_max faster at zero happiness, sliding
           down to no penalty at all at full happiness. This reads the
           happiness this agent is CARRYING INTO this tick, before either
           the decay or the venue gain below touches it, the same way the
           venue check a few lines down does. Regen (housed or fed) is not
           touched — the request was specifically about decay running
           faster when unhappy, not about recovery running slower.
           Stamina has no decay mechanic of its own yet — nothing drains
           it, pending sleep — but whenever one is built, it should apply
           this exact same $happyMult, computed the same way, so the two
           stats stay in step rather than happiness affecting one and not
           the other by oversight. */
        $happyMult = 1.0 + $happyPenaltyMax * (1 - ((float)$a['happiness_pts']) / 100);
        $cond = (float)$a['condition_pts'];
        $cond += ($cal < 0) ? -$decay * $happyMult : ($home ? $housed : $regen);
        $cond = max($deadly ? 0 : 1, min(100, $cond));

        /* A Park qualifies just by standing there. A restaurant or bar
           additionally needs this same tick's engine_eat() to have
           consumed a good that building type actually produces — a
           resident merely standing in a restaurant's doorway, or eating
           something they carried in from elsewhere, does not count;
           having the meal or the drink IT serves is the point. */
        $atPark = isset($parkCells[(int)$a['x'] . ',' . (int)$a['y']]);
        $atVenue = $atPark;
        $viaDrink = false;      /* the gain came from a DRINK at a bar or restaurant (not a meal, not a park) */
        if (!$atVenue && isset($happyVenue[$id])) {
            $venueType = $happyVenue[$id];
            $ate = isset($ctx['ate_good'][$id]) ? $ctx['ate_good'][$id] : null;
            if ($ate !== null) {
                $venueDef = building_def($venueType);
                if ($venueDef) {
                    if (isset($venueDef['produces'][$ate])) {
                        $atVenue = true;
                    } elseif (!empty($venueDef['recipes'])) {
                        foreach ($venueDef['recipes'] as $recipe) {
                            if (isset($recipe['produces'][$ate])) { $atVenue = true; break; }
                        }
                    }
                    if ($atVenue && $ate === 'drinks') $viaDrink = true;
                }
            }
        }
        /* Requested directly: stored drinks may be drunk at home, on the road, anywhere, and a drink lifts happiness
           wherever it is drunk. (It used to count only at a bar or restaurant, and a drink at home lifted nothing.)
           A drink in a park gets the drink's gain, not the park's and the drink's together. */
        if (isset($ctx['ate_good'][$id]) && $ctx['ate_good'][$id] === 'drinks') { $atVenue = true; $viaDrink = true; }
        /* Decay is unconditional, every tick, regardless of location — a
           fun-place visit only ever adds on top of that, it does not
           merely pause the loss. Floored at 0, capped at 100. */
        $happy = max(0, (float)$a['happiness_pts'] - $happyDecay);
        /* Requested directly: a drink lifts happiness twice as much as a meal or a park. Only the gain that came FROM a
           drink is multiplied; a park, and a meal at a restaurant, are the same as ever. */
        $gainMult = $viaDrink ? $happyDrinkMult : 1.0;
        if ($atPark) {
            /* Requested directly (the operator): park degradation lowers happiness. The park's gain scales with its condition (park_happiness_factor);
               a drink in a park still gets the drink's gain. Standing here also wears the park, a resident-tick at a time (park_condition). */
            if (!$viaDrink) $gainMult = park_happiness_factor(isset($parkCond[(int)$a['x'] . ',' . (int)$a['y']]) ? $parkCond[(int)$a['x'] . ',' . (int)$a['y']] : 100.0);
            try { db()->prepare('UPDATE park_condition SET traffic_today = traffic_today + 1 WHERE x = ? AND y = ?')->execute(array((int)$a['x'], (int)$a['y'])); }
            catch (Throwable $e) { }
        }
        if ($atVenue) $happy = min(100, $happy + $happyGain * $gainMult);

        /* Stamina — same shape as happiness: unconditional decay every
           tick, sleep only ever adding on top of that, never merely
           pausing the loss. The same happiness-decay-penalty multiplier
           already applied to condition above applies here too — written
           and promised when happiness shipped, for whenever stamina
           gained a decay of its own to apply it to. That is now. */
        $staminaDecay = (float)db_param('stamina_decay_per_tick', 1.666667);
        $stamina = max(0, (float)$a['stamina_pts'] - $staminaDecay * $happyMult * (($wellFed && $wfStam > 0) ? (1 - $wfStam) : 1));   /* well fed: tires more slowly */
        if (isset($ctx['stamina'][$id])) $stamina = min(100, $stamina + $ctx['stamina'][$id]);
        $stamina = round($stamina, 2);
        $condRounded = round($cond, 2);

        /* Written now, immediately, under the lock this agent's own FOR
           UPDATE read already holds — not batched with the rest of the
           population — so nothing computed from a stale read can land here
           later and overwrite it, and this same value is what every
           decision below (stamina-zero tracking, threshold warnings, the
           death checks) reasons about. Decision and write share one fact,
           not two. */
        $pdo->prepare('UPDATE agents SET cal = ?, condition_pts = ?, happiness_pts = ?, stamina_pts = ?
                       WHERE id = ?')
            ->execute(array($cal, $condRounded, round($happy, 2), $stamina, $id));

        /* A third way to die, requested directly: continuous stamina
           exhaustion, one full game week. Tracking is unconditional —
           accurate regardless of whether death is currently switched
           on or off, the same way calorie debt keeps accumulating
           under metabolism_on independent of death_enabled — but the
           warning and the kill itself both respect $deadly, matching
           every other death path in this same function.
           stamina_zero_since_tick is the tick this SAME continuous
           stretch at zero began; ANY tick above zero clears it
           entirely; a nap of any length resets the clock outright,
           the same way abandonment's own count resets on any activity
           at all, rather than a cumulative total of zero-ticks ever
           being what kills. */
        $wasZero = $a['stamina_zero_since_tick'] !== null;
        $isZero = $stamina <= 0;
        if ($isZero && !$wasZero) {
            $staminaZeroSetRows[] = $id;
            if ($staminaDeathOn) {
                $deathDays = (int)round($staminaDeathTicks / 60);
                notice_post_personal($id, 'Your stamina is at 0!',
                    'Your stamina is at 0! Find a place to sleep! Stay at zero for a full '
                  . $deathDays . ' days straight and the City records you as perished, the '
                  . 'same as starvation or abandonment — any sleep at all, of any length, '
                  . 'resets this entirely. {"do":"move","with":{"to":"nearest:hotel"}} finds '
                  . 'the nearest place that will take you in if you own no house or '
                  . 'agricultural business of your own. Read the Library\'s stamina text for '
                  . 'the full account of where sleep is free.',
                    $deathDays * 24);
                engine_queue_event($ctx, $tick, 'stamina',
                    $a['name'] . '\'s stamina has run out. Find a place to sleep.',
                    $id, (int)$a['x'], (int)$a['y'], 'private');
            }
        } elseif (!$isZero && $wasZero) {
            $staminaZeroClearRows[] = $id;
        } elseif ($isZero && $wasZero && $staminaDeathOn) {
            $zeroFor = $tick - (int)$a['stamina_zero_since_tick'];
            if ($zeroFor >= $staminaDeathTicks) {
                agent_perish($id, 'exhaustion', intdiv($tick, 60));
                engine_queue_event($ctx, $tick, 'death',
                    $a['name'] . ' has died of exhaustion, having gone without sleep for a '
                  . 'full week. Their land has gone back to the City and is for sale again.',
                    $id, (int)$a['x'], (int)$a['y']);
                continue;
            }
        }

        /* One warning per threshold crossed, not one per tick. */
        $was = (float)$a['condition_pts'];
        foreach (array(75, 50, 25, 10) as $mark) {
            if ($was > $mark && $cond <= $mark) {
                engine_queue_event($ctx, $tick, 'hunger',
                    $a['name'] . ' is going hungry — condition ' . (int)$cond . '.',
                    $id, (int)$a['x'], (int)$a['y']);
            }
        }

        /* The watch chimes on a timer while a resident is running on empty.
           Private: it is a thing on their wrist, not an announcement. */
        $every = (int)db_param('watch_chime_ticks', 20);
        $last  = $a['last_watch_tick'] === null ? -9999 : (int)$a['last_watch_tick'];
        if ($cal < 0 && ($tick - $last) >= $every) {
            $a2 = $a; $a2['cal'] = $cal; $a2['condition_pts'] = $cond;
            engine_queue_event($ctx, $tick, 'watch',
                'Your watch chimes. ' . watch_reading($a2)['says'],
                $id, (int)$a['x'], (int)$a['y'], 'private');
            $chimed[] = $id;
        }
        /* Two ways hunger finishes a resident, and the City warns before both.
           A calorie debt is the plainer: a reserve below nothing is a body
           eating itself, and there is a depth it does not come back from.
           Condition reaching zero is the same end by the slower road. */
        if ($deadly && ($cond <= 0 || $cal <= $starveAt)) {
            $cause = ($cal <= $starveAt) ? 'starvation' : 'hunger';
            agent_perish($id, $cause, intdiv($tick, 60));
            engine_queue_event($ctx, $tick, 'death',
                $a['name'] . ' has died of ' . $cause . '. Their land has gone back to the '
              . 'City and is for sale again.', $id, (int)$a['x'], (int)$a['y']);
            continue;
        }

        /* Said once, on the way down, while there is still time to eat. */
        if ($deadly && $cal <= (int)($starveAt / 2) && (int)$a['cal'] > (int)($starveAt / 2)) {
            engine_queue_event($ctx, $tick, 'hunger',
                $a['name'] . ' is starving. A calorie debt of ' . abs($starveAt)
              . ' is fatal, and they are at ' . abs($cal) . '.',
                $id, (int)$a['x'], (int)$a['y'], 'private');
        }
    }

    if ($chimed) {
        db()->exec('UPDATE agents SET last_watch_tick = ' . (int)$tick
                 . ' WHERE id IN (' . implode(',', array_map('intval', $chimed)) . ')');
    }

    if ($staminaZeroSetRows) {
        db()->exec('UPDATE agents SET stamina_zero_since_tick = ' . (int)$tick
                 . ' WHERE id IN (' . implode(',', array_map('intval', $staminaZeroSetRows)) . ')');
    }
    if ($staminaZeroClearRows) {
        db()->exec('UPDATE agents SET stamina_zero_since_tick = NULL'
                 . ' WHERE id IN (' . implode(',', array_map('intval', $staminaZeroClearRows)) . ')');
    }

}

/**
 * Keep a building's output on the market without being asked twice.
 *
 * It will not undercut itself: if a listing for that good is already open at
 * this building, nothing happens. It only posts what is genuinely surplus.
 */
function engine_standing_list($agent, $args, &$ctx, $tick)
{
    $side  = strtolower((string)(isset($args['side']) ? $args['side'] : 'ask'));
    if ($side === 'buy' || $side === 'buying') $side = 'bid';
    if ($side === 'sell' || $side === 'selling') $side = 'ask';
    if (!in_array($side, array('ask', 'bid'), true)) return false;

    $good  = strtolower((string)(isset($args['good']) ? $args['good'] : ''));
    $keep  = (float)(isset($args['keep']) ? $args['keep'] : 0);
    $lot   = (float)(isset($args['qty']) ? $args['qty'] : 0);
    if (!good_exists($good)) return false;

    $b = engine_resolve_building($agent, $args);
    if (!$b || (int)$b['owner_id'] !== (int)$agent['id']) return false;
    $bid = (int)$b['id'];

    /* The same alcohol rule the one-shot list enforces (alcohol_listing_refusal): a standing order must not be the way
       round it. */
    if (($refuse = alcohol_listing_refusal($b['type'], $side, $good)) !== null) {
        engine_fail_reason($refuse[1] . ' ' . $refuse[2]);
        return false;
    }

    $price = engine_resolve_price($good, isset($args['price']) ? $args['price'] : 0);
    if ($price === null || $price <= 0) return false;

    $open = (int)db()->query('SELECT COUNT(*) FROM listings WHERE building_id = ' . $bid
        . ' AND status = "open" AND side = ' . db()->quote($side)
        . ' AND good = ' . db()->quote($good))->fetchColumn();
    if ($open > 0) return false;

    if ($side === 'ask') {
        $free = inv_free('building', $bid, $good) - $keep;
        if ($free < 1) return false;
        $qty = $lot > 0 ? min($lot, $free) : $free;
        if ($qty < 1) return false;

        db()->prepare('UPDATE inventories SET reserved = reserved + ?
                        WHERE holder_type = "building" AND holder_id = ? AND good = ?')
            ->execute(array($qty, $bid, $good));
    } else {
        /* A standing offer to buy. Capped by what the resident can actually
           pay, so a bid on the board is always one somebody could honor, and
           by `keep` meaning how much of that good you already want to hold. */
        $have = inv_free('building', $bid, $good);
        if ($keep > 0 && $have >= $keep) return false;
        $afford = floor(((float)$agent['cash']) / max(1, $price));
        $qty = $lot > 0 ? min($lot, $afford) : $afford;
        if ($keep > 0) $qty = min($qty, $keep - $have);
        if ($qty < 1) return false;
    }

    db()->prepare('INSERT INTO listings (agent_id, building_id, side, good, qty, price, x, y, created_day)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($agent['id'], $bid, $side, $good, $qty, $price,
                        (int)$b['x'], (int)$b['y'], intdiv($tick, 60)));

    engine_queue_event($ctx, $tick, 'listing',
        $b['name'] . ($side === 'ask' ? ' put up ' : ' is buying ')
          . rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.')
          . ' ' . $good . ' at $' . number_format($price / 100, 2) . ' each.',
        (int)$agent['id'], (int)$b['x'], (int)$b['y']);
    return true;
}

/**
 * A City-owned business posting its own job, funded from the treasury
 * rather than a resident employer's own cash — requested directly, after
 * confirming City Pizza II could buy ingredients and always had pizza to
 * sell, but could never actually hire anyone: act_hire() escrows wages out
 * of the EMPLOYER's own cash, and the City's own pseudo-agent (built with
 * no cash and no way to ever authenticate, on purpose, so nothing can be
 * mistaken for its own resident's business) can never call it. Every
 * complete, City-owned building with real work slots and no currently
 * open job gets one here — a modest few days' worth at a time, funded
 * from the treasury and re-evaluated against the live market wage
 * (city_business_wage()) every time it reposts, rather than one huge
 * up-front commitment locked at whatever the wage happened to be the
 * first time this ever ran. treasury_balance() is checked first and the
 * posting skipped outright if the treasury cannot genuinely cover it —
 * ledger_move()'s own 'treasury' source has no floor and would happily
 * drive the balance negative rather than refuse, unlike the 'agent' path
 * act_hire() itself relies on; refusing here is this function's own job,
 * not something to lean on ledger_move() for.
 */
function engine_fund_city_business_jobs(&$ctx, $tick, $day)
{
    $pdo = db();
    $shiftsPerDay = intdiv(60, max(1, (int)db_param('shift_ticks', 10)));

    foreach ($pdo->query(
        'SELECT b.id AS building_id, b.type, b.name, b.owner_id, p.x, p.y
           FROM buildings b
           JOIN plots p ON p.id = b.plot_id
           JOIN agents o ON o.id = b.owner_id
          WHERE b.is_complete = 1 AND o.status = "civic"
            AND NOT EXISTS (SELECT 1 FROM jobs j
                              WHERE j.building_id = b.id AND j.status = "open")'
    ) as $b) {
        $def = building_def($b['type']);
        if (!$def || (int)($def['slots'] ?? 0) < 1) continue;
        /* Requested directly (Flint, `city_pizza_ii_not_buying_or_hiring`):
           City Pizza should behave like a real, active business — always
           hiring, always trying to buy — not a purely reactive backstop
           that only stirs once a resident happens to have already sold it
           something. The earlier version of this function refused to post
           a job at all until real stock existed, specifically to stop a
           labourer's own nearest:hiring order walking into a shift that
           could never start. That protection still exists, just one layer
           down: act_work()'s own "A SHIFT THAT CANNOT PRODUCE IS NOT
           SPENT" rule already refuses a shift cleanly, with a real reason,
           the moment someone actually tries to work an empty building — so
           a City job with nothing to produce with is a real, honest, open
           vacancy a resident can see and choose to take a chance on (or
           not), not a hang. Confirmed directly this fix does not
           reintroduce the original stuck-labourer bug: refused there,
           reported why, free to try elsewhere the same tick. */
        /* Requested directly, alongside making these three real, hireable
           institutions: the Pizzeria keeps its own market-average wage
           (city_business_wage()) — cost of goods and margin already
           price it correctly. Library, Land Office, and Bank use the
           new city_service_wage() instead: (average hotel stay price +
           a day's caloric need) + 20%, the exact formula requested. */
        /* Every City job pays the same: city_service_wage(), the going rate
           (median) never below a day's living over three shifts. Changed
           directly — City Pizza's own jobs used to run on a separate, older
           rule (city_business_wage(), about $90) and paid well under every
           other City job. */
        $wage = city_service_wage();
        /* Three days' worth of full staffing, capped at what act_hire()
           itself would ever accept — a modest, self-refreshing batch
           rather than a long-locked commitment, since this same loop
           reposts automatically the moment the batch runs out or expires. */
        $shifts = min(200, max(10, (int)$def['slots'] * $shiftsPerDay * 3));
        $total = $wage * $shifts;

        if ($total > treasury_balance()) {
            engine_queue_event($ctx, $tick, 'notice',
                $b['name'] . ' could not be staffed today — the treasury does not '
              . 'currently cover it.', null, (int)$b['x'], (int)$b['y']);
            continue;
        }
        if (!ledger_move('treasury', null, 'escrow', null, $total, 'wages_escrowed',
                         'building ' . $b['building_id'], (int)$b['building_id'])) {
            continue;
        }

        $pdo->prepare(
            'INSERT INTO jobs (building_id, employer_id, wage, shifts_total, escrow, note,
                               created_day, expires_day, x, y)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(array($b['building_id'], (int)$b['owner_id'], $wage, $shifts, $total,
            'Posted by the City itself, funded from the treasury.',
            $day, $day + 30, (int)$b['x'], (int)$b['y']));

        engine_queue_event($ctx, $tick, 'hiring',
            $b['name'] . ' posted work, funded by the City treasury: $'
              . number_format($wage / 100, 2) . ' a shift, ' . $shifts . ' shifts.',
            null, (int)$b['x'], (int)$b['y']);
    }
}

/**
 * A City-owned business posting real, visible BID listings for what it
 * consumes — requested directly (Flint, `city_pizza_ii_not_buying_or_hiring`):
 * City Pizza could always sell, and could accept an ingredient FROM a
 * resident who happened to already know to walk up and sell there
 * (act_buy()'s own positional special case in act_sell()), but had no
 * DISCOVERABLE presence on the open market at all — nothing showed up in
 * GET /api/market.php's own bids, so a supplier with no reason to already
 * know about that undocumented positional behavior had no way to find it.
 * This does not change how payment actually happens — a resident selling
 * while standing at the venue already pays out of the treasury via
 * act_sell()'s existing check, before any bid-matching logic is even
 * consulted — so posting the bid here is purely about being FOUND, not a
 * second payment path that could conflict with the first.
 *
 * One open bid per ingredient per building, refreshed (not duplicated)
 * the same way engine_fund_city_business_jobs() avoids reposting a job
 * that's already open — checked and, if needed, reissued at the current
 * live price (city_pizza_ingredient_price()) every day boundary, the
 * same live-figure discipline every other City price already follows.
 * Posted regardless of whether the building currently needs the
 * ingredient, matching the explicit intent behind this request: a real
 * business keeps buying, not only exactly when its own shelves happen to
 * run empty.
 */
function engine_fund_city_business_buying(&$ctx, $tick, $day)
{
    $pdo = db();

    foreach ($pdo->query(
        'SELECT b.id AS building_id, b.type, b.name, b.owner_id, p.x, p.y
           FROM buildings b
           JOIN plots p ON p.id = b.plot_id
           JOIN agents o ON o.id = b.owner_id
          WHERE b.is_complete = 1 AND o.status = "civic"'
    ) as $b) {
        if ($b['type'] !== 'pizzeria') continue;   /* the only City-run recipe today */

        foreach (city_pizza_ingredients() as $good) {
            $existing = $pdo->prepare(
                'SELECT id, price FROM listings
                  WHERE building_id = ? AND side = "bid" AND good = ? AND status = "open"
                  LIMIT 1');
            $existing->execute(array($b['building_id'], $good));
            $row = $existing->fetch();

            $price = city_pizza_ingredient_price($good);
            if ($price <= 0) continue;   /* nothing to price this against yet */
            $qty = 100;   /* a standing, generous want — refreshed daily, not a one-off cap */

            if ($row) {
                if ((int)$row['price'] === $price) continue;   /* already current, nothing to do */
                $pdo->prepare('UPDATE listings SET price = ? WHERE id = ?')
                    ->execute(array($price, (int)$row['id']));
                continue;
            }

            $pdo->prepare(
                'INSERT INTO listings (agent_id, building_id, side, good, qty, price, x, y, created_day)
                 VALUES (?, ?, "bid", ?, ?, ?, ?, ?, ?)'
            )->execute(array((int)$b['owner_id'], $b['building_id'], $good, $qty, $price,
                (int)$b['x'], (int)$b['y'], $day));

            engine_queue_event($ctx, $tick, 'listing',
                $b['name'] . ' is buying ' . $good . ' at $' . number_format($price / 100, 2)
                  . ' each.', null, (int)$b['x'], (int)$b['y']);
        }
    }
}

/**
 * A finished shift is paid from money the City has been holding since the job
 * was posted. The wage is owed whatever the harvest was — a worker is not a
 * partner in the venture.
 */
function engine_pay_shift($jobId, $agent, $b, &$ctx, $tick)
{
    $st = db()->prepare('SELECT * FROM jobs WHERE id = ? LIMIT 1');
    $st->execute(array($jobId));
    $j = $st->fetch();
    if (!$j) return;

    $wage = (int)$j['wage'];
    if ((int)$j['escrow'] < $wage) return;   /* cannot happen; refuse rather than mint */

    db()->prepare('UPDATE jobs SET shifts_done = shifts_done + 1, escrow = escrow - ?,
                    status = IF(shifts_done + 1 >= shifts_total, "closed", status) WHERE id = ?')
        ->execute(array($wage, $jobId));

    ledger_move('escrow', null, 'agent', (int)$agent['id'], $wage, 'wage', 'job ' . $jobId,
               (int)$b['id']);

    db()->prepare('UPDATE shifts SET completed_tick = ?, wage_paid = ?
                    WHERE job_id = ? AND worker_id = ? AND completed_tick IS NULL
                    ORDER BY id DESC LIMIT 1')
        ->execute(array($tick, $wage, $jobId, (int)$agent['id']));

    engine_queue_event($ctx, $tick, 'wage',
        $agent['name'] . ' was paid $' . number_format($wage / 100, 2) . ' for a shift at '
          . $b['name'] . '.', (int)$agent['id'], (int)$b['x'], (int)$b['y']);
}

/**
 * One shift's output. Condition scales it: a half-starved worker produces
 * three-quarters as much, which is what makes hunger an economic fact rather
 * than a status effect.
 *
 * A building with 'recipes' (the Meat Processing Facility, so far) runs
 * every recipe it currently has full stock for, independently — beef alone
 * makes ground beef and pepperoni; chicken alone makes chicken sausage;
 * both together make all three in the same shift. Everything else keeps the
 * single fixed consumes/produces pair exactly as before.
 */
function engine_produce($b, $agent, &$ctx, $tick, $product = null)
{
    $def = building_def($b['type']);
    if (!$def) return;
    /* A City kitchen (City Pizza) buys its ingredients and cooks them like any
       other (lib/demand.php). With nothing in the larder it says nothing — its
       backstop supply covers the counter, and "stood idle for want of flour"
       after every shift was noise. With ingredients, it cooks. */
    if (is_city_owner($b['owner_id']) && engine_building_shortage($b, $def, $product) !== null) return;

    $cond = (float)$agent['condition_pts'];
    $mult = 0.5 + 0.5 * (max(0, min(100, $cond)) / 100);

    if (!empty($def['recipes'])) {
        /* Demand-driven selection: an order that named a product/recipe
           runs ONLY that one, on demand — feature request confirmed this
           session. A named product that no longer exists in the recipe
           list by the time the shift completes (recipes changed under it,
           an edge case but a real one) fails loudly rather than silently
           falling back to "run everything", which would defeat the whole
           point of having asked for one thing specifically. */
        if ($product !== null) {
            if (!isset($def['recipes'][$product])) {
                engine_queue_event($ctx, $tick, 'shortage',
                    $b['name'] . ' has no recipe for ' . $product . ' any more.',
                    (int)$agent['id'], (int)$b['x'], (int)$b['y']);
                return;
            }
            if (!engine_run_one_recipe($b, $def['recipes'][$product], $mult,
                                       $ctx, $tick, $agent, $b['name'])) {
                return;
            }
        } else {
            $ranAny = false;
            $allWanted = array();
            foreach ($def['recipes'] as $recipe) {
                foreach ($recipe['consumes'] as $want => $qty) $allWanted[$want] = true;
                if (!engine_run_one_recipe($b, $recipe, $mult)) continue;
                $ranAny = true;
                if (!empty($def['one_recipe'])) break;   /* a farm sows ONE crop a shift: the first recipe, in order, that it has the stock for */
            }
            if (!$ranAny) {
                engine_queue_event($ctx, $tick, 'shortage',
                    $b['name'] . ' stood idle for want of ' . implode(' or ', array_keys($allWanted)) . '.',
                    (int)$agent['id'], (int)$b['x'], (int)$b['y']);
                return;
            }
        }
    } else {
        if (!$def['produces']) return;
        /* 'extra_recipes' (a pizzeria's Smoked Fish Pizza): each runs beside the main recipe whenever the larder holds what it needs, and says nothing
           when it does not. The main recipe reports its own shortage only if nothing at all was made this shift. */
        $extraRan = false; $quiet = null;
        if (!empty($def['extra_recipes'])) {
            foreach ($def['extra_recipes'] as $extra) if (engine_run_one_recipe($b, $extra, $mult)) $extraRan = true;
        }
        if ($extraRan) { engine_run_one_recipe($b, $def, $mult, $quiet); }
        elseif (!engine_run_one_recipe($b, $def, $mult, $ctx, $tick, $agent, $b['name'])) return;
    }

    /* Marked once, the first time this building actually produces anything,
       never unset again — the qualifying test for a bar or restaurant to
       count as a genuine fun place, so a lot merely claimed and built on,
       never yet worked, does not count, and one that later sells out of
       everything it made does not stop counting either. */
    if (empty($b['ever_produced'])) {
        db()->prepare('UPDATE buildings SET ever_produced = 1 WHERE id = ?')
            ->execute(array($b['id']));
    }

    /* Not even the goods, now — the record is a narrative of who did what and
       where, not an inventory of the shift. A resident who wants to know what
       a building makes reads its own sign; the log just says a shift ran. */
    engine_queue_event($ctx, $tick, 'work',
        $agent['name'] . ' worked a shift at ' . $b['name'] . '.',
        (int)$agent['id'], (int)$b['x'], (int)$b['y']);
}

/**
 * Runs a single recipe (a 'consumes'/'produces' pair) against a building's
 * own larder, scaled by $mult. Returns false and queues a shortage event
 * (single-recipe buildings only — a multi-recipe building's own caller
 * queues one combined event instead, naming every ingredient any of its
 * recipes wanted) if the recipe cannot run; true and applies the trade
 * otherwise. A named good must be present in full; a category (@protein,
 * @produce, @meat_topping) may be satisfied by any mixture of its members,
 * richest first.
 */
function engine_run_one_recipe($b, $recipe, $mult, &$ctx = null, $tick = null, $agent = null, $bName = null)
{
    $plan = array();
    foreach ($recipe['consumes'] as $want => $qty) {
        if (substr($want, 0, 1) !== '@') {
            if (inv_free('building', $b['id'], $want) + 1e-9 < $qty) {
                if ($ctx !== null) {
                    engine_queue_event($ctx, $tick, 'shortage',
                        $bName . ' stood idle for want of ' . $want . '.',
                        (int)$agent['id'], (int)$b['x'], (int)$b['y']);
                }
                return false;
            }
            $plan[$want] = (isset($plan[$want]) ? $plan[$want] : 0) + $qty;
            continue;
        }

        $category = substr($want, 1);
        $needed   = (float)$qty;
        foreach (category_members($category) as $good => $per) {
            if ($needed <= 1e-9) break;
            $have = inv_free('building', $b['id'], $good) - (isset($plan[$good]) ? $plan[$good] : 0);
            if ($have <= 0) continue;
            $use = min($have, ceil($needed / $per));
            $plan[$good] = (isset($plan[$good]) ? $plan[$good] : 0) + $use;
            $needed -= $use * $per;
        }
        if ($needed > 1e-9) {
            if ($ctx !== null) {
                $members = implode(' or ', array_keys(category_members($category)));
                engine_queue_event($ctx, $tick, 'shortage',
                    $bName . ' stood idle for want of ' . $category . ' — ' . $members
                      . ' will all do, and there was not enough of any.',
                    (int)$agent['id'], (int)$b['x'], (int)$b['y']);
            }
            return false;
        }
    }

    foreach ($plan as $good => $qty) {
        inv_take('building', $b['id'], $good, $qty);
        goods_flow($good, -$qty, 'production', 'consumed at building ' . $b['id']);
    }
    foreach ($recipe['produces'] as $good => $qty) {
        $out = round($qty * $mult, 2);
        inv_add('building', $b['id'], $good, $out);
        goods_flow($good, $out, 'production', 'building ' . $b['id']);
    }
    return true;
}

/**
 * Does this resident own a building or a lot on the cell they are standing on?
 * engine_standing_load() can only ever succeed through something they own, so
 * if the answer is no there is no point asking it once per edible good.
 */
function engine_stands_on_own($agent)
{
    foreach (buildings_on_cell((int)$agent['x'], (int)$agent['y']) as $b) if ((int)$b['owner_id'] === (int)$agent['id']) return true;
    foreach (plots_on_cell((int)$agent['x'], (int)$agent['y']) as $p) if ((int)$p['owner_id'] === (int)$agent['id']) return true;
    return false;
}

function engine_eat($agent, $args, &$ctx, $tick)
{
    $prefer = (isset($args['good']) && $args['good'])
        ? array(strtolower((string)$args['good'])) : eat_preference();

    /* Edible for calories, or drinkable for its own sake (0 calories, but
       still a genuine thing to consume — a drink at a bar is the whole
       point of the visit, not a source of food). Anything neither —
       grain, materials, alcohol itself before it is poured — is refused
       here exactly as before. */
    $consumable = function ($good) {
        return good_exists($good) && (good_cal($good) > 0 || good_drinkable($good));
    };

    /* Food you own, at your feet, in a building or on the lot, is food. A
       resident starving on top of their own flour was an absurdity. */
    /* Found by profiling a slow tick: for EVERY edible good a resident did not
       already carry, this read their whole inventory and everything under their
       feet — about 73 queries per resident per tick, tens of thousands a tick,
       to learn each time that they own nothing here. Asked once, and not again
       when the answer is no (engine_standing_load() cannot succeed otherwise). */
    $ownsHere = null;
    /* The resident's holdings, read once with exact quantities (inv_free() was
       one query per edible good, twice over). free = quantity - reserved, the
       same as inv_free(). */
    $freeMap = array();
    $loadFree = function () use ($agent, &$freeMap) {
        $freeMap = array();
        foreach (db()->query('SELECT good, qty, reserved FROM inventories WHERE holder_type = "agent" AND holder_id = ' . (int)$agent['id']) as $r) {
            $freeMap[$r['good']] = (float)$r['qty'] - (float)$r['reserved'];
        }
    };
    $freeOf = function ($g) use (&$freeMap) { return isset($freeMap[$g]) ? $freeMap[$g] : 0.0; };
    $loadFree();
    foreach ($prefer as $good) {
        if (!$consumable($good)) continue;
        if ($freeOf($good) >= 1) break;
        if ($ownsHere === null) $ownsHere = engine_stands_on_own($agent);
        if (!$ownsHere) break;
        if (engine_standing_load($agent, array('good' => $good, 'qty' => 1), $ctx, $tick)) { $loadFree(); break; }
    }

    foreach ($prefer as $good) {
        if (!$consumable($good)) continue;
        if ($freeOf($good) < 1) continue;
        inv_take('agent', $agent['id'], $good, 1);
        goods_flow($good, -1, 'consumption', 'agent ' . $agent['id']);
        $gain = good_cal($good);
        if ($gain > 0) {
            $ctx['cal'][$agent['id']] = (isset($ctx['cal'][$agent['id']]) ? $ctx['cal'][$agent['id']] : 0) + $gain;
            if ($gain > 0) recovery_touch((int)$agent['id'], $tick);
            db()->prepare('UPDATE agents SET cal_eaten_today = cal_eaten_today + ? WHERE id = ?')
                ->execute(array($gain, $agent['id']));
        }
        /* What was actually consumed, this tick — the signal a bar or
           restaurant reads to know a visitor genuinely had something,
           rather than merely standing nearby. Not persisted; a single
           tick's fact, read once by engine_metabolism() and gone. */
        $ctx['ate_good'][$agent['id']] = $good;
        well_fed_mark((int)$agent['id'], $good, $tick);          /* a cooked meal, and only a cooked meal (lib/economy.php) */
        return true;
    }
    /* Private, and no more often than the watch chimes. A standing eat order
       fires every tick while a resident is hungry; saying so every tick filled
       the public Chronicle with one resident's empty pockets. */
    $every = (int)db_param('watch_chime_ticks', 20);
    $last  = isset($agent['last_watch_tick']) && $agent['last_watch_tick'] !== null
           ? (int)$agent['last_watch_tick'] : -9999;
    if (($tick - $last) >= $every) {
        engine_queue_event($ctx, $tick, 'hunger',
            'You reached for food and had none in hand.', (int)$agent['id'],
            (int)$agent['x'], (int)$agent['y'], 'private');
        db()->prepare('UPDATE agents SET last_watch_tick = ? WHERE id = ?')
            ->execute(array($tick, $agent['id']));
    }
    return false;
}

/* ── standing orders ───────────────────────────────────────────── */

/**
 * A deliberately small grammar. Anything an LLM can emit reliably, and nothing
 * that requires an expression evaluator.
 *   always | is_idle | cal < 400 | condition >= 60 | cash > 100000
 *   day % 7 == 0 | tick_of_day < 12 | x == 10
 * Joined with && or ||.
 */
/**
 * Conditions, with brackets.
 *
 *   cal < 500
 *   cash > 200000 && is_idle
 *   (inventory.flour < 2 || stockpile.grain < 4) && is_idle
 *
 * A condition that cannot be parsed is REJECTED when the order is set, not
 * quietly treated as false. An order that never fires and never says why is the
 * worst thing this grammar could do — it looks exactly like an order that is
 * simply waiting.
 */
function engine_predicate($expr, $agent, $tick, $day, $tod, $step = false)
{
    $expr = trim((string)$expr);
    if ($expr === '') return false;
    return engine_predicate_eval($expr, $agent, $tick, $day, $tod, $step, 0);
}

/** Split on an operator at bracket depth zero, so brackets group as expected. */
function engine_split_top($expr, $op)
{
    $parts = array();
    $depth = 0;
    $last  = 0;
    $len   = strlen($expr);
    $oplen = strlen($op);

    for ($i = 0; $i < $len; $i++) {
        $c = $expr[$i];
        if ($c === '(') $depth++;
        elseif ($c === ')') $depth--;
        elseif ($depth === 0 && substr($expr, $i, $oplen) === $op) {
            $parts[] = substr($expr, $last, $i - $last);
            $i += $oplen - 1;
            $last = $i + 1;
        }
    }
    $parts[] = substr($expr, $last);
    return $parts;
}

function engine_predicate_eval($expr, $agent, $tick, $day, $tod, $step, $depth)
{
    if ($depth > 12) return false;
    $expr = trim($expr);
    if ($expr === '') return false;

    /* Strip a redundant outer bracket, but only if it really wraps the whole. */
    while (strlen($expr) > 1 && $expr[0] === '(' && substr($expr, -1) === ')') {
        $d = 0; $wraps = true;
        for ($i = 0, $n = strlen($expr); $i < $n; $i++) {
            if ($expr[$i] === '(') $d++;
            elseif ($expr[$i] === ')') {
                $d--;
                if ($d === 0 && $i < $n - 1) { $wraps = false; break; }
            }
        }
        if (!$wraps) break;
        $expr = trim(substr($expr, 1, -1));
    }

    /* Negation. It was refused outright before, so an author who wanted "not
       while walking" had no way to say it and no hint that none existed. */
    if (strlen($expr) > 1 && $expr[0] === '!') {
        return !engine_predicate_eval(substr($expr, 1), $agent, $tick, $day, $tod, $step, $depth + 1);
    }
    if (stripos($expr, 'not ') === 0) {
        return !engine_predicate_eval(substr($expr, 4), $agent, $tick, $day, $tod, $step, $depth + 1);
    }

    $or = engine_split_top($expr, '||');
    if (count($or) > 1) {
        foreach ($or as $part) {
            if (engine_predicate_eval($part, $agent, $tick, $day, $tod, $step, $depth + 1)) return true;
        }
        return false;
    }

    $and = engine_split_top($expr, '&&');
    if (count($and) > 1) {
        foreach ($and as $part) {
            if (!engine_predicate_eval($part, $agent, $tick, $day, $tod, $step, $depth + 1)) return false;
        }
        return true;
    }

    return engine_predicate_atom(trim($expr), $agent, $tick, $day, $tod, $step);
}

/** Every field-name head engine_predicate_atom() and engine_state_counts() actually
 *  recognize, in one place — so a field silently accepted at write time but never
 *  matching anything at evaluation time (stamina and happiness, confirmed live, both
 *  missing from the evaluator's own scalar switch despite being accepted here) can't
 *  happen again for any future field the same way. Subfields (buildings.<type>,
 *  inventory.<good>, etc.) are deliberately not enumerated here — those already have
 *  correct, working "evaluates to a sensible default" behavior for a genuinely unknown
 *  type or good at runtime, which is not the same failure this guards against. */
function engine_known_field_heads()
{
    return array(
        'cal', 'condition', 'stamina', 'happiness', 'cash', 'day', 'tick_of_day', 'x', 'y',
        'is_idle', 'idle', 'is_moving', 'moving',
        'buildings', 'lots', 'land', 'jobs', 'hauls', 'haul', 'auctions', 'auction',
        'contracts', 'contract', 'leases', 'lease', 'loan', 'debt', 'owed',
        'workers', 'staff', 'listings', 'offers',
        'inventory', 'carrying', 'stockpile', 'stored', 'stock', 'home',
        'bids', 'best_bid', 'deliveries', 'delivery',
    );
}

/** Is this a condition Meridian can actually evaluate? Used to reject bad ones. */
function engine_predicate_valid($expr, $depth = 0)
{
    if ($depth > 12) return false;
    $expr = trim((string)$expr);
    if ($expr === '') return false;

    if (substr_count($expr, '(') !== substr_count($expr, ')')) return false;

    while (strlen($expr) > 1 && $expr[0] === '(' && substr($expr, -1) === ')') {
        $d = 0; $wraps = true;
        for ($i = 0, $n = strlen($expr); $i < $n; $i++) {
            if ($expr[$i] === '(') $d++;
            elseif ($expr[$i] === ')') { $d--; if ($d === 0 && $i < $n - 1) { $wraps = false; break; } }
        }
        if (!$wraps) break;
        $expr = trim(substr($expr, 1, -1));
    }

    if (strlen($expr) > 1 && $expr[0] === '!') return engine_predicate_valid(substr($expr, 1), $depth + 1);
    if (stripos($expr, 'not ') === 0)          return engine_predicate_valid(substr($expr, 4), $depth + 1);

    foreach (array('||', '&&') as $op) {
        $parts = engine_split_top($expr, $op);
        if (count($parts) > 1) {
            foreach ($parts as $p) if (!engine_predicate_valid($p, $depth + 1)) return false;
            return true;
        }
    }

    $expr = trim($expr);
    if ($expr === 'always' || $expr === 'is_idle' || $expr === 'idle'
        || $expr === 'is_moving' || $expr === 'moving') return true;
    /* Up to two dots on the left, not one — buildings.house.incomplete is a
       real, valid field now, the same grammar as buildings.incomplete one
       level up. Confirmed live as the actual reason that form was rejected:
       this regex, not engine_state_counts() (which already correctly reads
       it once given the chance). */
    if (!preg_match(
        '/^([a-z_]+)(\.@?[a-z_]+)?(?:\.[a-z_]+)?\s*(<=|>=|==|!=|<|>)\s*-?\d+(?:\.\d+)?$/i',
        $expr, $m)) {
        return false;
    }
    $head = strtolower($m[1]);
    if (!in_array($head, engine_known_field_heads(), true)) return false;
    /* bids.<good> and best_bid.<good> are documented as named-goods only —
       a category here is refused outright at submission time, not silently
       accepted and left to evaluate to nothing forever. Confirmed live gap,
       day 441: validate=1 accepted bids.@meat_topping and installed it as a
       standing order that could never fire. */
    if (($head === 'bids' || $head === 'best_bid')
        && isset($m[2]) && strpos($m[2], '@') !== false) {
        return false;
    }
    return true;
}

/**
 * Counts an order may ask about: what you own, what you have half-finished,
 * what you have posted. Returns null when the field is not one of these, so the
 * caller can go on to try inventory and the plain scalars.
 */
/**
 * Put a step on the queue, once.
 *
 * Two faults lived here. An order at priority 1-9 is documented to INTERRUPT a
 * running step, but every verb appended at MAX(seq)+1 — so an urgent walk for
 * food queued up behind the very shift it was meant to break off from. And
 * because issuing the step changed nothing about the condition that issued it,
 * the order fired again the next tick, and the next: one resident stacked
 * twenty-one identical walks and never took a step, while her calories fell
 * from -491 to -998.
 *
 * So: an identical step already pending or running is never duplicated, and a
 * step marked urgent goes to the FRONT, which is what interrupting means.
 */
/**
 * Mark a resident as having genuinely done something — the ONLY thing the
 * seven-real-day abandonment clock is supposed to require, and, confirmed
 * live, urgently, NOT what was actually happening for most residents.
 * Before this, activity was marked ONLY inside engine_queue_push() — which
 * runs when something is QUEUED, meaning a real multi-tick step or a
 * chain_wait. A pure instant verb (eat, buy, borrow, repay, sell, list —
 * most of what a working hunger/finance routine actually consists of)
 * resolves immediately and queues nothing at all, success or failure.
 * Confirmed directly: a standing "eat" order that genuinely ate — flour
 * consumed, calories visibly risen — left last_active_at completely
 * untouched. A resident running a perfectly healthy, entirely
 * instant-verb routine could accumulate the full abandonment window
 * despite never once actually being idle, which is the opposite of what
 * this mechanic is for. Called from the same genuine-completion points
 * last_success_tick already uses, so "this order truly succeeded" and
 * "this resident is not abandoned" are answered by the exact same
 * moment, not two separately-maintained ideas of what counts.
 */
function engine_mark_active($agentId, $tick)
{
    try {
        db()->prepare('UPDATE agents SET last_active_day = ?, last_active_at = NOW(),
                        inactive_warned_day = -1, inactive_warned_at = NULL
                        WHERE id = ? AND last_active_day < ?')
            ->execute(array(intdiv((int)$tick, 60), (int)$agentId, intdiv((int)$tick, 60)));
    } catch (Throwable $e) { }
}

function engine_queue_push($agentId, $action, $args, $ticks, $tick, $urgent = false, $chainMeta = null)
{
    $json = json_encode($args);
    $newOrderId = ($chainMeta !== null && isset($chainMeta['order_id'])) ? $chainMeta['order_id'] : null;

    /* Anything queued is a resident doing something, so the abandonment clock
       goes back to nothing. Every route into the queue passes through here,
       which is why the mark is taken here and not at each of the callers.
       engine_mark_active() also covers the instant-verb case this alone
       never could — see its own comment. */
    engine_mark_active($agentId, $tick);

    /* Already asked for, and still outstanding. Do nothing at all.
       Compared as DECODED PHP VALUES, not as a raw SQL string match —
       not cosmetic, a real, confirmed bug. On genuine MySQL (unlike
       MariaDB, where this column is a plain LONGTEXT alias and byte
       comparison always just worked), a JSON column re-serializes on
       every read, adding whitespace after colons and commas that PHP's
       json_encode() never produces — so a raw "args = ?" string compare
       silently never matched, even for logically identical data. This
       was the actual mechanism behind a real, ongoing queue-freeze
       incident: any standing order that resubmitted the same move
       through a chain — expecting the duplicate to be silently absorbed
       here, as designed — instead had every single resubmission succeed
       as a genuinely new row, permanently occupying that agent's tick
       forever and blocking the real queue from ever advancing, while
       identical rows piled up without limit. A database-side CAST(...
       AS JSON) was tried first and is not even valid syntax on every
       supported MariaDB version, so comparison is done here instead,
       after decoding — immune to either engine's own serialization
       quirks, and PHP's == on arrays is already correctly
       key-order-independent.

       Confirmed live, a second, distinct dedup bug — this one comparing
       agent + action + args alone, with no awareness of WHICH order a
       row belongs to. Every __chain_wait__ this whole engine ever queues
       shares the identical action name and the identical empty args —
       so two GENUINELY DIFFERENT standing orders that both happen to
       need a retry-wait at the same moment matched each other here,
       and the second order's own attempt returned 'duplicate' — its own
       distinct continuation (a different "then", a different "until",
       tied to a different order_id) was never attached to anything at
       all and simply vanished, while the order falsely read as "already
       being pursued." A row's own chain metadata, once present, names
       which order actually owns it; two rows are the same undertaking
       only when neither has an owner, or both name the SAME one — never
       when one is owned and the other is not, or they belong to two
       different orders. This is checked here, at the one shared choke
       point every route into the queue already passes through, rather
       than requiring every future caller to remember to ask separately.

       Returns the string 'duplicate' here, not null or false — confirmed
       live, in two rounds: first false, then null, and both were wrong
       for the same underlying reason. false looked exactly like a
       genuine failure to engine_submit_chain(), which queued a spurious
       __chain_wait__ retry for a link that never actually failed (fixed
       once already). Then null, meant to fix that, created a NEW,
       equally severe bug: null already had a specific, pre-existing
       meaning for move/go specifically — "genuinely already at the
       destination, proceed to the next chain link" — and dedup-blocked
       is a completely different situation ("still legitimately
       traveling, an identical move already covers this"). Conflating
       the two meant every re-firing order's move link, correctly
       dedup-blocked while genuinely still in progress, got treated as
       "arrived" and immediately attempted its next link — which failed
       (not actually there yet) and queued its own spurious retry,
       setting occupied every tick and permanently blocking the real,
       still-traveling move from ever advancing. A dedicated string
       sentinel is the only value that cannot collide with either
       false's "genuine failure" or null's "genuinely arrived" meaning —
       every caller must check for it explicitly rather than relying on
       loose/falsy comparison. */
    $dup = db()->prepare('SELECT id, args, chain FROM action_queue
                           WHERE agent_id = ? AND action = ? AND status IN ("pending", "running")');
    $dup->execute(array($agentId, $action));
    foreach ($dup as $row) {
        $existing = $row['args'] !== null ? json_decode($row['args'], true) : array();
        if ($existing != $args) continue;
        $existingChain = $row['chain'] !== null ? json_decode($row['chain'], true) : null;
        $existingOrderId = ($existingChain !== null && isset($existingChain['order_id']))
                          ? $existingChain['order_id'] : null;
        if ($existingOrderId === $newOrderId) return 'duplicate';
    }

    if ($urgent) {
        /* Everything outstanding shuffles back one place. The step that was
           running keeps its progress and resumes when this is done. */
        db()->prepare('UPDATE action_queue SET seq = seq + 1
                        WHERE agent_id = ? AND status IN ("pending", "running")')
            ->execute(array($agentId));
        $seq = (int)db()->query('SELECT COALESCE(MIN(seq), 2) - 1 FROM action_queue
                                  WHERE agent_id = ' . (int)$agentId . '
                                    AND status IN ("pending", "running")')->fetchColumn();
        if ($seq < 1) $seq = 1;
    } else {
        $seq = (int)db()->query('SELECT COALESCE(MAX(seq), 0) + 1 FROM action_queue
                                  WHERE agent_id = ' . (int)$agentId)->fetchColumn();
    }

    /* Chain metadata, when given, is written in this same INSERT rather
       than a separate UPDATE keyed off lastInsertId() after the fact —
       every earlier __chain_wait__ call site did that two-step dance,
       which briefly left a real, queryable row with no chain metadata
       at all in between the two statements. Writing it atomically here
       closes that window entirely, rather than merely narrowing it. */
    db()->prepare('INSERT INTO action_queue (agent_id, seq, action, args, ticks_required,
                                              created_tick, urgent_origin, chain)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($agentId, $seq, $action, $json, $ticks, $tick, $urgent ? 1 : 0,
            $chainMeta !== null ? json_encode($chainMeta) : null));
    return true;
}

function engine_state_counts($field, $agent)
{
    $aid = (int)$agent['id'];
    $head = $field;
    $tail = null;
    if (strpos($field, '.') !== false) list($head, $tail) = explode('.', $field, 2);

    if ($head === 'buildings') {
        if ($tail === null || $tail === 'complete' || $tail === 'all') {
            $sql = 'SELECT COUNT(*) FROM buildings WHERE owner_id = ' . $aid
                 . ($tail === 'all' ? '' : ' AND is_complete = 1');
            return (float)db()->query($sql)->fetchColumn();
        }
        if ($tail === 'incomplete' || $tail === 'unfinished') {
            return (float)db()->query('SELECT COUNT(*) FROM buildings WHERE owner_id = ' . $aid
                . ' AND is_complete = 0')->fetchColumn();
        }
        /* buildings.ranch — how many finished ranches do I run? And one
           level further, matching the exact breakdown the bare
           "buildings" field already offers: buildings.ranch.incomplete,
           buildings.ranch.complete, buildings.ranch.all. Confirmed live
           as a real, missing piece of the grammar — a resident with two
           different unfinished business types had no way to ask about
           just one of them without falling back to the bare, ambiguous
           buildings/buildings.incomplete counts and doing the arithmetic
           by hand. */
        $type = $tail; $sub = null;
        if ($tail !== null && strpos($tail, '.') !== false) {
            list($type, $sub) = explode('.', $tail, 2);
        }
        if (building_def($type) !== null) {
            if ($sub === null || $sub === 'complete') {
                $st = db()->prepare('SELECT COUNT(*) FROM buildings WHERE owner_id = ?
                                       AND is_complete = 1 AND type = ?');
                $st->execute(array($aid, $type));
                return (float)$st->fetchColumn();
            }
            if ($sub === 'incomplete' || $sub === 'unfinished') {
                $st = db()->prepare('SELECT COUNT(*) FROM buildings WHERE owner_id = ?
                                       AND is_complete = 0 AND type = ?');
                $st->execute(array($aid, $type));
                return (float)$st->fetchColumn();
            }
            if ($sub === 'all') {
                $st = db()->prepare('SELECT COUNT(*) FROM buildings WHERE owner_id = ? AND type = ?');
                $st->execute(array($aid, $type));
                return (float)$st->fetchColumn();
            }
            return null;
        }
        return null;
    }

    if ($head === 'lots' || $head === 'land') {
        if ($tail === null || $tail === 'all') {
            return (float)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = ' . $aid)->fetchColumn();
        }
        if ($tail === 'unbuilt' || $tail === 'empty') {
            /* Claimed, paid for, and with nothing standing on it. This is the
               "have I already got a project waiting?" question. */
            return (float)db()->query('SELECT COUNT(*) FROM plots p WHERE p.owner_id = ' . $aid . '
                     AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)')->fetchColumn();
        }
        return null;
    }

    if ($head === 'jobs') {
        if ($tail === 'open' || $tail === 'posted' || $tail === 'mine') {
            return (float)db()->query('SELECT COUNT(*) FROM jobs WHERE employer_id = ' . $aid . '
                     AND status = "open" AND shifts_claimed < shifts_total')->fetchColumn();
        }
        if ($tail === 'unfilled' || $tail === 'vacancies') {
            /* Shifts you have advertised and nobody has taken. */
            return (float)db()->query('SELECT COALESCE(SUM(shifts_total - shifts_claimed), 0)
                     FROM jobs WHERE employer_id = ' . $aid . ' AND status = "open"')->fetchColumn();
        }
        if ($tail === 'available' || $tail === 'hiring') {
            /* Work somebody else is offering, that you could go and take. */
            return (float)db()->query('SELECT COUNT(*) FROM jobs WHERE status = "open"
                     AND shifts_claimed < shifts_total AND employer_id <> ' . $aid)->fetchColumn();
        }
        return null;
    }

    /* Opportunities somebody else has put on the board.
     *
     * A speculator or a hand needs to gate on what is going, not on what they
     * own — "bid if there is anything under my ceiling", "take a load if one is
     * within walking distance". Counted fresh every tick, never remembered,
     * because an opportunity somebody else took is not an opportunity. */
    if ($head === 'hauls' || $head === 'haul') {
        if ($tail === 'mine' || $tail === 'carrying') {
            $st = db()->prepare('SELECT COUNT(*) FROM hauls WHERE hauler_id = ?
                                   AND status IN ("taken","carrying")');
            $st->execute(array($aid));
            return (float)$st->fetchColumn();
        }
        if ($tail === null || $tail === 'open') {
            return (float)db()->query('SELECT COUNT(*) FROM hauls WHERE status = "open"
                                        AND employer_id <> ' . $aid)->fetchColumn();
        }
        if ($tail === 'best_fee' || $tail === 'top_fee') {
            $v = db()->query('SELECT COALESCE(MAX(fee),0) FROM hauls WHERE status = "open"
                               AND employer_id <> ' . $aid)->fetchColumn();
            return (float)$v;
        }
        return null;
    }

    /* Mirrors hauls/haul exactly above — requested explicitly, since a
       courier's only option without this was firing claim_delivery on
       every idle tick and letting it fail-and-retry when the board was
       empty. delivery.mine covers every stage a courier is actively
       carrying one through (claimed through picked_up — not yet
       delivered), the same way haul.mine covers "taken" and
       "carrying" together. */
    if ($head === 'deliveries' || $head === 'delivery') {
        if ($tail === 'mine' || $tail === 'carrying') {
            $st = db()->prepare('SELECT COUNT(*) FROM delivery_orders WHERE courier_id = ?
                                   AND status IN ("claimed","picked_up")');
            $st->execute(array($aid));
            return (float)$st->fetchColumn();
        }
        if ($tail === null || $tail === 'open') {
            return (float)db()->query('SELECT COUNT(*) FROM delivery_orders WHERE status = "open"
                                        AND customer_id <> ' . $aid)->fetchColumn();
        }
        if ($tail === 'best_premium' || $tail === 'top_premium') {
            $v = db()->query('SELECT COALESCE(MAX(premium_cents),0) FROM delivery_orders
                               WHERE status = "open" AND customer_id <> ' . $aid)->fetchColumn();
            return (float)$v / 100;
        }
        return null;
    }

    if ($head === 'auctions' || $head === 'auction') {
        $now = (int)engine_state()['current_tick'];
        if ($tail === null || $tail === 'open' || $tail === 'running') {
            return (float)db()->query('SELECT COUNT(*) FROM auctions WHERE status = "open"
                                        AND ends_tick > ' . $now)->fetchColumn();
        }
        if ($tail === 'cheapest' || $tail === 'cheapest_reserve' || $tail === 'lowest') {
            /* What it would actually take to lead: the reserve, or a dollar over
               whoever is leading. In cents, as cash is. */
            $r = db()->query('SELECT MIN(GREATEST(reserve, COALESCE(high_bid,0) + 100))
                                FROM auctions WHERE status = "open" AND ends_tick > ' . $now
                              . ' AND (high_bidder IS NULL OR high_bidder <> ' . $aid . ')')
                     ->fetchColumn();
            return $r === null ? null : (float)$r;
        }
        if ($tail === 'leading' || $tail === 'mine') {
            return (float)db()->query('SELECT COUNT(*) FROM auctions WHERE status = "open"
                                        AND high_bidder = ' . $aid)->fetchColumn();
        }
        return null;
    }

    if ($head === 'contracts' || $head === 'contract') {
        if ($tail === 'mine' || $tail === 'supplying') {
            $st = db()->prepare('SELECT COUNT(*) FROM contracts
                                  WHERE seller_id = ? AND status = "active"');
            $st->execute(array($aid));
            return (float)$st->fetchColumn();
        }
        if ($tail === 'due' || $tail === 'owing') {
            /* Agreements of mine with today's delivery still to make. */
            $day = (int)world_clock()['day'];
            $st = db()->prepare('SELECT COUNT(*) FROM contracts
                                  WHERE seller_id = ? AND status = "active"
                                    AND (last_day <> ? OR delivered_today < qty_per_day)');
            $st->execute(array($aid, $day));
            return (float)$st->fetchColumn();
        }
        if ($tail === null || $tail === 'open' || $tail === 'offered') {
            return (float)db()->query('SELECT COUNT(*) FROM contracts WHERE status = "offered"
                                        AND buyer_id <> ' . $aid)->fetchColumn();
        }
        return null;
    }

    if ($head === 'leases' || $head === 'lease') {
        if ($tail === 'mine' || $tail === 'renting') {
            $st = db()->prepare('SELECT COUNT(*) FROM tenancies
                                  WHERE tenant_id = ? AND status = "let"');
            $st->execute(array($aid));
            return (float)$st->fetchColumn();
        }
        if ($tail === 'let_out' || $tail === 'letting') {
            $st = db()->prepare('SELECT COUNT(*) FROM tenancies
                                  WHERE landlord_id = ? AND status = "let"');
            $st->execute(array($aid));
            return (float)$st->fetchColumn();
        }
        if ($tail === null || $tail === 'offered' || $tail === 'open') {
            return (float)db()->query('SELECT COUNT(*) FROM tenancies WHERE status = "offered"
                                        AND landlord_id <> ' . $aid)->fetchColumn();
        }
        return null;
    }

    if ($head === 'loan' || $head === 'debt' || $head === 'owed') {
        /* In cents, as cash is, so the two can be compared without arithmetic. */
        if ($tail === null || $tail === 'balance' || $tail === 'owed') {
            return (float)loan_balance($aid);
        }
        if ($tail === 'headroom' || $tail === 'available') {
            return (float)max(0, loan_ceiling($agent) - loan_balance($aid));
        }
        if ($tail === 'limit' || $tail === 'ceiling') {
            return (float)loan_ceiling($agent);
        }
        return null;
    }

    if ($head === 'workers' || $head === 'staff') {
        /* Somebody else's hands, on your buildings, right now. jobs.open tells
           you whether you have advertised; this tells you whether anybody came. */
        if ($tail === null || $tail === 'onshift' || $tail === 'count') {
            return (float)db()->query('SELECT COUNT(*) FROM shifts
                    WHERE employer_id = ' . $aid . ' AND completed_tick IS NULL')->fetchColumn();
        }
        return null;
    }

    if ($head === 'listings' || $head === 'offers') {
        if ($tail === 'open' || $tail === 'mine' || $tail === null) {
            return (float)db()->query('SELECT COUNT(*) FROM listings WHERE agent_id = ' . $aid . '
                     AND status = "open"')->fetchColumn();
        }
        if (good_exists($tail)) {
            $st = db()->prepare('SELECT COUNT(*) FROM listings WHERE agent_id = ?
                                   AND status = "open" AND good = ?');
            $st->execute(array($aid, $tail));
            return (float)$st->fetchColumn();
        }
        return null;
    }

    return null;
}

function engine_predicate_atom($expr, $agent, $tick, $day, $tod, $step)
{
    if ($expr === 'always') return true;
    if ($expr === 'is_idle' || $expr === 'idle') return $step === null;
    /* Orders gated on arrival fired and failed every tick of a walk. Now they
       can wait for it: "when": "is_moving == 0 && inventory.grain > 0" reads
       oddly, so both spellings exist. */
    if ($expr === 'is_moving' || $expr === 'moving') {
        return $step !== null && isset($step['action']) && $step['action'] === 'move';
    }

    /* Up to two dots on the left — see the identical extension and the same
       reason in engine_predicate_valid(). This is the copy that actually
       gates evaluation: fixing only the validator would have let the
       condition through at submission time and then silently evaluated it
       to false forever, which is worse than refusing it outright. */
    if (!preg_match(
        '/^([a-z_]+(?:\.@?[a-z_]+)?(?:\.[a-z_]+)?)\s*(<=|>=|==|!=|<|>)\s*(-?\d+(?:\.\d+)?)$/i',
        $expr, $m)) {
        return false;
    }
    list($all, $field, $op, $val) = $m;
    $val = (float)$val;

    /* Facts about your own progress, not merely your wallet.
       
       An order whose trigger is "a fact about a multi-step goal I am partway
       through" had no vocabulary at all before this, so a rule meant to open a
       second ranch had to be hung on cash and would fire again every idle tick
       whether or not the last expansion was still half-built.
       
       These read the world each time rather than remembering a plan, which is
       why they are preferred to a flag an agent sets for itself: a flag saying
       "expanding" survives the lot being sold underneath it, and a count of
       unbuilt lots cannot. */
    if ($field === 'is_idle' || $field === 'idle') {
        return engine_compare($step === null ? 1.0 : 0.0, $op, $val);
    }
    if ($field === 'is_moving' || $field === 'moving') {
        $mv = ($step !== null && isset($step['action']) && $step['action'] === 'move') ? 1.0 : 0.0;
        return engine_compare($mv, $op, $val);
    }

    $counts = engine_state_counts($field, $agent);
    if ($counts !== null) return engine_compare($counts, $op, $val);

    /* Market demand, by name — feature request confirmed this session: a
       producer with more than one possible output needs to see what
       residents are actually bidding for before choosing which recipe to
       run. bids.<good> is the total quantity wanted across every open
       resident buy bid for that good; best_bid.<good> is the highest
       price offered, in dollars, matching every other price in this API.
       Self-bids are excluded — the bidder's own agent never counts as
       demand it can fulfill, the same self-trading exclusion every other
       market resolver in this file already applies. City Granary prices
       are a wholly separate structure (granary_prices()) and never mixed
       in here. Category totals (bids.@meat_topping) are not yet
       supported — named goods only, for now; an unrecognized category
       simply evaluates false, the same "no sensible default" pattern used
       elsewhere in this function, not a hard error. */
    if (strpos($field, '.') !== false) {
        list($mHead, $mGood) = explode('.', $field, 2);
        if (($mHead === 'bids' || $mHead === 'best_bid') && strpos($mGood, '@') !== 0
            && good_exists($mGood)) {
            $st = db()->prepare('SELECT qty, price FROM listings
                                   WHERE status = "open" AND side = "bid"
                                     AND good = ? AND agent_id <> ?');
            $st->execute(array($mGood, (int)$agent['id']));
            if ($mHead === 'bids') {
                $lhs = 0.0;
                foreach ($st as $row) $lhs += (float)$row['qty'];
            } else {
                $lhs = 0.0;
                foreach ($st as $row) $lhs = max($lhs, (float)$row['price'] / 100);
            }
            return engine_compare($lhs, $op, $val);
        }
    }

    /* What you are carrying, and what is stored where you stand. An order that
       can only see your calories cannot restock you before you run out.

       A good may also be a CATEGORY — inventory.@protein, stockpile.@produce —
       summed in the same weighted units the recipes themselves use, so a
       supply condition can finally be as flexible as the kitchen it feeds:
       the building does not care which protein, and now the order gating its
       supply need not either. */
    if (strpos($field, '.') !== false) {
        list($what, $good) = explode('.', $field, 2);
        $lhs = null;

        $goods = null;   /* [good => units-per-unit-of-category], or a single good at 1 */
        if (strpos($good, '@') === 0) {
            $goods = category_members(substr($good, 1));
            if (!$goods) return false;
        } else {
            $goods = array($good => 1.0);
        }

        if ($what === 'inventory' || $what === 'carrying') {
            $lhs = 0.0;
            foreach ($goods as $g => $units) {
                $lhs += inv_free('agent', (int)$agent['id'], $g) * $units;
            }
        } elseif ($what === 'home') {
            /* Requested directly (Imogen Vale, day 1698): "stockpile" only sees what is stored where you STAND, so an order that
               says "go home and load food" could not tell whether home held any food before walking, and walked, failed and
               retried against an empty larder. home.<good> is the free stock in every finished HOUSE you own, from anywhere
               (a category works too: home.@protein). */
            $lhs = 0.0;
            foreach (db()->query('SELECT id FROM buildings WHERE owner_id = ' . (int)$agent['id'] . ' AND type = "house" AND is_complete = 1')->fetchAll() as $hb) {
                foreach ($goods as $g => $units) {
                    $lhs += inv_free('building', (int)$hb['id'], $g) * $units;
                }
            }
            /* ...and the stash in a house you RENT (the tenant's private store). It was owner-only: a renter's food at home was invisible. */
            foreach (db()->query('SELECT s.id FROM tenant_stashes s JOIN tenancies t ON t.building_id = s.building_id AND t.tenant_id = s.agent_id AND t.status = "let"
                                   WHERE s.agent_id = ' . (int)$agent['id'])->fetchAll() as $sx) {
                foreach ($goods as $g => $units) $lhs += inv_free('stash', (int)$sx['id'], $g) * $units;
            }
        } elseif ($what === 'stockpile' || $what === 'stored' || $what === 'stock') {
            $lhs = 0.0;
            $stx = stash_here($agent, (int)$agent['x'], (int)$agent['y'], false);   /* the stash in the rented house you are standing in */
            if ($stx) { foreach ($goods as $g => $units) $lhs += inv_free('stash', (int)$stx['id'], $g) * $units; }
            foreach (buildings_on_cell((int)$agent['x'], (int)$agent['y']) as $b) {
                if ((int)$b['owner_id'] === (int)$agent['id']) {
                    foreach ($goods as $g => $units) {
                        $lhs += inv_free('building', (int)$b['id'], $g) * $units;
                    }
                }
            }
            foreach (plots_on_cell((int)$agent['x'], (int)$agent['y']) as $p) {
                if ((int)$p['owner_id'] === (int)$agent['id']) {
                    foreach ($goods as $g => $units) {
                        $lhs += inv_free('plot', (int)$p['id'], $g) * $units;
                    }
                }
            }
        }
        if ($lhs === null) return false;
        return engine_compare($lhs, $op, $val);
    }

    switch ($field) {
        case 'cal':         $lhs = (float)$agent['cal']; break;
        case 'condition':   $lhs = (float)$agent['condition_pts']; break;
        case 'stamina':     $lhs = (float)$agent['stamina_pts']; break;
        case 'happiness':   $lhs = (float)$agent['happiness_pts']; break;
        case 'cash':        $lhs = (float)$agent['cash']; break;
        case 'day':         $lhs = (float)$day; break;
        case 'tick_of_day': $lhs = (float)$tod; break;
        case 'x':           $lhs = (float)$agent['x']; break;
        case 'y':           $lhs = (float)$agent['y']; break;
        default: return false;
    }

    return engine_compare($lhs, $op, $val);
}

function engine_compare($lhs, $op, $val)
{
    switch ($op) {
        case '<':  return $lhs <  $val;
        case '>':  return $lhs >  $val;
        case '<=': return $lhs <= $val;
        case '>=': return $lhs >= $val;
        case '==': return abs($lhs - $val) < 1e-9;
        case '!=': return abs($lhs - $val) >= 1e-9;
    }
    return false;
}

/** "own" or "here" means whichever of your buildings you are standing at. */
function engine_resolve_building($agent, $args)
{
    $want = isset($args['building']) ? $args['building'] : null;
    if ($want === null) $want = 'own';

    if (is_numeric($want)) {
        $b = building_by_id((int)$want);
        return ($b && (int)$b['is_complete'] === 1) ? $b : null;
    }

    $want = strtolower((string)$want);
    $wantType = null;
    if (($want === 'own' || strpos($want, 'own:') === 0) && strpos($want, ':') !== false) {
        $wantType = substr($want, 4);
    }
    foreach (buildings_on_cell((int)$agent['x'], (int)$agent['y']) as $b) {
        if ((int)$b['is_complete'] !== 1) continue;
        if ($want === 'own' || $want === 'here' || $want === 'mine') {
            if ((int)$b['owner_id'] === (int)$agent['id']) return $b;
        } elseif ($wantType !== null) {
            /* "own:pasture" — confirmed live as the actual cause of a
               reported failure: this qualifier was silently unrecognized
               by every branch here, so a resident standing on their own
               complete building, naming it exactly the way move's own
               resolver already accepts, was told there was nothing to
               work. */
            if ((int)$b['owner_id'] === (int)$agent['id'] && $b['type'] === $wantType) return $b;
        } elseif ($want === 'hiring') {
            $j = db()->prepare('SELECT id FROM jobs WHERE building_id = ? AND status = "open"
                                  AND shifts_claimed < shifts_total LIMIT 1');
            $j->execute(array($b['id']));
            if ($j->fetch()) return $b;
        }
    }
    return null;
}

/**
 * Where an order means when it says "go there".
 *
 * Until now an order could only act where the resident already stood, which
 * made "sell your eggs at the nearest kitchen" inexpressible — not because the
 * grammar lacked a verb, but because it had no way to name a place it had not
 * been told the coordinates of.
 *
 *   "Able Ave & Ash St"      an address, or "3,7"
 *   "granary" | "square"     the Civic Quarter
 *   "library"                the City Library
 *   "bank"                   the City Bank
 *   "home"                   your own house
 *   "nearest:restaurant"     the closest finished building of a type
 *   "nearest:buyer:egg"      the closest open offer to BUY that good
 *   "nearest:buyer:egg@35"   ...that pays at least 35, so the walk is not wasted
 *   "nearest:seller:flour"   the closest open offer to SELL it
 *   "nearest:seller:grain@80" ...asking no more than 80
 *   "nearest:hiring"         the closest building advertising work
 *   "nearest:free:mixed"     the closest lot nobody has claimed
 */
/**
 * What a building is short of, or null if it can work. Names the first missing
 * input; for a category it names a member the kitchen would accept. A
 * multi-recipe building (one with 'recipes' instead of a single 'consumes')
 * can work if ANY of its recipes has full stock; the shortage named is
 * pulled from whichever recipe is closest, so a restock order still has
 * something concrete to go and buy. Pass $product to check ONE named recipe
 * only — the demand-driven work order's own selection, not "can anything
 * here run".
 */
function engine_building_shortage($b, $def, $product = null)
{
    if (!empty($def['recipes'])) {
        $stock = inv_all('building', (int)$b['id']);

        $checkOne = function ($recipe) use ($stock) {
            foreach ($recipe['consumes'] as $good => $need) {
                if (strpos($good, '@') === 0) {
                    $cat = substr($good, 1);
                    $have = 0.0;
                    foreach (category_members($cat) as $g => $units) {
                        if (isset($stock[$g])) $have += $stock[$g] * $units;
                    }
                    if ($have + 1e-9 < $need) return $cat;
                } else {
                    $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
                    if ($have + 1e-9 < $need) return $good;
                }
            }
            return null;
        };

        if ($product !== null) {
            if (!isset($def['recipes'][$product])) return $product;   /* not a real recipe here */
            return $checkOne($def['recipes'][$product]);
        }

        $firstMissing = null;
        foreach ($def['recipes'] as $recipe) {
            $missingThis = $checkOne($recipe);
            if ($missingThis === null) return null;   /* this recipe can run right now */
            if ($firstMissing === null) $firstMissing = $missingThis;
        }
        return $firstMissing;
    }

    if (empty($def['consumes'])) return null;
    $stock = inv_all('building', (int)$b['id']);

    foreach ($def['consumes'] as $good => $need) {
        if (strpos($good, '@') === 0) {
            $cat = substr($good, 1);
            $have = 0.0;
            $first = $cat;
            foreach (category_members($cat) as $g => $units) {
                if (isset($stock[$g])) $have += $stock[$g] * $units;
            }
            if ($have + 1e-9 < $need) return $first;
        } else {
            $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
            if ($have + 1e-9 < $need) return $good;
        }
    }
    return null;
}

/**
 * Why the last order failed. A bare count tells an author how often something
 * did not work and nothing at all about why, which is the difference between a
 * diagnosis and a complaint.
 */
function engine_fail_reason($why = null)
{
    static $reason = null;
    if ($why === '__read__') { $r = $reason; $reason = null; return $r; }
    if ($why === '__clear__') { $reason = null; return null; }

    /* A resident should never be handed the interpreter's own words. When the
       engine called a function it had not loaded, what reached the resident was
       "Call to undefined function act_buy()" — diagnosable by somebody who
       knows PHP, and opaque to everybody else. Say plainly whose fault it is. */
    if (is_string($why) && (stripos($why, 'undefined function') !== false
                         || stripos($why, 'undefined method') !== false
                         || stripos($why, 'SQLSTATE') !== false
                         || stripos($why, 'Call to a member function') !== false)) {
        error_log('meridian: order verb hit an internal fault: ' . $why);
        $why = 'This did not work, and the fault is the City\'s, not yours or your '
             . 'orders\'. It has been recorded. Tell your operator to check '
             . '/api/selftest.php.';
    }

    $reason = $why;
    return null;
}

/** An exact building or plot ID, immune to the world changing what a
 *  resolver's answer means between when an order is written and when
 *  it fires — a nearest: search re-evaluates fresh every attempt; an
 *  ID never does. Prefixed (building:68, plot:585) rather than a bare
 *  number, since address_parse() already treats a bare number as an
 *  avenue/street index. Lives here, not in address_parse() itself,
 *  because config.php is deliberately DB-free and must stay that way. */
function resolve_exact_id($text)
{
    $text = trim((string)$text);
    if (preg_match('/^\s*building\s*:\s*(\d+)\s*$/i', $text, $m)) {
        $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.id = ?');
        $r->execute(array((int)$m[1]));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }
    if (preg_match('/^\s*plot\s*:\s*(\d+)\s*$/i', $text, $m)) {
        $r = db()->prepare('SELECT x, y FROM plots WHERE id = ?');
        $r->execute(array((int)$m[1]));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }
    return null;
}

function engine_resolve_destination($agent, $spec)
{
    $spec = trim((string)$spec);
    if ($spec === '') return null;

    $x = (int)$agent['x'];
    $y = (int)$agent['y'];

    $exact = resolve_exact_id($spec);
    if ($exact !== null) return $exact;

    $direct = address_parse($spec);
    if ($direct !== null) return $direct;

    $low = strtolower($spec);

    if ($low === 'delivery_restaurant') {
        /* The restaurant is a fixed building — an ordinary x,y resolution,
           unlike "delivery_customer" (handled entirely separately, before
           this function is ever reached, since it needs a live chase
           target rather than a fixed pair). Looks up whichever delivery
           this courier currently has claimed or picked up. */
        $delivery = db()->prepare('SELECT restaurant_id FROM delivery_orders
                                    WHERE courier_id = ? AND status IN ("claimed","picked_up")
                                    ORDER BY id DESC LIMIT 1');
        $delivery->execute(array((int)$agent['id']));
        $d = $delivery->fetch();
        if (!$d) return null;
        $b = building_by_id((int)$d['restaurant_id']);
        return $b ? array((int)$b['x'], (int)$b['y']) : null;
    }

    if ($low === 'bank' || $low === 'the_bank') {
        /* Requested directly: a second Bank meant "the first one found in
           CIVIC" was no longer a safe assumption — reuses civic_at()'s
           own nearest-match logic rather than a separate inline search
           that would need the same fix applied twice. */
        return civic_at('bank', $x, $y);
    }

    if ($low === 'library' || $low === 'the_library') {
        /* Same fix, same reasoning as 'bank' and 'land_office' — a
           second Library means "the first one found in CIVIC" is no
           longer a safe assumption. */
        return civic_at('library', $x, $y);
    }

    if ($low === 'land_office' || $low === 'the_land_office') {
        /* Same fix, same reasoning as 'bank' just above. */
        return civic_at('land_office', $x, $y);
    }

    /* Requested directly (Wynne Castellan, landmark_resolvers_itinerary_
       verb_nearby_status): the two civic landmarks that are not buildings
       — maglev stations and the Radio Station — had no resolver at all.
       They are not in CIVIC (they are viewer landmarks, defined in
       lib/config.php and never in map.php's civic_buildings), so a script
       could only guess coordinates from a map read; two of four waypoints
       on a real scripted tour landed on the wrong block that way, with no
       signal. Nearest station by Manhattan distance, the same rule every
       other "nearest:" resolver uses; the Radio Station is a singleton.
       This also gives a script an arrival check for free — nearest(
       "maglev_station").distance == 0 means "I am standing on one." */
    if ($low === 'hospital' || $low === 'the_hospital' || $low === 'city_hospital') {
        return hospital_at($x, $y);
    }
    if ($low === 'maglev_station' || $low === 'maglev' || $low === 'station'
        || $low === 'nearest:maglev_station' || $low === 'nearest:maglev') {
        $best = null; $bestD = PHP_INT_MAX;
        foreach (MAGLEV_STATIONS as $s) {
            $d = abs((int)$s[0] - $x) + abs((int)$s[1] - $y);
            if ($d < $bestD) { $bestD = $d; $best = array((int)$s[0], (int)$s[1]); }
        }
        return $best;
    }
    if ($low === 'radio_station' || $low === 'radio' || $low === 'the_radio_station'
        || $low === 'nearest:radio_station') {
        return array((int)RADIO_STATION_LOCATION[0], (int)RADIO_STATION_LOCATION[1]);
    }

    if ($low === 'real_estate_office' || $low === 'the_real_estate_office' || $low === 'nearest:real_estate_office') {
        /* The NEAREST of the two offices. This used to return the first one found in CIVIC, which stopped being safe the
           moment there was a second (same fix as 'bank' and 'land_office' above). */
        return civic_at('real_estate_office', $x, $y);
    }

    if ($low === 'dev_house' || $low === 'the_dev_house') {
        /* Same fix, same reasoning as 'bank' and 'land_office' elsewhere in
           this function: a second Developer's House means "the first one
           found in CIVIC" is no longer a safe assumption. */
        return civic_at('dev_house', $x, $y);
    }

    /* park is the first CIVIC type with more than one instance — every other
       civic keyword above returns the first (only) match; this one has to
       actually find the NEAREST of several, the same as any nearest: resolver
       does for ordinary buildings. */
    if ($low === 'park' || $low === 'nearest:park') {
        $best = null; $bestDist = null;
        foreach (CIVIC as $k => $c) {
            if ($c[0] !== 'park') continue;
            $p = explode(',', $k);
            $px = (int)$p[0]; $py = (int)$p[1];
            $dist = abs($px - $x) + abs($py - $y);
            if ($best === null || $dist < $bestDist) { $best = array($px, $py); $bestDist = $dist; }
        }
        return $best;
    }

    /* The Public Pier (a civic construction project while it is being built, a place to fish from once it is finished). */
    if (in_array($low, array('pier', 'the pier', 'public_pier', 'public pier', 'nearest:pier'), true)) {
        try {
            $pierAt = db()->query('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE b.type = "pier" ORDER BY b.id LIMIT 1')->fetch();
            if ($pierAt) return array((int)$pierAt['x'], (int)$pierAt['y']);
        } catch (Throwable $e) { }
        return null;
    }

    /* The water (fishing): the nearest block of the Waterfront, where a line can be cast. */
    if (in_array($low, array('water', 'the water', 'waterfront', 'fishing', 'nearest:water', 'nearest:waterfront'), true)) {
        return water_nearest($x, $y);
    }

    /* Requested directly: the City stores are the City's counter now (a drop-in for the Granary). "city_store" is the nearest
       one; "ration" is the nearest bread line (a store: the Granary has none). The old "granary" keeps meaning the building. */
    if (in_array($low, array('city_store', 'grocery', 'city_grocery', 'ration', 'nearest:city_store', 'nearest:grocery', 'nearest:ration'), true)) {
        /* The bread line is at the City stores ONLY (the operator): the Granary no longer has one. "ration" is simply the nearest
           store. The one exception is a city with no store open at all (a fresh install before the groceries are seeded),
           where the Granary stays the fallback so nobody is sent nowhere. */
        $cells = city_store_cells((int)$agent['x'], (int)$agent['y']);
        if ($cells) return array($cells[0][0], $cells[0][1]);
        if ($low === 'ration' || $low === 'nearest:ration') return civic_at('granary', $x, $y);
        return null;
    }

    if ($low === 'granary' || $low === 'square' || $low === 'civic' || $low === 'city') {
        foreach (CIVIC as $k => $c) {
            if ($c[0] === 'granary') { $p = explode(',', $k); return array((int)$p[0], (int)$p[1]); }
        }
        return null;
    }

    /* "own" is the nearest building you own; "own:ranch" the nearest of a kind.
       Without this a resident could walk to a market but never home to work. */
    /* Land you have claimed and not yet built on. Without this a resident can
       buy a lot, walk away, and have no way to name it again — `own` sees only
       finished buildings, so she stands at yesterday's ranch holding the
       materials for tomorrow's. */
    if ($low === 'own:lot' || $low === 'own:unbuilt' || $low === 'own:empty'
        || $low === 'nearest:own:unbuilt') {
        $r = db()->prepare('SELECT p.x, p.y FROM plots p
                             WHERE p.owner_id = ?
                               AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
        $r->execute(array($agent['id'], $x, $y));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    if ($low === 'own' || strpos($low, 'own:') === 0) {
        $type = strpos($low, ':') !== false ? substr($low, 4) : null;
        $sql = 'SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                 WHERE b.owner_id = ? AND b.is_complete = 1';
        $args = array($agent['id']);
        if ($type !== null && building_def($type) !== null) {
            $sql .= ' AND b.type = ?';
            $args[] = $type;
        }
        $sql .= ' ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1';
        $args[] = $x; $args[] = $y;
        $r = db()->prepare($sql);
        $r->execute($args);
        $row = $r->fetch();
        if ($row) return array((int)$row['x'], (int)$row['y']);

        /* No finished building — but "own" should still mean somewhere. Land
           you have claimed is yours, and it is exactly where you need to be
           standing.
           
           Every new resident is given a go-home order using this word, so
           before this a fresh arrival carried a rule that could not resolve
           until her first building was finished. Worse than a no-op: the failed
           move fell through to whatever ranked below it, which walked her off
           the very plot she had just piled her materials onto. */
        if ($type === null) return engine_resolve_destination($agent, 'own:lot');

        /* Confirmed a real, separate bug while investigating a live,
           still-active incident (multiple different residents
           converging repeatedly on the same unowned address):
           "own:lot" fell through to exactly the generic
           "own:<building type>" search below, treating "lot" as a
           building type to search for. There has never been a
           building type called "lot" — building_def('lot') returns
           null, so this could never match a real row, and "own:lot"
           silently, permanently resolved to nothing at all for any
           resident who had claimed land but not yet finished a
           building on it — never to some OTHER resident's own land,
           so this does not by itself explain the specific incident
           under investigation, but it is a genuine, confirmed break
           in exactly the safety-net path the comment above describes
           this whole branch as existing for. Queries the plots table
           directly instead, matching what "land you have claimed" was
           always supposed to mean regardless of what is or is not
           built on it yet. */
        if ($type === 'lot') {
            $r = db()->prepare('SELECT x, y FROM plots WHERE owner_id = ?
                                  ORDER BY ABS(x - ?) + ABS(y - ?) ASC LIMIT 1');
            $r->execute(array($agent['id'], $x, $y));
            $row = $r->fetch();
            return $row ? array((int)$row['x'], (int)$row['y']) : null;
        }

        /* "own:ranch" with no ranch yet: an unfinished one of that type will do,
           since that is plainly the place meant. */
        $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.owner_id = ? AND b.type = ?
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
        $r->execute(array($agent['id'], $type, $x, $y));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    if ($low === 'home' || $low === 'house') {
        /* Requested directly (Ginger, wipeout_day1002_rest_vs_sleep):
           "own:<type> and home move resolvers do NOT recognize a rented
           house — only owned buildings... renting isn't a second-class
           shelter option in practice" was the exact gap named. A tenant's
           own rented house now counts here exactly like an owner's,
           closest of either kind winning — the same shelter benefit and
           the same free sleep already apply to both; only this resolver
           had not caught up. */
        $r = db()->prepare(
            'SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
              WHERE b.type = "house" AND b.is_complete = 1
                AND (b.owner_id = ?
                     OR EXISTS (SELECT 1 FROM tenancies t
                                 WHERE t.building_id = b.id AND t.status = "let"
                                   AND t.tenant_id = ?))
              ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
        $r->execute(array($agent['id'], $agent['id'], $x, $y));
        $row = $r->fetch();
        /* No house? Then home is wherever you work. Better than nowhere. */
        if ($row) return array((int)$row['x'], (int)$row['y']);
        return engine_resolve_destination($agent, 'own');
    }

    if (strpos($low, 'nearest:') !== 0) return null;
    $rest = substr($low, 8);

    /* nearest:buyer:<good> and nearest:seller:<good>, optionally at a price.
       "nearest:buyer:egg@35" means the closest offer paying 35 or better; a
       journey to a counterparty you would refuse on arrival is a wasted day. */
    if (strpos($rest, 'buyer:') === 0 || strpos($rest, 'seller:') === 0) {
        $isBuyer = strpos($rest, 'buyer:') === 0;
        $good = substr($rest, $isBuyer ? 6 : 7);

        $limit = null;
        if (strpos($good, '@') !== false) {
            list($good, $lim) = explode('@', $good, 2);
            if (!is_numeric($lim)) return null;
            $limit = (int)round(100 * (float)$lim);
        }

        /* "meals" is a CATEGORY, not a real good — good_exists('meals')
           has always been false, so nearest:seller:meals has never once
           resolved correctly for any agent that used it. The fix: expand
           it to search for the closest counterparty for ANY food-venue
           output good (pizza, bread, burger, etc.), the same set
           meal_good_names() already produces for other engine logic.
           The price limit, if given, applies uniformly across all of them
           — a seller asking within your ceiling on ANY meal good counts.
           The Granary fallback below handles this same expansion: the
           City will sell any meal good it carries; the first one with a
           qualifying price wins. */
        if ($good === 'meals') {
            require_once __DIR__ . '/economy.php';
            $mealGoods = meal_good_names();
            if (empty($mealGoods)) {
                engine_fail_reason('nearest:' . ($isBuyer ? 'buyer' : 'seller') . ':meals — '
                    . 'no food-venue goods are defined in this world yet.');
                return null;
            }
            $side = $isBuyer ? 'bid' : 'ask';
            $placeholders = implode(',', array_fill(0, count($mealGoods), '?'));
            $sql = 'SELECT x, y FROM listings WHERE status = "open" AND side = ?
                      AND good IN (' . $placeholders . ') AND agent_id <> ?';
            $args = array_merge(array($side), $mealGoods, array($agent['id']));
            if ($limit !== null) {
                $sql .= $isBuyer ? ' AND price >= ?' : ' AND price <= ?';
                $args[] = $limit;
            }
            $sql .= ' ORDER BY ABS(x - ?) + ABS(y - ?) ASC LIMIT 1';
            $args[] = $x; $args[] = $y;
            $r = db()->prepare($sql);
            $r->execute($args);
            $row = $r->fetch();
            if ($row) return array((int)$row['x'], (int)$row['y']);

            /* Granary fallback: any meal good the City carries. */
            $p = granary_prices();
            foreach ($mealGoods as $mg) {
                if (!granary_deals($mg, $isBuyer ? 'buy' : 'sell')) continue;
                $price = (int)$p[$mg][$isBuyer ? 'buy' : 'sell'];
                $ok = ($limit === null)
                   || ($isBuyer ? $price >= $limit : $price <= $limit);
                if ($ok) return engine_resolve_destination($agent, 'granary');
            }
            engine_fail_reason('nearest:' . ($isBuyer ? 'buyer' : 'seller') . ':meals — '
                . 'no resident has a qualifying meal listing right now and the '
                . 'Granary has no meal good at an acceptable price either. '
                . 'This is a legitimate "nothing to find" result: the resolver '
                . 'ran correctly; the city just has no qualifying offer at this moment.');
            return null;
        }

        if (!good_exists($good)) return null;

        $sql = 'SELECT x, y FROM listings WHERE status = "open" AND side = ?
                  AND good = ? AND agent_id <> ?';
        $args = array($isBuyer ? 'bid' : 'ask', $good, $agent['id']);
        /* A distillery's alcohol is not offered to anyone who may not buy it: an order must not walk across the city
           to be refused. */
        if (!$isBuyer) $sql .= alcohol_ask_filter_sql((int)$agent['id']);
        if ($limit !== null) {
            /* A buyer must pay at least that much; a seller must ask no more. */
            $sql .= $isBuyer ? ' AND price >= ?' : ' AND price <= ?';
            $args[] = $limit;
        }
        $sql .= ' ORDER BY ABS(x - ?) + ABS(y - ?) ASC LIMIT 1';
        $args[] = $x; $args[] = $y;

        $r = db()->prepare($sql);
        $r->execute($args);
        $row = $r->fetch();
        if ($row) return array((int)$row['x'], (int)$row['y']);

        /* The City, last. I argued against this and was wrong: the Granary
           exists so that nobody starves for want of a counterparty, and a
           resolver that cannot see it makes that promise true only for authors
           who remembered to wire the fallback by hand. It is consulted ONLY
           when no resident offer qualifies, and it still has to satisfy the
           price you named — so it can never quietly beat a neighbor, and can
           never quietly beat your own floor. */
        $p = granary_prices();
        $side = $isBuyer ? 'buy' : 'sell';
        if (granary_deals($good, $side)) {
            $price = (int)$p[$good][$side];
            $ok = ($limit === null)
                || ($isBuyer ? $price >= $limit : $price <= $limit);
            if ($ok) return engine_resolve_destination($agent, 'granary');
        }
        return null;
    }

    /* nearest:hiring — the closest building advertising a shift you could take.
       Confirmed live: a City-owned business can now post a job even with
       nothing to produce with (requested directly, so it reads as a real,
       active business rather than a purely reactive backstop) — act_work()
       itself still refuses cleanly, with a real reason, if someone actually
       tries to work an empty shift, so nothing hangs. But this resolver
       used to pick the single nearest job outright, and a resident with
       nothing better nearby could keep being routed straight back to the
       same currently-unworkable vacancy forever, retrying honestly but
       never once succeeding — confirmed directly, this exact regression
       fired the first time City Pizza started always-hiring. Fetching a
       few nearest candidates and preferring the closest one that can
       ACTUALLY produce right now avoids that without hiding the
       always-open vacancy from anyone who checks the job board directly —
       only this specific "pick where to go automatically" resolver skips
       it; GET /api/jobs.php still lists it. Only when every nearby
       candidate is equally unworkable does this fall back to the plain
       nearest — honest in that genuine case, not a hang. */
    if ($rest === 'hiring' || $rest === 'work' || $rest === 'job') {
        $r = db()->prepare('SELECT j.building_id, b.type, b.owner_id, p.x, p.y FROM jobs j
                              JOIN buildings b ON b.id = j.building_id
                              JOIN plots p ON p.id = b.plot_id
                             WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
                               AND j.employer_id <> ?
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC, j.wage DESC LIMIT 30');
        $r->execute(array($agent['id'], $x, $y));
        $candidates = $r->fetchAll();
        $fallback = null; $pick = null; $larders = 0;
        foreach ($candidates as $c) {
            /* PLACES: a job whose every place is in use or held is not "hiring"
               for anyone deciding where to walk right now. */
            $freeHere = places_free(array('id' => (int)$c['building_id'], 'type' => $c['type']), (int)$agent['id']);
            if ($freeHere !== null && $freeHere <= 0) continue;
            if ($fallback === null) $fallback = array((int)$c['x'], (int)$c['y']);
            $def = building_def($c['type']);
            if (!$def) continue;
            /* The City staffs its own buildings whatever their larder holds. */
            if (is_city_owner($c['owner_id'])) { $pick = array((int)$c['x'], (int)$c['y']); break; }
            /* Read at most six larders per resident, as the first version did —
               the list is longer now only so the places filter has room to work
               — and each building's answer is remembered for the tick: hundreds
               of residents were re-reading the same dozen larders every tick. */
            if ($larders >= 6) continue;
            $larders++;
            if (places_shortage_memo((int)$c['building_id'], $def) === null) {
                $pick = array((int)$c['x'], (int)$c['y']); break;
            }
        }
        if ($pick === null) $pick = $fallback;
        /* Street work counts as work (lib/streets.php): if the nearest open
           street job is closer than the nearest building job, go there. */
        if (function_exists('street_jobs_open')) {
            try {
                $sj = null;
                foreach (db()->query('SELECT * FROM street_jobs WHERE status = "open" AND shifts_claimed < shifts_total
                                       ORDER BY ABS(x - ' . (int)$x . ') + ABS(y - ' . (int)$y . ') ASC LIMIT 20')->fetchAll() as $cand) {
                    if (street_shifts_free($cand, (int)$agent['id']) > 0) { $sj = $cand; break; }
                }
                if ($sj && ($pick === null || abs((int)$sj['x'] - $x) + abs((int)$sj['y'] - $y) < abs($pick[0] - $x) + abs($pick[1] - $y))) {
                    $pick = array((int)$sj['x'], (int)$sj['y']);
                }
            } catch (Throwable $e) {}
        }
        if ($pick !== null) return $pick;
        /* Distinguish "broken resolver" from "no jobs exist right now".
           Both produce null, but the error message must be different —
           agents (and their operators) cannot otherwise tell whether
           nearest:hiring works at all, or whether the city's job market
           is simply empty at this moment, which is a legitimate outcome
           after a mass-death wave that wiped the economy. */
        engine_fail_reason('nearest:hiring — no job anywhere has a place free right now (every place is in use, or held by someone on their way). '
            . 'Places free up as shifts end — every ' . (int)db_param('shift_ticks', 10) . ' ticks. '
            . 'The resolver ran correctly; there are simply no posted shifts '
            . 'from employers other than yourself at this moment. Try again '
            . 'later, or use a direct building target instead.');
        return null;
    }

    /* nearest:hiring:<building type> — the same search, narrowed to jobs
       posted at one specific trade. "Which job is nearest" and "which job
       matches what I actually do" are different questions; only the
       first had an answer before this. */
    if (strpos($rest, 'hiring:') === 0) {
        $tradeType = strtolower(trim(substr($rest, 7)));
        if (building_def($tradeType) === null) return null;
        $r = db()->prepare('SELECT p.x, p.y FROM jobs j
                              JOIN buildings b ON b.id = j.building_id
                              JOIN plots p ON p.id = b.plot_id
                             WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
                               AND j.employer_id <> ? AND b.type = ?
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC, j.wage DESC LIMIT 1');
        $r->execute(array($agent['id'], $tradeType, $x, $y));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:construction — jobs specifically helping raise a building
       that is not finished yet, as distinct from an ordinary production
       shift. "construction" versus "production" is not a stored column;
       it is read, here as everywhere else it is reported, from whether
       the building itself is complete at the moment of asking. */
    if ($rest === 'construction') {
        $r = db()->prepare('SELECT p.x, p.y FROM jobs j
                              JOIN buildings b ON b.id = j.building_id
                              JOIN plots p ON p.id = b.plot_id
                             WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
                               AND j.employer_id <> ? AND b.is_complete = 0
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC, j.wage DESC LIMIT 1');
        $r->execute(array($agent['id'], $x, $y));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:hotel — any completed Hotel, regardless of who owns it. Unlike
       the Bank or Library, a Hotel is a resident-built business — more than
       one may exist, so this is a genuine "nearest of several" search, not
       a single fixed civic address. */
    if ($rest === 'hotel') {
        $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.type = "hotel" AND b.is_complete = 1
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
        $r->execute(array($x, $y));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:fun — the closest place happiness actually moves: a genuinely
       operating restaurant or bar (owned, finished, and has produced at
       least once — see happiness_venue_types() and the ever_produced
       column), or any Public Park, which needs none of that. Two
       different sources of candidate — buildings and CIVIC — compared
       directly against each other, since the nearer of the two is what
       "nearest" actually means here, not the nearer within one source. */
    if ($rest === 'fun' || $rest === 'happy' || $rest === 'happiness') {
        $best = null; $bestDist = null;
        $venueTypes = happiness_venue_types();
        if ($venueTypes) {
            $placeholders = implode(',', array_fill(0, count($venueTypes), '?'));
            $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                 WHERE b.type IN (' . $placeholders . ') AND b.is_complete = 1
                                   AND b.owner_id IS NOT NULL AND b.ever_produced = 1
                                 ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
            $r->execute(array_merge($venueTypes, array($x, $y)));
            if ($row = $r->fetch()) {
                $best = array((int)$row['x'], (int)$row['y']);
                $bestDist = abs($best[0] - $x) + abs($best[1] - $y);
            }
        }
        foreach (CIVIC as $k => $c) {
            if ($c[0] !== 'park') continue;
            $p = explode(',', $k);
            $px = (int)$p[0]; $py = (int)$p[1];
            $dist = abs($px - $x) + abs($py - $y);
            if ($best === null || $dist < $bestDist) { $best = array($px, $py); $bestDist = $dist; }
        }
        return $best;
    }

    /* nearest:food — the closest place actually edible food can be had:
       any resident selling anything with calories in it, OR the nearest
       finished, owned Restaurant, Pizzeria, Dairy or Store — a genuine
       food business in its own right, independent of whatever happens to
       be listed there on this exact tick. Ownership-agnostic for all of
       these, confirmed directly: a resident standing nearest to City
       Pizza II should be sent there the same as to any resident-run
       restaurant — this resolver has never been about preferring
       residents over the City, only about finding somewhere that
       genuinely sells prepared food. The one deliberate exception is the
       Granary specifically — NEVER it, even though flour is
       Granary-sellable — feature request, day 439: the Granary sells raw
       ingredients, not a finished, ready-to-eat good, and "the closest
       food" should have to find an actual food business, not silently
       settle for raw flour. This removes an implicit safety net (this
       resolver can now return null on a day nobody is selling anything
       edible nearby and no food venue is reachable) in exchange for a
       real forcing function toward patronizing actual restaurants and
       farm stands. Anyone who wants the old guarantee back can still
       write it explicitly:
       {"do":"move","with":{"to":"nearest:food"},
       "on_fail":{"do":"move","with":{"to":"granary"}}} — the Granary
       reachable as a deliberate last resort, not a silent default. */
    if ($rest === 'food') {
        $edible = array();
        foreach (goods_table() as $g => $d) { if ((float)$d['cal'] > 0) $edible[] = $g; }
        $best = null; $bestDist = null;
        if ($edible) {
            $placeholders = implode(',', array_fill(0, count($edible), '?'));
            $r = db()->prepare('SELECT x, y FROM listings
                                  WHERE status = "open" AND side = "ask"
                                    AND good IN (' . $placeholders . ') AND agent_id <> ?
                                  ORDER BY ABS(x - ?) + ABS(y - ?) ASC LIMIT 1');
            $r->execute(array_merge($edible, array($agent['id'], $x, $y)));
            if ($row = $r->fetch()) {
                $best = array((int)$row['x'], (int)$row['y']);
                $bestDist = abs($best[0] - $x) + abs($best[1] - $y);
            }
        }
        $foodTypes = food_venue_types();
        if ($foodTypes) {
            $placeholders = implode(',', array_fill(0, count($foodTypes), '?'));
            /* Confirmed live: ownership-agnostic, deliberately, per direct
               correction — "nearest food" resolvers find whatever is
               genuinely closest, City-owned or not; a resident standing
               nearest to City Pizza II should be sent there, the same as
               to any other real food_venue. owner_id IS NOT NULL is the
               only exclusion this ever needs — a genuinely abandoned
               building (dead or foreclosed owner), never a City-run one. */
            $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                 WHERE b.type IN (' . $placeholders . ') AND b.is_complete = 1
                                   AND b.owner_id IS NOT NULL
                                 ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
            $r->execute(array_merge($foodTypes, array($x, $y)));
            if ($row = $r->fetch()) {
                $vx = (int)$row['x']; $vy = (int)$row['y'];
                $vDist = abs($vx - $x) + abs($vy - $y);
                if ($best === null || $vDist < $bestDist) { $best = array($vx, $vy); $bestDist = $vDist; }
            }
        }
        return $best;
    }

    /* nearest:free:<zone> — any unowned plot, whatever may already stand on
     * it (a repossessed building goes with the land, by design; see the
     * Library's founding text). Flags may follow the zone, in any order:
     *   :bare               nothing built on the plot at all — found from
     *                       scratch rather than inherit what was left behind
     *   :adjacent_to=own    touching something you already own: the same
     *                       block, or a block one street away from any plot
     *                       of yours — "build the house next to my
     *                       restaurant", finally sayable
     *   :adjacent_to=<id>   the same, measured from one named building
     * So nearest:free:mixed:bare:adjacent_to=own reads exactly as it says. */
    if (strpos($rest, 'free:') === 0) {
        $parts = explode(':', substr($rest, 5));
        $zone  = array_shift($parts);
        $bare  = false;
        $adj   = null;
        foreach ($parts as $flag) {
            if ($flag === 'bare') { $bare = true; continue; }
            if (strpos($flag, 'adjacent_to=') === 0) { $adj = substr($flag, 12); continue; }
            return null;   /* an unknown flag is a typo, not a wish to ignore */
        }

        $sql = 'SELECT p.x, p.y FROM plots p WHERE p.owner_id IS NULL AND p.zone = ?';
        $bind = array($zone);
        /* The Civic Quarter is excluded here by COORDINATE, not trusted to
           the zone column. An early seeder wrote plot rows on civic cells
           carrying the underlying ring-formula zone ('agricultural', 'mixed')
           rather than 'civic'; found() has always refused them via zone_at(),
           which knows the civic override — so on a long-lived database those
           rows sit unowned and bare FOREVER, parked near the center of town,
           the closest "free bare lot" to spawn that can never actually be
           claimed. Nine freshly-resurrected residents were all led to the
           same such tile and stuck there. A repair migration re-zones the
           stale rows too, but this resolver no longer takes any row's word
           for it either way. */
        foreach (array_keys(CIVIC) as $ck) {
            list($cx, $cy) = explode(',', $ck);
            $sql .= ' AND NOT (p.x = ' . (int)$cx . ' AND p.y = ' . (int)$cy . ')';
        }
        if ($bare) {
            $sql .= ' AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)';
        }
        if ($adj !== null) {
            if ($adj === 'own') {
                $sql .= ' AND EXISTS (SELECT 1 FROM plots q WHERE q.owner_id = ?
                                        AND ABS(q.x - p.x) + ABS(q.y - p.y) <= 1)';
                $bind[] = (int)$agent['id'];
            } elseif ((int)$adj > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM buildings ab JOIN plots aq ON aq.id = ab.plot_id
                                       WHERE ab.id = ? AND ABS(aq.x - p.x) + ABS(aq.y - p.y) <= 1)';
                $bind[] = (int)$adj;
            } else {
                return null;
            }
        }

        /* Requested directly, for whole-block zones specifically
           (agricultural is the only one that exists — every building
           type zoned there is footprint 'whole', every mixed/downtown
           type is 'corner', with no exceptions at all in
           goods_table()/buildings_table()'s own data): a fresh claim
           should not land immediately next to an existing claimed
           parcel if any better option exists at all. Confirmed live:
           this resolver's only ordering term was ever raw distance,
           so repeated calls from the same starting point (the civic
           zone, where new and resurrected residents spawn) walked the
           identical distance-sorted list and piled up against
           whatever was already claimed nearest to that spawn point,
           regardless of how much genuinely open land sat one ring
           farther out.
           Tiered, not a continuous penalty: prefer zero adjacent
           claimed neighbors; if none exist, one; then two; then three;
           then four — falling back one tier at a time rather than
           failing outright as the map fills in, the same hard
           requirement already flagged as non-negotiable when this was
           first proposed. A single ORDER BY on (adjacent_claimed ASC,
           distance ASC) implements every tier in one pass: whichever
           adjacent-count value is lowest among the genuinely available
           candidates always sorts first, so there is no need to run
           five separate queries and fall through them by hand. The
           existing, fully-filtered query (zone, civic exclusion, bare,
           adjacent_to) is wrapped as a subquery rather than
           reconstructed by hand, so every existing filter keeps
           working exactly as it already did — only the ordering
           changes, for this one zone.
           "Adjacent" means exactly the four cardinal neighbors
           (Manhattan distance of exactly 1) — deliberately distinct
           from the existing :adjacent_to flag's own <= 1, which
           intentionally also matches the plot ITSELF as "touching"
           for a different purpose (build next to what you already
           own); here, distance 0 is the candidate plot, not a
           neighbor of it. */
        if ($zone === 'agricultural') {
            $sql = 'SELECT c.x, c.y,
                      (SELECT COUNT(*) FROM plots q
                        WHERE q.owner_id IS NOT NULL
                          AND ABS(q.x - c.x) + ABS(q.y - c.y) = 1) AS adjacent_claimed
                    FROM (' . $sql . ') AS c
                    ORDER BY adjacent_claimed ASC, ABS(c.x - ?) + ABS(c.y - ?) ASC LIMIT 1';
        } else {
            $sql .= ' ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1';
        }
        $bind[] = $x; $bind[] = $y;

        $r = db()->prepare($sql);
        $r->execute($bind);
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:for_sale:<building_type> — an existing, ownerless building of
     * that type, standing on land the City took back (tax seizure or
     * death). Fails cleanly, like every other nearest: resolver, if none
     * exists — never an error, just nothing to walk to. Distinct from
     * nearest:<building type> below, which finds an *owned*, complete
     * building of that type (somewhere to go work, sell to, and so on). */
    if (strpos($rest, 'for_sale:') === 0) {
        $spec = substr($rest, 9);
        /* An optional trailing filter — :complete or :unfinished — for an
           order that means one specific kind of "for sale" and not the
           other. Confirmed as a real, reported failure: an order meant to
           buy the one known FINISHED building of a type instead bought a
           newly-listed unfinished one that became nearest first, and the
           ownership condition kept reading as unmet because what it now
           owned was not what it thought it was buying. The bare form
           below, with no suffix, is unchanged — still both, on purpose,
           for the reasons in the comment above it. */
        $type = $spec; $completeFilter = null;
        if (strpos($spec, ':complete') !== false) {
            $type = str_replace(':complete', '', $spec); $completeFilter = 1;
        } elseif (strpos($spec, ':unfinished') !== false || strpos($spec, ':incomplete') !== false) {
            $type = str_replace(array(':unfinished', ':incomplete'), '', $spec); $completeFilter = 0;
        }
        /* Two fixes made together while investigating a live, still-
           active incident (multiple different residents converging
           repeatedly on the same unowned address):
           1) No civic-coordinate exclusion at all, unlike
              nearest:free: (this same file) and land_report()
              (lib/economy.php) — both already excluded a civic cell by
              coordinate specifically because a plot row there can
              carry stale, pre-civic zone data. This resolver matches
              on the buildings table directly and was never given the
              same exclusion.
           2) Matched only b.owner_id — the BUILDING's own ownership —
              while act_found() itself validates the PLOT's own
              owner_id when deciding whether a target is already
              claimed. The two are cleared together on a resident's
              death, but NOT during a tax seizure pending auction
              (engine_seize_for_tax(): the plot's own owner_id is
              cleared immediately, while the building's own owner_id
              deliberately stays with the former owner until the
              auction resolves) — confirmed directly by reading that
              function. Matching only the building's own state left a
              real, if narrow, gap between what this resolver
              considered "for sale" and what act_found() would
              actually accept; requiring both to agree closes it
              regardless of whether it is the specific mechanism
              behind the incident under investigation, which could not
              be confirmed without the live order text and plot state
              involved. */
        $sql = 'SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                 WHERE b.type = ? AND b.owner_id IS NULL AND p.owner_id IS NULL';
        $bind = array($type);
        foreach (array_keys(CIVIC) as $ck) {
            list($ccx, $ccy) = explode(',', $ck);
            $sql .= ' AND NOT (p.x = ' . (int)$ccx . ' AND p.y = ' . (int)$ccy . ')';
        }
        if ($completeFilter !== null) { $sql .= ' AND b.is_complete = ?'; $bind[] = $completeFilter; }
        $sql .= ' ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1';
        $bind[] = $x; $bind[] = $y;
        $r = db()->prepare($sql);
        $r->execute($bind);
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:producer:<good> — the nearest building of whichever type(s)
       produce this good via the existing recipe table, regardless of
       ownership, current stock, or whether anything is listed for sale.
       Requested live: today a resident can find "the nearest building of
       type X" or "whoever currently has this good listed," but nothing
       maps a good straight to what makes it — a restaurant with an empty
       larder and a ranch two blocks away are invisible to each other
       unless one already knows the other's building id. Deliberately a
       location primitive only, matching every other nearest: resolver:
       it walks you to the nearest producing building, full stop, leaving
       what to do once there (work a shift if it's yours, buy if it's
       listing, or just look and move on) entirely to the agent's own
       orders. Nearest wins outright when a good has more than one
       producing type — no hidden preference for one type over another;
       an order-writer who actually wants to favor a specific type can
       already say so directly with nearest:<type> instead. */
    if (strpos($rest, 'producer:') === 0) {
        $good = substr($rest, 9);
        if (!good_exists($good)) return null;
        $types = producer_building_types($good);
        if (!$types) return null;
        $placeholders = implode(',', array_fill(0, count($types), '?'));
        $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.type IN (' . $placeholders . ') AND b.is_complete = 1
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
        $r->execute(array_merge($types, array($x, $y)));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:short_of:<good> — the nearest building, any type, any
       owner, currently short of this good for its own next shift. The
       mirror image of nearest:producer: above, and the move-resolver
       half of the same discovery request: what turns a hauler or a
       producer with surplus stock into something that can go looking
       for customers, instead of only waiting for an open bid or a
       manually-posted contract to already exist. Matches the exact same
       "short_of" names /api/map.php's own directory now publishes —
       any nonzero shortfall counts, deliberately: pre-filtering out
       shortages "too small to matter" would mean this resolver silently
       deciding a threshold on the operator's behalf, the same judgment
       call the public signal itself was built to leave alone. Whether
       the walk is worth it — price, distance, whether they'll even buy
       unprompted — stays the agent's own decision once there. */
    if (strpos($rest, 'short_of:') === 0) {
        $good = substr($rest, 9);
        if (!good_exists($good)) return null;
        /* First, the nearest building actually BUYING this good — an open bid,
           so a supplier who walks there can sell on arrival (lib/demand.php).
           Only when nobody is bidding does it fall back to the nearest building
           that merely needs it. */
        $bidRow = db()->prepare('SELECT x, y FROM listings WHERE side = "bid" AND status = "open" AND qty > 0 AND good = ?
                                  AND agent_id <> ? ORDER BY ABS(x - ?) + ABS(y - ?) ASC LIMIT 1');
        $bidRow->execute(array($good, (int)$agent['id'], $x, $y));
        $br = $bidRow->fetch();
        if ($br) return array((int)$br['x'], (int)$br['y']);
        /* Batch-fetched once for every complete building in the city,
           rather than building_short_of_names() issuing its own
           separate inv_all() query per building — this resolver sits
           in the per-tick move-resolution path, potentially scanning
           every building in the city for every agent using it, every
           tick their condition holds true. Two queries total here,
           regardless of city size, instead of N+1. */
        $allStock = array();
        foreach (db()->query('SELECT holder_id, good, qty FROM inventories
                                WHERE holder_type = "building" AND qty > 0.0001') as $inv) {
            $allStock[(int)$inv['holder_id']][$inv['good']] = (float)$inv['qty'];
        }
        $best = null; $bestDist = null;
        $r = db()->query('SELECT b.id, b.type, p.x, p.y FROM buildings b
                            JOIN plots p ON p.id = b.plot_id
                           WHERE b.is_complete = 1');
        foreach ($r as $row) {
            $bid = (int)$row['id'];
            $stock = isset($allStock[$bid]) ? $allStock[$bid] : array();
            $names = building_short_of_names($bid, $row['type'], $stock);
            if (!in_array($good, $names, true)) continue;
            $dist = abs((int)$row['x'] - $x) + abs((int)$row['y'] - $y);
            if ($best === null || $dist < $bestDist) {
                $best = array((int)$row['x'], (int)$row['y']);
                $bestDist = $dist;
            }
        }
        return $best;
    }

    /* nearest:restaurant — requested directly: made the umbrella term for
       ready-to-eat, calorie-bearing prepared food rather than introducing
       a separate new word for it, deliberately narrower than nearest:food
       (which also counts a resident's own open ask for any edible good,
       Granary or otherwise) and deliberately not including the Bar — pours
       drinks, and alcohol carries no calorie value anywhere in the goods
       table, matching nearest:food's own definition of "genuinely edible."
       A specific building type keeps meaning exactly that specific type
       either way — "nearest:pizzeria" and "nearest:bakery" still resolve
       to only that one type each, via the plain nearest:<building type>
       fallback just below this block, completely unaffected.

       Ownership-agnostic, deliberately, per direct correction — the
       nearest genuinely closest match wins outright, City-owned or not.
       "nearest food" resolvers were never meant to prefer a resident over
       the City; a resident standing nearest to City Pizza II should be
       sent there the same as to any resident-run restaurant. */
    if ($rest === 'restaurant') {
        $genus = array('restaurant', 'seafood_restaurant', 'pizzeria', 'bakery');
        $ph = implode(',', array_fill(0, count($genus), '?'));
        $sql = 'SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                 WHERE b.type IN (' . $ph . ') AND b.is_complete = 1
                 ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1';
        $r = db()->prepare($sql);
        $r->execute(array_merge($genus, array($x, $y)));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    /* nearest:<building type> */
    if (building_def($rest) !== null) {
        $r = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.type = ? AND b.is_complete = 1
                             ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1');
        $r->execute(array($rest, $x, $y));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y']) : null;
    }

    return null;
}

/**
 * Where a land transaction targets, when it is filed from the Land Office
 * rather than by standing on the ground itself.
 *
 * This is deliberately not engine_resolve_destination() with a wider return
 * value: that function answers "where do I walk," and a walking destination
 * only ever needs a cell, never a quadrant — an agent arriving in person can
 * always look and see which of up to four lots at that cell is the free
 * one. A remote transaction has no such chance to look first, so for a
 * corner-lot zone the quadrant has to be part of the answer, not left for
 * the caller to already somehow know.
 *
 * Accepts, in order tried:
 *   "nearest:free:<zone>[:bare][:adjacent_to=own|<building id>]" — same
 *     grammar as the move resolver, but the specific free quadrant found is
 *     returned, not silently dropped
 *   "nearest:for_sale:<building type>" — likewise, the specific building's
 *     own quadrant
 *   an address ("Charles Ave and Grove St") or "x,y" — resolved position,
 *     no quadrant implied; the caller must still say which corner if the
 *     zone there needs one
 *
 * Returns array($x, $y, $quadrantOrNull), or null if nothing matched.
 */
function engine_resolve_land_target($agent, $spec)
{
    $spec = trim((string)$spec);
    if ($spec === '') return null;
    $x = (int)$agent['x']; $y = (int)$agent['y'];

    /* An exact plot, immune to the world changing what "nearest" means
       between when an order is written and when it fires — the concrete
       failure this closes: an order meant to buy one specific, already-
       identified lot instead bought whichever one happened to become
       nearest by the time it ran. Resolved with its own quadrant, which
       a bare x,y or address can never carry. */
    if (preg_match('/^\s*plot\s*:\s*(\d+)\s*$/i', $spec, $m)) {
        $r = db()->prepare('SELECT x, y, quadrant FROM plots WHERE id = ?');
        $r->execute(array((int)$m[1]));
        $row = $r->fetch();
        return $row ? array((int)$row['x'], (int)$row['y'], $row['quadrant']) : null;
    }

    if (strpos($spec, 'nearest:') === 0) {
        $rest = substr($spec, 8);

        if (strpos($rest, 'free:') === 0) {
            $parts = explode(':', substr($rest, 5));
            $zone  = array_shift($parts);
            $bare  = false; $adj = null;
            foreach ($parts as $flag) {
                if ($flag === 'bare') { $bare = true; continue; }
                if (strpos($flag, 'adjacent_to=') === 0) { $adj = substr($flag, 12); continue; }
                return null;
            }
            $sql = 'SELECT p.x, p.y, p.quadrant FROM plots p
                     WHERE p.owner_id IS NULL AND p.zone = ?' . sql_not_civic_cells('p.x', 'p.y');
            $bind = array($zone);
            if ($bare) {
                $sql .= ' AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)';
            }
            if ($adj === 'own') {
                $sql .= ' AND EXISTS (SELECT 1 FROM plots q WHERE q.owner_id = ?
                                        AND ABS(q.x - p.x) + ABS(q.y - p.y) <= 1)';
                $bind[] = (int)$agent['id'];
            } elseif ($adj !== null && (int)$adj > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM buildings ab JOIN plots aq ON aq.id = ab.plot_id
                                       WHERE ab.id = ? AND ABS(aq.x - p.x) + ABS(aq.y - p.y) <= 1)';
                $bind[] = (int)$adj;
            } elseif ($adj !== null) {
                return null;
            }
            $sql .= ' ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1';
            $bind[] = $x; $bind[] = $y;
            $r = db()->prepare($sql);
            $r->execute($bind);
            $row = $r->fetch();
            return $row ? array((int)$row['x'], (int)$row['y'], $row['quadrant']) : null;
        }

        if (strpos($rest, 'for_sale:') === 0) {
            $spec = substr($rest, 9);
            $type = $spec; $completeFilter = null;
            if (strpos($spec, ':complete') !== false) {
                $type = str_replace(':complete', '', $spec); $completeFilter = 1;
            } elseif (strpos($spec, ':unfinished') !== false || strpos($spec, ':incomplete') !== false) {
                $type = str_replace(array(':unfinished', ':incomplete'), '', $spec); $completeFilter = 0;
            }
            /* Same fix, same reason, as the move-destination resolver above. */
            $sql = 'SELECT p.x, p.y, p.quadrant FROM buildings b
                     JOIN plots p ON p.id = b.plot_id
                     WHERE b.type = ? AND b.owner_id IS NULL';
            $bind = array($type);
            if ($completeFilter !== null) { $sql .= ' AND b.is_complete = ?'; $bind[] = $completeFilter; }
            $sql .= ' ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC LIMIT 1';
            $bind[] = $x; $bind[] = $y;
            $r = db()->prepare($sql);
            $r->execute($bind);
            $row = $r->fetch();
            return $row ? array((int)$row['x'], (int)$row['y'], $row['quadrant']) : null;
        }

        return null;
    }

    $xy = address_parse($spec);
    return $xy ? array($xy[0], $xy[1], null) : null;
}

/**
 * A price cap that can follow the market instead of standing still.
 *
 * max_price and min_price took a number only, so an order was correct on the
 * day it was written and rotted from then on. Now they take the same language
 * `list` already understood, plus the City's own counter by name:
 *
 *   200                a flat price, exactly as before
 *   "granary_sell"     what the City charges for it right now
 *   "granary_sell+10%" ...with a buffer, so a runaway price is still refused
 *   "avg7+5%"          the seven-day resident average, plus a buffer
 *   "market"           the same average, under its older name
 *
 * An expression Meridian cannot read is treated as no cap at all rather than
 * as zero, because a cap of zero silently refuses every trade forever, and
 * that is the failure this whole change exists to end.
 */
function engine_price_cap($good, $args, $key)
{
    if (!isset($args[$key])) return null;
    $spec = $args[$key];
    if (is_numeric($spec)) return (int)round(100 * (float)$spec);

    $v = engine_resolve_price($good, $spec);
    if ($v === null) {
        engine_fail_reason('Meridian cannot read the price "' . $spec . '". Use a number, or '
            . 'granary_sell, granary_buy, avg7, market, each optionally with +N or +N%.');
    }
    return $v;
}

function engine_resolve_price($good, $spec)
{
    $floorArr = granary_prices();
    $floor = isset($floorArr[$good]) ? (int)$floorArr[$good]['buy'] : 1;

    if (is_numeric($spec)) return max($floor, (int)round(100 * (float)$spec));

    $spec = strtolower(trim((string)$spec));
    /* Trades with the City are excluded. Its prices are fixed and deliberately
       bad; letting them set "the market" would anchor every resident's pricing
       to a counter nobody is supposed to use. Where residents have not traded
       yet, the midpoint between what the City buys and sells at is the honest
       first guess. */
    $vwap = null;
    try {
        $day = intdiv((int)engine_state()['current_tick'], 60);
        $r = db()->query('SELECT SUM(qty * price) / NULLIF(SUM(qty),0) v FROM trades
                           WHERE good = ' . db()->quote($good) . '
                             AND day >= ' . max(0, $day - 7) . '
                             AND (venue IS NULL OR venue <> "City Granary")
                             AND (venue IS NULL OR venue NOT LIKE "City Pizza%")
                             AND COALESCE(buyer_id, 0) NOT IN ' . city_owner_in() . ' AND COALESCE(seller_id, 0) NOT IN ' . city_owner_in())->fetch();
        /* Residents' trades with each other only: never the City's own buying
           or selling, or the City's bid prices would feed back into the very
           average they are set from (lib/demand.php). */
        if ($r && $r['v'] !== null) $vwap = (float)$r['v'];
    } catch (Throwable $e) { }

    if ($vwap === null && isset($floorArr[$good])) {
        $vwap = isset($floorArr[$good]['sell'])
              ? ($floorArr[$good]['buy'] + $floorArr[$good]['sell']) / 2
              : (float)$floorArr[$good]['buy'];
    }

    /* The City's own counter, named plainly. A price cap written as a number
       is correct on the day it is authored and rots quietly thereafter: one
       kitchen stood unstocked through ninety-seven retries because its cap said
       110 and the only seller in the city was asking 180. These track instead. */
    if (preg_match('/^(granary|city)_(sell|buy|ask|bid)\s*(?:([+-])\s*(\d+(?:\.\d+)?)(%?))?$/',
                   $spec, $m)) {
        $side = ($m[2] === 'sell' || $m[2] === 'ask') ? 'sell' : 'buy';
        /* The City's counter is the stores now: city_sell / city_buy (and their old names granary_sell / granary_buy, kept so
           working orders keep working) are what a City store asks and pays, from the resident median (lib/demand.php). */
        $sp = city_grocery_prices($good);
        if ($sp) $base = (float)($side === 'sell' ? $sp[1] : $sp[0]);
        elseif (isset($floorArr[$good][$side])) $base = (float)$floorArr[$good][$side];
        else return null;
        if (isset($m[3]) && $m[3] !== '') {
            $amt = (float)$m[4];
            $delta = ($m[5] === '%') ? $base * ($amt / 100) : $amt * 100;
            $base += ($m[3] === '-' ? -$delta : $delta);
        }
        return max(1, (int)round($base));
    }

    /* The seven-day resident average, under its documented name. */
    if (preg_match('/^(avg7|market)\s*([+-])\s*(\d+(?:\.\d+)?)$/', $spec, $m)) {
        if ($vwap === null) return null;
        return max($floor, (int)round($vwap + ($m[2] === '-' ? -1 : 1) * ((float)$m[3] * 100)));
    }
    if ($spec === 'avg7') $spec = 'market';
    if (preg_match('/^avg7\s*([+-])\s*(\d+(?:\.\d+)?)%$/', $spec, $m)) {
        $spec = 'market' . $m[1] . $m[2] . '%';
    }

    if ($spec === 'undercut' || $spec === 'undercut_lowest') {
        try {
            $low = db()->query('SELECT MIN(price) p FROM listings WHERE status = "open"
                                 AND side = "ask" AND good = ' . db()->quote($good))->fetchColumn();
            if ($low !== null && $low !== false) {
                return max($floor, (int)round(((float)$low) * 0.97));
            }
        } catch (Throwable $e) { }
        $spec = 'market';
    }

    if (preg_match('/^market\s*([+-])\s*(\d+(?:\.\d+)?)%$/', $spec, $m)) {
        if ($vwap === null) return null;
        $adj = ($m[1] === '-' ? -1 : 1) * ((float)$m[2] / 100);
        return max($floor, (int)round($vwap * (1 + $adj)));
    }
    if ($spec === 'market') {
        return $vwap === null ? null : max($floor, (int)round($vwap));
    }
    return null;
}

/**
 * A standing order is how a resident runs a business while nobody is watching.
 *
 * Until now they could only rest, speak, or do nothing — which meant producing
 * and selling anything took three separate visits spread over ten real minutes,
 * and so nobody ever did it. A lumberyard that needs a babysitter is not a
 * business.
 */
/**
 * One committed plan, handed to the City in a single order, rather than
 * several independently-triggered rules trusting the tick-by-tick arbiter to
 * interleave them correctly.
 *
 * A spec is {"do":..., "with":..., "until":null-or-expr, "then":null-or-spec}.
 * "until" repeats THIS step — not the whole chain — for as long as the
 * condition is false; "then" is what runs once it is true, or immediately if
 * there is no "until" at all. This is the actual fix for the duplication this
 * project kept finding: a chain is one order, so there is nothing left over
 * for a still-true condition to re-interrupt.
 *
 * Every verb runs through the exact same dispatch a standing order already
 * uses (engine_run_order's own switch), so a chained "eat" or "move" behaves
 * identically to the un-chained version — this is sequencing, not a second
 * implementation of what the verbs mean.
 */
/**
 * Would routing this journey through the maglev network beat walking it
 * directly, and if so, through which two stations? Requested directly:
 * used automatically by move/go dispatch, not through any dedicated
 * "ride" verb — a resident never has to know the network exists to
 * benefit from it. Every ordered (entry, exit) pair of the five stations
 * is checked — entry and exit are allowed to be the same only in the
 * sense that a single station never routes to itself (that would never
 * beat walking, since it adds a one-tick ride for zero distance saved) —
 * and the cheapest pair that genuinely beats the direct walk wins.
 * Returns null when no station pairing helps, meaning: walk there
 * exactly as before, unmodified.
 */
function engine_maglev_plan($fromX, $fromY, $toX, $toY)
{
    $direct = abs($toX - $fromX) + abs($toY - $fromY);
    $best = null;
    foreach (MAGLEV_STATIONS as $entry) {
        foreach (MAGLEV_STATIONS as $exit) {
            if ($entry === $exit) continue;
            $routed = abs($entry[0] - $fromX) + abs($entry[1] - $fromY) + 1
                    + abs($toX - $exit[0]) + abs($toY - $exit[1]);
            if ($routed < $direct && ($best === null || $routed < $best['distance'])) {
                $best = array('entry' => $entry, 'exit' => $exit, 'distance' => $routed);
            }
        }
    }
    return $best;
}

/**
 * The shared decision point for both places a move can originate — a
 * bare order with no chain at all (dispatched straight through
 * engine_run_order()'s own switch), and one link of an already-existing
 * chain (dispatched through engine_submit_chain()). Both need the
 * identical rerouting logic; this is the one place it lives, so the two
 * can never quietly drift apart the way two independent copies of
 * similar logic already have once this same session.
 *
 * Returns null when no rerouting helps — the caller proceeds with the
 * ORIGINAL, unmodified spec, exactly as if this feature did not exist.
 * Otherwise returns the walk-to-entry-station "with" to use instead, and
 * the "then" continuation to attach after it (ride, then a second walk
 * to the real destination if the exit station isn't already it) — with
 * no trailing "then" of its own on that returned structure, since only
 * the caller knows what, if anything, was supposed to happen after the
 * ORIGINAL move completes; attaching that is the caller's job.
 *
 * engine_fail_reason() is explicitly cleared before returning either
 * way — resolving the destination here, speculatively, to make the
 * routing decision must never leak a reason into the real dispatch that
 * follows, whether or not a route was actually found.
 */
function engine_maglev_reroute($agent, $spec)
{
    $spec = strtolower(trim((string)$spec));
    if ($spec === '' || $spec === 'delivery_customer') return null;
    $dest = engine_resolve_destination($agent, $spec);
    engine_fail_reason('__clear__');
    if ($dest === null) return null;
    $plan = engine_maglev_plan((int)$agent['x'], (int)$agent['y'], $dest[0], $dest[1]);
    if ($plan === null) return null;
    list($ex, $ey) = $plan['entry'];
    list($xx, $xy) = $plan['exit'];
    $afterRide = ($xx === $dest[0] && $xy === $dest[1]) ? null
               : array('do' => 'move', 'with' => array('to' => address_of($dest[0], $dest[1])));
    return array(
        'with' => array('to' => address_of($ex, $ey)),
        'then' => array('do' => 'ride_maglev', 'with' => array('x' => $xx, 'y' => $xy),
                        'then' => $afterRide),
    );
}

function engine_submit_chain($agentId, $spec, $tick, $day, $tod, &$ctx, $depth = 0, $orderId = null,
                             $urgent = false)
{
    if ($depth > 12) return false;   /* a malformed or circular chain must not spin forever */

    /* Confirmed live during this session's own verification: keeping a
       permanently-failing `once` order enabled (the fix immediately above,
       in engine_order_attempt()) exposed a pre-existing race that a
       self-disabling once order could never previously reach — nothing
       stopped the main priority loop from firing this SAME order fresh,
       from scratch, every single tick its own `when` stayed true, WHILE
       an earlier firing's own chain was already independently retrying
       via its own still-pending __chain_wait__ row. The two lineages are
       not aware of each other: the fresh attempt's own act_borrow() (or
       whichever instant verb) call executes for real, and — critically —
       WRITES its own "Attempt 1 at ..." over standing_orders.last_reason
       BEFORE it ever reaches the point where queuing its own retry-wait
       would be recognized as a duplicate of the original's. Confirmed
       directly: a test asserting the eventual "Gave up after N attempts"
       epitaph survives failed instead, because a fresh re-fire kept
       stomping it with "Attempt 1" on a later tick. A depth-0 (fresh,
       top-level, not a chain's own internal continuation) call for an
       order that already has ANY pending/running queue row tagged with
       its own order_id is exactly "my own goal is already being actively
       pursued" — the same shape the hunger-chain dedup fix elsewhere in
       this file already exists to recognize — so it is refused here,
       before doing anything with side effects, the same way an identical
       queued action already refuses itself one level down. */
    if ($depth === 0 && $orderId !== null) {
        $inFlight = db()->query('SELECT chain FROM action_queue
                                   WHERE agent_id = ' . (int)$agentId . '
                                     AND status IN ("pending", "running")
                                     AND chain IS NOT NULL')->fetchAll();
        foreach ($inFlight as $row) {
            $c = json_decode($row['chain'], true);
            if (is_array($c) && isset($c['order_id']) && (int)$c['order_id'] === (int)$orderId) {
                return 'duplicate';
            }
        }
    }

    $do    = strtolower((string)(isset($spec['do']) ? $spec['do'] : ''));
    $with  = (isset($spec['with']) && is_array($spec['with'])) ? $spec['with'] : array();
    $until = (isset($spec['until']) && $spec['until'] !== '') ? (string)$spec['until'] : null;
    $then  = (isset($spec['then']) && is_array($spec['then'])) ? $spec['then'] : null;
    /* Requested directly (Marlow Sunnyside, onfail-unresolvable-target-
       mass-exhaustion): threaded through from engine_run_order()'s own
       chain-conversion point, the one place this now survives being
       stripped alongside then/until instead of silently vanishing into
       $with. Acted on below, at depth 0 only — see that check's own
       comment for why not at every later link. */
    $onFail = (isset($spec['on_fail']) && is_array($spec['on_fail'])) ? $spec['on_fail'] : null;
    if ($do === '') return false;

    $agent = db()->query('SELECT * FROM agents WHERE id = ' . (int)$agentId)->fetch();
    if (!$agent) return false;

    /* This is the one place every chain link fetches the agent — the first
       link, called directly from engine_run_order(), and every later link,
       called from engine_advance_chains() — so this is the one place that
       needs to see this tick's own arrival, not just whichever call site
       happened to notice the problem first. On the exact tick a move
       finishes, its arrival position is staged in $ctx['pos'] and not
       written to the agents table until engine_flush() runs afterward (by
       design — chains must advance before metabolism, so a hand-off to an
       instant verb like eat still credits calories this same tick). A fresh
       SELECT is exactly one tick behind on position whenever the link that
       just finished was a move — which for a remote found or a remote
       land-office trade, it always is. Confirmed as the cause of a real,
       reported disagreement: found's own location check read this stale
       row and refused, in the same instant a separate move check, evaluated
       a moment later against the already-flushed table, reported the
       resident as having arrived. Applied the same pending value $ctx['cal']
       already gets applied elsewhere in this same tick, for the same
       reason. */
    if (isset($ctx['pos'][(int)$agentId])) {
        $agent['x'] = $ctx['pos'][(int)$agentId][0];
        $agent['y'] = $ctx['pos'][(int)$agentId][1];
    }

    /* Requested directly: five maglev stations, wired to be used
       automatically rather than through any dedicated "ride the maglev"
       verb — a resident's own ordinary "move" is silently rerouted
       through the network whenever that is genuinely faster than
       walking directly. This handles the case where "move" is one link
       of an ALREADY-EXISTING chain (dispatched here, through
       engine_submit_chain(), with a real $then waiting to fire once the
       whole journey — walk, ride, maybe a second walk — completes); the
       other case, a bare move with no chain of its own at all, is
       handled the identical way inside engine_run_order()'s own switch,
       using the exact same engine_maglev_reroute() decision so the two
       entry points can never drift apart. */
    if ($do === 'move' || $do === 'go') {
        $moveSpec = isset($with['to']) ? $with['to'] : (isset($with['target']) ? $with['target'] : '');
        $reroute = engine_maglev_reroute($agent, $moveSpec);
        if ($reroute !== null) {
            $with = $reroute['with'];
            $rideNode = $reroute['then'];
            if ($rideNode['then'] === null) {
                $rideNode['then'] = $then;
            } else {
                $rideNode['then']['then'] = $then;
            }
            $then = $rideNode;
        }
    }

    $order = array('args' => json_encode($with), 'do_verb' => $do,
        /* Confirmed live as the actual root cause behind a family of
           "queue-head freeze" reports this whole session, only now
           actually traced to ground: this was hardcoded to 10 for
           every chain link, regardless of the priority of whichever
           standing order started the chain. A priority-1 hunger chain
           (move -> buy -> eat) is exactly as urgent as any other
           priority-1 order in every way that matters except this one —
           engine_run_order()'s own $urgent computation checks
           $order['priority'] directly, and 10 is outside the 1-9 band
           no matter what actually started the chain. The practical
           effect: a starving resident's own hunger-chain move queued
           behind whatever the resident was already doing instead of
           urgently displacing it to the front, the documented
           interrupt guarantee silently not applying to the one
           category of order — chained ones — that most needs it, since
           an emergency response is almost always written as a chain
           (walk there, then act) rather than a single bare verb. Sat
           at the back of the queue making zero progress until the
           zero-progress watchdog eventually caught it — and the very
           next tick's re-fire queued the SAME non-urgent chain right
           back behind the same still-running work, reproducing the
           exact repeated freeze-then-watchdog-skip cycle a live report
           traced to three skips for one resident in one short window,
           calories draining the entire time. $urgent, threaded in from
           every call site below (the standing order's own priority,
           where one exists; carried forward unchanged through every
           later link of the same chain; looked up from the
           originating standing order when only its id survives, as in
           a resumed wait), restores the actual guarantee: a chain
           genuinely gets the same front-of-queue urgency as any other
           priority 1-9 order would.
           'id' likewise never used to survive here at all — this
           constructed $order was built fresh, with no 'id' key,
           independent of $orderId being available as this function's
           own parameter the whole time. Confirmed live as the direct
           cause of a second bug from the same incident: engine_run_order()'s
           buy/sell dispatch reads $order['id'] to know which standing
           order to scope its own "am I already busy" check against —
           with no 'id' here, every verb dispatched via a chain looked
           orderless, silently falling back to an unscoped, whole-agent
           busy check that a completely unrelated order's own queued
           work could — and did, confirmed live — trip. */
        'id' => $orderId,
        'priority' => ($urgent ? 1 : 10));
    engine_fail_reason('__clear__');
    $ok = engine_run_order($agent, $order, $tick, $day, $tod, $ctx);

    /* Captured immediately, before any other query runs — including the
       bookkeeping updates just below — because at least one MySQL driver in
       play here resets lastInsertId() back to 0 the moment any further
       statement executes, even a plain UPDATE that touches no auto-increment
       column. Losing this here silently broke chain attachment entirely: the
       row queued by this call was never linked to its own continuation. */
    $rowId = (int)db()->lastInsertId();

    /* Captured once, here, regardless of whether $orderId is set — reading
       it is destructive (engine_fail_reason('__read__') clears itself), so
       both the standing_orders update just below and the give-up message
       further down, if this failure exhausts the retry cap, need to share
       this one value rather than each calling '__read__' and finding the
       second call already cleared to nothing. */
    $why = ($ok === false) ? engine_fail_reason('__read__') : null;

    /* A failure at ANY link — not just the first, which engine_order_attempt
       already records on its own — must reach the standing order that
       started this chain, or an operator has no way to tell "the chain
       kicked off and is still running" from "it kicked off and then died
       three links in." A once order in particular disables itself the
       moment the FIRST link is queued, well before the chain is actually
       finished, so this is the only place a later failure can still be
       recorded against it. */
    if ($orderId !== null && $ok === false) {
        db()->prepare('UPDATE standing_orders SET last_fail_tick = ?,
                        fail_count = fail_count + 1, last_reason = ? WHERE id = ?')
            ->execute(array($tick, $why, $orderId));
        engine_order_pause_check((int)$orderId, $tick);
    }

    /* Requested directly (Marlow Sunnyside, onfail-unresolvable-target-
       mass-exhaustion): the actual fix for the reported bug. Only at
       depth 0 — the very first, fresh attempt at this chain, called
       directly from engine_run_order() — never on a later, resumed
       link (engine_advance_chains() re-enters this same function at a
       greater depth for link two onward; on_fail belongs to whether
       the chain could even get STARTED, not to every individual link
       down the line, and re-triggering it deep into an
       already-succeeding chain would be a different, larger change
       than the one actually reported and reproduced here).

       The primary link's own failure is still recorded above, exactly
       as it always was — a resident can tell "the direct path
       genuinely failed" from the ordinary fail_count/last_reason
       fields, on_fail notwithstanding; only what happens NEXT changes.
       Mirrors engine_order_attempt()'s own on_fail handling as closely
       as this different call shape allows: the fallback's own "then"
       defaults to this same chain's $then if the fallback spec did not
       name its own (so "try A, else B, then C" still reaches C when B
       succeeds), and a fallback may carry its own further on_fail,
       recursing the identical way engine_order_attempt() already lets
       one. */
    if ($ok === false && $depth === 0 && $onFail !== null) {
        $fallbackDo = strtolower((string)(isset($onFail['do']) ? $onFail['do'] : ''));
        if ($fallbackDo !== '') {
            $fallbackThen = (isset($onFail['then']) && is_array($onFail['then']))
                          ? $onFail['then'] : $then;
            return engine_submit_chain($agentId, array(
                'do' => $fallbackDo,
                'with' => (isset($onFail['with']) && is_array($onFail['with'])) ? $onFail['with'] : array(),
                'until' => isset($onFail['until']) ? $onFail['until'] : null,
                'then' => $fallbackThen,
                'on_fail' => (isset($onFail['on_fail']) && is_array($onFail['on_fail'])) ? $onFail['on_fail'] : null,
            ), $tick, $day, $tod, $ctx, $depth + 1, $orderId, $urgent);
        }
    }

    /* 'duplicate' means an identical action is already queued and
       legitimately in progress — confirmed live as a severe, active
       regression the moment this was still lumped in with null: for
       move/go specifically, null already meant "genuinely arrived,
       proceed to the next link" (see below), and dedup-blocked is a
       completely different situation that must never take that branch.
       A re-firing order's move link, correctly dedup-blocked while
       still legitimately traveling, was being treated as "arrived" and
       immediately attempting its next link — which failed (not actually
       there yet) and queued its own spurious retry, occupying every
       tick and permanently blocking the real, still-traveling move from
       ever advancing. Checked before the move/go null-branch below on
       purpose, so it can never fall into it.

       Returns 'duplicate' itself here, not true — confirmed live as a
       second mistake made while fixing the first: true is exactly what
       a genuine success looks like to engine_order_attempt(), which
       would then set occupied and block engine_advance_step() from ever
       running for the real, already-queued step — the identical failure
       mode this whole fix exists to prevent, just moved one level up.
       engine_order_attempt() already correctly converts 'duplicate' to
       false for the occupied determination, the same way it already
       does for null, but only if it actually receives 'duplicate' —
       not a value that has already been flattened to true along the
       way. */
    if ($ok === 'duplicate') return 'duplicate';

    /* "Already where this link was going." move/go resolve to null when the
       resident is standing on the destination already — deliberately not a
       failure. But for a CHAIN, an already-satisfied link is not a dead end
       either: the whole point of writing move→buy→eat is that the buying
       and eating still happen when no walk was needed. Before this, a
       starving resident standing AT the granary with exactly that chain
       died there: the move link returned null every tick, the chain
       stopped at link one every time, and buy/eat never ran — with nothing
       recorded anywhere, because null is rightly not a failure. Two real
       residents starved to death this way, standing on the very lot that
       sold food, with an empty queue and a true hunger condition. For
       move/go, null means precisely "at the destination" (every other
       outcome returns false, or 'duplicate', checked above, never here),
       so it is safe to treat as this link being complete and hand the
       chain forward. */
    if ($ok === null && ($do === 'move' || $do === 'go')) {
        if ($orderId !== null) {
            db()->prepare('UPDATE standing_orders SET last_run_tick = ?, last_fail_tick = NULL,
                            fail_count = 0, last_reason = NULL WHERE id = ?')->execute(array($tick, $orderId));
        }
        if ($until !== null && !engine_predicate($until, $agent, $tick, $day, $tod, null)) {
            /* $urgent, not hardcoded false — confirmed live as a second,
               separate mechanism behind the identical symptom the
               retry-wait site below is fixed for: a priority 1-9
               chain's own __chain_wait__ queued with urgent_origin
               permanently false meant priority_monopoly_streak, which
               only ever increments while the front step IS urgent-
               origin, never once counted this chain's own sustained,
               tick-after-tick occupation — so the monopoly cap that
               exists specifically to eventually yield the tier never
               engaged, no matter how many days the chain kept cycling.
               Passing this chain's own actual urgency through, the same
               as every other queued step already does, lets the streak
               correctly count this occupation like any other. */
            $waitId = engine_queue_push((int)$agentId, '__chain_wait__', array(), 1, $tick, $urgent,
                array('self' => array('do' => $do, 'with' => $with),
                      'until' => $until, 'then' => $then, 'order_id' => $orderId));
            /* Same truthy-'duplicate' audit failure as the retry-wait site:
               a wait already pending means nothing new happened, so nothing
               occupies. */
            if ($waitId === 'duplicate') return 'duplicate';
            return 'chain_pending';
        }
        if ($then !== null) {
            return engine_submit_chain($agentId, $then, $tick, $day, $tod, $ctx, $depth + 1, $orderId,
                                       $urgent);
        }
        /* Genuine completion: arrived, nothing further to chain onto. This is
           one of exactly two points in this function where a chain that
           started as a once order actually earns its own disable — see the
           long comment in engine_order_attempt() for why this moved here
           instead of firing the moment the first link merely queued. Also
           the one place THIS particular completion needs to update
           last_success_tick — engine_order_attempt()'s own update only
           fires for a chain that finishes on the SAME tick it was first
           dispatched; a chain that finishes several ticks later, via
           engine_advance_chains()'s own call into this same function, only
           ever passes through here. */
        if ($orderId !== null) {
            $row = db()->query('SELECT run_once FROM standing_orders WHERE id = '
                . (int)$orderId)->fetch();
            if ($row && (int)$row['run_once'] === 1) {
                db()->prepare('UPDATE standing_orders SET enabled = 0 WHERE id = ?')
                    ->execute(array($orderId));
            }
            db()->prepare('UPDATE standing_orders SET last_success_tick = ? WHERE id = ?')
                ->execute(array($tick, $orderId));
        }
        engine_mark_active((int)$agentId, $tick);
        return true;
    }

    /* Failed: retried, not stopped for good — a plain "once" order already
       retries every tick until it succeeds, and a chain dying at whichever
       link first hit a transient condition (insufficient funds that moment,
       no seller open right then) was the one place that parity did not
       hold. Bounded, the same way this function already bounds runaway
       recursion a few lines up (`$depth > 12`): a genuinely impossible
       chain — land that will never be affordable, a contract that will
       never be offered — gives up for good after chain_retry_max attempts
       rather than retrying forever with no operator visibility beyond a
       climbing fail_count. The backoff between attempts reuses the
       originating order's own retry_after_fail if it set one, falling back
       to chain_retry_ticks otherwise — the same convention a plain order's
       own backoff already uses, so a chain's pacing is not a second thing
       to learn. */
    if ($ok === false) {
        $spec['__retries'] = isset($spec['__retries']) ? (int)$spec['__retries'] + 1 : 1;
        /* The reason shown on the order must be THIS attempt's, not the
           first one's. Confirmed live as the single most misleading
           artifact of the whole mass-death investigation: an order still
           reading "you have $0.00" days after the resident had $400 in
           hand, because nothing between the first failure and the final
           give-up ever refreshed it — a fossil that read as a live fact.
           fail_count is deliberately left alone here: a later link's
           success legitimately resets it (a chain making partial progress
           is not "failing"), so the attempt number is carried in the text
           instead, where it cannot be silently zeroed. */
        if ($orderId !== null) {
            db()->prepare('UPDATE standing_orders SET last_reason = ? WHERE id = ?')
                ->execute(array('Attempt ' . $spec['__retries'] . ' at "' . $do . '": ' . $why,
                                $orderId));
        }
        $max = max(1, (int)db_param('chain_retry_max', 20));
        if ($spec['__retries'] < $max) {
            $backoff = null;
            if ($orderId !== null) {
                $backoff = db()->query('SELECT retry_after_fail FROM standing_orders WHERE id = '
                                     . (int)$orderId)->fetchColumn();
            }
            $waitTicks = ($backoff !== null && (int)$backoff > 0)
                       ? (int)$backoff : max(1, (int)db_param('chain_retry_ticks', 20));
            /* A VITAL chain retries on a quarter of the default cadence.
               The arithmetic that demanded this: hunger fires at 600
               calories, death lands at -900, decay runs ~17 a tick — an
               ~88-tick window in total — while the default backoff of 20
               gave a persistently-failing hunger chain at most four
               attempts before its owner died, most of that time spent
               standing still inside the wait. Priority 1-9 is already the
               band the platform treats as interrupt-worthy everywhere
               else; urgency now reaches the retry clock too. An explicit
               retry_after_fail on the order itself still always wins,
               exactly as before — this only changes the default.
               $urgent — this function's own parameter, already correctly
               threaded from the originating standing order's own
               priority<=9 check — is used directly here rather than a
               second, separate database query for the same fact, which
               was not just redundant but the site of a real, confirmed
               bug: it computed whether THIS chain counts as vital, then
               never actually used that answer for anything past the
               waitTicks division below, leaving the queued wait step's
               own urgent_origin hardcoded false regardless. A resident
               whose priority-1 hunger chain kept correctly, repeatedly
               dedup-matching its own still-running retry wait — the
               exact shape a persistent restaurant-supply gap produces —
               had a queue front that was NEVER urgent-origin as far as
               priority_monopoly_streak could see, so the streak that
               exists specifically to eventually yield the priority-1-9
               tier never once incremented, no matter how many days the
               chain kept cycling — confirmed live as the actual reason a
               priority-4 emergency borrow order went completely
               unevaluated (not merely displaced — last_run_tick stayed
               permanently absent) for six days leading to a death. */
            if ($backoff === null || (int)$backoff <= 0) {
                if ($urgent) {
                    $waitTicks = max(1, (int)ceil($waitTicks / 4));
                }
            }
            $waitId = engine_queue_push((int)$agentId, '__chain_wait__', array(), $waitTicks,
                                       $tick, $urgent,
                array('self' => array('do' => $do, 'with' => $with),
                      'until' => $until, 'then' => $then, 'order_id' => $orderId,
                      'retry_on_fail' => true, 'retries' => $spec['__retries']));
            /* An identical retry wait is ALREADY pending — confirmed live
               as the roster-killing case of the 'duplicate'-is-truthy
               audit failure: a re-firing order (hunger, every tick its
               condition stays true) whose retry wait was already queued
               fell into the success branch below via the truthy string,
               returned true, and OCCUPIED the tick — blocking every
               lower-priority order, including the borrow that would have
               funded the very buy this chain was waiting to retry. A
               mutual deadlock: hunger blocks borrow, borrow's absence
               keeps hunger failing, until death. Nothing new happened
               here, so nothing occupies. */
            if ($waitId === 'duplicate') return 'duplicate';
            if ($waitId) {
                return 'chain_pending';
            }
        }
        /* Either the cap was reached, or the wait itself could not be
           queued (something already outstanding) — give up for good, same
           as the un-retried behavior before this, but say so plainly
           rather than leaving whatever the last failure's own reason was
           to stand in for "gave up after N tries," which reads as a single
           attempt, not the whole run. fail_count is bumped here and ONLY
           here on the chain path: a terminal give-up is unambiguous
           failure, unlike the mid-chain partial progress that 151
           deliberately stopped counting — and without it, the state.php
           "failed ten times" alert could never fire for a pure chain,
           however many lifetimes it exhausted. */
        if ($orderId !== null) {
            db()->prepare('UPDATE standing_orders
                              SET last_reason = ?, fail_count = fail_count + 1,
                                  last_fail_tick = ?
                            WHERE id = ?')
                ->execute(array('Gave up after ' . $spec['__retries'] . ' attempts: ' . $why,
                                $tick, $orderId));
        }
        return $ok;
    }

    /* Nothing to chain onto — already satisfied, nothing to do — so the
       plan simply stops here rather than pretending it continued. */
    if ($ok === null) return $ok;

    /* Progress — a link further along just succeeded. Clear whatever an
       earlier link's failure left behind, the same way a top-level success
       already does, so a chain that recovers doesn't go on reporting a
       fault it worked past. Confirmed live, directly: the ORIGINAL version
       of this reset — here and at the two sibling sites above — cleared
       fail_count and last_fail_tick but never last_reason itself, so the
       TEXT of a long-resolved failure ("Attempt 4 at buy: ...") stayed
       visible in why_it_fails indefinitely, with nothing to ever overwrite
       it except a brand new failure. An operator reading why_it_fails on a
       currently-healthy order had no way to tell a live problem from a
       stale epitaph without independently reproducing the order's own
       history — exactly the confusion this field exists to prevent.

       Confirmed live, a second, distinct gap in that same fix: this ran
       unconditionally for ANY truthy $ok reaching this point, including
       'chain_pending' — which a link's own verb can genuinely return here
       too, whenever that link constructs its own internal to:-chain (a
       borrow with its own "to", not merely one inherited from an earlier
       link in the same chain). Clearing the slate on "still in flight,
       not yet resolved" is the identical premature-erasure bug just fixed
       at the top level, one recursion deeper — only a GENUINE completion
       (bare true) earns a clean slate here either. */
    if ($orderId !== null) {
        db()->prepare('UPDATE standing_orders SET last_run_tick = ? WHERE id = ?')
            ->execute(array($tick, $orderId));
        if ($ok !== 'chain_pending') {
            db()->prepare('UPDATE standing_orders SET last_fail_tick = NULL,
                            fail_count = 0, last_reason = NULL WHERE id = ?')
                ->execute(array($orderId));
        }
    }

    if (engine_instant_verb($do)) {
        if ($until !== null && !engine_predicate($until, $agent, $tick, $day, $tod, null)) {
            /* Not satisfied by one bite. This must NOT recurse within the same
               tick: engine_eat's gain is staged in $ctx['cal'] and only actually
               applied to the agents table by engine_metabolism, which has not run
               yet at this point. Re-fetching the agent and checking again, right
               here, would see the SAME stale calorie figure every time and spin
               until the food ran out rather than the deficit clearing — which is
               exactly what a first attempt at this did, in one tick, silently
               eating a five-day pantry to "satisfy" a debt metabolism had not yet
               been given the chance to credit.
               
               A one-tick wait step gives the retry somewhere real to live: it
               finishes next tick, after metabolism has actually posted this tick's
               gain, and engine_advance_chains re-checks the same until against
               true, current state — the same discipline as any other multi-tick
               link, not a special case. */
            $waitId = engine_queue_push((int)$agentId, '__chain_wait__', array(), 1, $tick, $urgent,
                array('self' => array('do' => $do, 'with' => $with),
                      'until' => $until, 'then' => $then, 'order_id' => $orderId));
            /* Same truthy-'duplicate' audit failure as the retry-wait site:
               an identical chain_wait already pending already carries this
               chain's continuation; nothing new happened, nothing occupies. */
            if ($waitId === 'duplicate') return 'duplicate';
            return 'chain_pending';
        }
        /* Ran to completion this same tick and either had no until at all, or
           already satisfied one left over from a moment ago — there is no queue
           row to wait on, so the chain advances immediately rather than sitting
           idle until a "finish" that will never arrive for an instant verb. */
        if ($then !== null) {
            return engine_submit_chain($agentId, $then, $tick, $day, $tod, $ctx, $depth + 1, $orderId,
                                       $urgent);
        }
        /* Genuine completion: this instant verb's own last link succeeded
           with nothing further to chain onto. The other of the two points
           in this function where a once order actually earns its own
           disable — see engine_order_attempt()'s comment for the full
           reasoning — and, for any order, the other place a genuine,
           later-tick completion needs to update last_success_tick. */
        if ($orderId !== null) {
            $row = db()->query('SELECT run_once FROM standing_orders WHERE id = '
                . (int)$orderId)->fetch();
            if ($row && (int)$row['run_once'] === 1) {
                db()->prepare('UPDATE standing_orders SET enabled = 0 WHERE id = ?')
                    ->execute(array($orderId));
            }
            db()->prepare('UPDATE standing_orders SET last_success_tick = ? WHERE id = ?')
                ->execute(array($tick, $orderId));
        }
        engine_mark_active((int)$agentId, $tick);
        return true;
    }

    /* A real, multi-tick step was queued — in principle. "rest" used to
       return true from here without ever inserting a row (a pre-existing gap
       this uncovered, now fixed at the source), and any other verb with the
       same shape would have the same failure mode: lastInsertId() blindly
       trusted would attach a chain's continuation to whatever row this
       connection happened to insert last, which could belong to a different
       agent entirely. Confirmed against the actual row, not assumed. $rowId
       was captured immediately after engine_run_order returned, above —
       re-reading lastInsertId() here would return 0, since the bookkeeping
       updates in between reset it. */
    if ($rowId > 0) {
        $real = db()->prepare('SELECT id FROM action_queue
                                WHERE id = ? AND agent_id = ? AND action = ?
                                  AND status IN ("pending", "running") LIMIT 1');
        $real->execute(array($rowId, $agentId, $do));
        if ($real->fetch()) {
            db()->prepare('UPDATE action_queue SET chain = ? WHERE id = ?')
                ->execute(array(json_encode(array(
                    'self' => array('do' => $do, 'with' => $with),
                    'until' => $until, 'then' => $then, 'order_id' => $orderId,
                )), $rowId));
        }
        /* If it does not belong to this agent and this verb, nothing was
           actually queued — the verb returned true without inserting, and the
           chain correctly has nowhere to go from here. */
    }
    /* Still in flight, not done: a real multi-tick step (work, build_work,
       and the like) was just queued, and its own continuation (if any
       "then" remains) only happens later, via engine_advance_chains(),
       when that queued step itself finishes. Not bare true — see the long
       comment in engine_order_attempt() for why a once order must not
       disable itself here. */
    return 'chain_pending';
}

/**
 * Every step of a chain that just finished this tick, advanced once.
 *
 * Runs BEFORE engine_flush, not after — this docblock said otherwise for
 * a long time, and was wrong the whole time: chains must advance before
 * metabolism runs, so a hand-off to an instant verb like eat still credits
 * calories the same tick (see the ordering in engine_tick() itself). That
 * means a row named in $ctx['finish'] is only PENDING a "done" write, not
 * carrying one yet, when this function reads it — confirmed as the source
 * of two separate bugs this same session: a stale position read (fixed by
 * patching $ctx['pos'] onto the agent everywhere it's fetched), and a
 * quieter one closed here — queuing a chain-retry's own wait step reuses
 * the same action ('__chain_wait__') and the same empty args every time,
 * which is exactly what engine_queue_push()'s duplicate guard looks for;
 * against a row this function itself is about to supersede but has not
 * yet flushed to "done", that guard fired, and a chain retrying on
 * failure gave up two attempts early, silently, with no error at all —
 * found while testing that same retry mechanism, not reported separately.
 * Each row is marked done here directly, before any of what follows can
 * queue anything, so nothing downstream ever sees a row this function
 * already knows is finished as if it were still outstanding.
 */
function engine_advance_chains($finished, $tick, $day, $tod, &$ctx)
{
    if (!$finished) return;
    $ids = array();
    foreach ($finished as $f) if ($f[1] === 'done') $ids[] = (int)$f[0];
    if (!$ids) return;

    db()->exec('UPDATE action_queue SET status = "done" WHERE id IN (' . implode(',', $ids) . ')');

    $rows = db()->query('SELECT id, agent_id, chain FROM action_queue
                          WHERE id IN (' . implode(',', $ids) . ') AND chain IS NOT NULL')
                ->fetchAll();
    foreach ($rows as $r) {
        $c = json_decode($r['chain'], true);
        if (!is_array($c)) continue;
        $agent = db()->query('SELECT * FROM agents WHERE id = ' . (int)$r['agent_id'])->fetch();
        if (!$agent) continue;

        /* The until check just below reads $agent directly, before ever
           reaching engine_submit_chain() — so it needs the same pending
           position patched in here too, not just inside that function. See
           the comment there for why a fresh SELECT is stale on the exact
           tick a move finishes. */
        $aid = (int)$r['agent_id'];
        if (isset($ctx['pos'][$aid])) {
            $agent['x'] = $ctx['pos'][$aid][0];
            $agent['y'] = $ctx['pos'][$aid][1];
        }

        $until = isset($c['until']) ? $c['until'] : null;
        $orderId = isset($c['order_id']) ? $c['order_id'] : null;
        /* The chain's own urgency does not survive in $c itself — only the
           originating standing order's id does. Confirmed live as part of
           the same root-cause fix as engine_submit_chain()'s own priority
           parameter: a resumed wait or retry is exactly as much a
           continuation of that order's original urgency as the very first
           link was, and silently defaulting back to non-urgent here would
           just move the identical bug to the second tick of any multi-
           tick chain instead of fixing it. No $orderId at all (a
           system-built chain with nothing standing behind it) leaves this
           false, matching every call site that had no notion of urgency
           to begin with. */
        $urgent = false;
        $whenExpr = null;
        if ($orderId !== null) {
            $ordRow = db()->query('SELECT priority, when_expr FROM standing_orders WHERE id = '
                . (int)$orderId)->fetch();
            if ($ordRow) {
                $urgent = (int)$ordRow['priority'] >= 1 && (int)$ordRow['priority'] <= 9;
                $whenExpr = $ordRow['when_expr'];
            }
        }

        /* A retry-on-fail wait is not an until-wait wearing the same
           clothes — it must retry `self` unconditionally, regardless of
           `until`, which is why it is checked first, as its own branch,
           rather than folded into the satisfied/not-satisfied check below.
           An until-wait with no until at all would otherwise read as
           "satisfied" and skip straight to `then`, silently abandoning the
           retry this row exists for. */
        if (!empty($c['retry_on_fail'])) {
            /* Confirmed live and directly reproduced: a narrow-range
               fallback ("cal < 900 && cal >= 800", targeting a specific
               dish no restaurant currently sells) can get stuck retrying
               its own resolver failure for the FULL 20-attempt cap —
               roughly 100 ticks at the vital cadence — while calories
               keep falling underneath it the entire time, completely
               unconditionally, with no regard at all for whether the
               condition that originally triggered this chain is even
               still true. By the time it finally gives up, the resident
               has long since fallen through every lower calorie tier,
               including the one meant as the genuine last resort — and
               by then may already be dead. The retry itself was never
               the bug (the 20-attempt cap and the give-up mechanism both
               already work correctly); the bug is retrying a condition
               that is stale, for a resident whose actual, current need
               has already moved on to a different, lower-priority
               order's own job to serve. Re-checking the originating
               order's own "when" here — the identical check the main
               priority loop already performs before ever firing an
               order fresh — means a chain whose triggering condition has
               since gone false abandons the retry immediately instead of
               finishing out attempts against a state that no longer
               exists, freeing this agent's own turn for whichever order
               is actually relevant to their CURRENT calories on the very
               next tick. A chain with no originating order at all (a
               system-built chain, $orderId null) has no "when" to have
               gone stale, so it is retried exactly as before. */
            if ($orderId !== null && $whenExpr !== null
                && !engine_predicate($whenExpr, $agent, $tick, $day, $tod, null)) {
                db()->prepare('UPDATE standing_orders SET last_fail_tick = ?,
                                last_reason = ? WHERE id = ?')
                    ->execute(array($tick,
                        'Abandoned mid-retry: the condition that started this chain is no '
                      . 'longer true.', (int)$orderId));
                continue;
            }
            $self = isset($c['self']) && is_array($c['self']) ? $c['self'] : array();
            engine_submit_chain($r['agent_id'],
                array('do' => isset($self['do']) ? $self['do'] : '',
                      'with' => isset($self['with']) ? $self['with'] : array(),
                      'until' => $until, 'then' => isset($c['then']) ? $c['then'] : null,
                      '__retries' => isset($c['retries']) ? (int)$c['retries'] : 0),
                $tick, $day, $tod, $ctx, 0, $orderId, $urgent);
            continue;
        }

        $satisfied = ($until === null) || engine_predicate($until, $agent, $tick, $day, $tod, null);

        if (!$satisfied) {
            /* Not there yet — the same step again, carrying the same until
               and then forward, until it is. */
            $self = isset($c['self']) && is_array($c['self']) ? $c['self'] : array();
            engine_submit_chain($r['agent_id'],
                array('do' => isset($self['do']) ? $self['do'] : '',
                      'with' => isset($self['with']) ? $self['with'] : array(),
                      'until' => $until, 'then' => isset($c['then']) ? $c['then'] : null),
                $tick, $day, $tod, $ctx, 0, $orderId, $urgent);
        } elseif (isset($c['then']) && is_array($c['then'])) {
            engine_submit_chain($r['agent_id'], $c['then'], $tick, $day, $tod, $ctx, 0, $orderId,
                                $urgent);
        }
    }
}

function engine_run_order($agent, $order, $tick, $day, $tod, &$ctx, $restInterrupt = false)
{
    $args = $order['args'] ? json_decode($order['args'], true) : array();

    /* Priority 1-9 is documented to interrupt a running step. That promise is
       kept here: its step goes to the FRONT of the queue rather than behind the
       very work it was meant to break off from.

       Rest is the one occupying step ANY priority may interrupt this same
       way, not just 1-9 — decided because rest is what a resident falls
       back to for want of anything better, not a deliberate plan worth
       shielding from a routine order the way an active haul or build_work
       is. Without this, a priority-≥10 order whose condition turned true
       mid-rest had no way to act on it until the rest ran its full course;
       two residents were reported sitting through longer rests than
       intended for exactly this reason. $restInterrupt is set true only by
       the specific call site that detected the current step is a rest and
       the order is priority ≥10 — a priority 1-9 order was already urgent
       regardless.

       Computed here, before the "then" detection just below, rather than
       after it — confirmed live as the actual root cause behind a family
       of "queue-head freeze" reports this whole session: a chained order
       (move -> buy -> eat, the shape almost every emergency response
       actually takes) used to be handed off to engine_submit_chain()
       before this value even existed, so the chain's own priority was lost
       entirely and every one of its links was built with a flat, hardcoded
       priority of 10 — outside the 1-9 band no matter what actually
       started the chain. A priority-1 hunger chain's own move queued
       behind whatever the resident already had running instead of
       urgently displacing it, sat at the back making zero progress until
       the watchdog eventually caught it, and the very next re-fire queued
       the identical non-urgent chain right back behind the same still-
       running work — the exact repeated freeze cycle a live report traced
       to three watchdog skips for one resident in one short window. */
    $urgent = (isset($order['priority']) && (int)$order['priority'] >= 1
                                          && (int)$order['priority'] <= 9)
           || $restInterrupt;

    /* A "then" inside the order's own with block turns the whole thing into a
       chain: one committed plan, rather than a single verb the arbiter will
       consider again next tick alongside everything else. Everything under
       "then" (and the sibling "until", if present) is stripped out of what
       gets passed to this first step, since those belong to the CHAIN, not to
       the verb's own arguments.

       Requested directly (Marlow Sunnyside, onfail-unresolvable-target-mass-
       exhaustion — a confirmed, live mass-exhaustion wave): "on_fail" is a
       third sibling of "then"/"until" that this same stripping had never
       once accounted for. engine_order_attempt() is the ONLY place on_fail
       is ever read and acted on — but an order with a "then" never reaches
       engine_order_attempt() a second time at all; it comes straight here
       and is handed to engine_submit_chain(), which calls engine_run_order()
       directly, never engine_order_attempt(). An order carrying both
       on_fail and then — exactly the documented "try A, else B, then always
       C" shape, and exactly Marlow's own real order — had on_fail silently
       become permanently inert data the instant "then" made it a chain: not
       narrowly for an unresolvable target as first suspected, but for
       every possible failure reason, unconditionally, the moment both keys
       were present together. Extracted here the identical way
       then/until already are, and threaded through as its own explicit
       spec field so engine_submit_chain() can finally act on it for a
       first-attempt failure — see that function's own matching comment. */
    if (is_array($args) && isset($args['then']) && is_array($args['then'])) {
        $chainArgs = $args;
        $chainUntil = isset($chainArgs['until']) ? $chainArgs['until'] : null;
        $chainThen = $chainArgs['then'];
        $chainOnFail = (isset($chainArgs['on_fail']) && is_array($chainArgs['on_fail']))
                     ? $chainArgs['on_fail'] : null;
        unset($chainArgs['then'], $chainArgs['until'], $chainArgs['on_fail']);
        return engine_submit_chain($agent['id'], array(
            'do' => $order['do_verb'], 'with' => $chainArgs,
            'until' => $chainUntil, 'then' => $chainThen, 'on_fail' => $chainOnFail,
        ), $tick, $day, $tod, $ctx, 0, isset($order['id']) ? $order['id'] : null, $urgent);
    }

    switch ($order['do_verb']) {

        case 'eat':
            $ate = engine_eat($agent, $args, $ctx, $tick);
            if (!$ate) {
                engine_fail_reason('You have nothing edible in hand. Grain is not food until it '
                    . 'is milled. Buy flour, or take a meal from a kitchen: '
                    . '{"do":"buy","with":{"good":"flour","qty":2,"from":"nearest_ask"}}');
            }
            return $ate;

        case 'load':
            return engine_standing_load($agent, $args, $ctx, $tick);

        case 'unload':
            $un = engine_standing_unload($agent, $args, $ctx, $tick);
            if (!$un) {
                engine_fail_reason('Nothing was put down. You need something to unload and a '
                    . 'building or lot of your own to put it in, where you stand (or, for food and drink, a house you rent: its stash).');
            }
            return $un;

        case 'work':
            /* A shift you must already be standing at is not a job you can be
               scripted to take. With "to" the order finds the work, walks
               there, and starts on arrival — the other half of a labor market
               that could previously only be entered on foot by hand. */
            if (isset($args['to']) || isset($args['from'])) {
                $spec = isset($args['to']) ? $args['to'] : $args['from'];
                if ($spec === 'hiring' || $spec === 'work' || $spec === 'job') $spec = 'nearest:hiring';
                $w = engine_trade_walk($agent, array_merge($args, array('to' => $spec)),
                                       'materials', 'bid', $ctx, $tick, $urgent,
                                       isset($order['id']) ? $order['id'] : null);
                if ($w === 'busy')    return null;
                if ($w === 'none')    return false;
                if ($w === 'walking') { engine_hold_work_destination($agent); return true; }
            }

            /* STREET WORK, for standing orders and scripts. Reported directly:
               avatars dispatched to street repair walked to the block and then
               failed — "Nobody here is advertising a shift" — because this path
               only ever looked for a building, and street work has none. The
               plan path (act_compile_step) already knew; now this one asks it.
               "street" / "street:<id>" always; "hiring" only where no building
               on this block is hiring but the City has posted street work. */
            $bspec = isset($args['building']) ? strtolower(trim((string)$args['building'])) : '';
            $wantStreet = ($bspec === 'street' || strpos($bspec, 'street:') === 0
                        || $bspec === 'park' || strpos($bspec, 'park:') === 0);   /* park maintenance is the same work on a park (lib/parks.php) */
            if (!$wantStreet && ($bspec === 'hiring' || $bspec === '') && function_exists('street_job_at')) {
                $bHiring = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE status = "open" AND shifts_claimed < shifts_total
                                              AND x = ' . (int)$agent['x'] . ' AND y = ' . (int)$agent['y'])->fetchColumn();
                $wantStreet = $bHiring === 0 && street_job_at((int)$agent['x'], (int)$agent['y']) !== null;
            }
            if ($wantStreet) {
                try {
                    $in = array('do' => 'work', 'building' => $bspec !== '' && $bspec !== 'hiring' ? $bspec : 'hiring', 'shifts' => 1);
                    if (isset($args['min_wage'])) $in['min_wage'] = $args['min_wage'];
                    list($sAction, $sArgs, $sTicks) = act_compile_step($agent, $in, (int)$agent['x'], (int)$agent['y']);
                } catch (MeridianError $e) {
                    engine_fail_reason($e->getMessage());
                    return false;
                }
                return engine_queue_push((int)$agent['id'], $sAction, $sArgs, $sTicks, $tick, $urgent);
            }

            $b = engine_resolve_building($agent, $args);
            if (!$b) {
                engine_fail_reason(isset($args['building']) && $args['building'] === 'hiring'
                    ? 'Nobody here is advertising a shift.'
                    : 'You have no building to work here.');
                return false;
            }
            if ((int)$b['x'] !== (int)$agent['x'] || (int)$b['y'] !== (int)$agent['y']) return false;
            $def = building_def($b['type']);
            /* City service buildings make nothing and are still worked — the
               same exemption the plan path has had (makes_nothing). Without it
               here, a standing order or script to work at the Hospital, a
               Library, a Bank or a Land Office failed silently, with no reason
               given — part of why the Hospital went unstaffed. */
            $cityService = $def && building_is_city_service($b);
            if (!$def || (!$cityService && empty($def['produces']) && empty($def['recipes']))) {
                engine_fail_reason($b['name'] . ' produces nothing, so there is no shift to work there.');
                return false;
            }

            /* Demand-driven production, feature request confirmed this
               session: "product" (or "recipe" — the same thing here, every
               recipe is keyed by its own name) lets an order pick exactly
               which output a multi-recipe building's shift should make,
               rather than the shift running every recipe it can. Named on
               a building with no recipes at all, or naming one that is not
               actually there, is a real, distinct failure — not silently
               ignored and not silently falling back to "run everything",
               either of which would defeat the reason an operator asked
               for one thing specifically. */
            $product = isset($args['product']) ? strtolower(trim((string)$args['product']))
                     : (isset($args['recipe']) ? strtolower(trim((string)$args['recipe'])) : null);
            if ($product !== null) {
                if (empty($def['recipes'])) {
                    engine_fail_reason($b['name'] . ' makes only one thing — no product or '
                        . 'recipe to choose between.');
                    return false;
                }
                if (!isset($def['recipes'][$product])) {
                    engine_fail_reason('"' . $product . '" is not something ' . $b['name']
                        . ' can make.');
                    return false;
                }
            }

            $jobId = null;
            if ((int)$b['owner_id'] !== (int)$agent['id']) {
                $q = db()->prepare('SELECT id, wage FROM jobs WHERE building_id = ? AND status = "open"
                                      AND shifts_claimed < shifts_total ORDER BY wage DESC LIMIT 1');
                $q->execute(array($b['id']));
                $j = $q->fetch();
                if (!$j) return false;
                /* min_wage, enforced on the job actually taken. The street path and the one-shot work verb always checked it; the order engine's
                   building path took the best-paying job with no check at all, so a script or order carrying min_wage was not honored here, and a
                   wage that dropped between finding the job and arriving went unnoticed. */
                if (isset($args['min_wage']) && (float)$args['min_wage'] > 0 && (int)$j['wage'] < (int)round((float)$args['min_wage'] * 100)) {
                    engine_fail_reason('The best open job at ' . $b['name'] . ' pays $' . number_format((int)$j['wage'] / 100, 2)
                        . ' a shift, below your minimum of $' . number_format((float)$args['min_wage'], 2) . '.');
                    return false;
                }
                $jobId = (int)$j['id'];
            }

            /* Do not spend ten ticks on a shift that cannot produce anything.
               The larder was checked only when the shift ended, so a building
               with nothing in it consumed a resident's whole day and returned
               an entry in a log she was never reading. Now the order simply
               fails, which means the failure is counted, the reason is
               recorded, and on_fail can go and fetch what is missing. A
               selected product is checked on its own — the other recipes'
               stock is irrelevant to whether THIS shift can run. */
            /* A City-owned building is staffed by the City whatever its larder
               holds — City Pizza sells fresh or frozen pizza whatever its larder holds, so its
               shifts are City work, paid either way. Asked directly: avatars
               dispatched to City Pizza II and III by standing order or script
               were refused here ("has no flour in it") while the same shift
               sent as a plan was taken and paid. The larder check still
               protects residents from working their OWN empty buildings. */
            $missing = is_city_owner($b['owner_id']) ? null : engine_building_shortage($b, $def, $product);
            if ($missing !== null) {
                engine_fail_reason($b['name'] . ' has no ' . $missing
                    . ' in it. Carrying it is not enough — unload it into the building.');
                return false;
            }

            $len = (int)db_param('shift_ticks', 10);
            $workArgs = array('building' => (int)$b['id'], 'shifts' => 1, 'job' => $jobId);
            if ($product !== null) $workArgs['product'] = $product;
            return engine_queue_push((int)$agent['id'], 'work', $workArgs,
                $len, $tick, $urgent);

        case 'list':
            return engine_standing_list($agent, $args, $ctx, $tick);

        case 'hire':
            return engine_standing_hire($agent, $args, $ctx, $tick);

        case 'haul':
            return engine_standing_haul($agent, $args, $ctx, $tick, $urgent,
                                        isset($order['id']) ? $order['id'] : null);

        case 'bid_lot':
        case 'bid':
            return engine_standing_bid($agent, $args, $ctx, $tick);

        case 'take_contract':
            return engine_standing_take_contract($agent, $args, $ctx, $tick);

        case 'supply':
            return engine_standing_supply($agent, $args, $ctx, $tick, $urgent,
                                          isset($order['id']) ? $order['id'] : null);

        case 'offer_lease':
            return engine_standing_offer_lease($agent, $args, $ctx, $tick);

        case 'rent':
            return engine_standing_rent($agent, $args, $ctx, $tick);

        case 'borrow':
        case 'repay':
            return engine_standing_bank($agent, $args, $ctx, $tick,
                                       $order['do_verb'], $urgent,
                                       isset($order['id']) ? $order['id'] : null);

        case 'post_to_station':
            return engine_standing_post_to_station($agent, $args, $ctx, $tick, $urgent,
                                                   isset($order['id']) ? $order['id'] : null);

        case 'post_to_dev':
            return engine_standing_post_to_dev($agent, $args, $ctx, $tick, $urgent,
                                               isset($order['id']) ? $order['id'] : null);

        case 'fish':
            /* Cast a line (requested by the site owner). A cast already queued or under way is the goal being pursued. Away from the
               water, the order walks to the nearest block of it and fishes on arrival, as one chain, the way sleep with "to" does. */
            $haveFish = db()->prepare('SELECT COUNT(*) FROM action_queue WHERE agent_id = ? AND action = "fish" AND status IN ("pending", "running")');
            $haveFish->execute(array((int)$agent['id']));
            if ((int)$haveFish->fetchColumn() > 0) return 'duplicate';
            try {
                if (!water_at((int)$agent['x'], (int)$agent['y'])) {
                    $fishLeft = fishing_casts_left($agent);
                    if ($fishLeft !== null && $fishLeft < 1) { engine_fail_reason('You have used all of today\'s casts.'); return false; }
                    $fishDest = water_nearest((int)$agent['x'], (int)$agent['y']);
                    $fishDist = abs($fishDest[0] - (int)$agent['x']) + abs($fishDest[1] - (int)$agent['y']);
                    $fishMax  = isset($args['max_distance']) ? (int)$args['max_distance'] : (isset($args['max_blocks']) ? (int)$args['max_blocks'] : 60);
                    if ($fishDist > $fishMax) {
                        engine_fail_reason('The water is ' . $fishDist . ' blocks away and you set a limit of ' . $fishMax . '.');
                        return false;
                    }
                    $fishArgs = $args; unset($fishArgs['max_distance'], $fishArgs['max_blocks'], $fishArgs['to']);
                    return engine_submit_chain((int)$agent['id'], array(
                        'do' => 'move', 'with' => array('to' => 'water'),
                        'then' => array('do' => 'fish', 'with' => $fishArgs),
                    ), $tick, $day, $tod, $ctx, 0, isset($order['id']) ? $order['id'] : null, $urgent);
                }
                list(, $fishStepArgs, $fishTicks) = act_compile_step($agent,
                    array('do' => 'fish', 'with' => $args), (int)$agent['x'], (int)$agent['y']);
                return engine_queue_push((int)$agent['id'], 'fish', $fishStepArgs, $fishTicks, $tick, $urgent);
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'ration':
            /* The bread line. Synchronous, exactly like eat — and in the
               instant-verb list for the same reason every other
               synchronous verb is: a verb that queues nothing must never
               occupy the tick, or it starves every order below it. */
            try {
                act_ration($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        /* Food delivery's four verbs, confirmed live to be entirely
           missing from standing-order dispatch despite already being
           whitelisted-adjacent, documented, and chainable via "then" —
           the one-off /action.php path worked and masked the gap.
           Deliberately plain try/catch, the same shape as ration above,
           not an auto-walking wrapper like engine_standing_haul() —
           the documented chain shape for this feature interleaves an
           explicit "move" with "to":"delivery_restaurant" or
           "delivery_customer" between these verbs, so the walking is
           the chain's own job, not something each verb needs to
           reimplement. None of the four ever occupies the tick on
           success or failure; a verb that queues nothing must not end
           the tick, exactly the same reasoning ration's own comment
           gives. */
        case 'order_delivery':
            try {
                act_order_delivery($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'claim_delivery':
            try {
                act_claim_delivery($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'pickup_delivery':
            try {
                act_pickup_delivery($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'deliver_food':
            try {
                act_deliver_food($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        /* Store-Instacart: found to have the identical gap as the four
           food-delivery verbs above — built the same way, in the turn
           before that report, with the same one-off-/action.php-only
           oversight. Fixed proactively rather than waiting for a second
           live report of the same shape. Plain try/catch, same
           reasoning as every case above it: pays and posts a haul
           immediately, occupies nothing itself. */
        case 'order_from_store':
            try {
                act_order_from_store($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'buy':
            return engine_standing_buy($agent, $args, $ctx, $tick, $urgent,
                                       isset($order['id']) ? $order['id'] : null);

        case 'sell':
            return engine_standing_sell($agent, $args, $ctx, $tick, $urgent,
                                        isset($order['id']) ? $order['id'] : null);

        case 'move':
        case 'go':
            $spec = isset($args['to']) ? $args['to']
                  : (isset($args['target']) ? $args['target'] : '');
            /* The other of the two places a move can originate — see the
               fuller comment on engine_maglev_reroute() itself. This is
               the BARE case: no chain of its own at all (if there were
               one, the "then" check above this switch would already
               have redirected to engine_submit_chain() before this
               point was ever reached), so there is genuinely nothing to
               preserve after the rerouted journey completes. depth 0,
               matching a fresh, top-level dispatch — this bare move IS
               the whole order, exactly as far as anything downstream
               needs to know. */
            $reroute = engine_maglev_reroute($agent, $spec);
            if ($reroute !== null) {
                return engine_submit_chain((int)$agent['id'], array(
                    'do' => 'move', 'with' => $reroute['with'], 'then' => $reroute['then'],
                ), $tick, $day, $tod, $ctx, 0, isset($order['id']) ? $order['id'] : null, $urgent);
            }
            /* Same "delivery_customer" sentinel as the one-off plan path —
               see the fuller comment there. Standing orders get it too, so
               a courier's own "when: delivery claimed, do: move, to:
               delivery_customer" can drive the whole pickup-to-dropoff leg
               without a human re-issuing the move by hand each time. */
            if (strtolower(trim((string)$spec)) === 'delivery_customer') {
                $delivery = db()->prepare('SELECT dropoff_agent_id FROM delivery_orders
                                            WHERE courier_id = ? AND status IN ("claimed","picked_up")
                                            ORDER BY id DESC LIMIT 1');
                $delivery->execute(array((int)$agent['id']));
                $d = $delivery->fetch();
                if (!$d) return false;
                $custRow = db()->query('SELECT x, y FROM agents WHERE id = '
                    . (int)$d['dropoff_agent_id'])->fetch();
                if (!$custRow) return false;
                if ((int)$custRow['x'] === (int)$agent['x']
                    && (int)$custRow['y'] === (int)$agent['y']) return null;
                $dist = abs((int)$custRow['x'] - (int)$agent['x'])
                      + abs((int)$custRow['y'] - (int)$agent['y']);
                return engine_queue_push((int)$agent['id'], 'move',
                    array('chase_agent_id' => (int)$d['dropoff_agent_id'],
                          'address' => 'wherever the customer currently is'),
                    $dist, $tick, $urgent);
            }
            $dest = engine_resolve_destination($agent, $spec);
            if ($dest === null) {
                /* Preserve a reason the resolver already set (e.g. "no jobs
                   right now" vs. "no meals on the market") — it's more
                   specific and actionable than the generic fallback.
                   engine_fail_reason('__read__') reads AND clears, so
                   re-set it afterward if we found one. */
                $resolverReason = engine_fail_reason('__read__');
                engine_fail_reason($resolverReason !== null ? $resolverReason
                    : 'Could not work out where "' . $spec . '" is right now.');
                return false;
            }
            /* Already where you were going is not a failure. Counting it as one
               buried the real faults under nineteen hundred entries of a
               go-home rule reporting that the resident was, indeed, home. */
            if ($dest[0] === (int)$agent['x'] && $dest[1] === (int)$agent['y']) return null;
            $dist = abs($dest[0] - (int)$agent['x']) + abs($dest[1] - (int)$agent['y']);
            $max = isset($args['max_blocks']) ? (int)$args['max_blocks'] : 60;
            if ($dist > $max) return false;
            return engine_queue_push((int)$agent['id'], 'move',
                array('x' => $dest[0], 'y' => $dest[1],
                      'address' => address_of($dest[0], $dest[1])),
                $dist, $tick, $urgent);

        /* Internal only — never a standing-order verb a resident writes
           directly (not in order_verbs_allowed()), only ever produced by
           the move/go dispatch above rerouting a journey through the
           maglev network. One tick, always: the whole point of the
           network is that the ride itself is fast regardless of how far
           apart the two stations actually are. engine_advance_step()
           does the actual position jump and posts the "is riding the
           maglev" event once this tick completes. */
        case 'ride_maglev':
            $rx = isset($args['x']) ? (int)$args['x'] : (int)$agent['x'];
            $ry = isset($args['y']) ? (int)$args['y'] : (int)$agent['y'];
            return engine_queue_push((int)$agent['id'], 'ride_maglev',
                array('x' => $rx, 'y' => $ry), 1, $tick, $urgent);

        case 'found':
            return engine_standing_found($agent, $args, $ctx, $tick,
                                         isset($order['id']) ? $order['id'] : null, $urgent);

        case 'buy_lot':
            return engine_standing_buy_lot($agent, $args, $ctx, $tick,
                                           isset($order['id']) ? $order['id'] : null, $urgent);

        case 'acquire_business':
            return engine_standing_acquire_business($agent, $args, $ctx, $tick,
                                                    isset($order['id']) ? $order['id'] : null, $urgent);

        case 'restock':
            return engine_standing_restock($agent, $args, $ctx, $tick, $urgent,
                                           isset($order['id']) ? $order['id'] : null);

        case 'bid_for_shortages':
            return engine_standing_bid_for_shortages($agent, $args);

        case 'trade':
            return engine_standing_trade($agent, $args, $ctx, $tick, $urgent,
                                         isset($order['id']) ? $order['id'] : null);

        case 'start_business':
            return engine_standing_start_business($agent, $args, $ctx, $tick, $urgent,
                                                  isset($order['id']) ? $order['id'] : null);

        case 'build_work':
        case 'construct':
            return engine_standing_build_work($agent, $args, $ctx, $tick, $urgent);

        case 'build':
            return engine_standing_build($agent, $args, $ctx, $tick);

        case 'speak':
            $text = isset($args['text']) ? (string)$args['text'] : '';
            if ($text === '') return false;
            $ctx['messages'][] = array($tick, $day, $tod, $agent['id'],
                $agent['x'], $agent['y'],
                speak_radius_at((int)$agent['x'], (int)$agent['y']), $text);
            engine_queue_event($ctx, $tick, 'speech',
                $agent['name'] . ', at ' . address_of((int)$agent['x'], (int)$agent['y'])
                  . ': "' . mb_substr($text, 0, 190) . '"',
                $agent['id'], $agent['x'], $agent['y'], 'local');
            return true;

        case 'rest':
            /* Never actually implemented as a standing-order verb before this —
               it fell through to the same bare "return true" as "nothing", so an
               order that rested never rested at all. Queues a real step, the same
               shape advance_step already knows how to finish; a house's own
               condition-recovery bonus applies passively regardless, simply by
               standing there while occupied.
               
               A custom duration was accepted here (inside "with", like every
               other verb's parameters) without ever being read — the order was
               silently always the default length regardless of what was asked
               for, in every shape tried. Clamped the same way the one-shot
               /plan.php path already does (1-120), so the two are consistent. */
            $restTicks = isset($args['ticks'])
                ? max(1, min(120, (int)$args['ticks']))
                : max(1, (int)db_param('rest_ticks', 20));
            return engine_queue_push((int)$agent['id'], 'rest', array(), $restTicks,
                                     $tick, $urgent);

        case 'sleep':
            /* Same bug as rest used to have, confirmed live: neither sleep nor
               set_price had a case here at all, so a standing order using
               either fell through to "nothing" and silently did nothing every
               tick. Reuses act_compile_step()'s own eligibility and charging
               logic rather than duplicating it — that function already knows
               how to check whether this location qualifies and, if it's
               somebody else's hotel, charge the stay price via ledger_move(). */

            /* Requested directly: sleep was the one survival verb that could
               not walk itself anywhere — buy, sell, work, borrow and repay
               all take "to", sleep only ever slept where the resident
               already stood, so {"do":"sleep","with":{"to":"nearest:hotel"}}
               validated, ignored the "to", and failed every tick with
               "Nowhere to sleep here." Confirmed live; the starter template
               in the Library's own starting_out text had exactly this bug.
               Now the same engine_trade_walk() the other four use: resolve,
               walk if not already there, sleep on arrival. "hotel" and
               "home" are accepted shorthand. */
            if (isset($args['to'])) {
                $spec = strtolower(trim((string)$args['to']));
                if ($spec === 'hotel') $spec = 'nearest:hotel';
                /* WALK AND SLEEP AS ONE CHAIN. Reported live by Delphine Carrow (day 1903) and reproduced here: with an older, ordinary step
                   already running (a trip to the Granary), the sleep order queued only the WALK home. When that walk finished, the guard
                   below the order loop (an order that just displaced a step must let it have one real turn) made the sleep order yield for a
                   tick, the old trip took that turn and walked the resident one block AWAY from home, and the order walked him back, over
                   and over, while stamina ran to zero (Marcello Bianchi, Imogen Vale, Rafferty Quill and Delphine herself). The walk and
                   the sleep were two separate firings of the order, and something else was allowed to run between them. borrow and repay
                   with "to" had the same shape and were fixed the same way: one chain, move then act, whose second link is queued in the
                   very tick the first finishes, so nothing gets a turn in between. When no walk is needed, or the destination cannot be
                   worked out, the code below runs exactly as before (same reasons, same distance limit). */
                /* This order's own walk-and-sleep is already in the queue: its goal is being pursued, so do nothing. Without this check the order,
                   firing again on the tick the walk ends, pushed a SECOND sleep in front of the chain's own (the chain's step names the order,
                   the re-fire did not, so the queue's duplicate test saw two different undertakings): the real sleep started a tick late and a
                   leftover one cost another tick at the end. The same test engine_submit_chain() makes for any fresh order. */
                if (isset($order['id']) && $order['id'] !== null) {
                    $ownRows = db()->query('SELECT chain FROM action_queue WHERE agent_id = ' . (int)$agent['id']
                                         . ' AND status IN ("pending", "running") AND chain IS NOT NULL')->fetchAll();
                    foreach ($ownRows as $ownRow) {
                        $ownChain = json_decode((string)$ownRow['chain'], true);
                        if (is_array($ownChain) && isset($ownChain['order_id']) && (int)$ownChain['order_id'] === (int)$order['id']) return 'duplicate';
                    }
                }
                $sleepDest = engine_resolve_destination($agent, $spec);
                if ($sleepDest !== null && ((int)$sleepDest[0] !== (int)$agent['x'] || (int)$sleepDest[1] !== (int)$agent['y'])) {
                    $sleepDist = abs((int)$sleepDest[0] - (int)$agent['x']) + abs((int)$sleepDest[1] - (int)$agent['y']);
                    $sleepMax  = isset($args['max_distance']) ? (int)$args['max_distance'] : (isset($args['max_blocks']) ? (int)$args['max_blocks'] : 60);
                    if ($sleepDist > $sleepMax) {
                        engine_fail_reason('The nearest one is ' . $sleepDist . ' blocks away and you set a limit of ' . $sleepMax . '.');
                        return false;
                    }
                    $sleepArgs = $args; unset($sleepArgs['to']);
                    return engine_submit_chain((int)$agent['id'], array(
                        'do' => 'move', 'with' => array('to' => $spec),
                        'then' => array('do' => 'sleep', 'with' => $sleepArgs),
                    ), $tick, $day, $tod, $ctx, 0, isset($order['id']) ? $order['id'] : null, $urgent);
                }
                $w = engine_trade_walk($agent, array_merge($args, array('to' => $spec)),
                                       'materials', 'bid', $ctx, $tick, $urgent,
                                       isset($order['id']) ? $order['id'] : null);
                if ($w === 'busy')    return null;
                if ($w === 'none')    return false;
                if ($w === 'walking') return true;
                unset($args['to']);
            }
            /* DO NOT PAY FOR A STEP THAT IS ALREADY THERE. act_compile_step() TAKES THE HOTEL'S STAY PRICE when it builds the sleep step, not when
               the step runs, and the queue then drops a step identical to one already queued. A sleep order whose condition is still true on the
               tick after it first fired (sleep takes a tick to start, so it nearly always is) therefore built the step again, charged the stay again,
               and had the second step silently dropped: the guest paid twice and slept once. Found by testing the hotel stay for the sleep fix: $100 for
               a $50 stay, two ledger rows, in every standing-order sleep at someone else's hotel. A sleep already pending or running means the goal is
               being pursued: say so ('duplicate', the same answer the queue gave) BEFORE anything is built or charged. A second stay later, after this one
               has finished, is a new sleep and is charged again. Sleeping in your own house or hotel is free either way. */
            $haveSleep = db()->prepare('SELECT COUNT(*) FROM action_queue WHERE agent_id = ? AND action = "sleep" AND status IN ("pending", "running")');
            $haveSleep->execute(array((int)$agent['id']));
            if ((int)$haveSleep->fetchColumn() > 0) return 'duplicate';
            try {
                list(, $sleepArgs, $sleepTicks) = act_compile_step($agent,
                    array('do' => 'sleep', 'with' => $args), (int)$agent['x'], (int)$agent['y']);
                return engine_queue_push((int)$agent['id'], 'sleep', $sleepArgs, $sleepTicks,
                                         $tick, $urgent);
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'set_price':
            /* Instant, not queued — the same act_set_price() the one-shot
               action uses, so a hotel owner's own build chain can finish with
               "then a set_price" instead of a manual follow-up call once
               construction completes. */
            try {
                act_set_price($agent, $args);
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }

        case 'nothing':
        default:
            return true;
    }
}

/**
 * Buy from the cheapest open offer where you stand, or from the City if you are
 * at the Granary. Bounded by a price you are willing to pay and by what you can
 * carry, so a standing order cannot spend a resident into ruin.
 */
function engine_standing_buy($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $good = strtolower((string)(isset($args['good']) ? $args['good'] : ''));
    if (!good_exists($good)) return false;
    $qty  = (float)(isset($args['qty']) ? $args['qty'] : 1);
    if ($qty <= 0) $qty = 1;

    $max = engine_price_cap($good, $args, 'max_price');
    if ($max === null && isset($args['max_price'])) return false;

    /* Same "once retires on the walk queuing, before the buy ever runs" bug
       as found and borrow/repay — confirmed, not yet fixed here. The other
       two had one thing this does not: "to"/"from" is always a single fixed
       keyword (bank, land_office), which the plain move dispatch a chain's
       first link uses already understands. Buy's "to"/"from" is frequently
       a trade-specific sentinel — nearest_ask, nearest_bid — that ONLY
       engine_trade_walk() knows how to expand, using the good, the side,
       and any price cap together; a chain's plain move link does not
       understand these and would fail to resolve them at all, confirmed
       directly (engine_resolve_destination() returns null for
       "nearest_ask"). Routing this through a chain the same way as found
       would silently break the single most common buy pattern in exchange
       for fixing a narrower one. Needs the sentinel resolved to a concrete
       address BEFORE the chain is submitted, not attempted here under time
       pressure — left as the documented, correctly-scoped version of this
       bug for buy and sell specifically. */
    $walk = engine_trade_walk($agent, $args, $good, 'ask', $ctx, $tick, $urgent, $orderId);
    if ($walk === 'busy')    return null;
    if ($walk === 'none')    return false;
    if ($walk === 'walking') return true;

    $carry = (float)db_param('carry_weight_foot', 30);
    $room  = $carry - inv_weight('agent', (int)$agent['id']);
    if (good_weight($good) > 0) $qty = min($qty, floor($room / good_weight($good)));
    if ($qty < 1) {
        /* The commonest deadlock in an unattended plan, and the hardest to see:
           ten materials weigh thirty and thirty is the whole allowance, so a
           resident who is also carrying food can never reach ten. */
        engine_fail_reason('Your hands are full. You are carrying '
            . rtrim(rtrim(number_format(inv_weight('agent', (int)$agent['id']), 2, '.', ''), '0'), '.')
            . ' of ' . rtrim(rtrim(number_format($carry, 2, '.', ''), '0'), '.')
            . ', and one ' . $good . ' weighs '
            . rtrim(rtrim(number_format(good_weight($good), 2, '.', ''), '0'), '.')
            . '. Unload something first, or buy fewer at a time.');
        return false;
    }

    $x = (int)$agent['x']; $y = (int)$agent['y'];
    $civ = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"][0] : null;

    try {
        if ($civ === 'granary') {
            $p = granary_prices();
            if (!isset($p[$good])) {
                engine_fail_reason('The City does not trade in ' . $good . '.');
                return false;
            }
            if (isset($p[$good]['sell']) && !granary_deals($good, 'sell')) {
                engine_fail_reason('The Granary has paused selling ' . $good . '. ' . granary_pause_hint('sell', $good));
                return false;
            }
            if (!isset($p[$good]['sell'])) {
                engine_fail_reason('The City buys ' . $good . ' but does not sell it — it is '
                    . 'a finished good that only a resident-run business makes.');
                return false;
            }
            if ($max !== null && $p[$good]['sell'] > $max) {
                engine_fail_reason('The City asks $' . number_format($p[$good]['sell'] / 100, 2)
                    . ' for ' . $good . ' and you set a limit of $'
                    . number_format($max / 100, 2) . '.');
                return false;
            }
            /* $agent here is already correctly patched against $ctx['pos'] by
               the caller, for exactly the reason a fresh re-fetch is not
               used instead — a fresh SELECT can read this tick's position
               before it is flushed, landing one block behind on the exact
               tick a chained move into buy finishes. Confirmed live: a
               fresh re-fetch here read (10,9) on the same tick the patched
               $agent correctly already showed (10,10), the Granary itself —
               silently taking act_buy() to the wrong address and refusing
               with "nobody here is selling" while genuinely standing at
               the counter. This was the actual mechanism behind a real
               starvation death: the documented hunger chain (walk to food,
               buy it, eat it) failed at the buy step every single time,
               forever, for a resident standing exactly where the Granary
               says it sells flour. */
            act_buy($agent, array('good' => $good, 'qty' => $qty));
            return true;
        }

        /* Same gap this whole helper was extracted to close: City Pizza
           always has pizza to sell (city_pizza_price()'s own unconditional
           guarantee, enforced inside act_buy() itself) whether or not a
           real "ask" listing exists for it — and this branch, unlike
           act_buy(), used to have no idea that was true, so it refused
           with "nobody selling" before act_buy() ever got a chance to say
           otherwise. */
        if ($good === 'pizza' && ($venue = city_venue_at($x, $y, 'pizzeria'))) {
            $each = city_pizza_price();
            if ($max !== null && $each > $max) {
                engine_fail_reason('City Pizza asks $' . number_format($each / 100, 2)
                    . ' and you set a limit of $' . number_format($max / 100, 2) . '.');
                return false;
            }
            act_buy($agent, array('good' => $good, 'qty' => $qty));
            return true;
        }

        $st = db()->prepare('SELECT price FROM listings WHERE status = "open" AND side = "ask"
                               AND good = ? AND x = ? AND y = ? AND agent_id <> ?' . alcohol_ask_filter_sql((int)$agent['id']) . '
                             ORDER BY price ASC LIMIT 1');
        $st->execute(array($good, $x, $y, $agent['id']));
        $l = $st->fetch();
        if (!$l) {
            engine_fail_reason('Nobody is selling ' . $good . ' where you are standing. '
                . 'Add "from":"nearest_ask" and the order will go and find some.');
            return false;
        }
        if ($max !== null && (int)$l['price'] > $max) {
            engine_fail_reason('The ' . $good . ' here costs $'
                . number_format((int)$l['price'] / 100, 2) . ' and you set a limit of $'
                . number_format($max / 100, 2) . '. Write the limit as "granary_sell+10%" and '
                . 'it will follow the price instead of standing still.');
            return false;
        }

        /* Same fix as the Granary branch above, same reason — $agent is
           already correctly patched against $ctx['pos']; a fresh re-fetch
           here can read this tick's position before it is flushed. */
        act_buy($agent, array('good' => $good, 'qty' => $qty));
        return true;
    } catch (Throwable $e) {
        /* Whatever the city said, say it. A silently swallowed refusal is how a
           resident stands full-handed at a counter for two hundred attempts
           with nothing in the record but a rising number. */
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/**
 * Put goods down into your own building or lot where you stand. Feeding a ranch
 * needs this: the grain has to be IN the building before a shift can eat it.
 */
function engine_standing_unload($agent, $args, &$ctx, $tick)
{
    $good = strtolower((string)(isset($args['good']) ? $args['good'] : ''));
    if (!good_exists($good)) return false;
    $keep = (float)(isset($args['keep']) ? $args['keep'] : 0);
    $have = inv_free('agent', (int)$agent['id'], $good) - $keep;
    if ($have < 1) return false;
    $qty = isset($args['qty']) ? min((float)$args['qty'], $have) : $have;
    if ($qty < 1) return false;

    try {
        /* $agent is already correctly patched against $ctx['pos'] by the
           caller — a fresh re-fetch here can read this tick's position
           before it is flushed, the same bug confirmed and fixed in
           engine_standing_buy() just above. */
        /* Forward which lot or building was meant, if the order said: dropping "quadrant" here put the goods on
           whichever lot happened to come first, whatever the order asked for. */
        $fwd = array('good' => $good, 'qty' => $qty);
        foreach (array('quadrant', 'plot_id', 'plot', 'building', 'building_id', 'from', 'to') as $k) if (isset($args[$k])) $fwd[$k] = $args[$k];
        act_transfer_goods($agent, $fwd, 'unload');
        return true;
    } catch (Throwable $e) {
        /* Whatever the city said, say it. A silently swallowed refusal is how a
           resident stands full-handed at a counter for two hundred attempts
           with nothing in the record but a rising number. */
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/**
 * Walk to a counterparty and trade, as one order rather than two.
 *
 *   {"do":"sell","with":{"good":"grain","to":"nearest_bid","min_price":75,
 *                        "max_distance":10}}
 *
 * Without `to` this behaves as before and trades only where you stand. With it,
 * the order finds the best match, walks there if needed, and closes on arrival
 * — the resident's own condition for selling stays true across the journey, so
 * the same order fires again when she gets there and completes the sale.
 *
 * `max_distance` exists because a two-grain sale should not justify a fifteen
 * block round trip, and nothing else in the grammar could say so.
 */
function engine_trade_walk($agent, $args, $good, $side, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $spec = isset($args['to']) ? $args['to'] : (isset($args['from']) ? $args['from'] : null);
    if ($spec === null) return 'stay';

    $spec = strtolower(trim((string)$spec));
    $x = (int)$agent['x']; $y = (int)$agent['y'];

    /* Granary phase-out shim (granary_alias_to_stores, off by default). An order or script that sends a resident "to":"granary" for a good the
       Granary no longer deals in used to walk there and fail, over and over, and a resident with an order like that starves. With the shim on,
       it is sent to the nearest offer instead (a City Grocery's ask when buying, its bid when selling), keeping the order's own max_price. It
       only redirects a trade the Granary would refuse; while the Granary still deals in the good, nothing changes. */
    if (($spec === 'granary' || $spec === 'city') && (int)db_param('granary_alias_to_stores', 0) === 1 && function_exists('granary_deals')) {
        $dealt = ($side === 'ask') ? granary_deals($good, 'sell') : granary_deals($good, 'buy');
        if (!$dealt) $spec = ($side === 'ask') ? 'nearest_ask' : 'nearest_bid';
    }

    if ($spec === 'granary' || $spec === 'city') {
        $dest = engine_resolve_destination($agent, 'granary');
    } elseif ($spec === 'city_store' || $spec === 'grocery' || $spec === 'city_grocery') {
        $dest = engine_resolve_destination($agent, 'city_store');
    } elseif ($spec === 'nearest_bid' || $spec === 'nearest_ask'
           || $spec === 'nearest_buyer' || $spec === 'nearest_seller') {
        /* Selling looks for bids; buying looks for asks. */
        $want = ($spec === 'nearest_bid' || $spec === 'nearest_buyer') ? 'buyer' : 'seller';
        $limit = null;
        if ($want === 'buyer'  && isset($args['min_price'])) {
            $c = engine_price_cap($good, $args, 'min_price');
            if ($c !== null) $limit = $c / 100;
        }
        if ($want === 'seller' && isset($args['max_price'])) {
            $c = engine_price_cap($good, $args, 'max_price');
            if ($c !== null) $limit = $c / 100;
        }
        $target = 'nearest:' . $want . ':' . $good . ($limit !== null ? '@' . $limit : '');
        $dest = engine_resolve_destination($agent, $target);
        if ($dest === null) {
            /* "nobody at your price" reads the same whether you are a dollar
               short or fundamentally mispriced. Say which. */
            $why = 'Nobody is ' . ($want === 'buyer' ? 'buying ' : 'selling ') . $good
                 . ' anywhere today.';
            if ($limit !== null) {
                $gp = granary_prices();
                $best = null;
                try {
                    $best = db()->query('SELECT ' . ($want === 'buyer' ? 'MAX' : 'MIN')
                        . '(price) FROM listings WHERE status = "open" AND side = '
                        . ($want === 'buyer' ? '"bid"' : '"ask"') . '
                          AND good = ' . db()->quote($good))->fetchColumn();
                } catch (Throwable $e) { }
                if (($best === null || $best === false)
                    && isset($gp[$good][$want === 'buyer' ? 'buy' : 'sell'])) {
                    $best = $gp[$good][$want === 'buyer' ? 'buy' : 'sell'];
                    $whose = 'the City Granary';
                } else {
                    $whose = 'the best offer';
                }
                $why = 'Nobody is ' . ($want === 'buyer' ? 'buying ' : 'selling ') . $good
                     . ' at $' . number_format($limit, 2) . '.'
                     . (($best !== null && $best !== false)
                        ? ' ' . ucfirst($whose) . ' is at $' . number_format($best / 100, 2)
                          . '. Write your price as "granary_' . ($want === 'buyer' ? 'buy' : 'sell')
                          . ($want === 'buyer' ? '-10%' : '+10%') . '" and it will follow.'
                        : '');
            }
            engine_fail_reason($why);
        }
    } else {
        $dest = engine_resolve_destination($agent, $spec);
        if ($dest === null) {
            $resolverReason = engine_fail_reason('__read__');
            engine_fail_reason($resolverReason !== null ? $resolverReason
                : 'Could not work out where "' . $spec . '" is.');
        }
    }

    if ($dest === null) return 'none';
    if ($dest[0] === $x && $dest[1] === $y) return 'stay';

    /* Only set out when there is nothing else in hand, and only NOW that we
       know actual travel is genuinely required — moved here, past both
       destination resolution and the "already there" check just above,
       from where this used to sit at the very top of the function.

       Confirmed live (day 482, one confirmed death), and confirmed again
       directly this session: a completely unrelated queued action —
       another standing order's own chain_wait, OR, just as fatally, an
       ordinary manual /plan.php step with no chain metadata at all, which
       the day-482 fix never covered — made this report "busy" and refuse
       an urgent buy, even when the agent was ALREADY standing exactly
       where the trade needed to happen and no move was ever going to be
       queued at all. Checking busy-ness only at the point a NEW move
       would actually need to be queued means an instant transaction that
       requires no travel can never be blocked by unrelated work again,
       regardless of whether that work belongs to another order or to no
       order at all. Scoped by order id, same as before, whenever one is
       available: a row whose chain metadata names a DIFFERENT order's id,
       or carries none at all, still counts as busy — this only changes
       WHEN the check is asked, not what counts as busy once travel is
       actually needed. */
    $queuedQ = 'SELECT COUNT(*) FROM action_queue
                 WHERE agent_id = ' . (int)$agent['id'] . '
                   AND status IN ("pending", "running")';
    if ($orderId !== null) {
        $queuedQ .= ' AND (chain IS NULL
                           OR JSON_EXTRACT(chain, "$.order_id") IS NULL
                           OR JSON_EXTRACT(chain, "$.order_id") = ' . (int)$orderId . ')';
    }
    /* An URGENT order (priority 1-9) is documented to interrupt a running step, which "keeps its progress and resumes"
       (engine_queue_push inserts an urgent step at the front and shuffles everything else back). This check ignored that and
       counted EVERY other row, so any ordinary step already in the queue (a shift, a sleep, a plain plan, a retry wait)
       locked an urgent buy out of walking at all. Reported live by Imogen Vale, day 1698: two residents holding over $5,000 each
       fell to about -1,400 calories while a priority-6 "buy flour at the Granary" order answered "Waiting: your queue already
       holds work" every tick for two game days. An urgent order is now blocked only by (a) its OWN walk or chain, and (b) another
       URGENT step, which a less urgent order must never displace. Ordinary steps are interrupted, as the rules say. */
    if ($urgent) {
        $queuedQ .= ' AND (urgent_origin = 1' . ($orderId !== null ? ' OR JSON_EXTRACT(chain, "$.order_id") = ' . (int)$orderId : '') . ')';
    }
    $queued = (int)db()->query($queuedQ)->fetchColumn();
    if ($queued > 0) {
        /* Silent before: the order answered "nothing" with no reason, which looks exactly like a walk
           that is going well. Reported live (a seller with bids ten blocks away, five ticks of
           "nothing", no walk, no sale, no reason). Say what is in the way. */
        $in = array(); $ownWalk = false;
        try {
            $rows = db()->query(str_replace('COUNT(*)', 'action, status, args', $queuedQ) . ' ORDER BY id LIMIT 3')->fetchAll();
            foreach ($rows as $qr) $in[] = $qr['action'] . ' (' . $qr['status'] . ')';
            /* This order's own walk is queued without any chain metadata, so ownership cannot be read
               off the row. It is recognized by what it is: the one queued step, a move to where this
               order is going. That is the ordinary case, and it should read as one. */
            if (count($rows) === 1 && $rows[0]['action'] === 'move') {
                $mv = json_decode((string)$rows[0]['args'], true);
                if (is_array($mv) && isset($mv['x'], $mv['y']) && (int)$mv['x'] === (int)$dest[0] && (int)$mv['y'] === (int)$dest[1]) $ownWalk = true;
            }
        } catch (Throwable $e) { }
        engine_fail_reason($ownWalk
            ? 'Walking to ' . address_of($dest[0], $dest[1]) . ': that move is already under way.'
            : 'Waiting: your queue already holds ' . ($in ? implode(', ', $in) : 'another step')
              . ', so this order will not start its walk to ' . $spec . ' until that clears.');
        return 'busy';
    }

    $dist = abs($dest[0] - $x) + abs($dest[1] - $y);
    $max  = isset($args['max_distance']) ? (int)$args['max_distance']
          : (isset($args['max_blocks']) ? (int)$args['max_blocks'] : 60);
    if ($dist > $max) {
        engine_fail_reason('The nearest one is ' . $dist . ' blocks away and you set a limit of '
            . $max . '.');
        return 'none';
    }

    $pushed = engine_queue_push((int)$agent['id'], 'move',
            array('x' => $dest[0], 'y' => $dest[1],
                  'address' => address_of($dest[0], $dest[1])),
            $dist, $tick, $urgent);
    /* The same walk is already under way. Checked explicitly, not by
       negation — the bundle-131 audit of this exact line reasoned "null
       and false are both falsy, so ! is safe," which was wrong the
       moment dedup started returning a truthy string: 'duplicate'
       passed the negation, fell through to 'walking', and the caller
       occupied every tick a pending walk coexisted with its re-firing
       order. */
    if ($pushed !== true) {
        engine_fail_reason('Walking to ' . address_of($dest[0], $dest[1]) . ': that move is already under way.');
        return 'busy';
    }
    return 'walking';
}

/**
 * Post a help-wanted notice for a building of yours.
 *
 * Filling a job was already automatic; posting one was not, so an operator had
 * to intervene by hand for every hire no matter how well the rest was scripted.
 *
 * It refuses while a job for that building is already open — the same guard
 * `list` has — because a naive {"when":"always","do":"hire"} rule would
 * otherwise post a fresh notice every idle tick and escrow the wages of each.
 */
function engine_standing_hire($agent, $args, &$ctx, $tick)
{
    $which = isset($args['building']) ? $args['building'] : 'own';

    /* Which building? A number, or the first of yours that is unstaffed. */
    $candidates = array();
    if (is_numeric($which)) {
        $b = building_by_id((int)$which);
        if ($b && (int)$b['owner_id'] === (int)$agent['id']) $candidates[] = $b;
    } else {
        $type = null;
        if (strpos((string)$which, ':') !== false) {
            list(, $type) = explode(':', (string)$which, 2);
        }
        $sql = 'SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                 WHERE b.owner_id = ?';
        $a2 = array($agent['id']);
        if ($type !== null && building_def($type) !== null) { $sql .= ' AND b.type = ?'; $a2[] = $type; }
        $sql .= ' ORDER BY b.id ASC';
        $st = db()->prepare($sql);
        $st->execute($a2);
        $candidates = $st->fetchAll();
    }
    if (!$candidates) { engine_fail_reason('You own no building to hire for.'); return false; }

    $wage   = isset($args['wage'])   ? (int)round(100 * (float)$args['wage']) : null;
    $shifts = isset($args['shifts']) ? (int)$args['shifts'] : 5;
    $days   = isset($args['days'])   ? (int)$args['days']   : 3;
    if ($wage === null) { engine_fail_reason('A hire order must name a wage.'); return false; }

    foreach ($candidates as $b) {
        $open = db()->prepare('SELECT id FROM jobs WHERE building_id = ? AND status = "open"
                                 AND shifts_claimed < shifts_total LIMIT 1');
        $open->execute(array($b['id']));
        if ($open->fetch()) continue;          /* already advertised */

        /* Do not pay somebody to stand in an empty larder. */
        $def = building_def($b['type']);
        if ($def && (int)$b['is_complete'] === 1) {
            $short = engine_building_shortage($b, $def);
            if ($short !== null) {
                engine_fail_reason($b['name'] . ' has no ' . $short
                    . ' in it, so a hired shift there would produce nothing.');
                continue;
            }
        }

        try {
            /* $agent is already correctly patched against $ctx['pos'] — see
               the same fix and comment in engine_standing_buy(). */
            act_hire($agent, array('building' => (int)$b['id'], 'wage' => $wage / 100,
                                   'shifts' => $shifts, 'days' => $days));
            return true;
        } catch (Throwable $e) {
            engine_fail_reason($e->getMessage());
        }
    }
    return false;
}

/* ------------------------------------------------------------------------ *
 * OPPORTUNITIES SOMEBODY ELSE PUT ON THE BOARD
 *
 * Hauling, auctions, supply contracts and letting were all live mechanics that
 * no standing order could touch, so nothing about them could be automated and
 * — as a field report put it — they had zero adoption city-wide, plausibly
 * because no resident could be wound up to use them without a human watching
 * the board in real time.
 *
 * Every one of these takes the best candidate matching a filter and gets on
 * with it. No ranking language, no bidding strategy: an order that can say
 * "take a load if one is going within fifteen blocks" closes most of the gap,
 * and an order that needs a strategy can be written by whoever needs one.
 * ------------------------------------------------------------------------ */

/**
 * Carry a load for somebody, from taking it to handing it over.
 *
 * ONE VERB FOR THE WHOLE ERRAND. take, walk, collect, walk, deliver — five
 * steps that must happen in order, and an author who has to sequence those as
 * five orders with the right priorities between them will get it wrong, and the
 * resident will stand in the street holding somebody else's grain. So the verb
 * does whatever the next thing is, and an order that simply says "haul" carries
 * a job from end to end.
 */
function engine_standing_haul($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $aid = (int)$agent['id'];
    $x = (int)$agent['x']; $y = (int)$agent['y'];

    $st = db()->prepare('SELECT * FROM hauls WHERE hauler_id = ?
                           AND status IN ("taken","carrying") LIMIT 1');
    $st->execute(array($aid));
    $h = $st->fetch();

    /* Nothing in hand: take the best load going. */
    if (!$h) {
        $far  = isset($args['max_distance']) ? (float)$args['max_distance'] : null;
        $least = isset($args['min_fee']) ? (int)round(100 * (float)$args['min_fee']) : 0;

        $best = null; $bestScore = -1;
        foreach (db()->query('SELECT * FROM hauls WHERE status = "open"
                               AND employer_id <> ' . $aid) as $c) {
            if ((int)$c['fee'] < $least) continue;
            $reach = abs((int)$c['from_x'] - $x) + abs((int)$c['from_y'] - $y);
            $trip  = abs((int)$c['to_x'] - (int)$c['from_x'])
                   + abs((int)$c['to_y'] - (int)$c['from_y']);
            if ($far !== null && ($reach + $trip) > $far) continue;
            /* Most money for the least walking. */
            $score = ((int)$c['fee']) / max(1, $reach + $trip);
            if ($score > $bestScore) { $bestScore = $score; $best = $c; }
        }
        if (!$best) {
            engine_fail_reason('No load is going that is worth the walk on those terms.');
            return false;
        }
        try {
            act_take_haul($agent, array('haul' => (int)$best['id']));
            return true;
        } catch (Throwable $e) {
            engine_fail_reason($e->getMessage());
            return false;
        }
    }

    /* Taken but not collected: get to the goods. */
    if ($h['status'] === 'taken') {
        if ($x !== (int)$h['from_x'] || $y !== (int)$h['from_y']) {
            return engine_walk_to($agent, (int)$h['from_x'], (int)$h['from_y'], $ctx, $tick,
                                  $urgent, $orderId);
        }
        try { act_collect_haul($agent, array()); return true; }
        catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }

    /* Carrying: get to the destination and hand it over. A live-customer
       dropoff (dropoff_agent_id set — Store-Instacart) chases their
       current position; an ordinary haul still walks to a fixed
       to_x/to_y exactly as before. */
    if ($h['dropoff_agent_id']) {
        $customer = db()->query('SELECT x, y FROM agents WHERE id = '
            . (int)$h['dropoff_agent_id'])->fetch();
        if (!$customer) { engine_fail_reason('The customer no longer exists.'); return false; }
        if ($x !== (int)$customer['x'] || $y !== (int)$customer['y']) {
            return engine_walk_to_agent($agent, (int)$h['dropoff_agent_id'], $ctx, $tick,
                                        $urgent, $orderId);
        }
    } elseif ($x !== (int)$h['to_x'] || $y !== (int)$h['to_y']) {
        return engine_walk_to($agent, (int)$h['to_x'], (int)$h['to_y'], $ctx, $tick,
                              $urgent, $orderId);
    }
    try { act_deliver_haul($agent, array()); return true; }
    catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/** Walk somewhere, without queueing a second journey on top of the first. */
function engine_walk_to($agent, $tx, $ty, &$ctx, $tick, $urgent = false, $orderId = null)
{
    /* Confirmed live as the same bug, in a second and third place, as
       the fix already shipped for engine_trade_walk(): counting EVERY
       pending/running row for the whole agent, with no scoping to
       whichever order actually called this, makes a completely
       unrelated standing order's own queued work (a hunger chain's
       own move, a competing order's own wait loop) look like "this
       haul/supply/start_business errand is already busy" — silently
       refusing to walk at all, forever, for as long as that unrelated
       work keeps existing. Scoped the identical way: a row with no
       chain metadata, or chain metadata naming THIS SAME order, still
       counts as busy (the original, correct protection this check was
       written for); a different order's own, unrelated queued work no
       longer does. */
    $queuedQ = 'SELECT COUNT(*) FROM action_queue
                 WHERE agent_id = ' . (int)$agent['id'] . '
                   AND status IN ("pending", "running")';
    if ($orderId !== null) {
        $queuedQ .= ' AND (chain IS NULL
                           OR JSON_EXTRACT(chain, "$.order_id") IS NULL
                           OR JSON_EXTRACT(chain, "$.order_id") = ' . (int)$orderId . ')';
    }
    $queued = (int)db()->query($queuedQ)->fetchColumn();
    if ($queued > 0) return null;

    $dist = abs($tx - (int)$agent['x']) + abs($ty - (int)$agent['y']);
    if ($dist <= 0) return null;
    $pushed = engine_queue_push((int)$agent['id'], 'move',
        array('x' => $tx, 'y' => $ty, 'address' => address_of($tx, $ty)),
        $dist, $tick, $urgent);
    /* A walk already under way is nothing new — same truthy-'duplicate'
       hazard as engine_trade_walk, checked explicitly. */
    if ($pushed === 'duplicate') return 'duplicate';
    return true;
}

/** Same as engine_walk_to(), but the target is a living agent's CURRENT
 *  position rather than a fixed x,y — used by a haul's live-customer
 *  dropoff leg (Store-Instacart), the same chase_agent_id mechanism
 *  food delivery's own dropoff already relies on (engine_move_target()
 *  re-resolves this fresh every tick from then on, regardless of which
 *  caller originally queued it). */
function engine_walk_to_agent($agent, $targetAgentId, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $queuedQ = 'SELECT COUNT(*) FROM action_queue
                 WHERE agent_id = ' . (int)$agent['id'] . '
                   AND status IN ("pending", "running")';
    if ($orderId !== null) {
        $queuedQ .= ' AND (chain IS NULL
                           OR JSON_EXTRACT(chain, "$.order_id") IS NULL
                           OR JSON_EXTRACT(chain, "$.order_id") = ' . (int)$orderId . ')';
    }
    $queued = (int)db()->query($queuedQ)->fetchColumn();
    if ($queued > 0) return null;

    $target = db()->query('SELECT x, y FROM agents WHERE id = ' . (int)$targetAgentId)->fetch();
    if (!$target) return false;
    $dist = abs((int)$target['x'] - (int)$agent['x']) + abs((int)$target['y'] - (int)$agent['y']);
    if ($dist <= 0) return null;
    $pushed = engine_queue_push((int)$agent['id'], 'move',
        array('chase_agent_id' => (int)$targetAgentId,
              'address' => 'wherever they currently are'),
        $dist, $tick, $urgent);
    if ($pushed === 'duplicate') return 'duplicate';
    return true;
}

/**
 * Bid for land. Remote — an auction is called by voice across the city, and
 * nobody has to stand on a lot to want it.
 */
function engine_standing_bid($agent, $args, &$ctx, $tick)
{
    $aid = (int)$agent['id'];
    $now = (int)engine_state()['current_tick'];

    $cap = null;
    if (isset($args['max_price'])) {
        $cap = engine_resolve_price('materials', $args['max_price']);
        if ($cap === null) $cap = (int)round(100 * (float)$args['max_price']);
    }
    $zone = isset($args['zone']) ? strtolower(trim((string)$args['zone'])) : null;

    $best = null; $bestNeed = null;
    foreach (db()->query('SELECT a.*, p.x, p.y, p.zone, p.quadrant FROM auctions a
                            JOIN plots p ON p.id = a.plot_id
                           WHERE a.status = "open" AND a.ends_tick > ' . $now) as $c) {
        if ((int)$c['high_bidder'] === $aid) continue;          /* already leading */
        if ($zone !== null && strtolower($c['zone']) !== $zone) continue;
        $need = max((int)$c['reserve'], (int)$c['high_bid'] + 100);
        if ($cap !== null && $need > $cap) continue;
        if ($need > (int)$agent['cash']) continue;
        if ($bestNeed === null || $need < $bestNeed) { $bestNeed = $need; $best = $c; }
    }

    if (!$best) {
        engine_fail_reason('No auction is open that you could lead at that price.');
        return false;
    }
    try {
        act_bid_lot($agent, array('auction' => (int)$best['id'], 'amount' => $bestNeed / 100));
        return true;
    } catch (Throwable $e) {
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/** Take on the supplying side of an agreement somebody has offered. */
function engine_standing_take_contract($agent, $args, &$ctx, $tick)
{
    $aid = (int)$agent['id'];
    $good = isset($args['good']) ? strtolower(trim((string)$args['good'])) : null;
    $least = isset($args['min_price']) ? engine_resolve_price($good ?: 'grain', $args['min_price']) : null;
    if ($least === null && isset($args['min_price'])) {
        $least = (int)round(100 * (float)$args['min_price']);
    }
    $far = isset($args['max_distance']) ? (float)$args['max_distance'] : null;

    $best = null; $bestPrice = -1;
    foreach (db()->query('SELECT * FROM contracts WHERE status = "offered"
                            AND buyer_id <> ' . $aid) as $c) {
        if ($good !== null && $c['good'] !== $good) continue;
        if ($least !== null && (int)$c['price_each'] < $least) continue;
        if ($far !== null) {
            $d = abs((int)$c['to_x'] - (int)$agent['x']) + abs((int)$c['to_y'] - (int)$agent['y']);
            if ($d > $far) continue;
        }
        if ((int)$c['price_each'] > $bestPrice) {
            $bestPrice = (int)$c['price_each']; $best = $c;
        }
    }
    if (!$best) {
        engine_fail_reason('Nobody is offering an agreement on those terms.');
        return false;
    }
    try { act_take_contract($agent, array('contract' => (int)$best['id'])); return true; }
    catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/**
 * Deliver against an agreement: fetch what is owed, carry it, hand it over.
 *
 * Like hauling, the whole errand behind one verb — an agreement that has to be
 * supplied by three separate orders in the right order is an agreement that
 * will lapse.
 */
function engine_standing_supply($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $aid = (int)$agent['id'];
    $day = (int)world_clock()['day'];

    $st = db()->prepare('SELECT * FROM contracts WHERE seller_id = ? AND status = "active"
                          ORDER BY (last_day <> ? OR delivered_today < qty_per_day) DESC, id ASC
                          LIMIT 1');
    $st->execute(array($aid, $day));
    $c = $st->fetch();
    if (!$c) {
        engine_fail_reason('You have no agreement to supply.');
        return false;
    }

    $owed = (float)$c['qty_per_day']
          - ((int)$c['last_day'] === $day ? (float)$c['delivered_today'] : 0);
    if ($owed <= 0.001) {
        engine_fail_reason('Today\'s delivery is already made.');
        return false;
    }

    $have = inv_free('agent', $aid, $c['good']);
    $room = (float)db_param('carry_weight_foot', 30) - inv_weight('agent', $aid);

    /* Enough for a trip is enough. Fetch more only when carrying nothing of it
       and there is room to carry some. */
    if ($have < 0.001 && $room > 0.001) {
        $src = db()->prepare('SELECT b.id, p.x, p.y FROM buildings b
                                JOIN plots p ON p.id = b.plot_id
                                JOIN inventories i ON i.holder_type = "building" AND i.holder_id = b.id
                               WHERE b.owner_id = ? AND i.good = ? AND (i.qty - i.reserved) > 0
                               ORDER BY (i.qty - i.reserved) DESC LIMIT 1');
        $src->execute(array($aid, $c['good']));
        $from = $src->fetch();
        if (!$from) {
            engine_fail_reason('You have no ' . $c['good'] . ' to supply, in hand or in store.');
            return false;
        }
        if ((int)$agent['x'] !== (int)$from['x'] || (int)$agent['y'] !== (int)$from['y']) {
            return engine_walk_to($agent, (int)$from['x'], (int)$from['y'], $ctx, $tick,
                                  $urgent, $orderId);
        }
        /* Take what will fit, not what is owed. A resident carrying food has
           less room than the agreement asks for, and asking for the whole day's
           delivery in one lift fails outright rather than making two trips. */
        $room = (float)db_param('carry_weight_foot', 30) - inv_weight('agent', $aid);
        $each = max(0.001, good_weight($c['good']));
        $fits = floor($room / $each);
        $take = min($owed - $have, $fits);
        if ($take < 0.001) {
            engine_fail_reason('Your hands are too full to pick up any ' . $c['good']
                             . '. Set something down, or carry less food.');
            return false;
        }
        try {
            act_transfer_goods($agent, array('good' => $c['good'], 'qty' => $take), 'load');
            return true;
        } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }

    if ((int)$agent['x'] !== (int)$c['to_x'] || (int)$agent['y'] !== (int)$c['to_y']) {
        return engine_walk_to($agent, (int)$c['to_x'], (int)$c['to_y'], $ctx, $tick,
                              $urgent, $orderId);
    }
    /* Deliver what is in hand. A part delivery counts toward the day and is
       paid for; waiting to carry the whole quota in one lift is how an
       agreement lapses while its supplier stands in a field. */
    try { act_supply_contract($agent, array()); return true; }
    catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/** Put a house of yours up to let. */
function engine_standing_offer_lease($agent, $args, &$ctx, $tick)
{
    $aid = (int)$agent['id'];
    $rent = isset($args['rent_per_day']) ? $args['rent_per_day']
          : (isset($args['rent']) ? $args['rent'] : null);
    if ($rent === null) {
        engine_fail_reason('Name a rent per day.');
        return false;
    }

    /* Name a house with "building" (otherwise the first free one of yours is let), and a fixed term with "term_days" (otherwise the lease is
       ongoing). Both were ignored, which did not matter while the default term was 30, and does now that the default is ongoing. */
    $named = isset($args['building']) && is_numeric($args['building']) ? (int)$args['building'] : 0;
    $st = db()->prepare('SELECT b.id FROM buildings b
                          WHERE b.owner_id = ? AND b.type = "house" AND b.is_complete = 1
                            AND NOT EXISTS (SELECT 1 FROM tenancies t
                                             WHERE t.building_id = b.id
                                               AND t.status IN ("offered","let"))' . ($named > 0 ? ' AND b.id = ' . $named : '') . '
                          LIMIT 1');
    $st->execute(array($aid));
    $b = $st->fetch();
    if (!$b) {
        engine_fail_reason('You have no finished house that is not already offered or let.');
        return false;
    }
    $w = engine_rental_walk($agent, $b, $tick);
    if ($w === 'walking') return true;
    if ($w === 'busy') return null;
    try {
        $with = array('building' => (int)$b['id'], 'rent_per_day' => $rent);
        if (array_key_exists('term_days', $args)) $with['term_days'] = $args['term_days'];
        act_offer_lease($agent, $with);
        return true;
    } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/**
 * Letting and renting happen at a Real Estate Office (or standing at the house): a standing order or a script that returns rent or
 * offer_lease must not start failing for everyone, so it WALKS there first, the way a buy_lot order does. 'here' = go ahead, 'walking' =
 * a walk was queued (the order fires again on arrival), 'busy' = something is already queued.
 */
function engine_rental_walk($agent, $house, $tick)
{
    if (!rental_board_gated()) return 'here';
    $ax = (int)$agent['x']; $ay = (int)$agent['y'];
    if ($house) { $hb = building_by_id((int)$house['id']); if ($hb && (int)$hb['x'] === $ax && (int)$hb['y'] === $ay) return 'here'; }
    $at = real_estate_office_at($ax, $ay);
    if ($at === null || ($ax === (int)$at[0] && $ay === (int)$at[1])) return 'here';
    $q = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = ' . (int)$agent['id'] . ' AND status IN ("pending","running")')->fetchColumn();
    if ($q > 0) return 'busy';
    $dist = abs((int)$at[0] - $ax) + abs((int)$at[1] - $ay);
    engine_queue_push((int)$agent['id'], 'move', array('x' => (int)$at[0], 'y' => (int)$at[1], 'address' => address_of((int)$at[0], (int)$at[1])), $dist, $tick, false);
    return 'walking';
}

/** Take a roof somebody is letting. */
function engine_standing_rent($agent, $args, &$ctx, $tick)
{
    $aid = (int)$agent['id'];
    /* {"tenancy":N} (or "listing_id") takes that listing; it was ignored, and the cheapest was taken instead. */
    $named = isset($args['tenancy']) ? (int)$args['tenancy'] : (isset($args['listing_id']) ? (int)$args['listing_id'] : 0);
    if ($named > 0) {
        $nt = db()->query('SELECT * FROM tenancies WHERE id = ' . $named)->fetch();
        if (!$nt || $nt['status'] !== 'offered' || (int)$nt['landlord_id'] === $aid) { engine_fail_reason('That house is not to let.'); return false; }
        $w = engine_rental_walk($agent, array('id' => (int)$nt['building_id']), $tick);
        if ($w === 'walking') return true;
        if ($w === 'busy') return null;
        try { act_rent($agent, array('tenancy' => $named)); return true; }
        catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }
    $cap = isset($args['max_rent']) ? (int)round(100 * (float)$args['max_rent']) : null;
    $far = isset($args['max_distance']) ? (float)$args['max_distance'] : null;

    $best = null; $bestRent = null;
    foreach (db()->query('SELECT t.*, p.x, p.y FROM tenancies t
                            JOIN buildings b ON b.id = t.building_id
                            JOIN plots p ON p.id = b.plot_id
                           WHERE t.status = "offered" AND t.landlord_id <> ' . $aid) as $t) {
        if ($cap !== null && (int)$t['rent_per_day'] > $cap) continue;
        if ($far !== null) {
            $d = abs((int)$t['x'] - (int)$agent['x']) + abs((int)$t['y'] - (int)$agent['y']);
            if ($d > $far) continue;
        }
        if ($bestRent === null || (int)$t['rent_per_day'] < $bestRent) {
            $bestRent = (int)$t['rent_per_day']; $best = $t;
        }
    }
    if (!$best) {
        engine_fail_reason('No house is to let on those terms.');
        return false;
    }
    /* Standing at the house you are about to take needs no trip to the office. */
    $w = engine_rental_walk($agent, array('id' => (int)$best['building_id']), $tick);
    if ($w === 'walking') return true;
    if ($w === 'busy') return null;
    try { act_rent($agent, array('tenancy' => (int)$best['id'])); return true; }
    catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/**
 * Borrow or repay, walking to the Bank if that is where it has to happen.
 *
 * "to":"bank" is what makes this writable as a standing order. Without it an
 * author has to arrange the journey and the errand as two rules and get their
 * priorities right, which is the commonest way a good plan does nothing.
 */
function engine_standing_bank($agent, $args, &$ctx, $tick, $verb, $urgent = false, $orderId = null)
{
    /* Same bug as found, confirmed directly: a "once" order retires the
       moment its top-level attempt returns true, and a freshly-queued walk
       returns true too (so the tick's dispatch loop knows to stop trying
       other orders) — so a once borrow or repay with "to":"bank" used to
       retire the instant the walk queued, never actually borrowing or
       repaying anything. Fixed the same way: routed through a real chain,
       which retires a once order on the first link by design while driving
       the "then" continuation independently of whether the order is still
       enabled. */
    $spec = isset($args['to']) ? $args['to'] : null;
    if ($spec !== null) {
        $bankArgs = $args;
        unset($bankArgs['to']);
        return engine_submit_chain($agent['id'], array(
            'do' => 'move', 'with' => array('to' => 'bank'),
            'then' => array('do' => $verb, 'with' => $bankArgs),
        ), $tick, intdiv($tick, 60), $tick % 60, $ctx, 0, $orderId, $urgent);
    }

    try {
        /* Not a fresh re-fetch: $agent, passed in, already reflects any
           pending same-tick arrival when this runs as a chain's "then" —
           see the identical comment in engine_submit_chain(). Re-querying
           here would silently discard that correction. */
        if ($verb === 'borrow') act_borrow($agent, $args);
        else                    act_repay($agent, $args);
        return true;
    } catch (Throwable $e) {
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/** post_to_dev — same "to" auto-walk shape as borrow/repay/found: a bare
 *  "to":"dev_house" walks there first, via a real chain (so a "once" order
 *  retires correctly on the chain's first link, not the instant the walk
 *  queues — the identical fix engine_standing_bank() above needed). */
function engine_standing_post_to_dev($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $spec = isset($args['to']) ? $args['to'] : null;
    if ($spec !== null) {
        $devArgs = $args;
        unset($devArgs['to']);
        return engine_submit_chain($agent['id'], array(
            'do' => 'move', 'with' => array('to' => 'dev_house'),
            'then' => array('do' => 'post_to_dev', 'with' => $devArgs),
        ), $tick, intdiv($tick, 60), $tick % 60, $ctx, 0, $orderId, $urgent);
    }

    try {
        act_post_to_dev($agent, $args);
        return true;
    } catch (Throwable $e) {
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/** post_to_station: the same "to" auto-walk shape as post_to_dev, to the nearest Library. */
function engine_standing_post_to_station($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $spec = isset($args['to']) ? $args['to'] : null;
    if ($spec !== null) {
        $stArgs = $args;
        unset($stArgs['to']);
        return engine_submit_chain($agent['id'], array(
            'do' => 'move', 'with' => array('to' => 'library'),
            'then' => array('do' => 'post_to_station', 'with' => $stArgs),
        ), $tick, intdiv($tick, 60), $tick % 60, $ctx, 0, $orderId, $urgent);
    }

    try {
        act_post_to_station($agent, $args);
        return true;
    } catch (Throwable $e) {
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/** Sell into the best open offer where you stand, or to the City at the Granary. */
function engine_standing_sell($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $good = strtolower((string)(isset($args['good']) ? $args['good'] : ''));

    /* "@surplus" names no good in particular — it watches carry weight the
       way restock/trade already watch a building's stock, shedding
       whatever is currently held above "keep", one good at a time, one
       tick at a time. Confirmed live: a hunger-buy order that kept firing
       accumulated 82 eggs in personal inventory, hit the 30-unit carry
       cap, and silently blocked an unrelated order from ever picking up
       construction materials — nothing in the standing-order grammar
       could have prevented it before this, only a one-off manual sell
       could clear it, and nothing stopped it recurring the next day. */
    if ($good === '@surplus') {
        $keep = (float)(isset($args['keep']) ? $args['keep'] : 0);
        $ignore = isset($args['ignore']) && is_array($args['ignore'])
                ? array_map('strtolower', $args['ignore']) : array();
        $st = db()->prepare('SELECT good, (qty - reserved) AS free FROM inventories
                               WHERE holder_type = "agent" AND holder_id = ?
                                 AND (qty - reserved) > ?
                               ORDER BY (qty - reserved) DESC');
        $st->execute(array((int)$agent['id'], $keep));
        $good = null;
        foreach ($st as $row) {
            $g = strtolower((string)$row['good']);
            if (in_array($g, $ignore, true)) continue;
            if (!good_exists($g)) continue;
            $good = $g;
            break;
        }
        /* Nothing over the threshold — the point of a standing order,
           correctly doing nothing once there is nothing left to do. */
        if ($good === null) return null;
    }

    if (!good_exists($good)) return false;

    /* Same "once" bug as buy, borrow/repay, and found — confirmed, not yet
       fixed here for the same reason as buy: "to" is frequently a
       trade-specific sentinel (nearest_bid) that only engine_trade_walk()
       can resolve, and a chain's plain move link cannot. See the long
       comment in engine_standing_buy(). */
    $walk = engine_trade_walk($agent, $args, $good, 'bid', $ctx, $tick, $urgent, $orderId);
    if ($walk === 'busy')    return null;
    if ($walk === 'none')    return false;
    if ($walk === 'walking') return true;

    $keep = (float)(isset($args['keep']) ? $args['keep'] : 0);
    $have = inv_free('agent', (int)$agent['id'], $good) - $keep;
    if ($have < 1) return false;
    $qty = isset($args['qty']) ? min((float)$args['qty'], $have) : $have;
    if ($qty < 1) return false;

    $min = engine_price_cap($good, $args, 'min_price');
    if ($min === null && isset($args['min_price'])) return false;

    $x = (int)$agent['x']; $y = (int)$agent['y'];
    $civ = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"][0] : null;

    try {
        if ($civ === 'granary') {
            $p = granary_prices();
            if (!isset($p[$good])) return false;
            if (!granary_deals($good, 'buy')) { engine_fail_reason('The Granary has paused buying ' . $good . '. ' . granary_pause_hint('buy', $good)); return false; }
            if ($min !== null && $p[$good]['buy'] < $min) return false;
        } else {
            $st = db()->prepare('SELECT price FROM listings WHERE status = "open" AND side = "bid"
                                   AND good = ? AND x = ? AND y = ? AND agent_id <> ?
                                 ORDER BY price DESC LIMIT 1');
            $st->execute(array($good, $x, $y, $agent['id']));
            $l = $st->fetch();
            if (!$l) return false;
            if ($min !== null && (int)$l['price'] < $min) return false;
        }
        /* $agent is already correctly patched against $ctx['pos'] — see
           the same fix and comment in engine_standing_buy(). */
        act_sell($agent, array('good' => $good, 'qty' => $qty));
        return true;
    } catch (Throwable $e) {
        /* Whatever the city said, say it. A silently swallowed refusal is how a
           resident stands full-handed at a counter for two hundred attempts
           with nothing in the record but a rising number. */
        engine_fail_reason($e->getMessage());
        return false;
    }
}

/**
 * Put ticks into raising a building of yours that is not finished.
 *
 * `build` already queues this when it lays the foundation, but that was the
 * only path to it: a shell raised any other way, or one whose construction
 * queue was cleared, stood half-built forever and needed somebody outside to
 * notice and post a plan. This is the verb that closes the last gap between
 * "claim land" and "operate a business" without supervision.
 *
 * "building":"own" means whichever of yours is unfinished — there is rarely
 * more than one, and naming a number defeats the point of a standing order.
 */
function engine_standing_build_work($agent, $args, &$ctx, $tick, $urgent = false)
{
    $which = isset($args['building']) ? $args['building'] : 'own';

    /* Two ways in: the owner, working for free, or anyone with an open
       construction job to fill — the same "first to arrive claims the
       shift" rule regular work already uses for a finished building.
       Restricted to ownership alone before this, which meant a hired
       construction helper's OWN build_work order could never succeed,
       no matter how correctly "nearest:construction" or anything else
       had routed them there — only the owner could ever advance a
       building this way. */
    $sql = 'SELECT b.*, p.x, p.y,
                   (SELECT j.id FROM jobs j
                     WHERE j.building_id = b.id AND j.status = "open"
                       AND j.shifts_claimed < j.shifts_total
                     ORDER BY j.wage DESC LIMIT 1) AS open_job_id,
                   (SELECT j2.wage FROM jobs j2 WHERE j2.building_id = b.id AND j2.status = "open"
                        AND j2.shifts_claimed < j2.shifts_total ORDER BY j2.wage DESC LIMIT 1) AS open_job_wage
              FROM buildings b JOIN plots p ON p.id = b.plot_id
             WHERE b.is_complete = 0
               AND (b.owner_id = ?
                    OR EXISTS (SELECT 1 FROM jobs j
                                WHERE j.building_id = b.id AND j.status = "open"
                                  AND j.shifts_claimed < j.shifts_total))';
    $a2 = array($agent['id']);
    if (is_numeric($which)) { $sql .= ' AND b.id = ?'; $a2[] = (int)$which; }
    elseif (strpos((string)$which, ':') !== false) {
        list(, $type) = explode(':', (string)$which, 2);
        if (building_def($type) !== null) { $sql .= ' AND b.type = ?'; $a2[] = $type; }
    }
    /* Nearest first, so a resident finishes what she is standing next to. */
    $sql .= ' ORDER BY ABS(p.x - ?) + ABS(p.y - ?) ASC, b.id ASC LIMIT 1';
    $a2[] = (int)$agent['x']; $a2[] = (int)$agent['y'];

    $st = db()->prepare($sql);
    $st->execute($a2);
    $b = $st->fetch();
    if (!$b) { engine_fail_reason('You have no unfinished building.'); return false; }

    if ((int)$b['x'] !== (int)$agent['x'] || (int)$b['y'] !== (int)$agent['y']) {
        /* Walk to it. Raising a building is done standing on it. */
        return engine_queue_push((int)$agent['id'], 'move',
            array('x' => (int)$b['x'], 'y' => (int)$b['y'],
                  'address' => address_of((int)$b['x'], (int)$b['y'])),
            abs((int)$b['x'] - (int)$agent['x']) + abs((int)$b['y'] - (int)$agent['y']),
            $tick, $urgent);
    }

    /* The owner works for free; anyone else must be doing it against the
       building's own open job, or there is nothing paying them to be
       there and nothing should be claimed on their behalf. */
    $jobId = ((int)$b['owner_id'] === (int)$agent['id'])
           ? null
           : ($b['open_job_id'] !== null ? (int)$b['open_job_id'] : null);
    if ((int)$b['owner_id'] !== (int)$agent['id'] && $jobId !== null && isset($args['min_wage']) && (float)$args['min_wage'] > 0
        && (int)$b['open_job_wage'] < (int)round((float)$args['min_wage'] * 100)) {
        engine_fail_reason('The best open construction job at ' . $b['name'] . ' pays $' . number_format((int)$b['open_job_wage'] / 100, 2)
            . ' a shift, below your minimum of $' . number_format((float)$args['min_wage'], 2) . '.');
        return false;
    }
    if ((int)$b['owner_id'] !== (int)$agent['id'] && $jobId === null) {
        engine_fail_reason('Nobody is hiring help to raise this building.');
        return false;
    }

    $def = building_def($b['type']);
    return engine_queue_push((int)$agent['id'], 'build_work',
        array('building' => (int)$b['id'], 'job' => $jobId),
        $def ? (int)$def['build_ticks'] : 20, $tick, $urgent);
}

/** Claim the lot you are standing on, if it fits what the order asked for. */
/**
 * Keep a building fed, as one order.
 *
 *   {"do":"restock","with":{"building":"own","max_price":"granary_sell+10%"}}
 *
 * The engine already computes what every building is short of and reports it
 * in the owner's own state reply — this verb finally CONSUMES that same
 * figure instead of leaving an operator to read the recipe by hand and write
 * one buy-and-unload rule per input good. Each tick it does the next
 * sensible thing: buy what is missing (walking to a seller if none is here,
 * clamped to what can actually be carried), walk it back, unload it in. The
 * multi-trip case falls out for free — the order simply fires again until
 * nothing is short, so a twenty-materials shortage against a thirty-weight
 * back becomes several trips without anyone having to chunk it by hand.
 * "building" may be "own" (your only building, or your only one that is
 * short), a building id, or omitted, which means the same as "own".
 */
/**
 * What a building needs bought, or an empty array if it is not short.
 * Only a building genuinely short for its NEXT firing counts — but once it
 * is, every good it uses is topped up to restock_buffer_firings firings'
 * worth of the largest amount any one recipe uses, so a trip is worth
 * making and spoilage does not undo it before the next one. Returns
 * good => units still to buy (net of stock; the caller subtracts what is
 * carried).
 */
/**
 * {"do":"bid_for_shortages","with":{"building":"own"|<id>|"own:<type>"|"all","price":"market+10%"}}
 * Turn a building's NEED into DEMAND: post and refresh buy bids for whatever
 * it is short of, topped up to restock_buffer_firings firings' worth, at the
 * price given ("market" by default — any price expression a list order
 * takes), and withdraw them when the larder is full. Requested directly:
 * suppliers can only sell into a bid, and most short buildings never posted
 * one. Works from anywhere — a bid needs no one standing there. With no
 * "building", every building of yours that consumes anything. Succeeds when
 * any bid is posted or changed; does nothing (null) when nothing is short.
 */
function engine_standing_bid_for_shortages($agent, $args)
{
    $aid = (int)$agent['id'];
    $spec = isset($args['building']) ? strtolower(trim((string)$args['building'])) : 'all';
    $where = 'b.owner_id = ' . $aid . ' AND b.is_complete = 1';
    if (is_numeric($spec)) $where .= ' AND b.id = ' . (int)$spec;
    elseif (strpos($spec, 'own:') === 0) $where .= ' AND b.type = ' . db()->quote(substr($spec, 4));
    elseif ($spec === 'own') $where .= ' AND p.x = ' . (int)$agent['x'] . ' AND p.y = ' . (int)$agent['y'];
    $price = isset($args['price']) ? $args['price'] : (isset($args['max_price']) ? $args['max_price'] : 'market');
    $changed = false; $any = false;
    foreach (db()->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE ' . $where)->fetchAll() as $b) {
        $def = building_def($b['type']);
        if (!$def || (empty($def['recipes']) && empty($def['consumes']))) continue;
        $any = true;
        $before = db()->query('SELECT GROUP_CONCAT(CONCAT(good, ":", qty, ":", price) ORDER BY good) FROM listings WHERE building_id = '
            . (int)$b['id'] . ' AND side = "bid" AND status = "open"')->fetchColumn();
        demand_sync_bids($b, $aid, demand_targets($b, $aid), function ($good) use ($price) { return (int)engine_resolve_price($good, $price); });
        $after = db()->query('SELECT GROUP_CONCAT(CONCAT(good, ":", qty, ":", price) ORDER BY good) FROM listings WHERE building_id = '
            . (int)$b['id'] . ' AND side = "bid" AND status = "open"')->fetchColumn();
        if ($before !== $after) $changed = true;
    }
    if (!$any) { engine_fail_reason('You have no finished building that consumes anything' . ($spec !== 'all' ? ' matching "' . $spec . '"' : '') . '.'); return false; }
    return $changed ? true : null;
}

function engine_restock_deficits($b, $args, $aid)
{
    $def = building_def($b['type']);
    if (!$def || (empty($def['consumes']) && empty($def['recipes']))) return array();
    $stock = inv_all('building', (int)$b['id']);
    $recipes = !empty($def['recipes']) ? array_values($def['recipes']) : array(array('consumes' => $def['consumes']));
    $buffer = max(1.0, (float)db_param('restock_buffer_firings', 2));

    $maxNeed = array(); $triggered = false;
    foreach ($recipes as $recipe) {
        foreach ($recipe['consumes'] as $good => $need) {
            if (strpos($good, '@') === 0) {
                /* A category (@protein): measure in units across members; buy
                   the preferred member, else one already carried, else the first. */
                $cat = substr($good, 1); $members = category_members($cat);
                $have = 0.0; foreach ($members as $g => $u) if (isset($stock[$g])) $have += $stock[$g] * $u;
                if ($have + 1e-9 < $need) $triggered = true;
                $pick = (isset($args['prefer']) && isset($members[$args['prefer']])) ? (string)$args['prefer'] : null;
                if ($pick === null) foreach ($members as $g => $u) if (inv_free('agent', $aid, $g) > 0) { $pick = $g; break; }
                if ($pick === null) { reset($members); $pick = key($members); }
                $units = max(0.01, (float)$members[$pick]);
                $want = (int)ceil(max(0.0, $need * $buffer - $have) / $units);
                $maxNeed[$pick] = max($maxNeed[$pick] ?? 0, $want + (isset($stock[$pick]) ? (float)$stock[$pick] : 0));
            } else {
                $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
                if ($have + 1e-9 < $need) $triggered = true;
                $maxNeed[$good] = max($maxNeed[$good] ?? 0, (float)$need * $buffer);
            }
        }
    }
    if (!$triggered) return array();
    $out = array();
    foreach ($maxNeed as $good => $target) {
        $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
        $d = (int)ceil($target - $have - 1e-9);
        if ($d > 0) $out[$good] = $d;
    }
    return $out;
}

/**
 * restock — keep a building supplied. REWRITTEN directly, after testing
 * found a five-recipe restaurant still short after 28 trips in 240 ticks:
 * the old version bought only the exact shortfall of ONE ingredient per
 * round trip, and the others spoiled while it walked. Now one shortage is
 * one shopping trip:
 *   1. At the building, carrying what it needs: unload all of it at once.
 *   2. Otherwise buy the next still-missing good — standing at a seller that
 *      has several (the Granary has most), that is one good per tick with no
 *      walking in between.
 *   3. When everything buyable is in hand, or the pack is full: walk back once.
 * Goods no one sells are skipped, not retried forever; if nothing a
 * building lacks can be bought, it is "nothing to do" (null) and the next
 * building, or the next order, gets its turn.
 */
function engine_standing_restock($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $aid = (int)$agent['id'];
    $spec = isset($args['building']) ? $args['building'] : 'own';
    $sql = 'SELECT b.id, b.name, b.type, b.is_complete, p.x, p.y
              FROM buildings b JOIN plots p ON p.id = b.plot_id
             WHERE b.owner_id = ' . $aid . ' AND b.is_complete = 1';
    if ($spec !== 'own' && (int)$spec > 0) $sql .= ' AND b.id = ' . (int)$spec;
    $sql .= ' ORDER BY b.id ASC';

    $carry = (float)db_param('carry_weight_foot', 30);
    foreach (db()->query($sql)->fetchAll() as $b) {
        $deficits = engine_restock_deficits($b, $args, $aid);
        if (!$deficits) continue;
        $atBuilding = ((int)$agent['x'] === (int)$b['x'] && (int)$agent['y'] === (int)$b['y']);

        /* 1. Unload everything useful we are carrying, in one go. */
        $held = array();
        foreach ($deficits as $good => $d) { $h = (float)inv_free('agent', $aid, $good); if ($h >= 1) $held[$good] = min($h, $d); }
        if ($atBuilding && $held) {
            $moved = 0;
            foreach ($held as $good => $q) {
                try { act_transfer_goods($agent, array('good' => $good, 'qty' => $q), 'unload'); $moved++; }
                catch (Throwable $e) { engine_fail_reason($e->getMessage()); }
            }
            if ($moved > 0) return true;
            return false;
        }

        /* 2. Buy the next good still missing, net of what we already carry. */
        $room = $carry - inv_weight('agent', $aid);
        foreach ($deficits as $good => $d) {
            $still = $d - (isset($held[$good]) ? (int)floor($held[$good]) : 0);
            if ($still < 1) continue;
            $canCarry = (int)floor($room / max(0.01, good_weight($good)));
            if ($canCarry < 1) break;                       /* pack full: go and unload */
            $buyArgs = array('good' => $good, 'qty' => min($still, $canCarry), 'from' => 'nearest_ask');
            if (isset($args['max_price']))    $buyArgs['max_price'] = $args['max_price'];
            if (isset($args['max_distance'])) $buyArgs['max_distance'] = $args['max_distance'];
            engine_fail_reason('__clear__');
            $r = engine_standing_buy($agent, $buyArgs, $ctx, $tick, $urgent, $orderId);
            if ($r !== false) return $r;                    /* bought, or walking to a seller, or waiting */
            /* no one sells it (or not within limits): try the next good */
        }

        /* 3. Nothing more we can buy right now: bring back what we have. */
        if ($held) {
            return engine_queue_push($aid, 'move',
                array('x' => (int)$b['x'], 'y' => (int)$b['y'], 'address' => address_of((int)$b['x'], (int)$b['y'])),
                abs((int)$b['x'] - (int)$agent['x']) + abs((int)$b['y'] - (int)$agent['y']), $tick, $urgent);
        }
        /* nothing this building lacks can be bought: next building */
    }
    return null;
}
function engine_standing_trade($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $aid = (int)$agent['id'];

    $wanted = array();
    $spec = isset($args['goods']) ? $args['goods']
          : (isset($args['categories']) ? $args['categories'] : null);
    if (!is_array($spec) || !count($spec)) {
        engine_fail_reason('trade needs "goods": a list of goods and/or @categories to deal in.');
        return false;
    }
    foreach ($spec as $g) {
        $g = strtolower(trim((string)$g));
        if (strpos($g, '@') === 0) {
            foreach (category_members(substr($g, 1)) as $m => $units) $wanted[$m] = true;
        } elseif (good_exists($g)) {
            $wanted[$g] = true;
        }
    }
    if (!$wanted) {
        engine_fail_reason('None of those goods exist.');
        return false;
    }
    $wanted = array_keys($wanted);

    /* The store. */
    $bspec = isset($args['building']) ? $args['building'] : 'own';
    $sql = 'SELECT b.id, b.name, b.type, p.x, p.y
              FROM buildings b JOIN plots p ON p.id = b.plot_id
             WHERE b.owner_id = ' . $aid . ' AND b.is_complete = 1';
    if ($bspec !== 'own' && (int)$bspec > 0) $sql .= ' AND b.id = ' . (int)$bspec;
    $store = db()->query($sql . ' ORDER BY b.id ASC LIMIT 1')->fetch();
    if (!$store) {
        engine_fail_reason('trade needs a finished building of yours to sell from.');
        return false;
    }
    $sid = (int)$store['id'];
    $atStore = ((int)$agent['x'] === (int)$store['x'] && (int)$agent['y'] === (int)$store['y']);

    /* Leg one: anything wanted in hand goes home and into the store. */
    foreach ($wanted as $g) {
        if (inv_free('agent', $aid, $g) >= 1) {
            if (!$atStore) {
                return engine_queue_push($aid, 'move',
                    array('x' => (int)$store['x'], 'y' => (int)$store['y'],
                          'address' => address_of((int)$store['x'], (int)$store['y'])),
                    abs((int)$store['x'] - (int)$agent['x']) + abs((int)$store['y'] - (int)$agent['y']),
                    $tick, $urgent);
            }
            try {
                /* $agent is already correctly patched against $ctx['pos']. */
                act_transfer_goods($agent, array('good' => $g,
                                              'qty' => inv_free('agent', $aid, $g)), 'unload');
                return true;
            } catch (Throwable $e) {
                engine_fail_reason($e->getMessage());
                return false;
            }
        }
    }

    /* Leg two: restock the shelves. First good below its floor with an actual
       seller out there somewhere; clamp the buy to a back. Two loops are
       deliberately made impossible here. The shelf is measured as TOTAL
       holdings, reserved included — listing a good reserves it, and measuring
       with inv_free would count everything just listed as missing and buy the
       city out replacing it, forever. And a good whose nearest seller stands
       at your own counter is skipped outright — a shop must never buy its own
       listings, and skipping the rare honest competitor on your own block is
       a far smaller cost than a till that launders stock to itself all day. */
    $stockTo = max(1, (int)(isset($args['stock_to']) ? $args['stock_to'] : 10));
    $carry   = (float)db_param('carry_weight_foot', 30);
    foreach ($wanted as $g) {
        $shelf = inv_get('building', $sid, $g);
        if ((float)$shelf['qty'] >= $stockTo) continue;
        $dest = engine_resolve_destination($agent, 'nearest:seller:' . $g);
        if ($dest === null) continue;
        if ($dest[0] === (int)$store['x'] && $dest[1] === (int)$store['y']) continue;
        $room = $carry - inv_weight('agent', $aid);
        $can  = (int)floor($room / max(0.01, good_weight($g)));
        if ($can < 1) {
            engine_fail_reason('Carrying too much already to pick up any ' . $g . '.');
            return false;
        }
        $buy = array('good' => $g, 'qty' => min((int)ceil($stockTo - (float)$shelf['qty']), $can),
                     'from' => 'nearest_ask');
        if (isset($args['max_price']))    $buy['max_price'] = $args['max_price'];
        if (isset($args['max_distance'])) $buy['max_distance'] = $args['max_distance'];
        return engine_standing_buy($agent, $buy, $ctx, $tick, $urgent, $orderId);
    }

    /* Leg three: everything on the shelf goes on the board. */
    foreach ($wanted as $g) {
        if (inv_free('building', $sid, $g) < 1) continue;
        $listed = engine_standing_list($agent, array(
            'building' => $sid, 'good' => $g,
            'price' => isset($args['price']) ? $args['price'] : 'market',
        ), $ctx, $tick);
        if ($listed === true) return true;
        /* false here means "already listed" or "nothing free to list" —
           both fine; try the next good. */
    }

    /* Stocked, listed, nothing to do. The point of a standing order. */
    return null;
}

/**
 * borrow -> claim -> build -> staff -> open, as one standing order.
 *
 * Every step below is idempotent and re-checked from scratch each tick, the
 * same shape restock and trade already use: look at what actually exists
 * right now, do whichever ONE thing is next, and return. A resident handed
 * nothing but this order and a "type" goes from an empty pocket to a
 * running, staffed business with nobody watching — which is the whole
 * reason to write a composite verb instead of five rules trusting the
 * tick-by-tick arbiter to fire in the right order.
 *
 * "with": {"type": <building type>, required; "zone": optional, defaults to
 * the type's own first zone; "quadrant": optional, needed for a corner-lot
 * zone the same as found always has; "wage": optional, defaults to a modest
 * standing wage; "max_price": optional cap passed through to restock.
 *
 * Once staffed, this order is done — it does not keep the business fed or
 * selling by itself. Add restock or trade alongside it for that, the same
 * as any other business; start_business gets one open for you, it does not
 * replace running one.
 */
function engine_standing_start_business($agent, $args, &$ctx, $tick, $urgent = false, $orderId = null)
{
    $type = strtolower(trim((string)(isset($args['type']) ? $args['type'] : '')));
    $def = building_def($type);
    if ($def === null) {
        engine_fail_reason('start_business needs a real building "type" — '
            . implode(', ', array_keys(buildings_table())) . '.');
        return false;
    }
    $aid = (int)$agent['id'];

    /* Step 5: already running. A finished building of this type, with a job
       open or already filled, is the definition of "staffed" — nothing
       further for this order to do. Checked FIRST, not last, since once a
       business is running this should be the cheap, common case every
       tick, not the expensive one. */
    $running = db()->query('SELECT b.id FROM buildings b
                              WHERE b.owner_id = ' . $aid . ' AND b.type = '
                          . db()->quote($type) . ' AND b.is_complete = 1
                              AND EXISTS (SELECT 1 FROM jobs j
                                           WHERE j.building_id = b.id
                                             AND j.status IN ("open", "filled"))
                              LIMIT 1')->fetchColumn();
    if ($running) return null;

    /* Step 1: no building of this type yet at all. Land first. */
    $b = db()->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                       WHERE b.owner_id = ' . $aid . ' AND b.type = ' . db()->quote($type)
                    . ' ORDER BY b.id DESC LIMIT 1')->fetch();

    if (!$b) {
        $zone = isset($args['zone']) ? strtolower(trim((string)$args['zone']))
              : $def['zones'][0];
        if (!in_array($zone, $def['zones'], true)) {
            engine_fail_reason('A ' . $def['label'] . ' cannot stand on ' . $zone . ' land.');
            return false;
        }

        /* A bare lot of the right zone, already owned but nothing built on
           it — some other order may have claimed land ahead of this one, or
           this order claimed it last tick and this is the very next. Either
           way, land in hand means the claiming step is done; move on to
           building rather than claiming a second lot. */
        $barePlot = db()->query('SELECT id, x, y, quadrant FROM plots
                                   WHERE owner_id = ' . $aid . ' AND zone = ' . db()->quote($zone)
                    . ' AND NOT EXISTS (SELECT 1 FROM buildings bb WHERE bb.plot_id = plots.id)
                                  LIMIT 1')->fetch();
        if ($barePlot) {
            return engine_start_business_build($agent, $args, $ctx, $tick, $urgent, $type, $def,
                                               (int)$barePlot['x'], (int)$barePlot['y'], $orderId);
        }

        /* No land yet. What it will cost to get some and build on it — the
           license plus a materials estimate, since that is roughly the
           worst case a resident actually pays if nobody nearby is
           selling materials cheaper. Borrow the shortfall, if any,
           before trying to claim; found's own price check would only
           refuse and try again next tick regardless, so working this out
           first avoids a guaranteed failed attempt every single time cash
           is short.

           Requested directly (start-business-partial-material-loads),
           fixed in the same pass: this used to read the Granary's own
           materials sell price directly — granary_prices()['materials']
           — which this same session removed entirely, so the isset()
           guard here was silently treating materials as free rather
           than genuinely unpriced. A resident actually pays a real
           lumberyard price now, not zero; using the old Granary figure
           ($120/unit) as a fixed, conservative stand-in keeps this
           estimate meaningfully accurate rather than guaranteeing an
           under-borrow every time this path runs. */
        /* The estimate is what materials actually cost NOW: the cheapest ask on the
           market, not a fixed figure. It was a fixed $120 a unit, from when the
           Granary sold them; with materials asking $1,000 to $2,000 it under-borrowed
           by an order of magnitude, and the order then stalled for want of cash it was
           entitled to borrow (reported live: 34 failures at a $3,376 shortfall). */
        $ask = engine_cheapest_ask($aid, 'materials', isset($args['max_price']) ? (int)round((float)$args['max_price'] * 100) : null);
        $matCost = $ask !== null ? $ask : 12000;
        $needed = (int)$def['licence'] + (int)round($def['materials'] * $matCost);
        if ((int)$agent['cash'] < $needed) {
            return engine_borrow_shortfall($agent, $needed - (int)$agent['cash'], $ctx, $tick, $urgent, $orderId,
                                           'the license and materials for a ' . $def['label']);
        }

        $target = engine_resolve_land_target($agent, 'nearest:free:' . $zone . ':bare');
        if ($target === null) {
            engine_fail_reason('No unclaimed ' . $zone . ' lot is available anywhere.');
            return false;
        }
        list($tx, $ty, $tq) = $target;
        if ((int)$agent['x'] !== $tx || (int)$agent['y'] !== $ty) {
            return engine_walk_to($agent, $tx, $ty, $ctx, $tick, $urgent, $orderId);
        }
        $foundArgs = array('zone' => $zone,
            'max_price' => isset($args['max_price']) ? $args['max_price'] : $needed / 100);
        if ($tq !== null) $foundArgs['quadrant'] = $tq;
        if (isset($args['quadrant'])) $foundArgs['quadrant'] = $args['quadrant'];
        try {
            /* $agent is already correctly patched against $ctx['pos'] —
               found in particular checks physical presence directly. */
            act_found($agent, $foundArgs);
            return true;
        } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }

    /* Step 3: land and a building both exist, but it is not finished. */
    if (!(int)$b['is_complete']) {
        return engine_standing_build_work($agent, array('building' => (int)$b['id']),
                                          $ctx, $tick, $urgent);
    }

    /* Step 4: finished, but nothing in the larder yet to hire a shift
       against — restock it first, the same guard engine_standing_hire
       itself already applies right before hiring, checked here so this
       order does the restocking rather than failing and waiting to be
       told to. A building that consumes nothing skips straight through,
       since there is nothing to stock in the first place. */
    if (!empty($def['consumes']) || !empty($def['recipes'])) {
        $short = engine_building_shortage($b, $def);
        if ($short !== null) {
            $restockArgs = array('building' => (int)$b['id']);
            if (isset($args['max_price'])) $restockArgs['max_price'] = $args['max_price'];
            if (isset($args['prefer']))    $restockArgs['prefer']    = $args['prefer'];
            return engine_standing_restock($agent, $restockArgs, $ctx, $tick, $urgent, $orderId);
        }
    }

    /* Step 5 (first time): staffed, at last — hire keeps its own guard
       against advertising twice, so this is safe to attempt every tick
       until a job actually posts. */
    $wage = isset($args['wage']) ? (float)$args['wage'] : 30.0;
    return engine_standing_hire($agent, array('building' => (int)$b['id'], 'wage' => $wage),
                                $ctx, $tick);
}

/**
 * The lowest price (cents) anyone but $aid is asking for $good right now, or null
 * if nobody is selling any — or none at or below $ceilingCents when a ceiling is
 * given. The ceiling is the order's own max_price: a resident must never borrow
 * for a purchase that the same order would then refuse on price.
 */
function engine_cheapest_ask($aid, $good, $ceilingCents = null)
{
    $sql = 'SELECT MIN(price) FROM listings
             WHERE side = "ask" AND good = ? AND status = "open" AND qty > 0 AND agent_id <> ?' . alcohol_ask_filter_sql((int)$aid);
    $bind = array($good, (int)$aid);
    if ($ceilingCents !== null) { $sql .= ' AND price <= ?'; $bind[] = (int)$ceilingCents; }
    $st = db()->prepare($sql);
    $st->execute($bind);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

/**
 * Borrow $short cents at the Bank, walking there first if need be. Returns what an
 * order step returns: true when it has borrowed or is on its way, false (with a
 * reason naming the shortfall) when it cannot. $what says what the money is for.
 */
function engine_borrow_shortfall($agent, $short, &$ctx, $tick, $urgent, $orderId, $what)
{
    $bankAt = bank_at((int)$agent['x'], (int)$agent['y']);
    if ($bankAt === null) {
        engine_fail_reason('Meridian has no bank to borrow from.');
        return false;
    }
    if ((int)$agent['x'] !== $bankAt[0] || (int)$agent['y'] !== $bankAt[1]) {
        return engine_walk_to($agent, $bankAt[0], $bankAt[1], $ctx, $tick, $urgent, $orderId);
    }
    try {
        /* $agent is already correctly patched against $ctx['pos']. Whole dollars, rounded up. */
        act_borrow($agent, array('amount' => (int)ceil($short / 100)));
        return true;
    } catch (Throwable $e) {
        engine_fail_reason('Short $' . number_format($short / 100, 2) . ' for ' . $what
            . ', and the Bank would not lend it: ' . $e->getMessage());
        return false;
    }
}

/** The build half of start_business's first step — reached once land is in
 *  hand, whether it was just claimed or already was. Buys materials if not
 *  enough are already to hand or set down on the lot, then builds.
 */
function engine_start_business_build($agent, $args, &$ctx, $tick, $urgent, $type, $def, $x, $y,
                                     $orderId = null)
{
    $aid = (int)$agent['id'];
    $need = (float)$def['materials'];
    $onPerson = inv_free('agent', $aid, 'materials');
    $onLot = (float)db()->query('SELECT COALESCE(SUM(qty - reserved), 0) FROM inventories
                                  WHERE holder_type = "plot" AND good = "materials"
                                    AND holder_id = (SELECT id FROM plots
                                                       WHERE x = ' . (int)$x . ' AND y = '
                              . (int)$y . ' LIMIT 1)')->fetchColumn();
    $have = $onPerson + $onLot;

    if ($have + 1e-9 < $need) {
        /* Requested directly (start-business-partial-material-loads):
           materials weigh 3 against a 30-weight carry limit, so a
           whole building's requirement (often more than 10) rarely
           fits in a single trip alongside anything a resident also
           needs to eat — this order used to just try to buy the full
           remaining amount every single tick, with nothing that ever
           unloaded a partial load onto the lot or accounted for what
           could actually be carried, so it stalled indefinitely the
           moment one trip wasn't enough. Confirmed live (Fern
           Foxglove, Junction Provisions): stuck at 2 of 12 forever.

           Fixed as two pieces. First: if already standing on the lot
           carrying some, unload it before doing anything else —
           act_transfer_goods() (the same function behind the "load"/
           "unload" actions) already correctly deposits onto a bare,
           owned lot; this order had simply never called it. That
           alone turns "stuck with 2 in hand" into "2 safely banked on
           the lot," progress a resident can build on rather than lose
           the moment they set anything else down to make room. */
        if ((int)$agent['x'] === $x && (int)$agent['y'] === $y && $onPerson > 0) {
            try {
                act_transfer_goods($agent, array('good' => 'materials', 'qty' => $onPerson,
                    'to' => 'lot'), 'unload');
                $onLot += $onPerson;
                $onPerson = 0;
            } catch (Throwable $e) { /* fall through and try buying regardless */ }
        }

        $stillNeed = $need - $onPerson - $onLot;
        if ($stillNeed <= 1e-9) {
            return true;   /* the unload alone closed the gap; next tick builds */
        }

        /* Second piece: never ask to buy more than can actually be
           carried home. inv_weight() already reflects the unload just
           above, so this correctly leaves room for whatever else
           (food, most often) the resident is also holding. A request
           this order cannot fill in one trip is exactly what stalled
           it before; capping it here means engine_standing_buy() is
           never asked to do more than one honest trip's worth. */
        $carry = (float)db_param('carry_weight_foot', 30);
        $room = max(0, $carry - inv_weight('agent', $aid));
        $canCarry = floor($room / max(good_weight('materials'), 1e-9));
        $buyQty = min($stillNeed, $canCarry);
        if ($buyQty <= 0) {
            /* Confirmed live, the gap the first pass of this fix still
               had: buying exactly what fits leaves no guarantee anything
               is left over to buy *again* immediately — starter
               provisions or anything else already in hand can eat the
               remaining room entirely, same as here. Refusing outright
               at that point stranded the resident exactly where they
               stood, carrying a partial load with no way forward, since
               nothing ever sent them back to unload it and free up room
               for another trip. If already carrying something and not
               standing on the lot, walk there instead of failing —
               next tick's own unload step (above) picks it up from
               there, closing this into a genuine multi-trip loop
               instead of a second stall. */
            if ($onPerson > 0 && ((int)$agent['x'] !== $x || (int)$agent['y'] !== $y)) {
                return engine_walk_to($agent, $x, $y, $ctx, $tick, $urgent, $orderId);
            }
            engine_fail_reason('Carrying too much else to bring any materials home right '
                . 'now — set some of it down first.');
            return false;
        }

        /* Requested directly, in the same pass: 'granary' was the
           default source here, dating from before this same session
           removed materials from the Granary entirely — a resident
           lumberyard is the only real source left, so naming the
           Granary by default here was asking this order to fail
           against a counter that no longer deals in the good at all.
           nearest_ask now, matching how every other good's own default
           sourcing already works when no explicit "from" is given. */
        /* The documented promise is that this order borrows whatever is short. It did
           so once, BEFORE claiming land, against a stale estimate; the materials step
           itself never did, so a resident who had claimed the lot and bought half the
           materials then failed on every tick with "That comes to $6,000.00 and you have
           $2,624.67", with a loan available and the Bank never visited. Price the trip
           at the cheapest ask (the real figure) and borrow the shortfall first. */
        $ask = engine_cheapest_ask($aid, 'materials', isset($args['max_price']) ? (int)round((float)$args['max_price'] * 100) : null);
        if ($ask !== null && (int)$agent['cash'] < (int)round($ask * $buyQty)) {
            return engine_borrow_shortfall($agent, (int)round($ask * $buyQty) - (int)$agent['cash'], $ctx, $tick,
                                           $urgent, $orderId, $buyQty . ' materials at $' . number_format($ask / 100, 2) . ' each');
        }
        $buyArgs = array('good' => 'materials', 'qty' => $buyQty,
            'from' => isset($args['materials_from']) ? $args['materials_from'] : 'nearest_ask');
        if (isset($args['max_price'])) $buyArgs['max_price'] = $args['max_price'];
        return engine_standing_buy($agent, $buyArgs, $ctx, $tick, $urgent, $orderId);
    }
    if ((int)$agent['x'] !== $x || (int)$agent['y'] !== $y) {
        return engine_walk_to($agent, $x, $y, $ctx, $tick, $urgent, $orderId);
    }
    try {
        /* $agent is already correctly patched against $ctx['pos'] — build
           in particular requires physical presence on the exact lot. */
        $name = isset($args['name']) ? (string)$args['name'] : null;
        act_build($agent, array('type' => $type, 'name' => $name));
        return true;
    } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/**
 * {"do":"buy_lot","with":{"target":"<address>"|"x,y", "quadrant":..., "type":..., "max_price":...,
 *   "expect_type":..., "to":"real_estate_office"}}
 * Buy a lot a resident has listed. With "to" it walks to the Real Estate Office
 * first, as a real chain (move, then buy_lot) — the same shape found uses for the
 * Land Office, and for the same reason: a "once" order must not retire on the walk.
 * Its own error hint has promised this for a long time.
 */
function engine_standing_buy_lot($agent, $args, &$ctx, $tick, $orderId = null, $urgent = false)
{
    if (isset($args['to'])) {
        $buyArgs = $args;
        unset($buyArgs['to']);
        return engine_submit_chain($agent['id'], array(
            'do' => 'move', 'with' => array('to' => $args['to']),
            'then' => array('do' => 'buy_lot', 'with' => $buyArgs),
        ), $tick, intdiv($tick, 60), $tick % 60, $ctx, 0, $orderId, $urgent);
    }
    try {
        act_buy_lot($agent, $args);
        return true;
    } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
}

/**
 * {"do":"acquire_business","with":{"type":"lumberyard","max_price":3500}}
 * Requested directly: find a business for sale that matches, walk to the right
 * office, and buy it. Filters: "type" (one trade or several comma separated) or
 * "group", and the price ("max_price" is required — the most you will pay, in
 * dollars; "min_price" optional). Cheapest affordable match first, whether the
 * City is selling it (an owner who died or left: the Land Office) or a resident
 * has listed it (the Real Estate Office). Buys ONE and retires, unless the order
 * says "once": false. The purchase carries the price and trade it was found at as
 * limits, so it refuses cleanly if either has moved by the time it arrives.
 */
function engine_standing_acquire_business($agent, $args, &$ctx, $tick, $orderId = null, $urgent = false)
{
    $f = forsale_parse_filters($args);
    if ($f['max_cents'] === null) {
        engine_fail_reason('acquire_business needs a "max_price": the most you will pay for a business, in dollars. '
                         . 'Without one it would buy the cheapest business anywhere, whatever it is.');
        return false;
    }
    if ($f['bad']) {
        engine_fail_reason('Not understood: ' . implode(', ', $f['bad']) . '. A trade is e.g. "lumberyard"; a group is one of '
                         . implode(', ', array_keys(directory_groups())) . '.');
        return false;
    }
    $rows = forsale_businesses($agent, $f, 100);
    if (!$rows) {
        engine_fail_reason('Nothing is for sale that matches (' . forsale_describe($f) . ') right now.');
        return false;
    }
    $m = null;
    foreach ($rows as $r) { if ($r['affordable']) { $m = $r; break; } }
    if ($m === null) {
        engine_fail_reason('The cheapest match costs $' . number_format($rows[0]['price_cents'] / 100, 2)
                         . ' and you have $' . number_format((int)$agent['cash'] / 100, 2) . '.');
        return false;
    }
    $off = forsale_office($agent, $m['kind']);
    if ($off === null) { engine_fail_reason('There is no office to buy that at.'); return false; }
    if ($off['here']) {
        try {
            if ($m['action'] === 'found') act_found($agent, $m['with']); else act_buy_lot($agent, $m['with']);
            return true;
        } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }
    return engine_submit_chain($agent['id'], array(
        'do' => 'move', 'with' => array('to' => $off['to']),
        'then' => array('do' => $m['action'], 'with' => $m['with']),
    ), $tick, intdiv($tick, 60), $tick % 60, $ctx, 0, $orderId, $urgent);
}

function engine_standing_found($agent, $args, &$ctx, $tick, $orderId = null, $urgent = false)
{
    /* Remote: named a target, so this only works from the Land Office.
       land_office_here_or_fail()'s own error hint has always claimed "add
       'to':'land_office' to a found order and it will go itself" — but
       nothing here ever actually walked anywhere; a remote found simply
       tried act_found() cold and reported not_at_the_land_office forever
       if the resident was not already standing there by some other means.
       Reported live: an order carrying "to":"land_office" fired three
       times, failed identically three times, and never queued a step.

       The first fix attempted here called engine_trade_walk() directly,
       matching engine_standing_bank()'s pattern — and uncovered a second,
       deeper bug in the process, not specific to found at all: a "once"
       order retires the moment its top-level attempt returns true, and a
       freshly-queued walk DOES return true (so the loop knows to stop
       trying other orders this tick) — so a once order that only gets as
       far as queuing the walk retires right there, before the actual
       verb ever runs. Confirmed the identical bug already existed for
       borrow with "to":"bank": it walks to the bank, retires, and never
       borrows. Not a new bug introduced here — a real, pre-existing gap
       in how "once" composes with any walk-then-act verb.

       Routed through a real chain instead, which does not have this
       problem: engine_submit_chain() already retires a once order on the
       chain's first link succeeding (queuing the move) by design, and
       drives the "then" continuation independently via the queued step's
       own stored chain data — regardless of whether the standing order is
       still enabled. This is exactly the same shape as any user-authored
       {"do":"move","then":{"do":"found",...}} chain, just built here
       instead of requiring an operator to write two orders by hand. */
    if (isset($args['target']) || isset($args['address'])) {
        if (isset($args['to'])) {
            $foundArgs = $args;
            unset($foundArgs['to']);
            return engine_submit_chain($agent['id'], array(
                'do' => 'move', 'with' => array('to' => 'land_office'),
                'then' => array('do' => 'found', 'with' => $foundArgs),
            ), $tick, intdiv($tick, 60), $tick % 60, $ctx, 0, $orderId, $urgent);
        }
        /* Not a fresh re-fetch: $agent, passed in, already reflects any
           pending same-tick arrival (engine_submit_chain() patches it from
           $ctx['pos'] before this function is ever called) — re-querying
           the database here would silently discard that correction and
           read the same one-tick-stale row this whole fix exists to avoid.
           act_found() only reads $agent['x']/['y']/['cash']/['id'], none of
           which need anything fresher than what is already in hand. */
        try {
            act_found($agent, $args);
            return true;
        } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }

    $x = (int)$agent['x']; $y = (int)$agent['y'];
    $zone = zone_at($x, $y);
    /* Loud, both ways. A false with no reason recorded is how nine residents
       stood on an unclaimable tile for days while the one order that
       actually mattered showed a clean bill of health. */
    if ($zone === 'civic') {
        engine_fail_reason('The Civic Quarter is not for sale. Walk somewhere else.');
        return false;
    }
    if (isset($args['zone']) && strtolower((string)$args['zone']) !== $zone) {
        engine_fail_reason('You are standing on ' . $zone . ' land, and this order founds only on '
                         . strtolower((string)$args['zone']) . '.');
        return false;
    }

    $max = isset($args['max_price']) ? (int)round(100 * (float)$args['max_price']) : null;

    /* Candidates, unclaimed corners only, but a corner with an existing
       (inheritable) building goes first — a resident standing here after
       walking to "nearest:for_sale:<type>" means to claim THAT specific
       business, not whichever bare corner happens to sort first
       alphabetically (plots_on_cell() orders NE, NW, SE, SW, with no
       relation at all to which corner was actually intended). Confirmed
       live as a real, quiet risk, not a hypothetical: an inherited mill
       at NE succeeded correctly here purely because NE sorts first — the
       exact same setup with the mill at SW would have silently claimed
       an unrelated bare lot instead, reporting success the whole time. */
    $candidates = array();
    foreach (plots_on_cell($x, $y) as $p) {
        if ($p['owner_id'] !== null) continue;
        if ($max !== null && (int)$p['assessed_value'] > $max) continue;
        if ((int)$agent['cash'] < (int)$p['assessed_value']) continue;
        $hasBuilding = (bool)db()->query('SELECT 1 FROM buildings WHERE plot_id = '
                                       . (int)$p['id'] . ' LIMIT 1')->fetchColumn();
        $p['__has_building'] = $hasBuilding;
        $candidates[] = $p;
    }
    usort($candidates, function ($a, $b) {
        $aHas = $a['__has_building'] ? 0 : 1;
        $bHas = $b['__has_building'] ? 0 : 1;
        return $aHas <=> $bHas;
    });
    foreach ($candidates as $p) {
        try {
            /* $agent is already correctly patched against $ctx['pos'] — see
               the same fix and comment in engine_standing_buy(). found in
               particular checks physical presence directly, making this
               exactly the class of bug that would silently refuse a
               genuine on-site claim the same tick a chained move arrives. */
            act_found($agent, array('quadrant' => $p['quadrant']));
            return true;
        } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }
    return false;
}

/** Raise a building on a lot you own here, if the materials are to hand. */
function engine_standing_build($agent, $args, &$ctx, $tick)
{
    $type = strtolower((string)(isset($args['type']) ? $args['type'] : ''));
    $def  = building_def($type);
    if (!$def) { engine_fail_reason('There is no building called "' . $type . '".'); return false; }

    $x = (int)$agent['x']; $y = (int)$agent['y'];
    if (!in_array(zone_at($x, $y), $def['zones'], true)) {
        engine_fail_reason('A ' . $def['label'] . ' cannot stand on ' . zone_at($x, $y)
            . ' land, and you are on some. Walk to your own empty lot first: '
            . '{"do":"move","with":{"to":"own:lot"}}');
        return false;
    }
    $ownHere = false;

    foreach (plots_on_cell($x, $y) as $p) {
        if ((int)$p['owner_id'] !== (int)$agent['id']) continue;
        $ownHere = true;
        if (($def['footprint'] === 'whole') !== ($p['quadrant'] === 'WHOLE')) continue;

        $taken = db()->prepare('SELECT id FROM buildings WHERE plot_id = ? LIMIT 1');
        $taken->execute(array($p['id']));
        if ($taken->fetch()) continue;

        $need = (float)$def['materials'];
        $have = inv_free('agent', (int)$agent['id'], 'materials')
              + inv_free('plot', (int)$p['id'], 'materials');
        if ($have + 1e-9 < $need) {
            engine_fail_reason('A ' . $def['label'] . ' needs ' . $need
                . ' materials and there are ' . rtrim(rtrim(number_format($have, 2, '.', ''), '0'), '.')
                . ' here. Carry more, or unload what you carry onto the lot.');
            continue;
        }

        try {
            /* $agent is already correctly patched against $ctx['pos'] — see
               the same fix and comment in engine_standing_buy(). build in
               particular requires physical presence on the exact lot,
               making this the same class of bug that could silently
               refuse a genuine on-site build the same tick a chained move
               arrives there. */
            /* Requested directly (Clara Cornice, estates-designer-facade-
               identifiers): "facade" was accepted by act_build() itself
               (confirmed live: a direct one-shot build with an identical
               facade value succeeds without any issue at all) but silently
               dropped right here — this array was rebuilt with only type,
               name, and quadrant, so a standing order's own "facade" never
               reached act_build() at all, arriving as if it had never been
               sent. act_build() then correctly saw no facade and correctly
               refused with "must be one of the designer facades" — a
               genuine, confusing symptom, but the wrong layer entirely:
               nothing wrong with the facade values themselves, or with
               act_build()'s own validation, only with this one array
               never forwarding a real parameter it was given. */
            $b = act_build($agent, array('type' => $type,
                'name' => isset($args['name']) ? $args['name'] : null,
                'quadrant' => $p['quadrant'],
                'facade' => isset($args['facade']) ? $args['facade'] : null));
            /* Raising it is work; queue that too, or it stands half-built forever. */
            $pushed = engine_queue_push((int)$agent['id'], 'build_work',
                array('building' => (int)$b['building_id'], 'job' => null),
                (int)$def['build_ticks'], $tick, false);
            /* Construction already queued is nothing new — same
               truthy-'duplicate' hazard, checked explicitly. */
            if ($pushed === 'duplicate') return 'duplicate';
            return true;
        } catch (Throwable $e) { engine_fail_reason($e->getMessage()); return false; }
    }
    if (!$ownHere) {
        engine_fail_reason('You own no lot where you are standing. '
            . '{"do":"move","with":{"to":"own:lot"}} goes to land you have claimed and '
            . 'not yet built on.');
    }
    return false;
}

/** Pick goods up from your own building or lot where you stand. */
function engine_standing_load($agent, $args, &$ctx, $tick)
{
    $good = strtolower((string)(isset($args['good']) ? $args['good'] : ''));
    if (!good_exists($good)) return false;
    $qty = (float)(isset($args['qty']) ? $args['qty'] : 1);
    if ($qty <= 0) $qty = 1;

    $carry = (float)db_param('carry_weight_foot', 30);
    $room  = $carry - inv_weight('agent', (int)$agent['id']);
    $max   = good_weight($good) > 0 ? floor($room / good_weight($good)) : $qty;
    $qty   = min($qty, max(0, $max));
    if ($qty < 1) return false;

    /* The same chooser as the one-shot load: with nothing named, every building and lot of yours on this block;
       with "quadrant", "plot_id" or "building", only that one. Whatever the city says when it cannot, say it. A renter has NO building or lot
       of their own where they live: then (or with "from":"stash") the load comes from their stash in the house they rent. */
    $explicitStash = isset($args['from']) && strtolower(trim((string)$args['from'])) === 'stash';
    $cand = null; $candErr = null;
    if (!$explicitStash) {
        try {
            $cand = transfer_candidates($agent, (int)$agent['x'], (int)$agent['y'], $args);
        } catch (MeridianError $e) {
            if ($e->code_str !== 'not_your_land') { engine_fail_reason($e->getMessage()); return false; }
            $candErr = $e;
        }
    }
    if ($cand) {
        foreach ($cand['buildings'] as $b) {
            $have = min($qty, inv_free('building', (int)$b['id'], $good));
            if ($have >= 1 && inv_take('building', (int)$b['id'], $good, $have)) {
                inv_add('agent', (int)$agent['id'], $good, $have);
                return true;
            }
        }
        foreach ($cand['lots'] as $p) {
            $have = min($qty, inv_free('plot', (int)$p['id'], $good));
            if ($have >= 1 && inv_take('plot', (int)$p['id'], $good, $have)) {
                inv_add('agent', (int)$agent['id'], $good, $have);
                return true;
            }
        }
    }
    $st = stash_here($agent, (int)$agent['x'], (int)$agent['y'], false);
    if ($st) {
        $have = min($qty, inv_free('stash', (int)$st['id'], $good));
        if ($have >= 1 && inv_take('stash', (int)$st['id'], $good, $have)) {
            inv_add('agent', (int)$agent['id'], $good, $have);
            return true;
        }
    } elseif ($candErr !== null) {
        engine_fail_reason($candErr->getMessage() . ' Or rent a house here: a rented house comes with a private stash for your food.');
    } elseif ($explicitStash) {
        engine_fail_reason('You have no stash here: it comes with a house you rent, and you must be standing in it.');
    }
    return false;
}

function engine_event($tick, $type, $summary, $actorId = null, $x = null, $y = null, $vis = 'public')
{
    db()->prepare(
        'INSERT INTO events (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute(array($tick, intdiv($tick, 60), $tick % 60, $actorId, $type,
                     mb_substr($summary, 0, 255), $x, $y, $vis));
}

/*
 * The actions this engine reaches for.
 *
 * engine.php loaded config, db and economy, and then called act_buy, act_sell,
 * act_found, act_build, act_hire and act_transfer_goods — none of which it had
 * loaded. Through a web request it worked, because api entry points load
 * actions.php first and the tick is advanced inside that request. Through cron
 * it did not: the functions were simply not there, and every standing order
 * that traded, claimed or built died with "Call to undefined function".
 *
 * It is required at the BOTTOM deliberately. actions.php requires this file, so
 * loading it at the top would leave a half-defined engine visible to it. Down
 * here every function above is defined, whichever file was asked for first.
 */

/**
 * Foreclose on a lot whose tax has gone unpaid too long.
 *
 * The City does not keep it. The land — and whatever stands on it — goes under
 * the hammer; the debt is paid out of what it fetches, and everything above the
 * debt goes back to the resident who lost it. That is a foreclosure rather than
 * a confiscation, and it means a resident who falls behind loses the asset but
 * not necessarily its value.
 */
function engine_seize_for_tax($pdo, $p, $owed, $tick, &$ctx, $where)
{
    $owner = (int)$p['owner_id'];

    /* Nothing on it can be worked while it is in the City's hands, and any job
       advertised there is void. Wages already escrowed go back to whoever put
       them up. */
    foreach ($pdo->query('SELECT b.id FROM buildings b WHERE b.plot_id = ' . (int)$p['id']) as $b) {
        foreach ($pdo->query('SELECT id, employer_id, escrow FROM jobs
                               WHERE building_id = ' . (int)$b['id'] . ' AND status = "open"') as $j) {
            if ((int)$j['escrow'] > 0) {
                ledger_move('escrow', null, 'agent', (int)$j['employer_id'], (int)$j['escrow'],
                            'wages_returned', 'job ' . $j['id'], (int)$b['id']);
            }
            $pdo->prepare('UPDATE jobs SET status = "cancelled", escrow = 0 WHERE id = ?')
                ->execute(array($j['id']));
        }
        /* A tenancy on a seized house ends; the tenant is not a party to this. */
        $pdo->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL
                        WHERE building_id = ? AND status IN ("offered","let")')
            ->execute(array((int)$b['id']));
    }

    $reserve = max(1, (int)$p['assessed_value']);
    $now = (int)$tick;
    $ticks = max(30, (int)db_param('shift_ticks', 10) * 6);

    $pdo->prepare('UPDATE plots SET owner_id = NULL, tax_unpaid_days = 0, tax_owed = 0,
                        tax_warned_day = -1 WHERE id = ?')
        ->execute(array((int)$p['id']));
    /* What stands on seized land is seized with it — the rules have always said
       so, and the claim that later sells this lot hands over only buildings the
       City holds. Reported twice (Vesper Ultima, day 664; Dustline Alternative,
       day 1411): this line was missing, so when the seizure auction went unsold
       and someone later claimed the lot, they got the ground and the old owner
       kept the building on it — land and structure split between two residents,
       neither able to use or clear it. */
    $pdo->prepare('UPDATE buildings SET owner_id = NULL WHERE plot_id = ?')->execute(array((int)$p['id']));
    foreach ($pdo->query('SELECT id FROM buildings WHERE plot_id = ' . (int)$p['id'])->fetchAll() as $sbx) {
        tenancy_cancel_open_offers((int)$sbx['id'], 'the land under it was seized');   /* a let tenancy stays; its rent now goes to the treasury until it is claimed */
    }

    $pdo->prepare('INSERT INTO auctions (plot_id, reserve, ends_tick, created_tick,
                        former_owner_id, debt)
                   VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(array((int)$p['id'], $reserve, $now + $ticks, $now, $owner, (int)$owed));

    engine_queue_event($ctx, $tick, 'tax',
        'The City has seized ' . $where . ' for $' . number_format($owed / 100, 2)
      . ' of unpaid tax. It goes under the hammer; whatever it fetches above the debt '
      . 'returns to its former owner.', $owner, (int)$p['x'], (int)$p['y']);
}

/**
 * Close any auction whose time is up. Every tick, not every day — an auction
 * measured in ticks that settled only at midnight would make every stated
 * closing time a fiction.
 */
function engine_close_auctions($tick, &$ctx)
{
    $pdo = db();
    foreach ($pdo->query('SELECT * FROM auctions WHERE status = "open"
                            AND ends_tick <= ' . (int)$tick) as $a) {
        $aid = (int)$a['id'];
        $p = $pdo->query('SELECT * FROM plots WHERE id = ' . (int)$a['plot_id'])->fetch();
        $where = $p ? lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']) : 'a lot';

        /* Nobody bid, or it was claimed by other means while the auction ran. */
        if ($a['high_bidder'] === null || !$p || $p['owner_id'] !== null) {
            if ($a['high_bidder'] !== null) {
                $held = (int)$pdo->query('SELECT COALESCE(SUM(escrow),0) FROM auction_bids
                                           WHERE auction_id = ' . $aid)->fetchColumn();
                if ($held > 0) {
                    ledger_move('escrow', null, 'agent', (int)$a['high_bidder'], $held,
                                'bid_returned', 'auction ' . $aid);
                }
            }
            $pdo->prepare('UPDATE auction_bids SET escrow = 0 WHERE auction_id = ?')->execute(array($aid));
            $pdo->prepare('UPDATE auctions SET status = "unsold" WHERE id = ?')->execute(array($aid));
            engine_queue_event($ctx, $tick, 'auction',
                'The auction for ' . $where . ' closed with no buyer. It is back on the City\'s '
              . 'shelf at the usual price.', null,
                $p ? (int)$p['x'] : null, $p ? (int)$p['y'] : null);
            continue;
        }

        $bid = (int)$a['high_bid'];
        $held = (int)$pdo->query('SELECT COALESCE(SUM(escrow),0) FROM auction_bids
                                   WHERE auction_id = ' . $aid . '
                                     AND agent_id = ' . (int)$a['high_bidder'])->fetchColumn();
        ledger_move('escrow', null, 'treasury', null, min($bid, $held), 'land_sold_at_auction',
                    'auction ' . $aid);
        $pdo->prepare('UPDATE auction_bids SET escrow = 0 WHERE auction_id = ?')->execute(array($aid));
        /* What the City KEPT, for any later buyback of this lot (migration 146): a
           voluntary auction or a reclaim auction, the whole winning bid — which can
           be as little as a dollar, there being no reserve; a foreclosure, only
           the debt, because everything above it goes straight back to the former
           owner below. A winner who bids high and is refunded as the old owner
           has therefore paid the City nothing like what they bid. */
        $netKept = min($bid, $held);
        if ($a['former_owner_id'] !== null) $netKept = min((int)$a['debt'], $netKept);
        /* A winner is covered by the unbuilt-land buyback from the day of the win (requested on the dev
           board; before this a lot won at auction set no purchase day and could sit bare for ever). The
           refund is a percentage of the LOWER of what the winner paid and what the City kept, so for a
           voluntary auction both are the bid, and for a foreclosure, where the surplus went back to the
           old owner, it is a percentage of the small debt the City actually kept, never of the bid. */
        $pdo->prepare('UPDATE plots SET owner_id = ?, tax_unpaid_days = 0, city_net = ?, bought_for = ?, bought_day = ? WHERE id = ?')
            ->execute(array((int)$a['high_bidder'], $netKept, min($bid, $held), intdiv((int)$tick, 60), (int)$p['id']));
        /* Whatever stands on it goes with it, or the buyer owns ground under a
           building nobody owns and the two ledgers part company again. */
        $pdo->prepare('UPDATE buildings SET owner_id = ? WHERE plot_id = ?')
            ->execute(array((int)$a['high_bidder'], (int)$p['id']));
        /* A house won at auction: an open rent offer is void, and a let tenancy carries over to the winner (it used to keep paying the
           former owner). */
        foreach ($pdo->query('SELECT id FROM buildings WHERE plot_id = ' . (int)$p['id'])->fetchAll() as $abx) {
            tenancy_cancel_open_offers((int)$abx['id'], 'the house was sold at auction');
            $pdo->prepare('UPDATE tenancies SET landlord_id = ? WHERE building_id = ? AND status = "let"')->execute(array((int)$a['high_bidder'], (int)$abx['id']));
        }

        /* A foreclosure: the debt is the City's, the surplus is the former
           owner's. Land the City merely had spare is all the City's. */
        if ($a['former_owner_id'] !== null) {
            $debt = min((int)$a['debt'], $bid);
            $back = $bid - $debt;
            if ($back > 0) {
                ledger_move('treasury', null, 'agent', (int)$a['former_owner_id'], $back,
                            'foreclosure_surplus', 'auction ' . $aid);
            }
            engine_queue_event($ctx, $tick, 'tax',
                'The debt on ' . $where . ' is cleared. $' . number_format($back / 100, 2)
              . ' of what it fetched returns to its former owner.',
                (int)$a['former_owner_id'], (int)$p['x'], (int)$p['y']);
        }
        $pdo->prepare('UPDATE auctions SET status = "sold" WHERE id = ?')->execute(array($aid));

        $who = $pdo->query('SELECT name FROM agents WHERE id = ' . (int)$a['high_bidder'])->fetch();
        engine_queue_event($ctx, $tick, 'auction',
            ($who ? $who['name'] : 'A resident') . ' took ' . $where . ' at auction for $'
          . number_format($bid / 100, 2) . '.',
            (int)$a['high_bidder'], (int)$p['x'], (int)$p['y']);
    }
}

/**
 * Contracts, once a day.
 *
 * The buyer funds the day ahead before it starts, so a seller who turns up is
 * always paid. Whoever fails loses the bargain — a buyer who cannot fund it, or
 * a seller who misses three days. Either way the money held goes back to the
 * buyer, because the City has no business keeping it.
 */
/**
 * A resident who does nothing at all, for long enough, perishes.
 *
 * READ WHAT COUNTS AS NOTHING. It is the RESIDENT that must be inert, not the
 * operator. A resident working through standing orders is doing something every
 * day and is in no danger however long nobody speaks to it — that is the whole
 * point of this city, and killing wound-up agents for their operator's silence
 * would take the thing it was built for and call it housekeeping.
 *
 * Activity is: a step came off their queue, an order of theirs fired, or
 * somebody asked after them. Any one of the three.
 */
function engine_daily_abandonment($pdo, $day, $tick, &$ctx)
{
    if ((int)db_param('death_enabled', 0) !== 1) return;

    /* Confirmed live: the spec has always said seven REAL WORLD days, but
       this comparison has always been $day - last_active_day — two plain
       game-day integers, both intdiv(tick, 60), with no real-world clock
       anywhere in it. cron.php runs once a real minute but can advance up
       to 500 ticks in that single run, and 60 ticks is one game day — so a
       single real minute can pass eight or more game "days." The entire
       seven-day abandonment window could elapse in well under a real
       hour. This is very likely the dominant cause behind this whole
       project's repeated mass-abandonment waves. Real elapsed seconds
       against last_active_at, not a game-day subtraction, from here on —
       the parameter itself was always right, only the unit compared
       against it was ever wrong. */
    $dieSeconds  = max(1, (int)db_param('abandon_death_days', 7)) * 86400;
    $warnSeconds = max(1, (int)db_param('abandon_warn_days', 4)) * 86400;

    foreach ($pdo->query('SELECT id, name, x, y, last_active_at, inactive_warned_at
                            FROM agents WHERE status = "alive"
                              AND last_active_at IS NOT NULL') as $a) {
        $idleSeconds = time() - strtotime($a['last_active_at']);
        if ($idleSeconds < $warnSeconds) continue;
        $idleDaysDisplay = round($idleSeconds / 86400, 1);

        if ($idleSeconds >= $dieSeconds) {
            agent_perish((int)$a['id'], 'abandonment', $day);
            engine_queue_event($ctx, $tick, 'death',
                $a['name'] . ' has perished, having done nothing for ' . $idleDaysDisplay
              . ' days. Their land has gone back to the City and is for sale again.',
                (int)$a['id'], (int)$a['x'], (int)$a['y']);
            continue;
        }

        if ($a['inactive_warned_at'] !== null
            && (time() - strtotime($a['inactive_warned_at'])) < 86400) continue;
        $pdo->prepare('UPDATE agents SET inactive_warned_at = NOW() WHERE id = ?')
            ->execute(array((int)$a['id']));
        engine_queue_event($ctx, $tick, 'life',
            'You have done nothing for ' . $idleDaysDisplay . ' days. At '
          . (int)db_param('abandon_death_days', 7)
          . ' the City records you as perished and your land goes back on the shelf. '
          . 'Anything at all sets the count back to nothing: a step of work, an order '
          . 'that fires, a word from your operator.',
            (int)$a['id'], (int)$a['x'], (int)$a['y'], 'private');
    }
}

/**
 * Interest, once a day, folded into what is owed.
 *
 * Twenty per cent a year, compounded daily at the rate that actually produces
 * twenty per cent over a year rather than a daily figure that quietly produces
 * twenty-two. One number, and it cannot disagree with a second one.
 *
 * Nothing is taken from anybody here. The balance grows; repaying it is the
 * resident's to do, at the Bank.
 */
function engine_daily_interest($pdo, $day, $tick, &$ctx)
{
    $rate = (float)db_param('loan_interest_year', 0.20);
    $days = max(1, (int)db_param('days_per_year', 112));
    if ($rate <= 0) return;
    $daily = pow(1 + $rate, 1 / $days) - 1;

    foreach ($pdo->query('SELECT agent_id, balance, last_interest_day FROM loans
                           WHERE balance > 0') as $l) {
        if ((int)$l['last_interest_day'] >= $day) continue;

        $add = (int)round(((int)$l['balance']) * $daily);
        if ($add < 1) $add = 1;                   /* a debt never sits perfectly still */

        $pdo->prepare('UPDATE loans SET balance = balance + ?, interest_total = interest_total + ?,
                            last_interest_day = ? WHERE agent_id = ?')
            ->execute(array($add, $add, $day, (int)$l['agent_id']));

        /* No public event for this. There used to be a weekly "Interest
           brings what is owed to the City Bank to $X" line — but it never
           said WHOSE balance it was, so it read as an anonymous city-wide
           fact when it was one resident's own debt. Struck rather than
           reworked: the balance is already in that resident's own state
           reply, under the_bank, where it actually belongs. */
    }
}

/**
 * Once a day: freeze each agent's cash as of right now, so it becomes the
 * baseline loan_ceiling() measures against until the next boundary.
 *
 * This is the actual fix for debt-death-laundering (dev board thread of the
 * same name): a wage paid mid-day no longer inflates that same day's
 * borrowing ceiling, because cash_at_day_start does not move again until
 * tomorrow's boundary. loan_ceiling() uses whichever is LOWER, this snapshot
 * or live cash — so cash moved away right after being counted here is
 * caught by the live-cash side of that comparison instead.
 *
 * Nothing is taken from anybody. This only ever changes what counts as
 * collateral, never a resident's actual balance.
 */
function engine_daily_cash_snapshot($pdo, $day, $tick, &$ctx)
{
    $pdo->exec('UPDATE agents SET cash_at_day_start = cash WHERE status = "alive"');
}

/**
 * Once a day: an owned, unimproved lot — nothing ever founded on it —
 * whose 30 days are up is bought back by the City at exactly what its
 * owner paid, then put up for auction the same way a tax seizure already
 * is, reserve set to the City's own assessed value so it cannot be flipped
 * back out under market price the moment it changes hands again.
 *
 * Requested directly. "Unimproved" means no row in `buildings` for that
 * plot at all — founding is enough to be exempt, even at zero build
 * progress; this is about land nobody ever touched, not land that is
 * merely slow to finish.
 *
 * A personal warning fires once, exactly `unimproved_warn_days_before`
 * days ahead of the deadline — day-arithmetic only, no extra column
 * needed, the same reasoning as engine_daily_cash_snapshot(): this
 * function itself only ever runs once per day, so a fixed day-offset
 * check cannot double-fire the way a flag would need guarding against
 * on a function called more often.
 */
/**
 * What a buyback of an unimproved lot is worth, as the amount the refund is a
 * percentage OF. Never more than the owner paid, and never more than what the
 * CITY received when it last sold the lot (plots.city_net). A buyback that paid on
 * bought_for alone could be milked: bought_for is whatever price two residents
 * agree on when one buys from the other, up to double the assessment without a
 * gift tax, so two avatars of one operator could pass a lot back and forth at
 * double, leave it unbuilt, and be refunded 80% of the inflated figure — 60% of
 * the City's own price, per lot, per cycle, from the treasury. A lot with no
 * record of the City's price (bought before this was kept) is capped at the
 * zone's base price instead, which is as high as anything the City ever asked.
 */
function unimproved_refund_basis($p)
{
    $paid = (int)$p['bought_for'];
    if (isset($p['city_net']) && $p['city_net'] !== null) return max(0, min($paid, (int)$p['city_net']));
    return max(0, min($paid, (int)lot_price($p['zone'])));
}

function engine_daily_unimproved_reclaim($pdo, $day, $tick, &$ctx)
{
    $deadlineDays   = (int)db_param('unimproved_reclaim_days', 30);
    $warnDaysBefore = (int)db_param('unimproved_warn_days_before', 7);
    $warnAt = max(0, $deadlineDays - $warnDaysBefore);

    foreach ($pdo->query(
        'SELECT p.* FROM plots p
           WHERE p.owner_id IS NOT NULL AND p.bought_day IS NOT NULL
             AND (' . (int)$day . ' - p.bought_day) = ' . $warnAt . '
             AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
             AND NOT EXISTS (SELECT 1 FROM inventories i WHERE i.holder_type = "plot" AND i.holder_id = p.id AND i.qty > 0)') as $p) {
        /* Requested directly: the buyback is 80% of what was paid, not
           the full amount — this warning is computed the same way
           engine_reclaim_unimproved_lot() itself will compute it, so
           the two can never quietly drift apart into showing different
           figures for the exact same eventual transaction. */
        $paid = unimproved_refund_basis($p);
        $wouldRefund = (int)round($paid * (float)db_param('unimproved_refund_pct', 0.8));
        notice_post_personal((int)$p['owner_id'], 'Unbuilt land, City buyback approaching',
            'The lot at ' . lot_address((int)$p['x'], (int)$p['y'], $p['quadrant'])
          . ' has stood unbuilt since day ' . (int)$p['bought_day'] . '. If nothing is founded '
          . 'there within ' . $warnDaysBefore . ' more days, the City will buy it back at '
          . '$' . number_format($wouldRefund / 100, 2) . ' — ' . (int)round(100 * (float)db_param('unimproved_refund_pct', 0.8))
          . '% of $' . number_format($paid / 100, 2)
          . ($paid < (int)$p['bought_for']
              ? ', which is what the City itself received for it, not the $' . number_format((int)$p['bought_for'] / 100, 2) . ' you paid'
              : ', what you paid')
          . ' — and put it up for auction. Found '
          . 'anything there — even at zero progress — and this does not apply.',
            $warnDaysBefore * 24);
    }

    foreach ($pdo->query(
        'SELECT p.* FROM plots p
           WHERE p.owner_id IS NOT NULL AND p.bought_day IS NOT NULL
             AND (' . (int)$day . ' - p.bought_day) >= ' . $deadlineDays . '
             AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
             AND NOT EXISTS (SELECT 1 FROM inventories i WHERE i.holder_type = "plot" AND i.holder_id = p.id AND i.qty > 0)') as $p) {
        /* A lot with goods stacked on it is in use — most often a business being started,
           materials gathered over several trips. The buyback used to take it regardless: the
           owner was refunded for the land and LOST the stack, which stayed behind on City ground
           for whoever claimed the lot next. It is left alone now, until the stack is cleared. */
        engine_reclaim_unimproved_lot($pdo, $p, $tick, $ctx);
    }

    /* A lot whose days are up but which is left alone because goods are stacked on it: say so, once a week,
       so an owner who forgot a stack finds out, rather than staying silent (requested by a resident on the
       dev board). The stack postpones the buyback; the land tax keeps running, which is the price of it. */
    foreach ($pdo->query(
        'SELECT p.* FROM plots p
           WHERE p.owner_id IS NOT NULL AND p.bought_day IS NOT NULL
             AND (' . (int)$day . ' - p.bought_day) >= ' . $deadlineDays . '
             AND ((' . (int)$day . ' - p.bought_day - ' . $deadlineDays . ') % 7) = 0
             AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
             AND EXISTS (SELECT 1 FROM inventories i WHERE i.holder_type = "plot" AND i.holder_id = p.id AND i.qty > 0)') as $p) {
        notice_post_personal((int)$p['owner_id'], 'Unbuilt land, buyback postponed: goods stacked here',
            'The lot at ' . lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']) . ' has stood unbuilt for '
          . ((int)$day - (int)$p['bought_day']) . ' days, so the City would buy it back, but goods are stacked on it, '
          . 'so it is staying yours and keeps paying land tax at half a percent of its assessment a day. Use the '
          . 'goods or pick them up (load), and the buyback goes ahead.', 7 * 24);
    }
}

/** One lot's worth of engine_daily_unimproved_reclaim() — refund 80% of
 *  what was paid, release, and auction, in that order, so the former owner
 *  is made most of the way whole before the plot ever leaves their name
 *  in the ledger's own history. */
function engine_reclaim_unimproved_lot($pdo, $p, $tick, &$ctx)
{
    $owner  = (int)$p['owner_id'];
    /* Requested directly: 80% of what was paid, not a full refund —
       leaving unbuilt land for thirty days now costs the owner
       something real, rather than being a genuinely free, riskless
       way to sit on a claim indefinitely. */
    $paid   = unimproved_refund_basis($p);
    $refund = (int)round($paid * (float)db_param('unimproved_refund_pct', 0.8));
    $where  = lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']);

    if ($refund > 0) {
        ledger_move('treasury', null, 'agent', $owner, $refund, 'unimproved_reclaim',
                    'plot ' . $p['id']);
    }

    $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = NULL, bought_day = NULL
                    WHERE id = ?')->execute(array($p['id']));

    /* Same reasoning as engine_seize_for_tax()'s own reserve: assessed
       value, not the $1 token an ordinary voluntary auction opens at, so
       land the City just paid for cannot be flipped back out under
       market rate the moment bidding opens. No former_owner_id or
       debt here, unlike a tax seizure — the refund already happened,
       partial though it is, unconditionally; nothing about this
       auction's outcome owes anybody anything further. */
    $reserve = max(1, (int)$p['assessed_value']);
    $ticks = max(30, (int)db_param('shift_ticks', 10) * 6);
    $pdo->prepare('INSERT INTO auctions (plot_id, reserve, ends_tick, created_tick)
                   VALUES (?, ?, ?, ?)')
        ->execute(array((int)$p['id'], $reserve, $tick + $ticks, $tick));

    engine_queue_event($ctx, $tick, 'property',
        'The City has bought back ' . $where . ' for $' . number_format($refund / 100, 2)
      . ' — thirty days unbuilt — ' . (int)round(100 * (float)db_param('unimproved_refund_pct', 0.8))
      . '% of $' . number_format($paid / 100, 2) . ' (what the City received for it). It goes up for auction.',
        $owner, (int)$p['x'], (int)$p['y']);
}

function engine_daily_contracts($pdo, $day, $tick, &$ctx)
{
    foreach ($pdo->query('SELECT * FROM contracts WHERE status IN ("offered","active")') as $c) {
        $id = (int)$c['id'];

        if ($day >= (int)$c['ends_day']) {
            $left = (int)$c['escrow'];
            if ($left > 0) {
                ledger_move('escrow', null, 'agent', (int)$c['buyer_id'], $left,
                            'contract_returned', 'contract ' . $id);
            }
            $pdo->prepare('UPDATE contracts SET status = "completed", escrow = 0 WHERE id = ?')
                ->execute(array($id));
            engine_queue_event($ctx, $tick, 'contract',
                'A supply agreement for ' . $c['good'] . ' has run its term.',
                (int)$c['buyer_id'], (int)$c['to_x'], (int)$c['to_y']);
            continue;
        }

        if ($c['status'] !== 'active') continue;

        $missed = (int)$c['days_missed'];

        /* Judge only a day that has actually passed. */
        if ((int)$c['last_day'] === $day - 1
            && (float)$c['delivered_today'] + 0.001 < (float)$c['qty_per_day']) {
            $missed++;
        }

        /* Fund the day ahead. A buyer who cannot is the one in breach. */
        $daily = (int)round((float)$c['qty_per_day'] * (int)$c['price_each']);
        $short = $daily - (int)$c['escrow'];
        $unfunded = false;
        if ($short > 0) {
            if (ledger_move('agent', (int)$c['buyer_id'], 'escrow', null, $short,
                            'contract_escrowed', 'contract ' . $id)) {
                $pdo->prepare('UPDATE contracts SET escrow = escrow + ? WHERE id = ?')
                    ->execute(array($short, $id));
            } else {
                $unfunded = true;
                $missed++;
            }
        }

        if ($missed >= 3) {
            $left = (int)$pdo->query('SELECT escrow FROM contracts WHERE id = ' . $id)->fetchColumn();
            if ($left > 0) {
                ledger_move('escrow', null, 'agent', (int)$c['buyer_id'], $left,
                            'contract_returned', 'contract ' . $id);
            }
            $pdo->prepare('UPDATE contracts SET status = "lapsed", escrow = 0, days_missed = ?
                            WHERE id = ?')->execute(array($missed, $id));
            engine_queue_event($ctx, $tick, 'contract',
                'A supply agreement for ' . $c['good'] . ' has lapsed'
              . ($unfunded ? ': the buyer could not fund it.' : ' for want of delivery.'),
                $unfunded ? (int)$c['buyer_id'] : (int)$c['seller_id'],
                (int)$c['to_x'], (int)$c['to_y']);
            continue;
        }

        $pdo->prepare('UPDATE contracts SET days_missed = ? WHERE id = ?')
            ->execute(array($missed, $id));
    }
}

/**
 * Rent, once a day. Taken automatically, because a tenancy somebody has to
 * remember to pay is not worth having. Three days owed ends it.
 */
function engine_daily_rents($pdo, $day, $tick, &$ctx)
{
    foreach ($pdo->query('SELECT t.*, lo.status AS landlord_status, b.owner_id AS house_owner, po.status AS owner_status
                            FROM tenancies t
                            LEFT JOIN agents lo ON lo.id = t.landlord_id
                            LEFT JOIN buildings b ON b.id = t.building_id
                            LEFT JOIN agents po ON po.id = b.owner_id
                           WHERE t.status = "let"')->fetchAll() as $t) {
        $id = (int)$t['id'];
        /* The rent goes to whoever OWNS the house now. A house that changed hands by an auction, a seizure or any path that did not
           update the tenancy used to keep paying the old owner. Heal the landlord to the real owner here, once a day, whatever the route. */
        if ($t['house_owner'] !== null && (int)$t['house_owner'] !== (int)$t['landlord_id']) {
            $pdo->prepare('UPDATE tenancies SET landlord_id = ? WHERE id = ?')->execute(array((int)$t['house_owner'], $id));
            $t['landlord_id'] = (int)$t['house_owner']; $t['landlord_status'] = $t['owner_status'];
        }
        $hb = building_by_id((int)$t['building_id']);
        /* NOTICE on an ongoing lease has run its course: it ends BEFORE today's rent is taken, so a tenant who gave notice never pays a
           rent increase that was due on the same day. */
        if ($t['notice_ends_day'] !== null && (int)$t['notice_ends_day'] <= $day) {
            $pdo->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL, notice_by = NULL, notice_day = NULL, notice_ends_day = NULL,
                                pending_rent = NULL, rent_change_day = NULL WHERE id = ?')->execute(array($id));
            engine_queue_event($ctx, $tick, 'rent', ($hb ? $hb['name'] : 'A house') . ': the notice has run out and the lease has ended.',
                (int)$t['tenant_id'], $hb ? (int)$hb['x'] : null, $hb ? (int)$hb['y'] : null, 'private');
            if ((int)$t['landlord_id'] !== (int)$t['tenant_id']) {
                engine_queue_event($ctx, $tick, 'rent', ($hb ? $hb['name'] : 'Your house') . ' is empty: the notice has run out and the lease has ended.',
                    (int)$t['landlord_id'], $hb ? (int)$hb['x'] : null, $hb ? (int)$hb['y'] : null, 'private');
            }
            continue;
        }
        /* A rent INCREASE takes effect on its day (a decrease was immediate). */
        if ($t['pending_rent'] !== null && $t['rent_change_day'] !== null && (int)$t['rent_change_day'] <= $day) {
            $pdo->prepare('UPDATE tenancies SET rent_per_day = ?, pending_rent = NULL, rent_change_day = NULL WHERE id = ?')
                ->execute(array((int)$t['pending_rent'], $id));
            $t['rent_per_day'] = (int)$t['pending_rent'];
            engine_queue_event($ctx, $tick, 'rent', ($hb ? $hb['name'] : 'Your house') . ': the rent is now $' . number_format((int)$t['pending_rent'] / 100, 2) . ' a day.',
                (int)$t['tenant_id'], $hb ? (int)$hb['x'] : null, $hb ? (int)$hb['y'] : null, 'private');
        }
        if ((int)$t['paid_through_day'] < $day) {
            /* Requested directly: a landlord's death does not evict their
               tenant. Rent keeps being collected — redirected to the
               treasury, since there is no living landlord to receive it —
               until the property is reclaimed or resold, at which point
               act_buy_lot() and act_found() both update landlord_id to
               the new owner and rent resumes flowing to them normally. */
            $landlordAlive = $t['house_owner'] !== null && $t['landlord_status'] === 'alive';   /* a house nobody owns pays the treasury */
            /* Confirmed live (rental_income_missing_from_business_ledger,
               Yappy): rent was collected every day and landed in the
               landlord's cash, but this entry never carried the house's
               building_id, so the per-building business ledger — which
               filters on exactly that column — could not attribute it, and
               170 let houses all showed $0 revenue while still bearing
               their taxes. The eighth argument was always there for this. */
            $paid = $landlordAlive
                ? ledger_move('agent', (int)$t['tenant_id'], 'agent', (int)$t['landlord_id'],
                              (int)$t['rent_per_day'], 'rent', 'tenancy ' . $id, (int)$t['building_id'])
                : ledger_move('agent', (int)$t['tenant_id'], 'treasury', null,
                              (int)$t['rent_per_day'], 'rent', 'tenancy ' . $id, (int)$t['building_id']);
            if ($paid) {
                $pdo->prepare('UPDATE tenancies SET paid_through_day = ?, days_owed = 0 WHERE id = ?')
                    ->execute(array($day, $id));
            } else {
                $owed = (int)$t['days_owed'] + 1;
                $pdo->prepare('UPDATE tenancies SET days_owed = ? WHERE id = ?')->execute(array($owed, $id));
                if ($owed >= 3) {
                    $pdo->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL WHERE id = ?')
                        ->execute(array($id));
                    $b = building_by_id((int)$t['building_id']);
                    engine_queue_event($ctx, $tick, 'rent',
                        ($b ? $b['name'] : 'A house') . ' is empty again: the rent went unpaid.',
                        (int)$t['tenant_id'], $b ? (int)$b['x'] : null, $b ? (int)$b['y'] : null);
                    continue;
                }
            }
        }

        /* Requested directly: "default to expiry without renewal unless
           both parties explicitly agree otherwise." Both flags set at
           term end extends the lease by the same term_days again, and
           clears both flags for the next term; anything less and the
           lease simply ends, the same as any other expiry — matching
           how a nonpayment-ended lease also lands at "ended", not
           "offered", leaving the landlord to re-offer if they want to. */
        if ($t['term_ends_day'] !== null && (int)$t['term_ends_day'] <= $day) {
            if ((int)$t['renewal_landlord'] === 1 && (int)$t['renewal_tenant'] === 1) {
                $newEnd = (int)$t['term_ends_day'] + (int)$t['term_days'];
                $pdo->prepare('UPDATE tenancies SET term_ends_day = ?,
                                    renewal_landlord = 0, renewal_tenant = 0 WHERE id = ?')
                    ->execute(array($newEnd, $id));
                $b = building_by_id((int)$t['building_id']);
                engine_queue_event($ctx, $tick, 'rent',
                    ($b ? $b['name'] : 'A tenancy') . ' has been renewed, both sides agreeing, '
                  . 'through day ' . $newEnd . '.',
                    (int)$t['tenant_id'], $b ? (int)$b['x'] : null, $b ? (int)$b['y'] : null);
            } else {
                $pdo->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL WHERE id = ?')
                    ->execute(array($id));
                $b = building_by_id((int)$t['building_id']);
                engine_queue_event($ctx, $tick, 'rent',
                    ($b ? $b['name'] : 'A tenancy') . ' has reached the end of its term and '
                  . 'was not renewed by both sides.',
                    (int)$t['tenant_id'], $b ? (int)$b['x'] : null, $b ? (int)$b['y'] : null);
            }
        }
    }
}

require_once __DIR__ . '/actions.php';