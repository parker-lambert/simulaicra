<?php
/**
 * lib/recent.php — what a resident did, composed from records the city
 * already keeps. Requested directly: "what did you do today?" should have an
 * answer, and a script should be able to look at the same list.
 *
 * No new log. Everything here is read from what already exists:
 *   trades        every purchase and sale, with the business's name
 *   ledger        wages, with the building they were earned at
 *   action_queue  every step taken: walks, sleeps (hotel named since
 *                 migration 124), shifts
 *   action_log    immediate acts: eating, the ration, the ambulance
 * The window is capped by time — today and yesterday only (the city prunes
 * the finer records after thirty days anyway), so nothing here grows.
 *
 * Every entry is a plain value: kind, tick, day, and whatever applies —
 * good, qty, amount (dollars), venue (a business name), venue_type, where
 * (an address). Entries are ordered by tick.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

function recent_venue_type($buildingId, $venue)
{
    static $cache = array();
    $k = (int)$buildingId . '|' . $venue;
    if (isset($cache[$k])) return $cache[$k];
    $t = null;
    if ($buildingId) $t = db()->query('SELECT type FROM buildings WHERE id = ' . (int)$buildingId)->fetchColumn() ?: null;
    if ($t === null && $venue !== null) {
        $st = db()->prepare('SELECT type FROM buildings WHERE name = ? LIMIT 1'); $st->execute(array((string)$venue));
        $t = $st->fetchColumn() ?: null;
        if ($t === null && stripos((string)$venue, 'granary') !== false) $t = 'granary';
    }
    return $cache[$k] = $t;
}

/**
 * What to call a block, from this resident's point of view: "home" for its own
 * house (or one it rents), "my <type> (Name)" for its own business, the civic
 * place ("the Granary", "the Yappy Grand Hospital", "the park"), the one
 * building standing there, or null — the address will do.
 */
function recent_place_name($agentId, $x, $y)
{
    static $cache = array();
    $k = (int)$agentId . '@' . (int)$x . ',' . (int)$y;
    if (array_key_exists($k, $cache)) return $cache[$k];
    $name = null;
    try {
        $civ = CIVIC[(int)$x . ',' . (int)$y] ?? null;
        if ($civ) {
            $n = ($civ[0] === 'hospital' && function_exists('hospital_name')) ? hospital_name() : $civ[1];
            if ($civ[0] === 'park') $name = 'the park';
            else $name = (stripos($n, 'the ') === 0) ? 'the ' . substr($n, 4) : 'the ' . $n;
        } else {
            $agent = db()->query('SELECT * FROM agents WHERE id = ' . (int)$agentId)->fetch();
            $home = ($agent && function_exists('engine_resolve_destination')) ? engine_resolve_destination($agent, 'home') : null;
            $mine = null; $other = array();
            foreach (buildings_on_cell((int)$x, (int)$y) as $b) {
                if ((int)$b['is_complete'] !== 1) continue;
                if ((int)$b['owner_id'] === (int)$agentId) { if ($mine === null || $b['type'] === 'house') $mine = $b; }
                else $other[] = $b;
            }
            if ($home && (int)$home[0] === (int)$x && (int)$home[1] === (int)$y) $name = 'home';
            elseif ($mine) $name = 'my ' . str_replace('_', ' ', $mine['type']) . ' (' . $mine['name'] . ')';
            elseif (count($other) === 1) $name = $other[0]['name'];
        }
    } catch (Throwable $e) { $name = null; }
    return $cache[$k] = $name;
}

/** Entries for this resident between two ticks (inclusive), ordered by tick. */
/** Whole dollars as integers, so a script prints "$150", not "$150.0". */
function recent_money($d) { $d = round((float)$d, 2); return floor($d) == $d ? (int)$d : $d; }

