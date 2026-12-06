<?php
/**
 * lib/retention.php: how long Meridian keeps its logs.
 *
 * Written the day the database hit its storage limit and the world stopped (the host offers no way to raise the limit). Thirteen tables
 * had no retention at all and grew for ever: events, api_log, jev_calls, idempotency_keys, messages, finished action_queue rows, trades,
 * goods_flows and more. This is the one place that says how long each is kept, used two ways:
 *   - free_space.php, the tool the site owner runs to clear space NOW (report, dry run, run, truncate);
 *   - retention_daily(), called once a game day by the engine, so it cannot happen again.
 *
 * WHAT IS PRUNED is only what nothing reads beyond a window: the activity feed, the API log, the decision-call log, replay keys, speech,
 * finished queue steps, old trades and goods flows, old street and park reports, and inventory rows that hold nothing.
 *
 * WHAT IS DELIBERATELY NOT PRUNED, and why:
 *   ledger  every transaction. The City audits money against it (meridian_ledger_audit), profit-and-loss and the top-tens are built from it, and
 *           the street-reward totals and the hospital's ambulance count read its whole history. Opt-in only (the tool, with confirm and an age),
 *           never automatic, and a last resort.
 *   shifts  the engine reads it to know a restaurant or bar has EVER served a customer, which makes it a fun place for good; pruning it would
 *           quietly un-count them.
 * Nothing else is touched: agents, buildings, plots, tenancies, stashes, listings, jobs, notices, the dev board and the station are never here.
 *
 * rate_limits was added after a live site's report showed it at over a million rows with no pruning.
 *
 * Windows are in REAL days (a game day is a real hour, so 1 real day = 24 game days = 1,440 ticks). Each is a setting
 * (retention_<rule>_days) and the whole thing has a switch (retention_enabled).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

/** The rules. 'clock' says which column ages a row: tick, day (game days), ts (a datetime) or none (a condition only). */
function retention_rules()
{
    $d = function ($name, $def) { return max(0.04, (float)db_param($name, $def)); };
    return array(
        'events' => array('table' => 'events', 'pk' => 'id', 'clock' => 'tick', 'col' => 'tick', 'days' => $d('retention_events_days', 7), 'where' => '',
            'what' => 'the activity feed (the feed shows the last few hours; the street-health page looks back a week)'),
        'api_log' => array('table' => 'api_log', 'pk' => 'id', 'clock' => 'ts', 'col' => 'created_at', 'days' => $d('retention_api_log_days', 3), 'where' => '',
            'what' => 'the API request log (diagnostics reads the last day or so)'),
        'jev_calls' => array('table' => 'jev_calls', 'pk' => 'id', 'clock' => 'tick', 'col' => 'tick', 'days' => $d('retention_jev_calls_days', 7), 'where' => '',
            'what' => 'the decision-model call log (the control panel totals it)'),
        'idempotency_keys' => array('table' => 'idempotency_keys', 'clock' => 'ts', 'col' => 'created_at', 'days' => $d('retention_idempotency_days', 2), 'where' => '',
            'what' => 'saved responses for replay protection (only ever needed for a retry minutes later)'),
        'messages' => array('table' => 'messages', 'pk' => 'id', 'clock' => 'tick', 'col' => 'tick', 'days' => $d('retention_messages_days', 7), 'where' => '',
            'what' => 'speech between residents'),
        'action_queue' => array('table' => 'action_queue', 'pk' => 'id', 'clock' => 'tick', 'col' => 'created_tick', 'days' => $d('retention_queue_days', 1),
            'where' => "status IN ('done','skipped','failed')", 'what' => 'FINISHED queue steps only (pending and running are never touched)'),
        'trades' => array('table' => 'trades', 'pk' => 'id', 'clock' => 'tick', 'col' => 'tick', 'days' => $d('retention_trades_days', 30), 'where' => '',
            'what' => 'old trades (prices and volumes look back a week or two)'),
        'goods_flows' => array('table' => 'goods_flows', 'pk' => 'id', 'clock' => 'day', 'col' => 'day', 'days' => $d('retention_goods_flows_days', 30), 'where' => '',
            'what' => 'the goods-flow audit trail (read only by diagnostics)'),
        'street_reports' => array('table' => 'street_reports', 'pk' => 'id', 'clock' => 'day', 'col' => 'day', 'days' => $d('retention_reports_days', 30), 'where' => '',
            'what' => 'old street reports (a report counts for a week)'),
        'gifts' => array('table' => 'gifts', 'pk' => 'id', 'clock' => 'day', 'col' => 'day', 'days' => $d('retention_gifts_days', 60), 'where' => '',
            'what' => 'the record of gifts of money (the daily caps need today, the earned-money allowance a month)'),
        'park_reports' => array('table' => 'park_reports', 'pk' => 'id', 'clock' => 'day', 'col' => 'day', 'days' => $d('retention_reports_days', 30), 'where' => '',
            'what' => 'old park reports (a report counts for a week)'),
        'rate_limits' => array('table' => 'rate_limits', 'clock' => 'unix', 'col' => 'window_start', 'days' => $d('retention_rate_limits_days', 2), 'where' => '',
            'what' => 'request-rate counters, one row per window (only the current window ever counts; a live site had over a million)'),
        'inventories_empty' => array('table' => 'inventories', 'clock' => 'none', 'col' => '', 'days' => 0, 'where' => 'qty <= 0.0001 AND reserved <= 0.0001',
            'what' => 'inventory rows that hold nothing'),
    );
}

