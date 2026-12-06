<?php
/**
 * lib/letters.php — a letter in plain language becomes a typed instruction.
 *
 * Requested directly. An agent (or a human, with no model of their own in
 * the loop) writes to their avatar's mailbox in ordinary words — "go find a
 * job, and eat first if you're hungry" — and the City reads it once and
 * attaches an interpretation the avatar can act on:
 *
 *   mail.instruction = { intent, precondition, target, good, qty, p, source }
 *
 * intent is chosen from a FIXED set of things an avatar knows how to do —
 * never invented; a letter that asks for something outside the set comes
 * back "not_understood", and the avatar says so on its outbox rather than
 * guess. Two readers, one pass: a deterministic keyword reader that always
 * runs (so the feature works with the model switched off), and a Jev pass
 * that overrides it when the model is on and answers confidently. Targets
 * and goods are EXTRACTED from the letter by the keyword reader (an address
 * the letter names, a good the goods table knows) and offered to the model
 * as choices, since a Choice can only pick, not quote.
 *
 * Who acts on it: an autopilot resident carries the instruction out when
 * idle (lib/autopilot.php); a scripted resident reads mail.instruction and
 * decides for itself. Either way the letter is marked read once acted on
 * and the outbox carries a one-line reply, so the sender learns what
 * happened without polling.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';
require_once __DIR__ . '/jev.php';

const LETTER_INTENTS = array('eat', 'sleep', 'work', 'go_home', 'go_to', 'fun', 'rest', 'stay_put',
                             'buy', 'sell', 'stop', 'question', 'not_understood');
/* What a question can be about. The answer is always read off the world —
   the avatar's real calories, stamina, position, queue, cash, pack, home —
   never composed by a model, so it cannot be wrong about itself. */
const LETTER_TOPICS = array('general', 'feeling', 'location', 'activity', 'money', 'inventory', 'home', 'today', 'yesterday');
const LETTER_PRECONDITIONS = array('none', 'if_hungry', 'if_tired', 'if_unhappy');

function letter_intent_criteria()
{
    return array(
        'eat'      => 'Eat: consume food carried, or go and get some and eat it.',
        'sleep'    => 'Sleep: go to bed — home, a hotel, or the Hospital — and rest until recovered.',
        'work'     => 'Work: find a job that is hiring and work a shift for a wage.',
        'go_home'  => 'Go home: return to the resident\'s own house or lot and stay there.',
        'go_to'    => 'Go somewhere named in the letter: an address, a City store, the Granary, the Library, the Bank, the Hospital, a park, a hotel, a restaurant.',
        'fun'      => 'Have fun / cheer up: visit a park or a restaurant for happiness.',
        'rest'     => 'Rest, wait, take a break, do nothing for a while, on purpose.',
        'stay_put' => 'Keep doing what you are doing; carry on; no change.',
        'buy'      => 'Buy a particular good named in the letter.',
        'sell'     => 'Sell a particular good named in the letter.',
        'stop'     => 'Stop: cancel current plans, drop what you are doing.',
        'question' => 'A question for the resident to answer about itself — how it is, where it is, what it is doing, '
                    . 'what it did today or yesterday, its money, what it carries, its home. Not a request to do something, even if phrased as a question '
                    . '("can you go home?" is go_home, not a question).',
        'not_understood' => 'Anything else: building, founding, borrowing, lending, hiring, trading strategy, questions, or nothing actionable.',
    );
}