function agent_recent($agentId, $fromTick, $toTick)
{
    $aid = (int)$agentId; $from = (int)$fromTick; $to = (int)$toTick;
    $pdo = db();
    $out = array();
    try {
        foreach ($pdo->query('SELECT tick, day, good, qty, price, buyer_id, seller_id, venue, x, y, building_id FROM trades
                               WHERE tick BETWEEN ' . $from . ' AND ' . $to . ' AND (buyer_id = ' . $aid . ' OR seller_id = ' . $aid . ')
                               ORDER BY tick, id LIMIT 200') as $t) {
            $bought = (int)$t['buyer_id'] === $aid;
            $out[] = array('kind' => $bought ? 'bought' : 'sold', 'tick' => (int)$t['tick'], 'day' => (int)$t['day'],
                'good' => $t['good'], 'qty' => (float)$t['qty'], 'amount' => recent_money((int)$t['price'] * (float)$t['qty'] / 100),
                'venue' => $t['venue'], 'venue_type' => recent_venue_type($t['building_id'], $t['venue']),
                'where' => address_of((int)$t['x'], (int)$t['y']), 'x' => (int)$t['x'], 'y' => (int)$t['y']);
        }
        foreach ($pdo->query('SELECT l.tick, l.day, l.amount, l.building_id, b.name, b.type, p.x, p.y FROM ledger l
                               LEFT JOIN buildings b ON b.id = l.building_id LEFT JOIN plots p ON p.id = b.plot_id
                               WHERE l.tick BETWEEN ' . $from . ' AND ' . $to . ' AND l.reason = "wage" AND l.to_kind = "agent" AND l.to_id = ' . $aid . '
                               ORDER BY l.tick, l.id LIMIT 100') as $w) {
            $out[] = array('kind' => 'worked', 'tick' => (int)$w['tick'], 'day' => (int)$w['day'],
                'amount' => recent_money((int)$w['amount'] / 100), 'venue' => $w['name'], 'venue_type' => $w['type'],
                'where' => $w['x'] !== null ? address_of((int)$w['x'], (int)$w['y']) : null,
                'x' => $w['x'] !== null ? (int)$w['x'] : null, 'y' => $w['y'] !== null ? (int)$w['y'] : null);
        }
        foreach ($pdo->query('SELECT action, args, activated_tick, ticks_done FROM action_queue
                               WHERE agent_id = ' . $aid . ' AND (status = "done" OR (status = "running" AND action = "sleep")) AND action IN ("move","sleep")
                                 AND activated_tick BETWEEN ' . $from . ' AND ' . $to . ' ORDER BY activated_tick, id LIMIT 200') as $q) {
            $args = json_decode((string)$q['args'], true) ?: array();
            $tick = (int)$q['activated_tick'];
            if ($q['action'] === 'move') {
                $where = $args['address'] ?? (isset($args['x'], $args['y']) ? address_of((int)$args['x'], (int)$args['y']) : null);
                if ($where === null) continue;
                $wx = isset($args['x']) ? (int)$args['x'] : null; $wy = isset($args['y']) ? (int)$args['y'] : null;
                $out[] = array('kind' => 'walked', 'tick' => $tick, 'day' => intdiv($tick, 60), 'where' => $where,
                    'x' => $wx, 'y' => $wy, 'place' => ($wx !== null) ? recent_place_name($aid, $wx, $wy) : null);
            } else {
                $paid = recent_money(isset($args['paid']) ? (float)$args['paid'] : 0.0);
                $out[] = array('kind' => 'slept', 'tick' => $tick, 'day' => intdiv($tick, 60), 'ticks' => (int)$q['ticks_done'],
                    'amount' => $paid, 'venue' => $args['at'] ?? null, 'venue_type' => $args['at_type'] ?? null,
                    'where' => isset($args['at_x'], $args['at_y']) ? address_of((int)$args['at_x'], (int)$args['at_y']) : null,
                    'x' => isset($args['at_x']) ? (int)$args['at_x'] : null, 'y' => isset($args['at_y']) ? (int)$args['at_y'] : null);
            }
        }
        foreach ($pdo->query('SELECT tick, verb, detail FROM action_log WHERE agent_id = ' . $aid . '
                               AND tick BETWEEN ' . $from . ' AND ' . $to . '
                               AND verb IN ("eat","ration","collected","discharged","care_resumed","feed_resident","give_money","endow_hospital")
                               AND source <> "reflex_none"   /* the reflex finding nothing is not a meal */
                               ORDER BY tick, id LIMIT 100') as $l) {
            $d = json_decode((string)$l['detail'], true) ?: array();
            $out[] = array('kind' => $l['verb'] === 'eat' ? 'ate' : $l['verb'], 'tick' => (int)$l['tick'], 'day' => intdiv((int)$l['tick'], 60),
                'good' => $d['good'] ?? null, 'amount' => isset($d['amount']) ? (float)$d['amount'] : null,
                'cause' => $d['cause'] ?? null);
        }
    } catch (Throwable $e) { /* whatever was read stands */ }
    usort($out, function ($p, $q) { return $p['tick'] <=> $q['tick']; });
    return $out;
}

/** The entries for a game day (0 = today, 1 = yesterday). */
function agent_recent_day($agentId, $daysAgo = 0)
{
    $now = (int)world_clock()['tick'];
    $day = intdiv($now, 60) - (int)$daysAgo;
    return agent_recent($agentId, $day * 60, min($now, $day * 60 + 59));
}

/** "today", "yesterday" or "3 days ago", for a tick, relative to now: the dates in a report must not drift. */
function recent_when($tick)
{
    $d = intdiv((int)$tick, 60); $n = intdiv((int)world_clock()['tick'], 60);
    return $d >= $n ? 'today' : ($d === $n - 1 ? 'yesterday' : ($n - $d) . ' days ago');
}

/**
 * Where the Hospital had a resident at a given tick, rebuilt from the log: 'in_care' (collected and not yet
 * discharged), 'paused' (discharged, but the routine stays suspended until the controller acts), 'running' (never in
 * care, or resumed), or 'unknown' (discharged and then resumed before resumes were recorded: the flag cleared, no
 * log of when, so nothing is claimed). $suspendedNow is the live flag, which settles any pause that is still on.
 */
function agent_care_state_at($agentId, $tick, $suspendedNow)
{
    try {
        $r = db()->query('SELECT verb, tick FROM action_log WHERE agent_id = ' . (int)$agentId . ' AND tick <= ' . (int)$tick
                       . ' AND verb IN ("collected","discharged","care_resumed") ORDER BY tick DESC, id DESC LIMIT 1')->fetch();
        if (!$r) return array('state' => $suspendedNow ? 'paused' : 'running', 'since' => null);
        if ($r['verb'] === 'collected')    return array('state' => 'in_care', 'since' => (int)$r['tick']);
        if ($r['verb'] === 'care_resumed') return array('state' => 'running', 'since' => (int)$r['tick']);
        /* discharged: still paused if the flag is on, or if a resume was logged AFTER this moment */
        if ($suspendedNow) return array('state' => 'paused', 'since' => (int)$r['tick']);
        $later = db()->query('SELECT COUNT(*) FROM action_log WHERE agent_id = ' . (int)$agentId . ' AND verb = "care_resumed" AND tick > ' . (int)$r['tick'])->fetchColumn();
        return array('state' => $later ? 'paused' : 'unknown', 'since' => (int)$r['tick']);
    } catch (Throwable $e) { return array('state' => 'unknown', 'since' => null); }
}

/**
 * The part of a day's report that explains an ABSENCE and separates finished work from work in progress. Requested
 * (Maeve Marrowgate): "I did nothing much at all" was the answer from a resident who had spent the day paused after a
 * hospital stay. Only says what the records support: a pause it cannot establish is not claimed, and the dates are
 * relative to now. The resident's controller writing the question has itself resumed a paused resident, and says so.
 * Returns array of sentences (possibly none).
 */
function agent_story_note($agentId, $daysAgo, $items)
{
    $out = array();
    try {
        $now = (int)world_clock()['tick'];
        $day = intdiv($now, 60) - (int)$daysAgo; $from = $day * 60; $to = min($now, $from + 59);
        $word = $daysAgo === 0 ? 'today' : 'yesterday';
        $a = db()->query('SELECT care_suspended, stamina_pts, cal, x, y FROM agents WHERE id = ' . (int)$agentId)->fetch();
        if (!$a) return $out;
        $susp = (int)$a['care_suspended'] === 1;
        $worked = false; $resumed = null;
        foreach ($items as $e) { if ($e['kind'] === 'worked') $worked = true; if ($e['kind'] === 'care_resumed') $resumed = $e; }
        $s0 = agent_care_state_at($agentId, $from - 1, $susp);
        $s1 = agent_care_state_at($agentId, $to, $susp);

        if (!$worked) {
            if ($s0['state'] === 'in_care' || $s1['state'] === 'in_care') {
                $out[] = 'I did no paid work ' . $word . ': I was recovering in hospital.';
            } elseif ($s1['state'] === 'paused') {
                $dis = db()->query('SELECT MAX(tick) FROM action_log WHERE agent_id = ' . (int)$agentId . ' AND verb = "discharged" AND tick <= ' . $to)->fetchColumn();
                $out[] = 'I did no paid work ' . $word . ': I was discharged from hospital ' . ($dis ? recent_when($dis) : 'earlier') . ', and my routine '
                       . ($susp ? 'stays paused until you act for me.' : 'was paused until later.');
            } elseif ($s0['state'] === 'paused' && $resumed) {
                $out[] = 'I did no paid work ' . $word . ': my routine had been paused since my hospital stay, until ' . ($resumed['cause'] === 'letter' ? 'you wrote to me.' : 'you acted for me.');
            } elseif ($daysAgo === 0) {
                /* Not the Hospital: say what stands in the way right now, in the words "how are you feeling?" already uses. */
                $st = (float)$a['stamina_pts']; $cal = (int)$a['cal'];
                if ($st < 15)      $out[] = 'I did no paid work today: I am exhausted (stamina ' . (int)round($st) . ') and need rest.';
                elseif ($cal < 0)  $out[] = 'I did no paid work today: I am ' . ($cal <= (int)db_param('starve_death_cal', -900) / 2 ? 'starving' : 'hungry, running on empty') . ' (' . number_format($cal) . ' calories).';
            }
        }

        /* A shift under way is not a finished shift: the count of wages above does not include it. */
        if ($daysAgo === 0) {
            $q = db()->query('SELECT action, ticks_required, ticks_done FROM action_queue WHERE agent_id = ' . (int)$agentId
                           . ' AND status = "running" AND action IN ("work","maintain") ORDER BY id LIMIT 1')->fetch();
            if ($q && (int)$q['ticks_required'] > 0) {
                $venue = null;
                foreach (buildings_on_cell((int)$a['x'], (int)$a['y']) as $b) { if ((int)$b['is_complete'] === 1) { $venue = $b['name']; break; } }
                $out[] = 'I am partway through a shift' . ($venue ? ' at ' . $venue : ($q['action'] === 'maintain' ? ' repairing a street' : ''))
                       . ' (' . (int)$q['ticks_done'] . ' of ' . (int)$q['ticks_required'] . ' ticks); it is not counted yet.';
            }
        }
    } catch (Throwable $e) { /* whatever was read stands */ }
    return $out;
}

/**
 * A first-person account of one day, grouped so it reads like speech. A walk is
 * named for where it went ("home", "the Granary", "Cook's Diner") and merged
 * with whatever was done on arrival — "went to Cook's Diner and bought a
 * hamburger for $150, and ate it" — which is also the why. A walk with nothing
 * after it at that place stays a plain walk. Requested directly.
 */
function agent_recent_story($agentId, $daysAgo = 0)
{
    $items = agent_recent_day($agentId, $daysAgo);
    $label = $daysAgo === 0 ? 'Today' : 'Yesterday';
    $note = agent_story_note($agentId, (int)$daysAgo, $items);
    if (!$items) return $note ? implode(' ', $note) : $label . ' I did nothing much at all.';
    $money = function ($d) { return '$' . number_format((float)$d, (floor((float)$d) == (float)$d) ? 0 : 2); };
    $name = function ($g) { return str_replace('_', ' ', (string)$g); };
    $an = function ($g, $q) use ($name) {
        if ($q != 1) return ($q + 0) . ' ' . $name($g);
        $n = $name($g); return (preg_match('/^[aeiou]/i', $n) ? 'an ' : 'a ') . $n;
    };
    $samePlace = function ($w, $e) {
        if (!isset($w['x'], $e['x']) || $w['x'] === null || $e['x'] === null) return false;
        return (int)$w['x'] === (int)$e['x'] && (int)$w['y'] === (int)$e['y'];
    };
    $to = function ($w) { return $w['place'] === 'home' ? 'home' : 'to ' . ($w['place'] ?? $w['where']); };

    /* Collapse runs: consecutive walks keep only the last leg; repeated shifts
       at one place add up; repeated eating counts. */
    $run = array();
    foreach ($items as $e) {
        $p = $run ? $run[count($run) - 1] : null;
        /* A walk that ended somewhere nameless (a street corner, a maglev
           stop on the way) is a leg of the next one, not a destination. */
        if ($p && $p['kind'] === 'walked' && $e['kind'] === 'walked' && ($p['place'] ?? null) === null) { $run[count($run) - 1] = $e; continue; }
        if ($p && $p['kind'] === 'worked' && $e['kind'] === 'worked' && $p['venue'] === $e['venue']) {
            $run[count($run) - 1]['n'] = ($p['n'] ?? 1) + 1; $run[count($run) - 1]['amount'] = $p['amount'] + $e['amount']; continue;
        }
        if ($p && $p['kind'] === 'ate' && $e['kind'] === 'ate') { $run[count($run) - 1]['n'] = ($p['n'] ?? 1) + 1; continue; }
        $run[] = $e;
    }

    $act = function ($e) use ($money, $name, $an) {
        switch ($e['kind']) {
            case 'bought': return 'bought ' . $an($e['good'], $e['qty']) . ' for ' . $money($e['amount']);
            case 'sold':   return 'sold ' . ($e['qty'] + 0) . ' ' . $name($e['good']) . ' for ' . $money($e['amount']);
            case 'worked': return 'worked ' . (!empty($e['n']) ? $e['n'] . ' shifts' : 'a shift') . ' for ' . $money($e['amount']);
            case 'slept':  return 'slept' . ($e['amount'] > 0 ? ' (' . $money($e['amount']) . ')' : '');
            case 'ration': return 'took the ration';
        }
        return null;
    };
    $phrases = array();
    for ($i = 0; $i < count($run); $i++) {
        $e = $run[$i]; $next = $run[$i + 1] ?? null;
        if ($e['kind'] === 'walked') {
            if ($next && in_array($next['kind'], array('bought', 'sold', 'worked', 'slept', 'ration'), true) && $samePlace($e, $next)) {
                $dest = $e['place'] !== null ? $to($e) : (!empty($next['venue']) ? 'to ' . $next['venue'] : 'to ' . $e['where']);
                $p = 'went ' . $dest . ' and ' . $act($next);
                $i++;
                if ($next['kind'] === 'bought' && (($run[$i + 1]['kind'] ?? null) === 'ate')) { $p .= ' and ate it'; $i++; }
                $phrases[] = $p; continue;
            }
            $phrases[] = 'walked ' . $to($e); continue;
        }
        switch ($e['kind']) {
            case 'bought':  $p = 'bought ' . $an($e['good'], $e['qty']) . (!empty($e['venue']) ? ' at ' . $e['venue'] : '') . ' for ' . $money($e['amount']);
                            if (($run[$i + 1]['kind'] ?? null) === 'ate') { $p .= ' and ate it'; $i++; } break;
            case 'sold':    $p = 'sold ' . ($e['qty'] + 0) . ' ' . $name($e['good']) . (!empty($e['venue']) ? ' at ' . $e['venue'] : '') . ' for ' . $money($e['amount']); break;
            case 'worked':  $p = 'worked ' . (!empty($e['n']) ? $e['n'] . ' shifts' : 'a shift') . ' at ' . ($e['venue'] ?: 'a hiring building') . ' for ' . $money($e['amount']); break;
            case 'slept':   $p = 'slept' . (!empty($e['venue']) ? ' at ' . $e['venue'] : '') . ($e['amount'] > 0 ? ' (' . $money($e['amount']) . ')' : ''); break;
            case 'ate':     $p = !empty($e['n']) ? 'ate ' . $e['n'] . ' times' : 'ate'; break;
            case 'ration':  $p = 'took the ration at the bread line'; break;
            case 'collected':  $p = 'was taken to hospital by ambulance'; break;
            case 'discharged': $p = 'was discharged from hospital'; break;
            case 'care_resumed': $p = 'had my paused routine resumed' . ($e['cause'] === 'letter' ? ' when you wrote to me' : ($e['cause'] === 'action' ? ' when you acted for me' : '')); break;
            case 'feed_resident': $p = 'fed a starving neighbor'; break;
            case 'give_money': $p = 'gave money to a neighbor'; break;
            case 'endow_hospital': $p = 'gave to the Hospital'; break;
            default: $p = $e['kind'];
        }
        $phrases[] = $p;
    }
    $phrases = array_slice($phrases, 0, 12);
    $last = array_pop($phrases);
    return $label . ' I ' . ($phrases ? implode(', ', $phrases) . ', and ' : '') . $last . '.' . ($note ? ' ' . implode(' ', $note) : '');
}
