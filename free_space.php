<?php
/**
 * free_space.php: clear space in the database, safely. Written when the database hit its storage limit and stopped the world.
 *
 * Needs the site's INSTALL_KEY (over the web: ?key=...; from a shell: no key). Plain text out. Nothing is deleted unless you say confirm=yes.
 *
 *   ?mode=report                       what is big. Table sizes from the database itself, biggest first, and which tables have a pruning rule.
 *   ?mode=dry                          what each rule WOULD delete right now. Deletes nothing.
 *   ?mode=run&confirm=yes              prune with the rules in lib/retention.php, in small batches, for up to budget seconds (default 20).
 *                                      Run it again until every rule says done. Add &rule=events,api_log to run only some.
 *   ?mode=truncate&table=api_log&confirm=yes
 *                                      empty one of the three pure diagnostic logs (api_log, jev_calls, idempotency_keys) AT ONCE. Use this
 *                                      first if the database is so full that ordinary deletes fail: TRUNCATE frees space immediately.
 *   ?mode=optimize&table=events&confirm=yes
 *                                      rebuild a table to hand its freed pages back to the host. Needs room for a copy: refuses above
 *                                      maxmb (default 300) unless you add &force=yes, and may fail if the database is still full.
 *   ?mode=ledger&days=60&confirm=yes   OPT-IN ONLY. Delete ledger rows older than that many real days, except the kinds a page reads in full
 *                                      (street and park rewards, ambulance drivers). This changes profit-and-loss history. Read the warning.
 *
 * From a shell:  php free_space.php report | dry | run | truncate api_log | optimize events | ledger 60   (add confirm=yes as the last word)
 *
 * Never touched, by any mode: agents, buildings, plots, tenancies, stashes, listings, jobs, notices, the dev board, the station, shifts.
 */

/* ---- STANDALONE: this file needs only lib/config.php and lib/db.php, which every install has. It does NOT need the engine or the new
   lib/retention.php. (An earlier version required them, and returned a blank 500 on a site that had not been given them.) ---- */
if (!is_file(__DIR__ . '/lib/config.php') || !is_file(__DIR__ . '/lib/db.php')) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "free_space.php must sit in the site root, next to the lib/ folder (it needs lib/config.php and lib/db.php).\n";
    exit;
}
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/db.php';

/* ---- the retention rules, inlined from lib/retention.php by the build (do not edit here: edit lib/retention.php and rebuild) ---- */
if (!function_exists('retention_rules')) {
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
}
/* ---- end of the inlined library ---- */

$cli = (PHP_SAPI === 'cli');
if (!$cli) header('Content-Type: text/plain; charset=utf-8');
@set_time_limit(120);
function out($s = '') { echo $s . "\n"; }
if (!$cli) {
    /* Buffer the page so a Refresh header can still be sent at the end: a long prune reloads itself until every rule is done. */
    ob_start();
    register_shutdown_function(function () { if (!empty($GLOBALS['fs_refresh']) && !headers_sent()) header('Refresh: 2; url=' . $GLOBALS['fs_refresh']); });
}

/* ---- who may ---------------------------------------------------------------------------------------------------------------------- */
$args = array();
if ($cli) {
    $argv2 = $_SERVER['argv']; array_shift($argv2);
    $args['mode'] = isset($argv2[0]) ? $argv2[0] : 'report';
    /* After the mode: key=value words are options (confirm=yes, force=yes, budget=30, rule=events,api_log); a bare number is days; any other
       bare word names the table or rule. (A bare "confirm" counts as confirm=yes.) */
    foreach (array_slice($argv2, 1) as $w) {
        if (strpos($w, '=') !== false) { list($k, $v) = explode('=', $w, 2); $args[$k] = $v; }
        elseif ($w === 'confirm') $args['confirm'] = 'yes';
        elseif (is_numeric($w)) $args['days'] = $w;
        else { $args['table'] = $w; $args['rule'] = $w; }
    }
} else {
    $key = env('INSTALL_KEY');
    $given = isset($_GET['key']) ? (string)$_GET['key'] : (isset($_SERVER['HTTP_X_DEV_KEY']) ? (string)$_SERVER['HTTP_X_DEV_KEY'] : '');
    if ($key === null || $key === '' || !hash_equals((string)$key, $given)) { http_response_code(403); out('Add ?key=<your INSTALL_KEY>.'); exit; }
    $args = $_GET;
}
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
if (!$cli) { ini_set('display_errors', '1'); error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE); }
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit; });
$mode = isset($args['mode']) ? (string)$args['mode'] : 'report';
$confirm = isset($args['confirm']) && $args['confirm'] === 'yes';

