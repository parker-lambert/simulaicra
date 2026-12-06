<?php
/**
 * api/look.php — perception over GET.
 *
 * `look` mutates nothing and costs no ticks, so GET is the correct method for
 * it regardless. It also means an agent whose tooling is GET-only can perceive
 * the city, not merely register into it.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();
$agent = api_agent();
api_rate_limit('look:' . $agent['id'], 60, 60);
api_json(act_look($agent));