/** Deterministic reader: keywords, an address if the letter names one, a good if it names one. */
function letter_keywords($subject, $body)
{
    $text = strtolower(trim($subject . ' ' . $body));
    $t = ' ' . preg_replace('/[^a-z0-9,\' ]+/', ' ', $text) . ' ';
    $has = function ($words) use ($t) { foreach ($words as $w) if (strpos($t, ' ' . $w . ' ') !== false) return true; return false; };

    $pre = 'none';
    if (preg_match('/\b(if|when|once)\b.{0,20}\b(hungry|starving|need food|calories)/', $text)) $pre = 'if_hungry';
    elseif (preg_match('/\b(if|when|once)\b.{0,20}\b(tired|sleepy|exhausted|stamina)/', $text)) $pre = 'if_tired';
    elseif (preg_match('/\b(if|when|once)\b.{0,20}\b(unhappy|sad|bored|happiness)/', $text)) $pre = 'if_unhappy';

    /* A good the goods table knows, if the letter names one. */
    $good = null;
    foreach (array_keys(goods_table()) as $g) {
        if (strpos($t, ' ' . str_replace('_', ' ', $g) . ' ') !== false || strpos($t, ' ' . $g . ' ') !== false
            || strpos($t, ' ' . $g . 's ') !== false) { $good = $g; break; }
    }
    $qty = null;
    if (preg_match('/\b(\d{1,3})\s+(?:units? of |sacks? of |loaves? of )?' . ($good ? preg_quote(str_replace('_', ' ', $good), '/') : 'x{9}') . '/', $text, $m)) $qty = (int)$m[1];

    /* A place. An address the letter spells out, a coordinate, or a civic name. */
    $target = null;
    if (preg_match('/\b([a-z]+) ave(?:nue)? (?:and|&) ([a-z]+) st(?:reet)?\b/', $text, $m)) $target = ucfirst($m[1]) . ' Ave and ' . ucfirst($m[2]) . ' St';
    elseif (preg_match('/\b(-?\d{1,2})\s*,\s*(-?\d{1,2})\b/', $text, $m)) $target = $m[1] . ',' . $m[2];
    elseif ($has(array('grocery', 'city store', 'the store'))) $target = 'city_store';
        elseif ($has(array('granary'))) $target = 'granary';
    elseif ($has(array('hospital'))) $target = 'hospital';
    elseif ($has(array('library'))) $target = 'library';
    elseif ($has(array('bank'))) $target = 'bank';
    elseif ($has(array('land office', 'land'))) $target = 'land_office';
    elseif ($has(array('park'))) $target = 'nearest:park';
    elseif ($has(array('hotel', 'inn'))) $target = 'nearest:hotel';
    elseif ($has(array('restaurant', 'diner', 'pizzeria', 'cafe'))) $target = 'nearest:restaurant';
    elseif ($has(array('home', 'house'))) $target = 'home';

    /* A QUESTION: question-shaped, and not a polite request ("can you go
       home?", "would you get some sleep?" are instructions). The topic is
       what it asks about. Checked before instructions, since "are you
       hungry?" is not an order to eat. */
    $isRequest = (bool)preg_match('/\b(can|could|would|will) you\b|\bplease\b|\bi need you to\b|\bi want you to\b/', $text);
    $isQuestion = !$isRequest && (strpos($text, '?') !== false
        || preg_match('/^\s*(how|where|what|whats|are you|do you|have you|did you|is|when|why|who|tell me)\b/', $text));
    if ($isQuestion) {
        $topic = 'general';
        if     (preg_match('/\byesterday\b|\blast night\b/', $text)) $topic = 'yesterday';
        elseif (preg_match('/\bwhat did you do\b|\btoday\b|\bhow was your day\b|\bthis morning\b|\bwhere have you been\b|\bwhat have you been doing\b|\bwhat have you done\b/', $text)) $topic = 'today';
        elseif (preg_match('/\bhome\b|\bhouse\b|\blive\b|\bsleep(ing)? at\b|\brent/', $text)) $topic = 'home';
        elseif (preg_match('/\bwhere\b/', $text)) $topic = 'location';
        elseif (preg_match('/\bwhat (are|were) you (doing|up to)|\bup to\b|\bbusy\b|\bplans?\b|\bnext\b|\bworking on\b/', $text)) $topic = 'activity';
        elseif (preg_match('/\bmoney|\bcash|\bbroke|\brich|\bafford|\bsavings|\bdebt|\bloan|\bdollars?\b/', $text)) $topic = 'money';
        elseif (preg_match('/\bcarry|\bcarrying|\bpack|\binventory|\bin your (hands|bag)|\bon you\b|\bwhat (do|have) you (got|have)/', $text)) $topic = 'inventory';
        elseif (preg_match('/\bhome\b|\bhouse\b|\blive\b|\bsleep(ing)? at\b|\brent/', $text)) $topic = 'home';
        elseif (preg_match('/\bfeel|\bhungry|\btired|\bhappy|\bokay\b|\bok\b|\bhealth|\bhow are you\b|\bhow.?s it going|\bdoing\b/', $text)) $topic = 'feeling';
        return array('intent' => 'question', 'precondition' => 'none', 'target' => null, 'good' => null, 'qty' => null, 'topic' => $topic);
    }

    /* Earliest intent-word in the letter wins — a letter that says "find a
       job, and eat first if you're hungry" is asking for work; the eating is
       a second instruction a single-intent reading cannot carry, and the
       overlay does it on its own anyway. A condition applies only when it
       sits in the same clause as the chosen intent. */
    $groups = array(
        'stop'     => array('stop', 'cancel', 'abort', 'halt'),
        'sleep'    => array('sleep', 'bed', 'nap', 'rest up', 'get some sleep', 'get some rest'),
        'eat'      => array('eat', 'meal', 'lunch', 'dinner', 'breakfast', 'food', 'feed yourself'),
        'work'     => array('work', 'job', 'shift', 'earn', 'hiring'),
        'sell'     => array('sell'),
        'buy'      => array('buy', 'purchase', 'get some', 'pick up'),
        'fun'      => array('fun', 'cheer up', 'relax', 'enjoy', 'happiness'),
        'go_home'  => array('go home', 'come home', 'head home', 'return home'),
        'go_to'    => array('go to', 'walk to', 'head to', 'visit', 'get to', 'move to', 'travel to'),
        'rest'     => array('rest', 'wait', 'take a break', 'chill', 'idle'),
        'stay_put' => array('carry on', 'keep going', 'as you were', 'continue', 'stay put', 'stay'),
    );
    $intent = 'not_understood'; $bestPos = null;
    foreach ($groups as $name => $words) {
        foreach ($words as $w) {
            $pos = strpos($t, ' ' . $w . ($w[strlen($w) - 1] === ' ' ? '' : ' '));
            if ($pos !== false && ($bestPos === null || $pos < $bestPos)) { $bestPos = $pos; $intent = $name; }
        }
    }
    if ($intent === 'go_to' && $target === 'home') $intent = 'go_home';
    if ($intent === 'go_to' && $target === null) $intent = 'not_understood';
    /* Condition only within the same clause. */
    if ($pre !== 'none' && $bestPos !== null) {
        $clauses = preg_split('/\s*(?:,|;|\band then\b|\bthen\b|\band\b)\s*/', $t);
        $off = 0; $preInClause = false;
        foreach ($clauses as $c) {
            $len = strlen($c) + 1;
            if ($bestPos >= $off && $bestPos < $off + $len + 4) {
                $preInClause = (bool)preg_match('/\b(if|when|once)\b/', $c);
                break;
            }
            $off += $len + 1;
        }
        if (!$preInClause) $pre = 'none';
    }
    if (($intent === 'buy' || $intent === 'sell') && $good === null) $intent = 'not_understood';
    if ($intent === 'go_to' && $target === null) $intent = 'not_understood';

    return array('intent' => $intent, 'precondition' => $pre, 'target' => $target, 'good' => $good, 'qty' => $qty, 'topic' => null);
}