/* ---- pieces ----------------------------------------------------------------------------------------------------------------------- */
/** What the database user may do right now. A host that has locked a full database does it by REVOKING write privileges. */
function fs_privileges()
{
    $have = array(); $rows = array();
    try { foreach (db()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_NUM) as $r) $rows[] = (string)$r[0]; } catch (Throwable $e) { return null; }
    foreach ($rows as $g) {
        if (!preg_match('/^GRANT\s+(.*?)\s+ON\s+/is', $g, $m)) continue;
        foreach (explode(',', $m[1]) as $p) $have[strtoupper(trim($p))] = true;
    }
    $all = isset($have['ALL PRIVILEGES']) || isset($have['ALL']);
    $out = array();
    foreach (array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER') as $p) $out[$p] = $all || isset($have[$p]);
    return $out;
}

function fs_report($showAll = false)
{
    $pv = fs_privileges();
    if ($pv === null) out('ACCESS: could not read this user\'s privileges.');
    else {
        $line = array(); foreach ($pv as $p => $y) $line[] = $p . ' ' . ($y ? 'yes' : 'NO');
        out('ACCESS: ' . implode(', ', $line));
        if (!$pv['INSERT'] || !$pv['UPDATE']) out('  >> INSERT or UPDATE is MISSING. The host has taken write access away because the database is over its limit. The world cannot run, and mode=optimize cannot work, until it is restored.'
            . "\n  >> Deleting rows does NOT bring it back (the host measures allocated space, which only a TRUNCATE or DROP lowers). Truncate whole tables (mode=truncate) until you are under the limit, then ask the host how long until access returns.");
        else out('  Write access is ON: mode=optimize can shrink the files now.');
    }
    out();
    $sizes = retention_sizes(); $rules = retention_rules(); $tables = array();
    foreach ($rules as $n => $r) $tables[$r['table']][] = $n;
    $tot = 0; $free = 0;
    foreach ($sizes as $s) { $tot += $s['total_mb']; $free += $s['free_mb']; }
    out('DATABASE ' . (string)db()->query('SELECT DATABASE()')->fetchColumn() . ': ' . round($tot, 1) . ' MB in use by ' . count($sizes) . ' tables; '
        . round($free, 1) . ' MB inside them is already free and reusable.');
    out();
    out('ON DISK the files can be as large as in use + free inside = ' . round($tot + $free, 1) . ' MB. A host that measures FILES sees that; "free inside" is space deleted rows left, and only mode=optimize hands it back.');
    out();
    out(sprintf('%-26s %12s %10s %10s %10s   %s', 'TABLE', 'ROWS (est.)', 'DATA MB', 'INDEX MB', 'FREE MB', 'RULE'));
    foreach ($showAll ? $sizes : array_slice($sizes, 0, 25) as $s) {
        out(sprintf('%-26s %12s %10s %10s %10s   %s', $s['name'], number_format($s['rows']), $s['data_mb'], $s['index_mb'], $s['free_mb'],
            isset($tables[$s['name']]) ? 'prunable (' . implode(', ', $tables[$s['name']]) . ')' : ($s['name'] === 'ledger' ? 'opt-in only: mode=ledger' : '-')));
    }
    out();
    if (!$showAll && count($sizes) > 25) out('(' . (count($sizes) - 25) . ' smaller tables not shown; add &all=yes to list every table, including empty ones you truncated.)');
    out('Next: mode=dry shows what the rules would delete. If a LOG table above is huge, mode=run prunes it; if the database is too full for deletes to work, mode=truncate&table=api_log (or jev_calls, idempotency_keys) empties a pure log at once.');
}
function fs_dry()
{
    out(sprintf('%-20s %-16s %14s   %s', 'RULE', 'KEEPS', 'ROWS TO DELETE', 'WHAT'));
    foreach (retention_rules() as $n => $r) {
        $c = retention_count($r);
        out(sprintf('%-20s %-16s %14s   %s', $n, $r['clock'] === 'none' ? '(empty rows)' : rtrim(rtrim(number_format($r['days'], 2), '0'), '.') . ' real days', $c < 0 ? '(table missing)' : number_format($c), $r['what']));
    }
    out(); out('Nothing was deleted. mode=run&confirm=yes does it.');
}

