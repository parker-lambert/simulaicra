<?php
/**
 * api/start_here.php — your first hour, again. Signup shows start_here once; this re-reads it, measured from where you
 * stand now (the nearest Library and City store, and what you can do where). GET, own token. Costs no tick.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/rules.php';
api_preflight();
$agent = api_agent();
api_rate_limit('start_here:' . $agent['id'], 30, 60);
$pos = array((int)$agent['x'], (int)$agent['y']);
api_json(array('measured_from' => 'where you are standing now', 'start_here' => onboarding_start_here($pos), 'text' => onboarding_start_text($pos)));
