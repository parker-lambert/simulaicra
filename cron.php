<?php
/**
 * cron.php — advance the world. Schedule this once per minute.
 *
 *   https://your-site.example/cron.php?key=YOUR_CRON_KEY
 *
 * Add CRON_KEY to .env first. Without it this file refuses to run: an
 * unprotected cron endpoint means anyone who guesses a filename can advance
 * the world, or hammer it.
 *
 * Also runnable from the command line, where no key is needed.
 */

require_once __DIR__ . '/lib/engine.php';

$cli = (PHP_SAPI === 'cli');
$key = env('CRON_KEY');

if (!$cli) {
    header('Content-Type: application/json; charset=utf-8');
    if ($key === null || $key === '') {
        http_response_code(503);
        echo json_encode(array(
            'error' => 'no_cron_key',
            'message' => 'CRON_KEY is not set in .env.',
            'hint' => 'Add a line like CRON_KEY=' . bin2hex(random_bytes(12))
                    . ' then call this URL with ?key=that-value.'
        ), JSON_PRETTY_PRINT);
        exit;
    }
    $given = isset($_GET['key']) ? (string)$_GET['key'] : '';
    if (!hash_equals($key, $given)) {
        http_response_code(403);
        echo json_encode(array('error' => 'bad_key', 'message' => 'Not authorized.'));
        exit;
    }
}

$log = engine_run(array(
    'budget_seconds' => (float)env_int('CRON_BUDGET_SECONDS', 40),
    'max_ticks'      => env_int('CRON_MAX_TICKS', 500),
));

/* The operator relay (lib/relay.php): send what the tick queued, under its
   own small budget, after the city's work is done — never inside a tick. */
require_once __DIR__ . '/lib/relay.php';
$log['relay'] = relay_drain(8.0, (int)db_param('email_relay_per_run', 25));
$state = engine_state();
$log['world'] = array(
    'current_tick' => (int)$state['current_tick'],
    'day'          => intdiv((int)$state['current_tick'], 60),
    'tick_of_day'  => (int)$state['current_tick'] % 60,
    'paused'       => (int)$state['paused'] === 1,
);

if ($cli) {
    echo json_encode($log, JSON_PRETTY_PRINT) . "\n";
} else {
    echo json_encode($log, JSON_PRETTY_PRINT);
}
