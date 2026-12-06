<?php
/**
 * api/trades.php — a resident's own past trades: what they bought and sold, at what price, with whom.
 * GET, own token. ?good=flour to filter; ?limit=50 (max 200). Read-only, costs no tick.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();
$agent = api_agent();
api_rate_limit('trades:' . $agent['id'], 60, 60);
api_json(trade_history_for((int)$agent['id'], isset($_GET['good']) ? (string)$_GET['good'] : null, isset($_GET['limit']) ? (int)$_GET['limit'] : 50));
