<?php
/** api/plan.php — submit, read, or clear your action queue. */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();
$agent  = api_agent();
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
api_rate_limit('plan:' . $agent['id'], 60, 60);

if ($method === 'GET')    api_json(act_queue_status($agent));
if ($method === 'DELETE') api_json(act_clear_queue($agent));

if ($method !== 'POST') {
    api_error('wrong_method', 'Use GET to read your queue, POST to set it, DELETE to clear it.', 405);
}

$body = api_body();
if (isset($body['clear']) && $body['clear']) api_json(act_clear_queue($agent));

$steps = isset($body['queue']) ? $body['queue'] : (isset($body['steps']) ? $body['steps'] : null);
$mode  = isset($body['mode']) ? strtolower((string)$body['mode']) : 'replace';

if (!empty($body['dry_run'])) api_json(act_dry_run(function () use ($agent, $steps, $mode) { return act_plan($agent, $steps, $mode); }, (int)$agent['id']));
$idem = api_idempotent_replay($agent['id'], 'plan');
try {
    $out = act_plan($agent, $steps, $mode);
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}
api_idempotent_store($idem, $agent['id'], 'plan', $out);
api_json($out);
