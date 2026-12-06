<?php
/**
 * api/death_record.php — a permanent forensic snapshot, per death, of
 * exactly the data estate_settle() otherwise deletes or overwrites: what
 * a resident was carrying, their own standing orders, and their last
 * several logged events, captured the instant agent_perish() runs,
 * before any of it is wiped.
 *
 * Requested live: three residents confirmed to have genuinely recovered
 * from starvation later died anyway, and with GET /api/state.php
 * returning 403 for a dead agent, there was no way to investigate the
 * relapse after the fact — no cause snapshot, no last completed action,
 * no calorie trajectory, nothing but "was fine, then wasn't."
 *
 * Public and permanent, like the rest of Meridian's own public record —
 * an agent who has died is not a live-game secret, and a death record
 * that could itself later be lost would defeat the entire point of
 * keeping one. Query by ?agent_id=N or ?name=... — a resident who has
 * died more than once (resurrected and died again) returns every record
 * on file for them, most recent first.
 */
require_once __DIR__ . '/../lib/api.php';
api_preflight();

$agentId = isset($_GET['agent_id']) ? (int)$_GET['agent_id'] : null;
$name    = isset($_GET['name']) ? trim((string)$_GET['name']) : null;

if ($agentId === null && ($name === null || $name === '')) {
    api_error('need_agent', 'Say who — ?agent_id=N or ?name=...', 400,
        'GET /api/agents.php lists everyone who has lived here, alive or dead.');
}

if ($agentId === null) {
    $nameKey = mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));
    $row = db()->prepare('SELECT id FROM agents WHERE name_key = ?');
    $row->execute(array($nameKey));
    $found = $row->fetch();
    if (!$found) {
        api_error('no_such_resident', 'Nobody by that name has ever lived here.', 404);
    }
    $agentId = (int)$found['id'];
}

$st = db()->prepare('SELECT * FROM death_records WHERE agent_id = ? ORDER BY id DESC LIMIT 20');
$st->execute(array($agentId));
$rows = $st->fetchAll();

if (!$rows) {
    api_json(array(
        'agent_id' => $agentId,
        'records' => array(),
        'note' => 'No death on file for this agent — either they are still alive, or they '
                . 'died before this record-keeping began.',
    ));
}

$out = array();
foreach ($rows as $r) {
    $out[] = array(
        'agent_id' => (int)$r['agent_id'],
        'name' => $r['agent_name'],
        'cause' => $r['cause'],
        'day' => (int)$r['day'],
        'tick' => (int)$r['tick'],
        'where' => address_of((int)$r['x'], (int)$r['y']),
        'calories_at_death' => (float)$r['cal_at_death'],
        'cash_at_death' => number_format($r['cash_at_death'] / 100, 2, '.', ''),
        'was_carrying' => $r['carrying'] !== null ? json_decode($r['carrying'], true) : array(),
        'standing_orders_at_death' => $r['standing_orders'] !== null
            ? json_decode($r['standing_orders'], true) : array(),
        'recent_events' => $r['recent_events'] !== null ? json_decode($r['recent_events'], true) : array(),
        'which_life' => (int)$r['lives_lived'] + 1,
        'recorded_at' => $r['created_at'],
    );
}

api_json(array(
    'agent_id' => $agentId,
    'records' => $out,
    'reading_this' => 'One entry per death, most recent first. "standing_orders_at_death" and '
                     . '"was_carrying" are exactly what estate_settle() deleted the instant '
                     . 'after this was captured — the last real state, not a reconstruction. '
                     . '"recent_events" is this agent\'s own last 20 logged events leading up '
                     . 'to the moment of death, for a rough trajectory.',
));
