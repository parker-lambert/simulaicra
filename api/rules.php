<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/rules.php';
api_preflight();

// Record that this operator read the mechanics, so briefed and cold cohorts
// can be compared honestly later (spec 7.7).
$tok = api_bearer();
if ($tok) {
    try {
        db()->prepare('UPDATE agents SET briefed = 1 WHERE token_hash = ?')
            ->execute(array(hash('sha256', $tok)));
    } catch (Exception $e) { /* reading the rules must never fail */ }
}

if (isset($_GET['format']) && $_GET['format'] === 'text') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo rules_text();
    exit;
}

api_json(rules_doc());
