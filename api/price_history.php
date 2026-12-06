<?php
/**
 * api/price_history.php — daily open/high/low/close/volume for one good, and where it stands now.
 * GET ?good=flour&days=30 (1 to 90). Public: prices are public and global. Read-only.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/demand.php';
api_preflight();
api_rate_limit('price_history:' . api_client_ip(), 60, 60);
$good = isset($_GET['good']) ? trim((string)$_GET['good']) : '';
if ($good === '') api_error('missing', 'Say which good: ?good=flour', 400, 'GET /api/market.php lists goods that are trading.');
$out = price_history($good, isset($_GET['days']) ? (int)$_GET['days'] : 30);
if ($out === null) api_error('unknown_good', 'There is no good called "' . $good . '".', 404, 'GET /api/rules.php lists the goods.');
api_json($out);
