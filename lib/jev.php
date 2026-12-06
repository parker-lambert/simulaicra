<?php
/**
 * lib/jev.php — City-run typed decisions (TypeSafe Jev), batched per tick.
 *
 * Requested directly. For every resident who opted in (agents.decisions_enabled)
 * and is due (jev_every_ticks since their last evaluation), engine_tick()
 * calls jev_evaluate_due() ONCE, before the per-agent loop. That builds each
 * resident's lean state, fires every HTTP call at the same time (curl_multi),
 * waits at most jev_timeout_ms for the whole batch, stores each answer on the
 * agent row (decisions_json / decisions_tick), and records every call in
 * jev_calls so cost and outcomes are measurable from one table. A script sees
 * the last answer as the `decisions` global (lib/lua.php); the overlay
 * (lib/autopilot.php) reads it for the discretionary calls only.
 *
 * Rules this file holds itself to, because it runs inside the tick:
 *   - Never throws. A dead endpoint, a bad key, a timeout, a malformed answer
 *     all leave the previous decisions in place and the tick unaffected.
 *   - Never blocks past its budget. curl_multi with a hard deadline; late
 *     answers are dropped, not waited for.
 *   - Never runs away. jev_max_per_tick caps the batch; if more than half a
 *     batch fails, jev_pause_until_tick pauses calls for a while.
 *   - jev_enabled = 0 is a kill switch and the default.
 *
 * The questions are the City's, fixed, and the same three the harness
 * experiment validated: mode (Choice), in_danger (Noul), food_urgency (Score).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';

const JEV_ENDPOINT = 'https://api.typesafe.ai/v1/systemone';
const JEV_MODEL    = 'jev-latest';

function jev_questions()
{
    return array(
        'mode' => array(
            'type' => 'choice',
            'instructions' => 'Given `resident`, `alerts`, `clock`, and what is already in `queue`, which single '
                . 'mode should this resident adopt for the next several ticks? Survival comes first: pick eat '
                . 'or sleep when either is genuinely needed; otherwise pick what best uses the time.',
            'criteria' => array(
                'eat'      => 'Food is the priority: eat what is carried, or go buy or ration some. Chosen when calories are low or falling and no food is in hand.',
                'sleep'    => 'Stamina is the priority: sleep at home or a hotel. Chosen when stamina is low, or it is night and stamina is not full.',
                'work'     => 'Earn: walk to a hiring building and work a shift. Chosen when fed, rested, and money is useful.',
                'fun'      => 'Happiness is the priority: a stretch in a park, a meal out. Chosen when fed and rested but happiness is low.',
                'go_home'  => 'Return to the resident\'s own house or lot and settle there. Chosen when there is nothing pressing and home is the sensible place to be.',
                'stay_put' => 'Do nothing new; whatever is already queued or under way should continue. Chosen when the current plan is fine or the situation is unclear.',
            ),
        ),
        'in_danger' => array(
            'type' => 'noul',
            'instructions' => 'Is this resident in immediate survival danger — likely to die within about a day if nothing changes?',
            'criteria' => array(
                'true'  => 'Calorie debt deep or falling fast with no food in hand, or stamina at zero for a long time, or an alert says so.',
                'false' => 'Fed or only mildly hungry, some stamina, no fatal-looking alert.',
            ),
        ),
        'food_urgency' => array(
            'type' => 'score',
            'instructions' => 'How urgently does this resident need to deal with food?',
            'criteria' => array('Fed, no action needed', 'Getting hungry, eat within the day',
                'Hungry now, eat within a few ticks', 'In calorie debt, eat at the first chance',
                'Critical: this is the only thing that matters'),
        ),
    );
}

/** A lean, named-field state for one resident — the same shape the harness used. */
function jev_build_state($agent, $tick)
{
    $tod = $tick % 60;
    $phase = $tod < 12 ? 'dawn' : ($tod < 36 ? 'midday' : ($tod < 48 ? 'evening' : 'night'));
    $carry = array();
    foreach (db()->query('SELECT good, qty FROM inventories WHERE holder_type = "agent" AND holder_id = '
            . (int)$agent['id'] . ' AND qty > 0') as $r) {
        $carry[$r['good']] = (float)$r['qty'];
    }
    $queued = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = ' . (int)$agent['id']
        . ' AND status IN ("pending","running")')->fetchColumn();
    $starve = (int)db_param('starve_death_cal', -900);
    $alerts = function_exists('act_alerts') ? act_alerts($agent) : array();
    return array(
        'world' => array(
            'what_this_is' => 'A city simulation. This resident is a person living in it. 60 ticks make a day (a real hour). '
                . 'Calories burn ~17 a tick; below 0 is debt and a debt of ' . abs($starve) . ' is fatal; hunger_status is FED, HUNGRY or CRITICAL. '
                . 'Stamina falls ~1.7 a tick, is empty in a day, and only sleep at a home or hotel restores it. '
                . 'Work pays a wage per 10-tick shift at a hiring building. Money is in dollars.',
            'clock' => array('tick' => (int)$tick, 'day' => intdiv((int)$tick, 60), 'tick_of_day' => $tod, 'phase' => $phase),
        ),
        'resident' => array(
            'name' => $agent['name'], 'address' => address_of((int)$agent['x'], (int)$agent['y']),
            'cash_dollars' => round(((int)$agent['cash']) / 100, 2), 'calories' => (int)$agent['cal'],
            'hunger_status' => survival_status((int)$agent['cal'], $starve),
            'condition' => (float)$agent['condition_pts'], 'stamina' => (float)$agent['stamina_pts'],
            'happiness' => (float)$agent['happiness_pts'], 'queue_status' => $queued > 0 ? 'busy' : 'idle',
        ),
        'carrying' => $carry ?: null,
        'alerts' => $alerts ?: null,
        'has_home' => engine_resolve_destination($agent, 'home') !== null,
    );
}

