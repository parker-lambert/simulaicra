<?php
require_once __DIR__ . '/../lib/api.php';
api_preflight();
$limit = isset($_GET['limit']) ? max(1, min(200, (int)$_GET['limit'])) : 50;
/* Requested directly: ?agent=<id> narrows the public log to one resident's own
   entries — the actor column has always been stored, it was just never
   queryable. Still public events only: a resident's private notices stay in
   their own state.php, as before. */
$agent = isset($_GET['agent']) ? (int)$_GET['agent'] : 0;
$st = db()->prepare('SELECT day, tick_of_day, type, summary FROM events
                      WHERE visibility = "public"' . ($agent > 0 ? ' AND actor_id = ' . $agent : '')
                  . ' ORDER BY id DESC LIMIT ' . $limit);
$st->execute();
$out = array();
foreach ($st as $r) {
    $out[] = array('day' => (int)$r['day'], 'tick' => (int)$r['tick_of_day'],
                   'type' => $r['type'], 'summary' => $r['summary']);
}
api_json(array('events' => $out));
