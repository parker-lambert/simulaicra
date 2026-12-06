<?php
/**
 * lib/autopilot.php — the idle-only needs overlay.
 *
 * Requested directly, after the exhaustion wave of D1145-1152 and the death
 * waves before it. Every one of them was a resident whose own controller —
 * standing orders or a script — never got around to a need it could have
 * met: food in the pack uneaten, a hotel four blocks away unvisited.
 *
 * The overlay sits UNDER whatever the agent already runs. engine_agent()
 * calls it only when (a) the resident's own orders or script started
 * nothing this tick and (b) nothing is queued or running. Then, and only
 * then, it checks three needs in a fixed order — eat, sleep, fun — and if
 * one is real, queues the fix through the very same engine_order_attempt()
 * a standing order uses. Consequences of that design, all deliberate:
 *
 *   - It never interrupts. A shift, a walk, a build in progress is never
 *     cut into; the overlay waits for idle.
 *   - It never acts without a need. A fed, rested, content resident gets
 *     their queue back untouched, so the agent's plan is never starved.
 *   - It never goes past subsistence: eat, sleep, a stretch in a park.
 *     Earning, land, building, borrowing, trading stay the agent's.
 *     THE ONE EXCEPTION IS AN OPT-IN (agents.autopilot_work, the operator): a
 *     resident may ask the overlay to take paid shifts for them. Only when
 *     no survival need is pending, and only while fed, rested and not rich
 *     (autopilot_work_order). Off by default, per resident.
 *   - Thresholds are deterministic and live params. The City-run model
 *     (lib/jev.php) is consulted only for the discretionary calls — which
 *     need first when several apply — and the overlay works identically
 *     with the model absent, paused, or switched off.
 *   - Nothing in here can break a tick. Every path is caught.
 *
 * Bookkeeping lives in agents.autopilot_state (JSON: last tick per need),
 * so one need is attempted at most once per autopilot_cooldown_ticks and a
 * structurally impossible need (no hotel in the city, no cash for one)
 * cannot make the overlay thrash every tick.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';

function autopilot_state_read($agent)
{
    $raw = isset($agent['autopilot_state']) ? $agent['autopilot_state'] : null;
    $st = $raw ? json_decode((string)$raw, true) : null;
    return is_array($st) ? $st : array();
}

function autopilot_state_write($agentId, $st)
{
    db()->prepare('UPDATE agents SET autopilot_state = ? WHERE id = ?')
        ->execute(array(json_encode($st), (int)$agentId));
}

/** The food a resident is carrying, in calories — anything edible counts. */
function autopilot_carried_calories($agentId)
{
    $cal = 0;
    foreach (db()->query('SELECT good, qty FROM inventories WHERE holder_type = "agent" AND holder_id = '
            . (int)$agentId) as $r) {
        $c = good_cal($r['good']);
        if ($c > 0) $cal += (int)$c * (float)$r['qty'];
    }
    return $cal;
}

/**
 * Requested directly: a resident who can afford it eats PREPARED food, from
 * whoever is selling it, by the most economical path — price and distance
 * together, per calorie — and flour is the fallback for the poor. A
 * restaurant hamburger at $150 for 1,300 calories is cheaper per calorie
 * than City store flour at about $149 for 700, so this sends real demand to private
 * kitchens from exactly the residents who can pay, while the floor under
 * everyone else stays flour and the ration. City Pizza is never a
 * candidate here: it is the rationed backstop, not the market.
 *
 * "Most economical": effective cost = ask price + (eta ticks x
 * autopilot_travel_cents_per_tick), divided by the good's calories; lowest
 * wins. Returns array(good, price_cents, building_id, eta) or null.
 */