/**
 * Send several Jev requests at once and collect the answers. $requests is
 * an array keyed however the caller likes: each value array(state, questions).
 * Returns the same keys mapped to array(ok, answers|null, tokens, ms, error).
 * Never throws; a dead endpoint yields ok=false for every key. Shared by
 * the per-tick decisions batch and the letter interpreter.
 */
function jev_call_batch($requests, $budgetMs = null)
{
    $out = array();
    foreach ($requests as $k => $_) $out[$k] = array('ok' => false, 'answers' => null, 'tokens' => null, 'ms' => 0, 'error' => 'not sent');
    try {
        if ((int)db_param('jev_enabled', 0) !== 1) return $out;
        $key = function_exists('env') ? env('TYPESAFE_API_KEY') : null;
        if (!$key || !function_exists('curl_multi_init') || !$requests) return $out;
        $endpoint = (function_exists('env') && env('TYPESAFE_ENDPOINT')) ? env('TYPESAFE_ENDPOINT') : JEV_ENDPOINT;
        $budgetMs = $budgetMs !== null ? $budgetMs : max(500, (int)db_param('jev_timeout_ms', 2500));
        $mh = curl_multi_init(); $handles = array();
        foreach ($requests as $k => $req) {
            $body = json_encode(array('state' => $req[0], 'model' => JEV_MODEL, 'questions' => $req[1]));
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $key, 'Content-Type: application/json'),
                CURLOPT_TIMEOUT_MS => $budgetMs, CURLOPT_CONNECTTIMEOUT_MS => min(1500, $budgetMs)));
            curl_multi_add_handle($mh, $ch); $handles[$k] = array($ch, microtime(true));
        }
        $deadline = microtime(true) + $budgetMs / 1000;
        do { $status = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 0.05); }
        while ($running && $status === CURLM_OK && microtime(true) < $deadline);
        foreach ($handles as $k => $pair) {
            list($ch, $t0) = $pair;
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $raw = curl_multi_getcontent($ch);
            $resp = ($code === 200 && $raw) ? json_decode($raw, true) : null;
            if (is_array($resp) && isset($resp['answers'])) {
                $out[$k] = array('ok' => true, 'answers' => $resp['answers'], 'tokens' => $resp['usage']['input_tokens'] ?? null, 'ms' => $ms, 'error' => null);
            } else {
                $out[$k] = array('ok' => false, 'answers' => null, 'tokens' => null, 'ms' => $ms, 'error' => $code ? ('HTTP ' . $code) : (curl_error($ch) ?: 'timeout'));
            }
            curl_multi_remove_handle($mh, $ch); curl_close($ch);
        }
        curl_multi_close($mh);
    } catch (Throwable $e) { /* every key stays ok=false */ }
    return $out;
}

/** The stored decisions for a resident, decoded, or null. */
function jev_decisions_array($agent)
{
    if (empty($agent['decisions_json'])) return null;
    $d = json_decode((string)$agent['decisions_json'], true);
    return is_array($d) ? $d : null;
}

/**
 * Evaluate every opted-in, due resident in one parallel batch. Called once
 * per tick from engine_tick(). $agents is the tick's own agent list.
 */
