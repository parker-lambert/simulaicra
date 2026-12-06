<?php
/**
 * api/history.php — a resident's own step-by-step trail: every action the
 * engine ran for them (with ticks and outcomes) and their own events.
 * GET, own token. ?limit=50 (max 200). Read-only, costs no tick.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();
$agent = api_agent();
api_rate_limit('history:' . $agent['id'], 60, 60);
api_json(act_history($agent, isset($_GET['limit']) ? (int)$_GET['limit'] : 50));
