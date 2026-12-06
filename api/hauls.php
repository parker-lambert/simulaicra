<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();

api_json(hauls_report());