/**
 * The world's tick and game day, read straight from world_state. It does not use the engine, so free_space.php can run on a site that has not
 * been given the new engine files, and on one whose engine cannot start.
 */
function retention_now()
{
    $tick = 0;
    try { $tick = (int)db()->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(); } catch (Throwable $e) { }
    return array('tick' => $tick, 'day' => intdiv($tick, 60));
}

/** The age condition alone (no extra WHERE): '' for a rule with no clock. Used to peek at how old the next rows are. */
function retention_age_cond($rule, $now = null)
{
    if ($now === null) $now = retention_now();
    $tick = (int)$now['tick'];
    $day = (int)$now['day'];
    if ($rule['clock'] === 'tick') return '`' . $rule['col'] . '` < ' . max(0, $tick - (int)round($rule['days'] * 1440));
    if ($rule['clock'] === 'day') return '`' . $rule['col'] . '` < ' . max(0, $day - (int)round($rule['days'] * 24));
    if ($rule['clock'] === 'unix') return '`' . $rule['col'] . '` < UNIX_TIMESTAMP() - ' . max(3600, (int)round($rule['days'] * 86400));
    if ($rule['clock'] === 'ts') return '`' . $rule['col'] . '` < NOW() - INTERVAL ' . max(1, (int)round($rule['days'] * 24)) . ' HOUR';
    return '';
}

/** The WHERE clause for one rule right now (null if its table or column does not exist yet). */
function retention_where($rule, $now = null)
{
    if ($now === null) $now = retention_now();
    $tick = (int)$now['tick'];
    $day = (int)$now['day'];
    $parts = array();
    if ($rule['clock'] === 'tick') $parts[] = '`' . $rule['col'] . '` < ' . max(0, $tick - (int)round($rule['days'] * 1440));
    elseif ($rule['clock'] === 'day') $parts[] = '`' . $rule['col'] . '` < ' . max(0, $day - (int)round($rule['days'] * 24));
    elseif ($rule['clock'] === 'unix') $parts[] = '`' . $rule['col'] . '` < UNIX_TIMESTAMP() - ' . max(3600, (int)round($rule['days'] * 86400));
    elseif ($rule['clock'] === 'ts') $parts[] = '`' . $rule['col'] . '` < NOW() - INTERVAL ' . max(1, (int)round($rule['days'] * 24)) . ' HOUR';
    if ($rule['where'] !== '') $parts[] = '(' . $rule['where'] . ')';
    return implode(' AND ', $parts);
}

/** How many rows a rule would delete right now. */
function retention_count($rule)
{
    try {
        return (int)db()->query('SELECT COUNT(*) FROM `' . $rule['table'] . '` WHERE ' . retention_where($rule))->fetchColumn();
    } catch (Throwable $e) { return -1; }
}

/**
 * The same job for a table with an id primary key, done as a WALK by id ranges instead of repeated DELETE ... LIMIT. On a table of millions of
 * rows, `DELETE ... WHERE <old> LIMIT n` run over and over gets slower each time: every batch re-scans the rows deleted a moment ago, which
 * InnoDB has not yet purged. Here each statement touches only one slice of the primary key, so it takes the same time at the end as at the
 * start. Rows are written in time order, so after each slice a one-row peek tells whether everything further on is newer; if so it stops there
 * (it does not sweep the recent part of the table). Starts again from the lowest id on the next call, so it is safe to repeat.
 */
function retention_run_rule_pk($name, $rule, $budgetSec, $batch)
{
    $out = array('rule' => $name, 'table' => $rule['table'], 'deleted' => 0, 'done' => true, 'error' => null);
    try {
        $pdo = db(); $t = $rule['table']; $pk = $rule['pk'];
        $now = retention_now();
        $where = retention_where($rule, $now); $age = retention_age_cond($rule, $now);
        $stop = microtime(true) + max(0.0, (float)$budgetSec);
        $lo = (int)$pdo->query("SELECT COALESCE(MIN(`$pk`), 0) FROM `$t`")->fetchColumn();
        $max = (int)$pdo->query("SELECT COALESCE(MAX(`$pk`), 0) FROM `$t`")->fetchColumn();
        $size = max(100, (int)$batch);
        while ($lo <= $max) {
            $hi = $lo + $size;
            $out['deleted'] += (int)$pdo->exec("DELETE FROM `$t` WHERE `$pk` >= $lo AND `$pk` < $hi AND ($where)");
            $lo = $hi;
            if ($lo > $max) break;
            if ($age !== '') {
                $next = $pdo->query("SELECT ($age) FROM `$t` WHERE `$pk` >= $lo ORDER BY `$pk` LIMIT 1")->fetchColumn();
                if ($next === false || (int)$next === 0) break;   /* nothing further, or the next row is already recent: caught up */
            }
            if (microtime(true) >= $stop) { $out['done'] = false; break; }
        }
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage(); $out['done'] = false;
    }
    return $out;
}

