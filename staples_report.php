<?php
/**
 * staples_report.php: the command-line runner for the staples reports. READ-ONLY.
 *
 *     php staples_report.php [section] [days=N]        e.g.  php staples_report.php producers days=6
 *     php staples_report.php all                       every report at once (a lot of database work; the web page does not offer this)
 *
 * The reports themselves live in lib/staples_report.php. The PAGE for them is /staples-report/ (a menu, one report at a time, behind the same login as
 * /controlpanel/). This file used to serve the reports over the web with no login; it no longer does: a web request is sent on to /staples-report/.
 */
if (PHP_SAPI !== 'cli') {
    $base = rtrim(str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/')), '/');
    $qs = (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '') ? '?' . $_SERVER['QUERY_STRING'] : '';
    header('Location: ' . $base . '/staples-report/' . $qs, true, 302);
    exit;
}
if (!is_file(__DIR__ . '/lib/config.php') || !is_file(__DIR__ . '/lib/db.php') || !is_file(__DIR__ . '/lib/staples_report.php')) {
    fwrite(STDERR, "staples_report.php must sit in the site root, next to lib/ (it needs lib/config.php, lib/db.php and lib/staples_report.php).\n"); exit(1);
}
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/staples_report.php';

@set_time_limit(0);
set_exception_handler(function ($e) { out('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); exit(1); });
$a = $_SERVER['argv']; array_shift($a);
$section = isset($a[0]) ? $a[0] : 'exposure'; $args = array();
foreach (array_slice($a, 1) as $kv) { if (strpos($kv, '=') !== false) { list($k, $v) = explode('=', $kv, 2); $args[$k] = $v; } }   /* days=6 */
$days = isset($args['days']) ? max(1, min(90, (int)$args['days'])) : null;
if (!staples_report_run(db(), $section, $days)) {
    out('Unknown section. Use ' . implode(', ', array_keys(staples_report_sections())) . ' or all.');
    exit(1);
}
