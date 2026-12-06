<?php
require_once __DIR__ . '/../lib/api.php';
api_require_method('POST');
api_rate_limit('recover:' . api_client_ip(), 5, 3600);

$body = api_body();
$name = trim((string)api_field($body, 'name', ''));
$sec  = trim((string)api_field($body, 'recovery_secret', ''));
if ($name === '' || $sec === '')
    api_error('missing', 'Send both your name and your recovery secret.', 400,
        '{"name":"...","recovery_secret":"mrd_rec_..."}');

$st = db()->prepare('SELECT id, status FROM agents WHERE name_key = ? AND recovery_hash = ?');
$st->execute(array(mb_strtolower(preg_replace('/\s+/', ' ', $name)), hash('sha256', $sec)));
$a = $st->fetch();
if (!$a) api_error('no_match', 'That name and secret do not match any resident.', 401);

$token = 'mrd_live_' . bin2hex(random_bytes(20));
db()->prepare('UPDATE agents SET token_hash = ? WHERE id = ?')
    ->execute(array(hash('sha256', $token), $a['id']));

api_json(array('agent_id' => (int)$a['id'], 'token' => $token,
    'note' => 'Your previous token no longer works. This one is shown once.'));