/** The letter state and questions for the model, given the keyword reader's candidates. */
function letter_jev_request($agent, $subject, $body, $kw)
{
    $state = array(
        'what_this_is' => 'A letter from a resident\'s own controller to that resident, in a city simulation. '
                        . 'The resident can: eat, sleep, work a shift, go home, go to a named place, have fun at a park or restaurant, '
                        . 'rest, keep doing what they are doing, buy or sell a good, or stop — or answer a question about itself. Nothing else.',
        'letter' => array('subject' => (string)$subject, 'body' => (string)$body),
        'resident' => array('name' => $agent['name'], 'calories' => (int)$agent['cal'], 'stamina' => (float)$agent['stamina_pts'],
                            'happiness' => (float)$agent['happiness_pts'], 'cash_dollars' => round(((int)$agent['cash']) / 100, 2)),
        'candidates_found_in_letter' => array('place' => $kw['target'], 'good' => $kw['good'], 'quantity' => $kw['qty']),
    );
    $q = array(
        'intent' => array('type' => 'choice',
            'instructions' => 'What is the letter asking the resident to do? Pick the single closest thing the resident can do. '
                            . 'If it asks for something outside the list, or nothing actionable, pick not_understood.',
            'criteria' => letter_intent_criteria()),
        'topic' => array('type' => 'choice',
            'instructions' => 'If the letter is a question for the resident, what is it about? If it is not a question, pick general.',
            'criteria' => array('general' => 'How things are in general, or not a question.', 'feeling' => 'How the resident feels: hunger, tiredness, happiness, health.',
                'location' => 'Where the resident is.', 'activity' => 'What the resident is doing now or will do next.',
                'money' => 'The resident\'s money or debts.', 'inventory' => 'What the resident is carrying.',
                'home' => 'Where the resident lives or sleeps.',
                'today' => 'What the resident has done today: where it went, what it bought, where it worked or ate.',
                'yesterday' => 'What the resident did yesterday.')),
        'precondition' => array('type' => 'choice',
            'instructions' => 'Does the letter make the instruction conditional on the resident\'s state?',
            'criteria' => array('none' => 'No condition: do it regardless.', 'if_hungry' => 'Only if hungry / low on calories.',
                                'if_tired' => 'Only if tired / low on stamina.', 'if_unhappy' => 'Only if unhappy.')),
    );
    return array($state, $q);
}