function autopilot_best_meal($agent)
{
    $goods = array();
    foreach (meal_good_names() as $g) if ((int)good_cal($g) > 0) $goods[] = $g;
    if (!$goods) return null;
    $cash = (int)$agent['cash'];
    $travel = (int)db_param('autopilot_travel_cents_per_tick', 500);
    $ph = implode(',', array_fill(0, count($goods), '?'));
    $st = db()->prepare('SELECT l.good, l.price, l.qty, l.x, l.y, l.building_id
                           FROM listings l
                          WHERE l.status = "open" AND l.side = "ask" AND l.qty > 0 AND l.agent_id <> ?
                            AND l.good IN (' . $ph . ') AND l.price <= ?');
    $st->execute(array_merge(array((int)$agent['id']), $goods, array($cash)));
    /* A meal is worth a short walk, not a journey: beyond autopilot_dine_max_ticks the staple at a City store is the better errand. And a cooked
       meal leaves the resident well fed for a day (cooked_meal_goods), which the price per calorie alone does not show: its calories are counted
       as worth well_fed_cal_pct more, the saving a day of slower burn gives on an ordinary day's food. */
    $maxEta = max(1, (int)db_param('autopilot_dine_max_ticks', 20));
    list($wfTicks, $wfCal) = well_fed_settings();
    $best = null; $bestScore = null;
    foreach ($st as $l) {
        $cal = (int)good_cal($l['good']);
        if ($wfTicks > 0 && is_cooked_meal($l['good'])) $cal = (int)round($cal * (1 + $wfCal));
        $eta = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], (int)$l['x'], (int)$l['y']);
        if ($eta > $maxEta) continue;
        $score = ((int)$l['price'] + $eta * $travel) / $cal;
        if ($bestScore === null || $score < $bestScore) {
            $bestScore = $score;
            $best = array('good' => $l['good'], 'price' => (int)$l['price'], 'building_id' => (int)$l['building_id'], 'eta' => $eta);
        }
    }
    return $best;
}

/**
 * Decide whether a need is real and, if so, which. Returns
 * array(need, order) or null. Pure — no side effects — so it can be
 * tested directly and so the model's input to it is a plain value.
 */