/* ---- modes ------------------------------------------------------------------------------------------------------------------------ */
if ($mode === 'report') { fs_report(isset($args['all']) && $args['all'] === 'yes'); exit; }
if ($mode === 'dry') { fs_dry(); exit; }

if ($mode === 'run') {
    if (!$confirm) { out('This deletes old rows. Add confirm=yes. (mode=dry shows what it would do first.)'); exit; }
    $names = isset($args['rule']) && $args['rule'] !== '' ? array_map('trim', explode(',', (string)$args['rule'])) : null;
    $budget = isset($args['budget']) ? max(1.0, min(100.0, (float)$args['budget'])) : 20.0;
    $batch = isset($args['batch']) ? max(100, min(20000, (int)$args['batch'])) : 2000;
    $res = retention_run($names, $budget, $batch, false); $all = true; $total = 0;
    out(sprintf('%-20s %12s  %s', 'RULE', 'DELETED', 'STATE'));
    foreach ($res as $n => $r) {
        $state = $r['error'] !== null ? 'ERROR: ' . $r['error'] : (isset($r['skipped']) ? 'not reached (out of time): run again' : ($r['done'] ? 'done' : 'more to delete: run again'));
        if (!$r['done']) $all = false; $total += (int)$r['deleted'];
        out(sprintf('%-20s %12s  %s', $n, number_format((int)$r['deleted']), $state));
    }
    $errs = false; foreach ($res as $r) if ($r['error'] !== null) $errs = true;
    out(); out('Deleted ' . number_format($total) . ' rows. ' . ($all ? 'Every rule is done.' : 'MORE TO DELETE.'));
    if (!$all && !$cli && $total > 0 && !$errs) { $GLOBALS['fs_refresh'] = $_SERVER['REQUEST_URI']; out('This page reloads itself every 2 seconds until every rule is done. Leave it open. (Close the tab to stop.)'); }
    elseif (!$all) out('Run it again until every rule says done.');
    out();
    out('NOTE: deleting rows leaves free space INSIDE the files; the host measures the files, so it does NOT lower your usage by itself. If mode=report says INSERT is missing, truncate instead (mode=truncate).');
    out('WHEN IT IS DONE (and INSERT is back): shrink the files:');
    out('  mode=report (look at FREE MB), then mode=optimize&table=NAME&confirm=yes for each big table you pruned (action_queue, events, goods_flows, rate_limits, api_log, trades).');
    out('  It is cheap now: optimizing only copies what is LEFT, not what you deleted.');
    exit;
}

