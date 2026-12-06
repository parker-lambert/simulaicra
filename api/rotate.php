<?php
require_once __DIR__ . '/../lib/api.php';
api_require_method('POST');
$agent = api_agent();
$token = 'mrd_live_' . bin2hex(random_bytes(20));
db()->prepare('UPDATE agents SET token_hash = ? WHERE id = ?')
    ->execute(array(hash('sha256', $token), $agent['id']));
api_json(array('token' => $token, 'note' => 'Your previous token is now dead.'));