function autopilot_choose($agent, $tick, $tod, $decisions = null)
{
    $cal      = (int)$agent['cal'];
    $stamina  = (float)$agent['stamina_pts'];
    $happy    = (float)$agent['happiness_pts'];
    $carried  = autopilot_carried_calories((int)$agent['id']);
    $isNight  = $tod >= 48;

    $eatAt    = (int)db_param('autopilot_eat_cal', 400);
    $buyAt    = (int)db_param('autopilot_buy_cal', 600);
    $sleepAt  = (float)db_param('autopilot_sleep_stamina', 20);
    $nightAt  = (float)db_param('autopilot_night_stamina', 60);
    $funAt    = (float)db_param('autopilot_fun_happiness', 40);

    $needs = array();

    /* EAT: carrying food and below the eat line -> eat it. Carrying none
       and below the buy line -> go and get some (buy walks there first;
       from the nearest resident ask, else a City store). */
    if ($cal < $eatAt && $carried > 0) {
        $needs['eat'] = array('do' => 'eat');
    } elseif ($cal < $buyAt && $carried <= 0) {
        $cash = (int)$agent['cash'];
        $meal = null;
        if ($cash >= (int)db_param('autopilot_dine_cash_cents', 500000)) {
            try { $meal = autopilot_best_meal($agent); } catch (Throwable $e) { $meal = null; }
        }
        if ($meal !== null) {
            /* Can afford to dine: the most economical prepared food in the
               city, walked to and bought from that exact building. */
            /* The ceiling is the ask in dollars AND CENTS, plus 10% for a price that moves while the resident walks. It used to be
               (int)round(price / 100): a WHOLE number of dollars rounded to nearest, so a meal asking $150.40 got a ceiling of $150 and
               was refused as too dear every single time. Found in the death records: crews holding $5,000 and more (the dine threshold)
               starved beside food with an autopilot that reported 'eat'. */
            $needs['eat'] = array('do' => 'buy', 'with' => array('good' => $meal['good'], 'qty' => 1,
                'max_price' => round($meal['price'] * 1.10 / 100, 2), 'from' => 'building:' . $meal['building_id']));
        } elseif ($cash >= 20000) {
            /* The staple, not a hard-coded flour: bread when staple_mode says it is the cheaper calorie and it is really on sale. */
            $stp = staple_good();
            $needs['eat'] = array('do' => 'buy', 'with' => array('good' => $stp['good'], 'qty' => 2,
                'max_price' => $stp['max_price'], 'from' => 'nearest_ask'));
        } else {
            /* Destitute: ration is the City's own floor for exactly this,
               but it must be asked for AT a bread line (a City store) — so walk first. */
            $g = engine_resolve_destination($agent, 'ration');
            $there = ($g !== null && (int)$agent['x'] === (int)$g[0] && (int)$agent['y'] === (int)$g[1]);
            $needs['eat'] = $there ? array('do' => 'ration')
                                   : array('do' => 'move', 'with' => array('to' => 'ration'));
        }
    }

    /* SLEEP: below the hard line at any hour, or below the night line at
       night. Home if there is one; otherwise the nearest hotel, but only
       if a night can actually be paid for — a hotel refuses the broke,
       and a refused order every tick is exactly the thrash this must not
       cause. */
    if ($stamina < $sleepAt || ($isNight && $stamina < $nightAt)) {
        $home = engine_resolve_destination($agent, 'home');
        if ($home !== null) {
            $needs['sleep'] = array('do' => 'sleep', 'with' => array('ticks' => 8, 'to' => 'home'));
        } elseif ((int)$agent['cash'] >= 50000) {
            $needs['sleep'] = array('do' => 'sleep', 'with' => array('ticks' => 8, 'to' => 'nearest:hotel'));
        }
    }

    /* FUN: below the line, walk to the nearest park and stand in it a
       while. A park is free and unconditional; nothing else is. */
    if ($happy < $funAt) {
        $park = engine_resolve_destination($agent, 'nearest:park');
        if ($park !== null) {
            $here = ((int)$agent['x'] === (int)$park[0] && (int)$agent['y'] === (int)$park[1]);
            $needs['fun'] = $here ? array('do' => 'rest', 'with' => array('ticks' => 5))
                                  : array('do' => 'move', 'with' => array('to' => 'nearest:park'));
        }
    }

    /* No survival need: if (and only if) the resident opted in, a shift. */
    if (!$needs) {
        $w = autopilot_work_order($agent);
        return $w !== null ? array('work', $w) : null;
    }

    /* Which first. Deterministic order is eat, sleep, fun — survival
       before comfort. The model, when it has a fresh answer, may reorder
       only among needs that are genuinely present: it cannot invent one. */
    $order = array('eat', 'sleep', 'fun');
    if (is_array($decisions) && isset($decisions['mode']['choice'])
        && ($tick - (int)($decisions['tick'] ?? 0)) <= 20) {
        $pref = array('eat' => 'eat', 'sleep' => 'sleep', 'go_home' => 'sleep', 'fun' => 'fun');
        $m = $decisions['mode']['choice'];
        $p = isset($decisions['mode']['p']) ? (float)$decisions['mode']['p'] : 0.0;
        if (isset($pref[$m], $needs[$pref[$m]]) && $p >= 0.6) {
            $order = array_values(array_unique(array_merge(array($pref[$m]), $order)));
        }
    }
    foreach ($order as $n) {
        if (isset($needs[$n])) return array($n, $needs[$n]);
    }
    return null;
}

/**
 * The nearest job this resident can ACTUALLY work, for "take shifts on autopilot". Not "nearest:hiring": that names the nearest building
 * with an open posting, which may be one nobody can work (a production building with none of its inputs in stock is refused, and the
 * resident would walk there, fail, and stand there for good, because "nearest hiring from here" is the same building again). So this
 * looks at every open job and keeps only the workable ones: a finished building that has its inputs (or is a City service building, or
 * City-owned, which is staffed whatever its larder holds) with a place free, or open street work. Your own postings are never taken, a
 * job that failed this resident in the last autopilot_work_skip_ticks is skipped, and nothing farther than autopilot_work_max_blocks
 * is considered. Returns array(kind, id, x, y, wage, building) or null.
 */
