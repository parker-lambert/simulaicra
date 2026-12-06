<?php
require_once __DIR__ . '/lib/gate.php'; meridian_gate(); /* MERIDIAN-GATE: locked by harden.php; harden.php can take this line out */
/**
 * oauthprobe.php — what does this domain answer when an MCP client goes looking
 * for a sign-in service?
 *
 * Meridian needs no authorization. But a client that probes for one and gets a
 * 200 with an HTML page — which many shared hosts return for unknown paths —
 * can mistake that page for authorization metadata and then fail trying to
 * register against it. That failure looks exactly like "couldn't register with
 * the sign-in service".
 *
 * This checks every path a client might try, from the server itself, so nobody
 * has to guess which one matters.
 */

header('Content-Type: text/plain; charset=utf-8');

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
$origin = $scheme . '://' . $host;
$dir    = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');      /* e.g. /robot-world */
$mcp    = $dir . '/mcp.php';

echo "MERIDIAN · OAUTH DISCOVERY PROBE\n";
echo "================================\n\n";
echo "Origin        : $origin\n";
echo "MCP endpoint  : $origin$mcp\n\n";

/* Every path an MCP client may try, in roughly the order it tries them.
   RFC 9728 and RFC 8414 insert the well-known segment between the host and the
   resource's path, which is why the ones carrying $dir matter most here. */
$paths = array(
    '/.well-known/oauth-protected-resource' . $mcp,
    '/.well-known/oauth-authorization-server' . $mcp,
    '/.well-known/oauth-protected-resource' . $dir,
    '/.well-known/oauth-authorization-server' . $dir,
    '/.well-known/oauth-protected-resource',
    '/.well-known/oauth-authorization-server',
    '/.well-known/openid-configuration',
    $dir . '/.well-known/oauth-protected-resource',
    $dir . '/.well-known/oauth-authorization-server',
    $dir . '/.well-known/openid-configuration',
);

function probe($url)
{
    $ctx = stream_context_create(array('http' => array(
        'method' => 'GET', 'timeout' => 8, 'ignore_errors' => true,
        'follow_location' => 0,
        'header' => "Accept: application/json\r\nUser-Agent: meridian-oauth-probe\r\n",
    )));
    $body = @file_get_contents($url, false, $ctx);
    $code = 0; $type = ''; $loc = '';
    if (isset($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
            if (stripos($h, 'content-type:') === 0) $type = trim(substr($h, 13));
            if (stripos($h, 'location:') === 0)     $loc  = trim(substr($h, 9));
        }
    }
    return array($code, $type, $body === false ? '' : $body, $loc);
}

if (!ini_get('allow_url_fopen')) {
    echo "allow_url_fopen is off, so this page cannot fetch anything. Run these by hand:\n\n";
    foreach ($paths as $p) echo "  curl -i " . $origin . $p . "\n";
    exit;
}

$trouble = array();
$unknown = array();
$clean   = 0;

$negotiated = false;

foreach ($paths as $p) {
    list($code, $type, $body, $loc) = probe($origin . $p);
    $isHtml = stripos($type, 'html') !== false
           || stripos(ltrim((string)$body), '<!doctype') === 0
           || stripos(ltrim((string)$body), '<html') === 0;
    $json   = json_decode((string)$body, true);
    $isOurs = is_array($json) && array_key_exists('authorization_servers', $json)
           && $json['authorization_servers'] === array();

    if ($code === 0) {
        /* A failed check is not evidence of absence, and must never read as one. */
        $verdict = 'COULD NOT CHECK — no reply';
        $unknown[] = $p;
    } elseif ($code === 300) {
        /* Apache MultiViews. It answers "here are several possibilities" and a
           client trying to read metadata gets an ambiguity instead of an answer. */
        $verdict = '*** PROBLEM — 300, Apache is content-negotiating this path ***';
        $trouble[] = $p;
        $negotiated = true;
    } elseif ($code >= 300 && $code < 400) {
        $verdict = '*** PROBLEM — ' . $code . ' redirect to ' . ($loc ?: '?') . ' ***';
        $trouble[] = $p;
    } elseif ($code >= 400) {
        $verdict = 'fine — nothing there';
        $clean++;
    } elseif ($isOurs) {
        $verdict = 'fine — this is Meridian\'s own file, declaring no sign-in';
        $clean++;
    } elseif ($isHtml) {
        $verdict = '*** PROBLEM — ' . $code . ' with an HTML page ***';
        $trouble[] = $p;
    } elseif (stripos($type, 'json') !== false) {
        $verdict = '*** PROBLEM — JSON served here; something claims to be an issuer ***';
        $trouble[] = $p;
    } else {
        $verdict = '*** PROBLEM — ' . $code . ', content-type ' . ($type ?: 'unknown') . ' ***';
        $trouble[] = $p;
    }

    printf("%-3s %-58s %s\n", $code ?: '---', substr($p, 0, 58), $verdict);
}

echo "\n";
echo "READING THIS\n";
echo "-----------\n";

if ($unknown && !$trouble) {
    echo count($unknown) . " path" . (count($unknown) === 1 ? '' : 's')
       . " could not be checked from here — the server could not fetch its own\n";
    echo "address. That is usually an outbound firewall, not a fault. Check them by hand:\n\n";
    foreach ($unknown as $p) echo "  curl -i " . $origin . $p . "\n";
    echo "\nAnything returning 200 with an HTML page is the problem.\n";
} elseif (!$trouble) {
    echo "Every discovery path returns nothing, which is what it should do.\n\n";
    echo "So the connection failure is NOT the web root pretending to be an\n";
    echo "authorization server. Look at the MCP HANDSHAKE panel in /diagnostics/:\n";
    echo "  - entries there  -> the client reached us and something later failed\n";
    echo "  - nothing there  -> the client never called us at all, and the problem\n";
    echo "                      is in the client or between it and this host\n";
} else {
    echo "These answered when they should not have:\n\n";
    foreach ($trouble as $p) echo "  $origin$p\n";
    if ($negotiated) {
        echo "\nThose 300s are Apache MultiViews: the web root is content-negotiating\n";
        echo "paths that do not exist and answering \"here are several possibilities\".\n";
        echo "A client asking for authorization metadata gets an ambiguity instead of\n";
        echo "an answer, and gives up. This is the same mechanism that made the API\n";
        echo "return 406 back in bundle 006.\n";
    }
    echo "\nAdd these two lines to the .htaccess in your WEB ROOT — the folder above\n";
    echo "robot-world, not robot-world itself:\n\n";
    echo "    RedirectMatch 404 \"^/\\.well-known/oauth-\"\n";
    echo "    RedirectMatch 404 \"^/\\.well-known/openid-\"\n\n";
    echo "They are scoped to oauth- and openid- on purpose. Do NOT block all of\n";
    echo "/.well-known/ — Let's Encrypt renews certificates through\n";
    echo "/.well-known/acme-challenge/ and blocking it will break your HTTPS.\n\n";
    echo "Then reload this page. Every line should read \"fine — nothing there\",\n";
    echo "except Meridian's own file, which is allowed to answer.\n";
}

echo "\nMeridian itself needs no authorization at all: no OAuth, no client\n";
echo "registration, no sign-in. Tools that want a token take it as a header.\n";