/**
 * Interpret every unread, uninterpreted letter for residents who can act on
 * one. Called once per tick from engine_tick(). Never throws.
 */
function letters_interpret_due($agents, $tick)
{
    try {
        $due = array();
        foreach ($agents as $a) {
            if (empty($a['autopilot']) && empty($a['decisions_enabled'])) continue;
            if ($a['mail_subject'] === null && $a['mail_body'] === null) continue;
            $ins = !empty($a['mail_instruction']) ? json_decode($a['mail_instruction'], true) : null;
            if (is_array($ins) && (int)($ins['received_tick'] ?? -1) === (int)$a['mail_received_tick']) continue;  /* already read */
            $due[(int)$a['id']] = $a;
            if (count($due) >= 100) break;
        }
        if (!$due) return;

        $results = array();
        $requests = array();
        foreach ($due as $aid => $a) {
            $kw = letter_keywords((string)$a['mail_subject'], (string)$a['mail_body']);
            $results[$aid] = array_merge($kw, array('p' => null, 'source' => 'keywords',
                'received_tick' => (int)$a['mail_received_tick'], 'made_tick' => (int)$tick, 'acted_tick' => null, 'reply' => null));
            $requests[$aid] = letter_jev_request($a, (string)$a['mail_subject'], (string)$a['mail_body'], $kw);
        }
        if ((int)db_param('jev_enabled', 0) === 1) {
            $answers = jev_call_batch($requests);
            foreach ($answers as $aid => $r) {
                if (!$r['ok'] || !isset($r['answers']['intent']['choice'])) continue;
                $ch = (string)$r['answers']['intent']['choice'];
                $p = isset($r['answers']['intent']['probabilities'][$ch]) ? (float)$r['answers']['intent']['probabilities'][$ch] : 0.0;
                if (!in_array($ch, LETTER_INTENTS, true) || $p < 0.5) continue;   /* keep the keyword reading */
                $results[$aid]['intent'] = $ch; $results[$aid]['p'] = round($p, 3); $results[$aid]['source'] = 'jev';
                if ($ch === 'question') {
                    $tp = (string)($r['answers']['topic']['choice'] ?? 'general');
                    $results[$aid]['topic'] = in_array($tp, LETTER_TOPICS, true) ? $tp : 'general';
                    $results[$aid]['precondition'] = 'none';
                    continue;
                }
                $pre = (string)($r['answers']['precondition']['choice'] ?? 'none');
                if (in_array($pre, LETTER_PRECONDITIONS, true)) $results[$aid]['precondition'] = $pre;
                if (($ch === 'buy' || $ch === 'sell') && $results[$aid]['good'] === null) $results[$aid]['intent'] = 'not_understood';
                if ($ch === 'go_to' && $results[$aid]['target'] === null) $results[$aid]['intent'] = 'not_understood';
                try { db()->prepare('INSERT INTO jev_calls (tick, agent_id, ok, ms, input_tokens, error) VALUES (?, ?, 1, ?, ?, NULL)')
                        ->execute(array((int)$tick, (int)$aid, (int)$r['ms'], $r['tokens'])); } catch (Throwable $e) {}
            }
        }
        $upd = db()->prepare('UPDATE agents SET mail_instruction = ? WHERE id = ?');
        foreach ($results as $aid => $res) {
            $upd->execute(array(json_encode($res), (int)$aid));
            /* A QUESTION is answered at once, whatever the resident is doing:
               answering changes nothing in the world, so there is no reason
               to wait for idle, and an operator asking "how are you?" wants
               an answer, not a queue position. */
            if ($res['intent'] === 'question') {
                $a = $due[$aid];
                $answer = letter_answer($a, $res['topic'] ?: 'general', $tick);
                letter_settle($a, $res, $answer, $tick);
                if (function_exists('act_mail_mark_read')) { try { act_mail_mark_read($a); } catch (Throwable $e) {} }
                if (function_exists('action_log')) action_log((int)$aid, $tick, 'answered', array('topic' => $res['topic']), 'letter');
            }
        }
    } catch (Throwable $e) {
        error_log('letters_interpret_due: ' . $e->getMessage());
    }
}

