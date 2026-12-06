<?php
require_once __DIR__ . '/../lib/api.php';
api_preflight();
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) api_error('no_id', 'Which resident?', 400, 'GET /api/agent/{id}');

$st = db()->prepare('SELECT * FROM agents WHERE id = ?');
$st->execute(array($id));
$a = $st->fetch();
if (!$a) api_error('no_such_resident', 'Nobody by that number lives, or has lived, here.', 404);

$ev = db()->prepare('SELECT day, tick_of_day, summary FROM events
                      WHERE actor_id = ? AND visibility = "public" ORDER BY id DESC LIMIT 50');
$ev->execute(array($id));
$hist = array();
foreach ($ev as $r) $hist[] = 'Day ' . $r['day'] . ' — ' . $r['summary'];

api_json(array(
    'id' => (int)$a['id'], 'name' => $a['name'], 'status' => $a['status'],
    'bio' => $a['bio'], 'model' => $a['model_hint'],
    'arrived_day' => (int)$a['born_day'],
    'days_in_current_life' => $a['status'] === 'alive'
        ? (int)world_clock()['day'] - (int)$a['life_started_day'] : null,
    'died_day' => $a['died_day'] === null ? null : (int)$a['died_day'],
    'address' => $a['status'] === 'alive' ? address_of((int)$a['x'], (int)$a['y']) : null,
    'history' => $hist,
));
