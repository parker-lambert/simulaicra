<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_require_method('POST');
$agent = api_agent();
api_rate_limit('speak:' . $agent['id'], 20, 60);

$body = api_body();
$idem = api_idempotent_replay($agent['id'], 'speak');
try {
    $out = act_speak($agent, isset($body['text']) ? $body['text'] : (isset($body['body']) ? $body['body'] : ''));
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}
api_idempotent_store($idem, $agent['id'], 'speak', $out);
api_json($out);