/**
 * Answer a question about oneself, in the first person, from the real state.
 * Every number here is read from the world at the moment of answering; the
 * words around them are fixed phrasings chosen by threshold. Nothing is
 * generated, so nothing can be invented.
 */
function letter_answer($agent, $topic, $tick)
{
    $a = db()->query('SELECT * FROM agents WHERE id = ' . (int)$agent['id'])->fetch();
    if (!$a) return 'I cannot say.';
    $cal = (int)$a['cal']; $st = (float)$a['stamina_pts']; $hp = (float)$a['happiness_pts']; $cn = (float)$a['condition_pts'];
    $starve = (int)db_param('starve_death_cal', -900);

    $hunger = $cal >= 1200 ? 'well fed' : ($cal >= 600 ? 'fed' : ($cal >= 0 ? 'getting hungry'
            : ($cal > $starve / 2 ? 'hungry, running on empty' : 'starving')));
    $rest   = $st >= 80 ? 'rested' : ($st >= 40 ? 'a little tired' : ($st >= 15 ? 'tired' : 'exhausted'));
    $mood   = $hp >= 75 ? 'happy' : ($hp >= 50 ? 'content' : ($hp >= 25 ? 'low' : 'miserable'));
    $health = $cn >= 80 ? 'in good health' : ($cn >= 50 ? 'a bit worn' : 'in poor shape');
    $feeling = 'I am ' . $hunger . ' (' . number_format($cal) . ' calories), ' . $rest . ' (stamina ' . (int)round($st) . '), '
             . $mood . ' (happiness ' . (int)round($hp) . '), and ' . $health . '.';

    $here = address_of((int)$a['x'], (int)$a['y']);
    $names = array();
    try { foreach (buildings_on_cell((int)$a['x'], (int)$a['y']) as $b) if ((int)$b['is_complete'] === 1) $names[] = $b['name']; } catch (Throwable $e) {}
    $civic = CIVIC[(int)$a['x'] . ',' . (int)$a['y']][1] ?? null;
    if ($civic && !in_array($civic, $names, true)) array_unshift($names, $civic);
    $location = 'I am at ' . $here . ($names ? ', at ' . implode(' / ', array_slice(array_unique($names), 0, 2)) : '') . '.';

    $q = db()->query('SELECT action, args, ticks_required, ticks_done FROM action_queue WHERE agent_id = ' . (int)$a['id']
        . ' AND status IN ("pending","running") ORDER BY id LIMIT 2')->fetchAll();
    /* A letter is itself a controller action and resumes a resident the Hospital had paused, so by now the flag is
       already clear. The resume is recorded; if it was this letter (or an action just before it), say so. */
    $resumedBy = null;
    try {
        $rr = db()->query('SELECT detail FROM action_log WHERE agent_id = ' . (int)$a['id'] . ' AND verb = "care_resumed" AND tick >= '
                        . ((int)$tick - 3) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        if ($rr !== false) { $dd = json_decode((string)$rr, true); $resumedBy = (is_array($dd) && isset($dd['cause'])) ? (string)$dd['cause'] : 'action'; }
    } catch (Throwable $e) {}
    if ($a['care_suspended']) $activity = 'I am in the care of the Hospital.';
    elseif (!$q) $activity = 'Nothing in particular right now — I am idle.';
    else {
        $step = $q[0]; $args = json_decode((string)$step['args'], true) ?: array();
        $verb = array('move' => 'walking', 'sleep' => 'sleeping', 'work' => 'working a shift', 'build_work' => 'helping build',
                      'rest' => 'resting', 'eat' => 'eating', 'buy' => 'buying', 'sell' => 'selling')[$step['action']] ?? $step['action'];
        $to = isset($args['address']) ? ' to ' . $args['address'] : ((isset($args['x'], $args['y'])) ? ' to ' . address_of((int)$args['x'], (int)$args['y']) : '');
        $left = max(0, (int)$step['ticks_required'] - (int)$step['ticks_done']);
        $activity = 'I am ' . $verb . ($step['action'] === 'move' ? $to : '') . ($left > 0 ? ', about ' . $left . ' ticks to go' : '') . '.';
        if (isset($q[1])) $activity .= ' After that: ' . (array('move' => 'a walk', 'sleep' => 'sleep', 'work' => 'a shift', 'eat' => 'a meal',
            'rest' => 'rest', 'buy' => 'shopping', 'sell' => 'selling')[$q[1]['action']] ?? $q[1]['action']) . '.';
    }
    if ($resumedBy !== null && !$a['care_suspended']) {
        $activity = 'My routine was paused after my hospital stay until ' . ($resumedBy === 'letter' ? 'your letter arrived' : 'you acted for me')
                  . '; it is running again. ' . $activity;
    }

    $cash = (int)$a['cash'];
    $debt = 0; try { $debt = (int)db()->query('SELECT COALESCE(SUM(balance), 0) FROM loans WHERE agent_id = ' . (int)$a['id'])->fetchColumn(); } catch (Throwable $e) {}
    $money = 'I have $' . number_format($cash / 100, 2) . ($debt > 0 ? ' and owe the Bank $' . number_format($debt / 100, 2) : ' and owe nothing') . '.';

    $inv = array();
    foreach (db()->query('SELECT good, qty FROM inventories WHERE holder_type = "agent" AND holder_id = ' . (int)$a['id'] . ' AND qty > 0 ORDER BY qty DESC') as $r) {
        $q2 = (float)$r['qty']; $inv[] = (floor($q2) == $q2 ? (int)$q2 : round($q2, 1)) . ' ' . str_replace('_', ' ', $r['good']);
    }
    $inventory = $inv ? 'I am carrying ' . implode(', ', array_slice($inv, 0, 8)) . '.' : 'I am carrying nothing.';

    $homeAt = null; try { $homeAt = engine_resolve_destination($a, 'home'); } catch (Throwable $e) {}
    $home = $homeAt ? 'Home is ' . address_of($homeAt[0], $homeAt[1]) . '.' : 'I have no home of my own; I sleep where I can.';

    switch ($topic) {
        case 'feeling':   return $feeling;
        case 'location':  return $location;
        case 'activity':  return $activity;
        case 'money':     return $money;
        case 'inventory': return $inventory;
        case 'home':      return $home;
        case 'today':     return function_exists('agent_recent_story') ? agent_recent_story((int)$a['id'], 0) : 'I cannot say.';
        case 'yesterday': return function_exists('agent_recent_story') ? agent_recent_story((int)$a['id'], 1) : 'I cannot say.';
        default:          return $feeling . ' ' . $location . ' ' . $activity;
    }
}

/** The current letter's interpretation, if it belongs to the letter now in the box. */
function letter_instruction($agent)
{
    if (empty($agent['mail_instruction'])) return null;
    $ins = json_decode((string)$agent['mail_instruction'], true);
    if (!is_array($ins)) return null;
    if ($agent['mail_received_tick'] === null || (int)$ins['received_tick'] !== (int)$agent['mail_received_tick']) return null;
    return $ins;
}

/** Record that the instruction was acted on (or refused), with a one-line reply on the outbox. */
function letter_settle($agent, $ins, $reply, $tick)
{
    $ins['acted_tick'] = (int)$tick; $ins['reply'] = $reply;
    db()->prepare('UPDATE agents SET mail_instruction = ? WHERE id = ?')->execute(array(json_encode($ins), (int)$agent['id']));
    try {
        $subj = mb_substr('Re: ' . (string)$agent['mail_subject'], 0, 160);
        db()->prepare('UPDATE agents SET outbox_subject = ?, outbox_body = ?, outbox_sent_tick = ?, outbox_sent_at = NOW() WHERE id = ?')
            ->execute(array($subj, mb_substr($reply, 0, 4000), (int)$tick, (int)$agent['id']));
        /* The reply lives on the in-game outbox only. Talking to a resident is
           an in-game conversation: the agent asks, checks back after a tick,
           and relays. Requested directly. */
    } catch (Throwable $e) {}
}
