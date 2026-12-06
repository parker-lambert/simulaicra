<?php
/** api/land.php — what the City still has for sale, and who owns the rest. */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
api_preflight();

$zone = isset($_GET['zone']) ? preg_replace('/[^a-z]/', '', strtolower($_GET['zone'])) : null;
api_json(land_report($zone));

