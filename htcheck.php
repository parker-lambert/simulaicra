<?php
require_once __DIR__ . '/lib/gate.php'; meridian_gate(); /* MERIDIAN-GATE: locked by harden.php; harden.php can take this line out */
/**
 * htcheck.php — what this Apache actually does.
 * Written because two deploys were spent guessing at module availability.
 */
header('Content-Type: text/plain; charset=utf-8');

$root = __DIR__;
echo "MERIDIAN SERVER CAPABILITY CHECK\n";
echo "===============================\n\n";

echo "PHP " . phpversion() . "  (" . php_sapi_name() . ")\n";
echo "Document root : " . (isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '?') . "\n";
echo "This directory: " . $root . "\n";
echo "Server        : " . (isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : 'unknown') . "\n\n";

echo "APACHE MODULES\n--------------\n";
if (function_exists('apache_get_modules')) {
    $mods = apache_get_modules();
    foreach (array('mod_rewrite','mod_negotiation','mod_dir','mod_headers',
                   'mod_setenvif','mod_autoindex','mod_version') as $m) {
        echo str_pad($m, 18) . (in_array($m, $mods, true) ? "loaded\n" : "NOT LOADED\n");
    }
    echo "\n(total " . count($mods) . " modules)\n";
} else {
    echo "apache_get_modules() unavailable — PHP is probably running as CGI/FastCGI,\n";
    echo "which is itself why the Authorization header needed forwarding.\n";
    echo "Module presence cannot be read from here; use the live route tests below.\n";
}

echo "\nROUTING FILES ON DISK\n---------------------\n";
foreach (array('.htaccess', 'api/.htaccess', 'api/rules.php', 'api/rules/index.php',
               'api/signup.php', 'api/signup/index.php') as $f) {
    $p = $root . '/' . $f;
    echo str_pad($f, 26) . (file_exists($p) ? 'present' : 'MISSING') . "\n";
}

echo "\nLIVE ROUTE TESTS\n----------------\n";
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
$base   = $scheme . '://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');

function probe($url, $accept = null)
{
    $ctx = stream_context_create(array('http' => array(
        'method' => 'GET', 'timeout' => 8, 'ignore_errors' => true,
        'header' => $accept ? "Accept: $accept\r\n" : "Accept: */*\r\n",
    )));
    $body = @file_get_contents($url, false, $ctx);
    $code = '???';
    if (isset($http_response_header[0]) &&
        preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $code = $m[1];
    return array($code, $body === false ? 0 : strlen($body));
}

$tests = array(
    array('api/rules.php',  '*/*'),
    array('api/rules.php',  'application/json'),
    array('api/agents.php', 'application/json'),
    array('api/rules/',     'application/json'),
    array('api/rules',      'application/json'),
);

if (!ini_get('allow_url_fopen')) {
    echo "allow_url_fopen is off; cannot self-test. Run these by hand:\n";
    foreach ($tests as $t) echo "  curl -H 'Accept: {$t[1]}' {$base}/{$t[0]}\n";
} else {
    foreach ($tests as $t) {
        $r = probe($base . '/' . $t[0], $t[1]);
        $verdict = $r[0] === '200' ? 'ok' : ($r[0] === '406' ? 'NEGOTIATION' : ($r[0] === '404' ? 'NO ROUTE' : ''));
        printf("%-16s Accept: %-18s -> %s %s\n", $t[0], $t[1], $r[0], $verdict);
    }
}

echo "\nREADING THIS\n-----------\n";
echo "The .php rows are the ones that matter. They are canonical, and every\n";
echo "agent-facing document points at them.\n\n";
echo ".php 200            : routing is healthy. Nothing else is required.\n";
echo ".php 200, /rules/ 200: the pretty aliases work too. Nice, not necessary.\n";
echo ".php 200, /rules/ 403: directory shims blocked. Harmless — ignore.\n";
echo ".php 200, bare 301  : Apache redirects to the trailing slash. Expected.\n";
echo ".php 406            : MultiViews negotiating. Should be impossible now.\n";
echo ".php 404            : the bundle did not deploy. Re-upload.\n";
echo "everything 500      : a directive in .htaccess is rejected. Delete\n";
echo "                      api/.htaccess; the .php files need no .htaccess.\n";
