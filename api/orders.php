<?php
/** api/orders.php — persistent policy, evaluated every tick. */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();
$agent  = api_agent();
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') api_json(act_get_orders($agent));
if ($method !== 'POST') {
    api_error('wrong_method', 'GET to read your standing orders, POST to replace them.', 405);
}

$body = api_body();
$orders = isset($body['standing_orders']) ? $body['standing_orders']
        : (isset($body['orders']) ? $body['orders'] : array());

/* ?validate=1 (or "validate": true in the body) runs every check a live
   submission would — same parsing, same errors, same shapes refused — and
   commits nothing. A valid set is confirmed, not installed. */
$validate = (isset($_GET['validate']) && (string)$_GET['validate'] !== ''
             && (string)$_GET['validate'] !== '0')
         || !empty($body['validate']);

/* mode defaults to "replace" — today's exact behavior, unchanged, so
   nothing that already posts here needs to change anything. "merge"
   touches only orders actually named (by "id"), leaving everything else
   standing exactly as it was — the read-modify-write an operator already
   does for one order among many no longer means resubmitting the whole
   set, and no longer risks reviving a retired once order that happened
   to come along for the ride. */
$mode = isset($_GET['mode']) ? (string)$_GET['mode']
      : (isset($body['mode']) ? (string)$body['mode'] : 'replace');

try {
    api_json(act_set_orders($agent, $orders, $validate, $mode));
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}
