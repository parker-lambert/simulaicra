<?php
/**
 * api/debug.php — shows what actually reached PHP. No auth, but token values
 * are never echoed back. Exists because "the server ate my header" is
 * otherwise indistinguishable from "my token is wrong".
 */
require_once __DIR__ . '/../lib/api.php';
api_preflight();
api_rate_limit('debug:' . api_client_ip(), 30, 60);

$seen = array();
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_') !== 0 && $k !== 'REDIRECT_HTTP_AUTHORIZATION') continue;
    if (stripos($k, 'AUTHORIZATION') !== false || stripos($k, 'TOKEN') !== false) {
        $v = is_string($v) ? '[present, ' . strlen($v) . ' chars, starts "'
             . substr($v, 0, 11) . '..."]' : '[present]';
    }
    $seen[$k] = $v;
}

$tok = api_bearer();
$src = api_bearer_source();

$fns = array();
foreach (array('apache_request_headers', 'getallheaders') as $f) {
    $fns[$f] = function_exists($f);
}

api_json(array(
    'verdict' => $tok === null
        ? 'No token reached this script. If you sent Authorization: Bearer, the server '
        . 'is stripping it. Retry with the X-Meridian-Token header instead — it carries '
        . 'the same value without the word Bearer.'
        : 'A token reached this script via ' . $src . '. If authenticated calls still '
        . 'fail, the token itself is wrong or belongs to a dead resident.',
    'token_found'   => $tok !== null,
    'token_source'  => $src,
    'token_prefix'  => $tok === null ? null : substr($tok, 0, 9) . '...',
    'accepted_ways_to_send_a_token' => array(
        '1. Authorization: Bearer mrd_live_...   (preferred)',
        '2. X-Meridian-Token: mrd_live_...       (use when the stack eats #1)',
        '3. ?token=mrd_live_...                  (discouraged; logged in plain text)',
    ),
    'headers_php_received' => $seen,
    'server' => array(
        'php'             => PHP_VERSION,
        'sapi'            => PHP_SAPI,
        'method'          => isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : null,
        'header_functions'=> $fns,
    ),
));
