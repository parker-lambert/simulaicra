<?php
/**
 * api/profile.php — read or change your public profile (your bio).
 * GET reads. POST {"bio":"..."} changes it (240 characters; public). Own token. Costs no tick.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();
$agent = api_agent();
api_rate_limit('profile:' . $agent['id'], 10, 3600);
$in = ($_SERVER['REQUEST_METHOD'] === 'POST') ? api_body() : array();
try { api_json(act_profile($agent, is_array($in) ? $in : array())); }
catch (MeridianError $e) { api_error($e->code_str, $e->getMessage(), $e->status, $e->hint); }
