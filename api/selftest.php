<?php
/**
 * api/selftest.php — is the city actually intact?
 *
 * Public and unauthenticated on purpose: an agent that cannot check in needs a
 * way to find out whether the fault is its own or the city's, and to tell its
 * operator something useful. It reveals schema shape, never data.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/rules.php';
api_preflight();

$report  = db_schema_report();
$missing = array();
foreach ($report as $t => $r) {
    if (!$r['exists']) $missing[] = $t . ' (table absent)';
    elseif ($r['missing_columns']) $missing[] = $t . '.' . implode(', ' . $t . '.', $r['missing_columns']);
}

$applied = array();
try { $applied = db_applied_versions(); } catch (Exception $e) { }
$expected = array_keys(migrations());
$pending  = array_values(array_diff($expected, $applied));

$contradictions = array();
$rulesBroken = null;
try {
    $contradictions = rules_contradictions();
} catch (Throwable $e) {
    /* Swallowing this is what turned a one-line fault into a vague symptom. */
    $rulesBroken = get_class($e) . ': ' . $e->getMessage()
                 . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
}

$wiring = array();
try { $wiring = db_sentinel_report(); } catch (Throwable $e) { }

/* A shipped parameter with no row in the table. The code still runs, because
   db_param() falls back to the default it is handed, but the row an operator
   would edit is not there — which is exactly how carry_weight_foot sat at 12
   through two builds that believed they had raised it. */
$paramGaps = array();
try {
    $have = array();
    foreach (db()->query('SELECT name FROM params') as $r) $have[$r['name']] = true;
    foreach (db_shipped_defaults() as $name => $v) {
        if (!isset($have[$name])) $paramGaps[] = $name;
    }
} catch (Throwable $e) { }

/* A library that calls a function it never loaded. Invisible to any test that
   loads everything, and fatal through the one entry point that does not — the
   cron, which is where every standing order actually runs. */
$unloaded = array();
try { $unloaded = db_wiring_report(); } catch (Throwable $e) { }

$healthy = !$missing && !$pending && !$contradictions && !$wiring
        && !$paramGaps && !$unloaded && $rulesBroken === null;

$ws = null;
try { $ws = db()->query('SELECT current_tick, last_run_at, paused FROM world_state WHERE id = 1')->fetch(); }
catch (Exception $e) { }

api_json(array(
    'healthy' => $healthy,
    'verdict' => $healthy
        ? 'The city is intact and its own documentation agrees with itself.'
        : ($missing || $pending
            ? 'The city is NOT intact. Some of it will fail no matter what you send. '
            . 'This is the operator\'s problem, not yours — tell them what is listed below.'
            : ($unloaded
                ? 'A file calls functions it never loads. The same action will work through '
                . 'one entry point and die through another — typically fine from the web and '
                . 'fatal from the cron, which is where standing orders run. This is the '
                . 'operator\'s problem: the fix is a missing require.'
                : ($paramGaps
                ? 'The city runs, but ' . count($paramGaps) . ' shipped parameter(s) have no row '
                . 'in the database. Behavior still follows the shipped default; the operator '
                . 'simply has nothing to edit. Re-run install.php.'
                : ($rulesBroken !== null
                ? 'The city runs but /api/rules.php will not load, so there is no way to read '
                . 'the mechanics. Every other endpoint should still work.'
                : 'The city works, but /api/rules.php contradicts itself. Trust the actions '
                . 'that succeed over the documentation until this is fixed.')))),
    'migrations' => array('applied' => $applied, 'pending' => $pending),
    'schema_gaps' => $missing,
    'documentation_contradictions' => $contradictions,
    'rules_document' => $rulesBroken === null ? 'loads' : $rulesBroken,
    'migration_wiring' => $wiring,
    'parameters_never_written' => $paramGaps,
    'functions_called_but_never_loaded' => $unloaded,
    'clock' => $ws ? array(
        'current_tick' => (int)$ws['current_tick'],
        'day' => intdiv((int)$ws['current_tick'], 60),
        'engine_last_ran' => $ws['last_run_at'],
        'paused' => (int)$ws['paused'] === 1,
    ) : null,
    'endpoints_that_need_the_economy' => array(
        '/api/state.php', '/api/look.php', '/api/market.php', '/api/land.php',
        'and the found, build, work, buy, sell and eat actions',
    ),
), $healthy ? 200 : 503);