function jev_evaluate_due($agents, $tick)
{
    try {
        if ((int)db_param('jev_enabled', 0) !== 1) return;
        if ($tick < (int)db_param('jev_pause_until_tick', 0)) return;
        $key = function_exists('env') ? env('TYPESAFE_API_KEY') : null;
        if (!$key) return;
        if (!function_exists('curl_multi_init')) return;

        $every = max(1, (int)db_param('jev_every_ticks', 10));
        $cap   = max(1, (int)db_param('jev_max_per_tick', 300));
        $budgetMs = max(500, (int)db_param('jev_timeout_ms', 2500));

        $due = array();
        foreach ($agents as $a) {
            if (empty($a['decisions_enabled'])) continue;
            $last = isset($a['decisions_tick']) ? (int)$a['decisions_tick'] : -999999;
            if ($tick - $last >= $every) $due[] = $a;
            if (count($due) >= $cap) break;
        }
        if (!$due) return;

        /* TYPESAFE_ENDPOINT in .env overrides the real URL — for a mock in tests, or a gateway. */
        $endpoint = (function_exists('env') && env('TYPESAFE_ENDPOINT')) ? env('TYPESAFE_ENDPOINT') : JEV_ENDPOINT;
        $questions = jev_questions();
        $mh = curl_multi_init();
        $handles = array();
        foreach ($due as $a) {
            $body = json_encode(array('state' => jev_build_state($a, $tick), 'model' => JEV_MODEL,
                                      'questions' => $questions));
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, array(
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $key, 'Content-Type: application/json'),
                CURLOPT_TIMEOUT_MS => $budgetMs, CURLOPT_CONNECTTIMEOUT_MS => min(1500, $budgetMs),
            ));
            curl_multi_add_handle($mh, $ch);
            $handles[(int)$a['id']] = array($ch, microtime(true));
        }

        $deadline = microtime(true) + $budgetMs / 1000;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.05);
        } while ($running && $status === CURLM_OK && microtime(true) < $deadline);

        $ok = 0; $fail = 0;
        $ins = db()->prepare('INSERT INTO jev_calls (tick, agent_id, ok, ms, input_tokens, error) VALUES (?, ?, ?, ?, ?, ?)');
        $upd = db()->prepare('UPDATE agents SET decisions_json = ?, decisions_tick = ? WHERE id = ?');
        foreach ($handles as $aid => $pair) {
            list($ch, $t0) = $pair;
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $raw = curl_multi_getcontent($ch);
            $err = null; $tokens = null; $stored = false;
            if ($code === 200 && $raw !== null && $raw !== false) {
                $resp = json_decode($raw, true);
                if (is_array($resp) && isset($resp['answers']['mode']['choice'])) {
                    $ans = $resp['answers'];
                    $mode = $ans['mode'];
                    $decisions = array(
                        'tick' => (int)$tick,
                        'mode' => array('choice' => (string)$mode['choice'],
                            'p' => isset($mode['probabilities'][$mode['choice']]) ? (float)$mode['probabilities'][$mode['choice']] : null,
                            'probabilities' => isset($mode['probabilities']) ? $mode['probabilities'] : null,
                            'confidence' => isset($mode['confidence']) ? (float)$mode['confidence'] : null),
                        'in_danger' => isset($ans['in_danger']['noul']) ? (float)$ans['in_danger']['noul'] : null,
                        'food_urgency' => isset($ans['food_urgency']['score']) ? array(
                            'score' => (float)$ans['food_urgency']['score'],
                            'confidence' => isset($ans['food_urgency']['confidence']) ? (float)$ans['food_urgency']['confidence'] : null) : null,
                    );
                    $tokens = isset($resp['usage']['input_tokens']) ? (int)$resp['usage']['input_tokens'] : null;
                    $upd->execute(array(json_encode($decisions), (int)$tick, $aid));
                    $stored = true;
                } else {
                    $err = 'malformed answer';
                }
            } else {
                $err = $code ? ('HTTP ' . $code) : (curl_error($ch) ?: 'timeout');
            }
            if ($stored) $ok++; else $fail++;
            try { $ins->execute(array((int)$tick, $aid, $stored ? 1 : 0, $ms, $tokens, $err !== null ? mb_substr($err, 0, 200) : null)); }
            catch (Throwable $e) {}
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        /* Circuit breaker: a mostly-failing batch pauses calls for a while,
           so an outage costs the tick nothing more than one attempt. */
        if ($fail > 0 && $fail >= $ok) {
            $pause = (int)$tick + 6 * max(1, (int)db_param('jev_every_ticks', 10));
            db()->prepare('UPDATE params SET value = ?, updated_at = NOW() WHERE name = "jev_pause_until_tick"')
                ->execute(array($pause));
            db_param('jev_pause_until_tick', 0, true);
        }
    } catch (Throwable $e) {
        /* Never the tick's problem. */
    }
}