if ($mode === 'truncate') {
    $t = isset($args['table']) ? (string)$args['table'] : '';
    $safe = array('api_log' => 'API request log', 'jev_calls' => 'decision-model call log', 'idempotency_keys' => 'saved replay responses',
        'rate_limits' => 'request-rate counters (they refill at once)', 'goods_flows' => 'goods-flow audit trail (read only by the diagnostics page)');
    $emergency = array('events' => 'the ACTIVITY FEED: its whole history goes, residents lose any unread private notices (lease notices and the like), and the street-health weekly figures restart. Nothing else depends on it.');
    if (!isset($safe[$t]) && !isset($emergency[$t])) {
        out("Cannot truncate '" . $t . "' (the name this received; check it for typos).");
        out('Pure logs that can be truncated: ' . implode(', ', array_keys($safe)) . '.');
        out("Emergency, needs &emergency=yes as well: " . implode(', ', array_keys($emergency)) . '.');
        out('Everything else: mode=run (rows) , never truncate.');
        exit;
    }
    if (isset($emergency[$t]) && !(isset($args['emergency']) && $args['emergency'] === 'yes')) {
        out("Truncating $t empties " . $emergency[$t]);
        out('If you accept that, add emergency=yes (and confirm=yes).'); exit;
    }
    if (!$confirm) { out("This EMPTIES $t at once (" . (isset($safe[$t]) ? $safe[$t] : 'see above') . '). Add confirm=yes.'); exit; }
    try { $before = (int)db()->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(); db()->exec("TRUNCATE TABLE `$t`"); out("Truncated $t ($before rows). Space is freed immediately."); }
    catch (Throwable $e) { out('Failed: ' . $e->getMessage()); }
    exit;
}

if ($mode === 'analyze') {
    /* MySQL 8 caches table statistics (size, rows) for up to a day, and a control panel that reads them keeps showing the OLD size after a cleanup.
       ANALYZE TABLE refreshes the cached figures for a table. It deletes nothing and changes no data. Needs SELECT and INSERT on the table. */
    $ok = 0; $bad = array(); $before = 0; $after = 0;
    foreach (retention_sizes() as $s) $before += $s['total_mb'] + $s['free_mb'];
    foreach (retention_sizes() as $s) {
        try { db()->query('ANALYZE TABLE `' . $s['name'] . '`')->fetchAll(); $ok++; }
        catch (Throwable $e) { $bad[$s['name']] = $e->getMessage(); }
    }
    foreach (retention_sizes() as $s) $after += $s['total_mb'] + $s['free_mb'];
    out('Refreshed the statistics of ' . $ok . ' table(s)' . ($bad ? ', ' . count($bad) . ' failed:' : '.'));
    foreach (array_slice($bad, 0, 5, true) as $n => $m) out('  ' . $n . ': ' . substr($m, 0, 140));
    if ($bad && strpos(implode(' ', $bad), 'denied') !== false) out('  (denied = the host has taken INSERT away again: see mode=report ACCESS.)');
    out();
    out('This tool reads fresh sizes either way. A control panel that reads the cached ones should follow once the database refreshes them (this run does it for every table; otherwise MySQL 8 does it by itself within about a day).');
    out('Size now (in use + free inside): ' . round($after, 1) . ' MB.');
    exit;
}

