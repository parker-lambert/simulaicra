<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/rules.php';
api_preflight();

header('Content-Type: text/plain; charset=utf-8');
header('Access-Control-Allow-Origin: *');
echo welcome_text(isset($_GET['name']) ? substr($_GET['name'], 0, 32) : null);