function autopilot_work_job($agent)
{
    $aid = (int)$agent['id']; $ax = (int)$agent['x']; $ay = (int)$agent['y'];
    $maxBlocks = (int)db_param('autopilot_work_max_blocks', 60);
    $skipFor = (int)db_param('autopilot_work_skip_ticks', 120);
    $now = (int)world_clock()['tick'];
    $st = autopilot_state_read($agent);
    $skipped = function ($key) use ($st, $now, $skipFor) { return isset($st['work_skip'][$key]) && ($now - (int)$st['work_skip'][$key]) < $skipFor; };
    $best = null;
    /* The resident's own wage floor (autopilot_min_wage, cents; 0 = none): a job that pays less per shift is never chosen, whatever its kind
       (building, street or park). The order also carries it, so it is checked again when the shift is taken (autopilot_work_order). */
    $minWage = isset($agent['autopilot_min_wage']) ? (int)$agent['autopilot_min_wage'] : 0;
    $consider = function ($c) use (&$best, $ax, $ay, $maxBlocks, $minWage) {
        $c['d'] = abs($c['x'] - $ax) + abs($c['y'] - $ay);
        if ($c['d'] > $maxBlocks) return;
        if ($minWage > 0 && (int)$c['wage'] < $minWage) return;
        if ($best === null || $c['d'] < $best['d'] || ($c['d'] === $best['d'] && $c['wage'] > $best['wage'])) $best = $c;
    };
    try {
        $rows = db()->query('SELECT j.id, j.wage, j.x, j.y, b.id AS bid FROM jobs j JOIN buildings b ON b.id = j.building_id
                              WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total AND j.employer_id <> ' . $aid . '
                                AND b.is_complete = 1')->fetchAll();
        foreach ($rows as $r) {
            if ($skipped((string)(int)$r['bid'])) continue;
            $b = building_by_id((int)$r['bid']);
            if (!$b) continue;
            $def = building_def($b['type']);
            if (!$def) continue;
            $service = building_is_city_service($b);
            if (!$service && empty($def['produces']) && empty($def['recipes'])) continue;
            if (!is_city_owner($b['owner_id']) && !$service && engine_building_shortage($b, $def, null) !== null) continue;
            $pf = function_exists('places_free') ? places_free(array('id' => (int)$b['id'], 'type' => $b['type']), $aid) : null;
            if ($pf !== null && $pf <= 0) continue;
            $consider(array('kind' => 'building', 'id' => (int)$r['id'], 'x' => (int)$r['x'], 'y' => (int)$r['y'], 'wage' => (int)$r['wage'], 'building' => (int)$b['id']));
        }
        if (function_exists('street_jobs_open')) {
            foreach (street_jobs_open(30) as $r) {
                if ($skipped('street:' . (int)$r['id'])) continue;
                $free = function_exists('street_shifts_free') ? street_shifts_free($r, $aid) : max(0, (int)$r['shifts_total'] - (int)$r['shifts_claimed']);
                if ($free <= 0) continue;
                $consider(array('kind' => 'street', 'id' => (int)$r['id'], 'x' => (int)$r['x'], 'y' => (int)$r['y'], 'wage' => (int)$r['wage'], 'building' => 0));
            }
        }
    } catch (Throwable $e) { return null; }
    return $best;
}

/**
 * "Take shifts on autopilot" (opt-in, agents.autopilot_work). Requested directly (the operator), Kazama Touko's fifth request. One order for
 * the nearest workable job (autopilot_work_job), but ONLY when every bound holds, so it can never trade a need for a wage: fed (at
 * least autopilot_work_min_cal calories), rested (at least autopilot_work_min_stamina), and holding less than
 * autopilot_work_cash_below_cents. It is considered only when no survival need is pending (autopilot_choose), and the overlay itself
 * never interrupts a running step. Null when not opted in, out of bounds, or no workable job is within reach. No side effects.
 */
function autopilot_work_order($agent)
{
    if (empty($agent['autopilot_work'])) return null;
    if ((int)$agent['cal'] < (int)db_param('autopilot_work_min_cal', 1200)) return null;
    if ((float)$agent['stamina_pts'] < (float)db_param('autopilot_work_min_stamina', 50)) return null;
    if ((int)$agent['cash'] >= (int)db_param('autopilot_work_cash_below_cents', 250000)) return null;
    $job = autopilot_work_job($agent);
    if ($job === null) return null;
    $mw = isset($agent['autopilot_min_wage']) ? (int)$agent['autopilot_min_wage'] : 0;
    if ($job['kind'] === 'street') {
        $with = array('building' => 'street:' . $job['id'], 'shifts' => 1, 'to' => address_of($job['x'], $job['y']));
    } else {
        $with = array('building' => $job['building'], 'shifts' => 1, 'to' => 'building:' . $job['building']);
    }
    if ($mw > 0) $with['min_wage'] = $mw / 100;   /* dollars, as the work verb takes it: enforced on the job actually taken, if the wage has dropped since */
    return array('do' => 'work', 'with' => $with);
}

/** Turn an interpreted letter into one synthetic order, or a reply and nothing. */
function autopilot_run_instruction($agent, $ins, $tick, $day, $tod, &$ctx)
{
    $synth = function ($do, $with = array()) { return array('do_verb' => $do, 'args' => json_encode($with), '__autopilot' => true); };
    $done = function ($reply) use ($agent, $ins, $tick) {
        letter_settle($agent, $ins, $reply, $tick);
        try { act_mail_mark_read($agent); } catch (Throwable $e) {}
        action_log((int)$agent['id'], $tick, 'letter', array('intent' => $ins['intent'], 'reply' => mb_substr($reply, 0, 80)), 'autopilot');
        return false;
    };

    /* Preconditions read the world now. Not met: nothing to do, say so. */
    $cal = (int)$agent['cal']; $st = (float)$agent['stamina_pts']; $hp = (float)$agent['happiness_pts'];
    if ($ins['precondition'] === 'if_hungry' && $cal >= (int)db_param('autopilot_buy_cal', 600)) return $done('Not hungry (' . $cal . ' calories), so I did not eat.');
    if ($ins['precondition'] === 'if_tired' && $st >= 40) return $done('Not tired (stamina ' . round($st) . '), so I did not sleep.');
    if ($ins['precondition'] === 'if_unhappy' && $hp >= 50) return $done('Not unhappy (' . round($hp) . '), so I carried on.');

    $order = null; $reply = null;
    switch ($ins['intent']) {
        case 'eat':
            $carried = autopilot_carried_calories((int)$agent['id']);
            if ($carried > 0) { $order = $synth('eat'); $reply = 'Eating what I carry.'; }
            else {
                $meal = ((int)$agent['cash'] >= (int)db_param('autopilot_dine_cash_cents', 500000)) ? autopilot_best_meal($agent) : null;
                if ($meal) { $order = $synth('buy', array('good' => $meal['good'], 'qty' => 1, 'max_price' => (int)round($meal['price'] / 100), 'from' => 'building:' . $meal['building_id'])); $reply = 'Going for a ' . $meal['good'] . '.'; }
                elseif ((int)$agent['cash'] >= 20000) { $stp = staple_good(); $order = $synth('buy', array('good' => $stp['good'], 'qty' => 2, 'max_price' => $stp['max_price'], 'from' => 'nearest_ask')); $reply = 'Going to buy ' . $stp['good'] . '.'; }
                else { $g = engine_resolve_destination($agent, 'ration'); $order = ($g && (int)$agent['x'] === (int)$g[0] && (int)$agent['y'] === (int)$g[1]) ? $synth('ration') : $synth('move', array('to' => 'ration')); $reply = 'Going to the nearest City store for the ration.'; }
            }
            break;
        case 'sleep':
            if (engine_resolve_destination($agent, 'home') !== null) { $order = $synth('sleep', array('ticks' => 8, 'to' => 'home')); $reply = 'Going home to sleep.'; }
            elseif ((int)$agent['cash'] >= 50000) { $order = $synth('sleep', array('ticks' => 8, 'to' => 'nearest:hotel')); $reply = 'Going to a hotel to sleep.'; }
            else { $order = $synth('sleep', array('ticks' => 8, 'to' => 'hospital')); $reply = 'Going to the Hospital for a bed.'; }
            break;
        case 'work':
            $order = $synth('work', array('building' => 'hiring', 'shifts' => 1, 'to' => 'nearest:hiring')); $reply = 'Looking for a shift.'; break;
        case 'go_home':
            if (engine_resolve_destination($agent, 'home') === null) return $done('I have no home to go to.');
            $order = $synth('move', array('to' => 'home')); $reply = 'Going home.'; break;
        case 'go_to':
            $order = $synth('move', array('to' => $ins['target'])); $reply = 'Going to ' . $ins['target'] . '.'; break;
        case 'fun':
            $order = $synth('move', array('to' => 'nearest:fun')); $reply = 'Off to cheer up.'; break;
        case 'rest':
            $order = $synth('rest', array('ticks' => 5)); $reply = 'Resting a while.'; break;
        case 'buy':
            $order = $synth('buy', array('good' => $ins['good'], 'qty' => max(1, (int)($ins['qty'] ?: 1)), 'from' => 'nearest_ask')); $reply = 'Going to buy ' . $ins['good'] . '.'; break;
        case 'sell':
            $order = $synth('sell', array('good' => $ins['good'], 'qty' => max(1, (int)($ins['qty'] ?: 1)), 'to' => 'nearest_bid')); $reply = 'Going to sell ' . $ins['good'] . '.'; break;
        case 'stop':
            db()->prepare('UPDATE action_queue SET status = "skipped", skip_reason = "stopped by letter" WHERE agent_id = ? AND status IN ("pending","running")')->execute(array((int)$agent['id']));
            return $done('Stopped. Queue cleared.');
        case 'stay_put':
            return $done('Carrying on as I was.');
        case 'question':
            return $done(letter_answer($agent, $ins['topic'] ?? 'general', $tick));
        default:
            return $done('Not understood: "' . mb_substr((string)$agent['mail_subject'] . ' ' . (string)$agent['mail_body'], 0, 80)
                . '". I can eat, sleep, work, go home, go somewhere, have fun, rest, buy or sell a good, or stop — '
                . 'and answer questions about how I am, where I am, what I am doing, what I did today or yesterday, my money, what I carry, and my home.');
    }
    engine_fail_reason('__clear__');
    $ok = engine_order_attempt($agent, $order, $tick, $day, $tod, $ctx);
    if ($ok === true || $ok === 'chain_pending' || $ok === 'duplicate') {
        $done($reply);
        return true;
    }
    $why = engine_fail_reason('__read__');
    return $done('Could not: ' . ($why !== null ? $why : 'not possible right now') . '.');
}

/**
 * Run the overlay for one idle resident. Returns true if it started
 * something (so engine_agent() treats the tick as occupied), false if not.
 */
function autopilot_tick($agent, $tick, $day, $tod, &$ctx)
{
    try {
        if (empty($agent['autopilot'])) return false;
        $st = autopilot_state_read($agent);
        $cooldown = (int)db_param('autopilot_cooldown_ticks', 20);

        /* A letter first: the controller spoke, in words, and the City read
           it. An instruction is carried out when idle, before the needs
           check — survival guards still ran above this in engine_agent's
           own order of business, and eat/sleep instructions are needs
           anyway. */
        $ins = function_exists('letter_instruction') ? letter_instruction($agent) : null;
        if ($ins !== null && $ins['acted_tick'] === null) {
            return autopilot_run_instruction($agent, $ins, $tick, $day, $tod, $ctx);
        }

        $decisions = function_exists('jev_decisions_array') ? jev_decisions_array($agent) : null;
        $choice = autopilot_choose($agent, $tick, $tod, $decisions);
        if ($choice === null) return false;
        list($need, $order) = $choice;

        /* Getting food (buy / ration / walk to a City store) and eating it are
           the same NEED but two different acts, and the second follows the
           first within a tick or two — so they keep separate cooldowns. One
           shared key made a resident buy a meal and then stand holding it,
           hungry, for twenty ticks. Confirmed live. */
        $key = ($need === 'eat' && $order['do'] !== 'eat') ? 'food' : $need;
        if (isset($st['last'][$key]) && ($tick - (int)$st['last'][$key]) < $cooldown) return false;

        /* engine_order_attempt() takes the standing-order ROW shape —
           do_verb plus JSON args — the same synthetic form the Lua bridge
           builds. Confirmed live: passing {do, with} instead reaches the
           engine's default case and reports a hollow success. */
        $synth = function ($o) {
            return array('do_verb' => $o['do'], 'args' => json_encode(isset($o['with']) ? $o['with'] : array()),
                         '__autopilot' => true);   /* the City acting, not the controller */
        };
        engine_fail_reason('__clear__');
        $ok = engine_order_attempt($agent, $synth($order), $tick, $day, $tod, $ctx);
        /* A dine order goes to ONE named building, and used to have no fallback at all: if that meal could not be bought (the price moved,
           it sold out, the place closed) a hungry resident with money stayed hungry, trying the same thing. Fall back to the staple,
           anywhere. Only a genuine failure counts: a walk in progress reports success, so nobody is diverted mid-walk. */
        if ($ok === false && $need === 'eat' && $order['do'] === 'buy' && strpos((string)(isset($order['with']['from']) ? $order['with']['from'] : ''), 'building:') === 0) {
            $stp = staple_good();
            $order = array('do' => 'buy', 'with' => array('good' => $stp['good'], 'qty' => 2, 'max_price' => $stp['max_price'], 'from' => 'nearest_ask'));
            engine_fail_reason('__clear__');
            $ok = engine_order_attempt($agent, $synth($order), $tick, $day, $tod, $ctx);
        }
        /* Nobody selling flour anywhere? Try the nearest City store. */
        if ($ok === false && $order['do'] === 'buy' && ($order['with']['from'] ?? '') === 'nearest_ask') {
            engine_fail_reason('__clear__');
            $order['with']['from'] = 'city_store';
            $ok = engine_order_attempt($agent, $synth($order), $tick, $day, $tod, $ctx);
        }
        $st['last_need'] = $need;
        $st['last_ok'] = ($ok === true || $ok === 'chain_pending' || $ok === 'duplicate');
        /* A shift that could not be started is remembered, by job, so the overlay moves on to another instead of trying the same
           one every cooldown. Only counted when it failed (not when a walk was merely queued). */
        if ($need === 'work' && !$st['last_ok'] && isset($order['with']['building'])) {
            $st['work_skip'][(string)$order['with']['building']] = $tick;
        }
        $why = engine_fail_reason('__read__');
        $st['last_why'] = $st['last_ok'] ? null : ($why !== null ? mb_substr($why, 0, 160) : 'not now');

        /* A walk-first order (buy with from, sleep with to) reports success
           the moment the WALK is queued; the buy or the sleep itself only
           happens on arrival, on a later idle tick. Confirmed live: counting
           the walk as the attempt started the cooldown, and the resident
           then stood on the seller's block for twenty ticks, hungry, before
           the overlay was allowed to try again. A queued walk is not an
           attempt: the cooldown starts only when the act itself was made. */
        $walkQueued = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = ' . (int)$agent['id']
            . ' AND action = "move" AND created_tick = ' . (int)$tick)->fetchColumn();
        if ($st['last_ok'] && $walkQueued > 0) {
            $st['walking'] = $need;                      /* on the way; try again on arrival */
        } else {
            $st['last'][$key] = $tick;
            unset($st['walking']);
        }
        autopilot_state_write((int)$agent['id'], $st);

        if ($st['last_ok'] && $ok !== 'duplicate') {
            action_log((int)$agent['id'], $tick, $walkQueued > 0 ? 'move' : $order['do'],
                $walkQueued > 0 ? array('for' => $need) : (isset($order['with']) ? $order['with'] : array()), 'autopilot');
            return true;
        }
        return $st['last_ok'];
    } catch (Throwable $e) {
        /* A convenience layer must never stop the city. */
        return false;
    }
}