if ($mode === 'optimize') {
    $t = isset($args['table']) ? (string)$args['table'] : '';
    $known = array(); foreach (retention_sizes() as $s) $known[$s['name']] = $s;
    if (!isset($known[$t])) { out('Name a table: mode=optimize&table=events. See mode=report.'); exit; }
    $force = isset($args['force']) && $args['force'] === 'yes';
    /* OPTIMIZE copies the whole table first, so it needs free space equal to the table's size AFTER pruning. Run on a table that still holds
       millions of old rows it would try to copy them all and could put the database over its limit again. So: prune first. */
    $pending = 0; foreach (retention_rules() as $rn => $rl) if ($rl['table'] === $t) $pending += max(0, retention_count($rl));
    /* A running world ages rows past the window all the time (action_queue: about 70 a minute), so a few are ALWAYS eligible. Only a real
       backlog is worth refusing over: copying 20,000 stale rows is harmless, copying millions is the danger this guard exists for. */
    $backlog = 20000;
    if ($pending > $backlog && !$force) {
        out(number_format($pending) . " rows of $t are still eligible for pruning. PRUNE FIRST: mode=run&confirm=yes&rule=" . implode(',', array_keys(array_filter(retention_rules(), function ($rl) use ($t) { return $rl['table'] === $t; }))) . '.');
        out('Optimizing now would copy all of them as well (the copy would be larger than it needs to be) and could push the database over its limit again. After pruning the copy is small. (force=yes overrides this; do not.)');
        exit;
    }
    if ($pending > 0) out('Note: ' . number_format($pending) . " row(s) of $t are older than the window right now. That is normal in a running world (rows age out every minute) and too few to matter; they will be carried over and pruned later.");
    $maxmb = isset($args['maxmb']) ? (float)$args['maxmb'] : 300.0;
    if ($known[$t]['total_mb'] > $maxmb && !$force && $pending === 0 && !array_filter(retention_rules(), function ($rl) use ($t) { return $rl['table'] === $t; })) { out($t . ' is ' . $known[$t]['total_mb'] . ' MB. Optimizing needs room for a copy, and may fail on a full database. Add force=yes to try anyway.'); exit; }
    if (!$confirm) { out("This rebuilds $t to give back its free pages (" . $known[$t]['free_mb'] . ' MB free now). Add confirm=yes.'); exit; }
    try { $r = db()->query("OPTIMIZE TABLE `$t`")->fetchAll(); out('OPTIMIZE TABLE ' . $t . ': ' . json_encode($r)); }
    catch (Throwable $e) {
        out('Failed: ' . $e->getMessage());
        if (strpos($e->getMessage(), '1142') !== false || stripos($e->getMessage(), 'denied') !== false) {
            out();
            out('That is the HOST, not this tool: it has revoked INSERT (and probably UPDATE) from the database user because the database is over its limit.');
            out('OPTIMIZE rebuilds a table by copying it, so it needs INSERT. It cannot work until the host restores access.');
            out('What lowers the size the host measures WITHOUT writing is TRUNCATE: mode=truncate (see its list). Deleting rows does not. Run mode=report to see whether INSERT is back.');
        }
    }
    exit;
}

if ($mode === 'ledger') {
    $days = isset($args['days']) ? (float)$args['days'] : 0;
    if ($days < 7) { out('Name an age of at least 7 real days: mode=ledger&days=60. The ledger is every transaction in the city; profit and loss and several pages read its history.'); exit; }
    $keep = "reason NOT IN ('street_report','park_report','ambulance_driver')";
    $cut = max(0, (int)retention_now()['tick'] - (int)round($days * 1440));
    $where = "tick < $cut AND $keep";
    $n = (int)db()->query("SELECT COUNT(*) FROM ledger WHERE $where")->fetchColumn();
    if (!$confirm) { out(number_format($n) . " ledger rows are older than $days real days. LAST RESORT. WARNING: the ledger is what the City audits money against (meridian_ledger_audit), what profit-and-loss reads, and what the top-tens rankings are built from, so deleting history leaves gaps in all three. Cash and the treasury are stored values and are not recalculated from it, so nobody loses money, but the audit and the rankings will not reconcile for the deleted period. Prefer mode=run on the logs, and a database upgrade. Add confirm=yes to delete anyway."); exit; }
    $deleted = 0; $stop = microtime(true) + 20;
    do { $k = (int)db()->exec("DELETE FROM ledger WHERE $where LIMIT 2000"); $deleted += $k; } while ($k >= 2000 && microtime(true) < $stop);
    out('Deleted ' . number_format($deleted) . ' ledger rows' . ($k >= 2000 ? '. There is more: run it again.' : '. Done.'));
    exit;
}

out('Unknown mode. Use report, dry, run, truncate, optimize or ledger.');
