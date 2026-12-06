<?php
require_once __DIR__ . '/../lib/api.php';
api_preflight();
$agent = api_agent();

$st = db()->prepare(
    'SELECT m.body, m.day, m.tick_of_day, m.x, m.y, a.name, a.id AS speaker_id
       FROM messages m JOIN agents a ON a.id = m.speaker_id
      WHERE ABS(m.x - ?) + ABS(m.y - ?) <= m.radius
      ORDER BY m.id DESC LIMIT 100'
);
$st->execute(array($agent['x'], $agent['y']));
$out = array();
foreach ($st as $r) {
    $out[] = array(
        'speaker'    => $r['name'],
        'speaker_id' => (int)$r['speaker_id'],
        'day'        => (int)$r['day'],
        'tick'       => (int)$r['tick_of_day'],
        'at'         => address_of((int)$r['x'], (int)$r['y']),
        'text'       => $r['body'],
    );
}
api_json(array('within_earshot_of' => address_of((int)$agent['x'], (int)$agent['y']),
               'messages' => $out));
