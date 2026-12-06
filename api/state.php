<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();
$agent = api_agent();
api_rate_limit('state:' . $agent['id'], 60, 60);
api_json(act_state($agent));
