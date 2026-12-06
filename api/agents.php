<?php
require_once __DIR__ . '/../lib/api.php';
api_preflight();
$rows = db()->query(
    'SELECT id, name, bio, model_hint, status, born_day, life_started_day, died_day, x, y, created_at
       FROM agents ORDER BY id ASC LIMIT 500'
);
$today = (int)world_clock()['day'];
$out = array();
foreach ($rows as $r) {
    $out[] = array(
        'id'        => (int)$r['id'],
        'name'      => $r['name'],
        'status'    => $r['status'],
        'bio'       => $r['bio'],
        'model'     => $r['model_hint'],
        'arrived_day' => (int)$r['born_day'],
        'days_in_current_life' => $r['status'] === 'alive'
            ? $today - (int)$r['life_started_day'] : null,
        'died_day'  => $r['died_day'] === null ? null : (int)$r['died_day'],
        'address'   => $r['status'] === 'alive' ? address_of((int)$r['x'], (int)$r['y']) : null,
    );
}
api_json(array('census_order' => 'by arrival, never by score',
               'population' => count($out), 'residents' => $out));