/**
 * Delete what a rule says, in small batches, until none is left or the time budget is spent. Idempotent: run it again to carry on.
 * Returns array('deleted' => n, 'done' => bool, 'error' => string|null). $dry counts instead of deleting.
 */
function retention_run_rule($name, $rule, $budgetSec = 2.0, $batch = 1000, $dry = false)
{
    $out = array('rule' => $name, 'table' => $rule['table'], 'deleted' => 0, 'done' => true, 'error' => null);
    try {
        $where = retention_where($rule);
        if ($dry) { $out['would_delete'] = retention_count($rule); return $out; }
        if (!empty($rule['pk'])) return retention_run_rule_pk($name, $rule, $budgetSec, $batch);
        $stop = microtime(true) + max(0.0, (float)$budgetSec);
        $pdo = db();
        do {
            $n = (int)$pdo->exec('DELETE FROM `' . $rule['table'] . '` WHERE ' . $where . ' LIMIT ' . max(100, (int)$batch));
            $out['deleted'] += $n;
            if ($n < max(100, (int)$batch)) return $out;
        } while (microtime(true) < $stop);
        $out['done'] = false;   /* there is more; run it again */
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage(); $out['done'] = false;
    }
    return $out;
}

/** All rules (or the named ones), sharing one time budget. Returns the per-rule results. */
function retention_run($names = null, $budgetSec = 3.0, $batch = 1000, $dry = false)
{
    $rules = retention_rules(); $res = array();
    $stop = microtime(true) + max(0.0, (float)$budgetSec);
    foreach ($rules as $name => $rule) {
        if ($names !== null && !in_array($name, $names, true)) continue;
        $left = $dry ? 0.0 : max(0.0, $stop - microtime(true));
        if (!$dry && $left <= 0.0) { $res[$name] = array('rule' => $name, 'table' => $rule['table'], 'deleted' => 0, 'done' => false, 'error' => null, 'skipped' => 'out of time'); continue; }
        $res[$name] = retention_run_rule($name, $rule, $left, $batch, $dry);
    }
    return $res;
}

/** Called once a game day by the engine. Small and bounded: a few seconds at most, never throws. */
function retention_daily($budgetSec = 3.0)
{
    try {
        if ((int)db_param('retention_enabled', 1) !== 1) return;
        $res = retention_run(null, $budgetSec, 1000, false);
        /* Say what it did, so the server log shows it working (and shows a backlog it could not finish in its few seconds). */
        $deleted = array(); $more = array(); $errs = array();
        foreach ($res as $n => $r) {
            if ((int)$r['deleted'] > 0) $deleted[] = $n . ' ' . (int)$r['deleted'];
            if (!$r['done']) $more[] = $n;
            if ($r['error'] !== null) $errs[] = $n . ': ' . $r['error'];
        }
        if ($deleted || $errs) error_log('retention: pruned ' . ($deleted ? implode(', ', $deleted) : 'nothing') . ($more ? '; more to do in ' . implode(', ', $more) : '') . ($errs ? '; ERRORS ' . implode(' | ', $errs) : ''));
    } catch (Throwable $e) { error_log('retention_daily: ' . $e->getMessage()); }
}

/** Table sizes from the database itself, biggest first: array of {name, rows, data_mb, index_mb, free_mb, total_mb}. */
function retention_sizes()
{
    $out = array();
    /* Some servers (MySQL 8 and later) cache information_schema statistics for up to a day, so a table that was just truncated still shows its old
       size. Ask for fresh ones; a server without the setting (MariaDB) just refuses and nothing changes. */
    try { db()->exec('SET SESSION information_schema_stats_expiry = 0'); } catch (Throwable $e) { }
    try {
        foreach (db()->query('SELECT TABLE_NAME n, TABLE_ROWS r, DATA_LENGTH d, INDEX_LENGTH i, DATA_FREE f FROM information_schema.TABLES
                               WHERE TABLE_SCHEMA = DATABASE() ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC')->fetchAll() as $t) {
            $out[] = array('name' => $t['n'], 'rows' => (int)$t['r'], 'data_mb' => round($t['d'] / 1048576, 2), 'index_mb' => round($t['i'] / 1048576, 2),
                'free_mb' => round($t['f'] / 1048576, 2), 'total_mb' => round(($t['d'] + $t['i']) / 1048576, 2));
        }
    } catch (Throwable $e) { }
    return $out;
}
