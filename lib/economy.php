<?php
/**
 * lib/economy.php — what things are, what they cost, and how value moves.
 *
 * Every constant here is provisional and belongs in `params` once the
 * simulator has an opinion. They live in code for now so the shape is legible.
 *
 * hauls_report() below calls qty_str(), defined in actions.php — the exact
 * shape of the bug that caused the day-914 wipeout (a file calling functions
 * it never loads, fine from the web, fatal from cron). Required explicitly
 * below rather than left to chance on whatever else happens to load first.
 * actions.php already requires this file the other way; require_once makes
 * the cycle harmless regardless of which one loads first.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/tunables.php';
require_once __DIR__ . '/actions.php';

/* ── goods ─────────────────────────────────────────────────────── */

function goods_table_raw()
{
    return array(
        'seed'      => array('weight' => 0.5, 'cal' => 0,   'spoil' => 0.01,
                             'desc' => 'Sows a farm. Returned with the harvest.'),
        'grain'     => array('weight' => 1.0, 'cal' => 0, 'spoil' => 0.02,
                             'desc' => 'The one thing in Meridian nobody can eat as it stands. '
                                     . 'Mill it into flour, or feed it to birds.'),
        'flour'     => array('weight' => 1.0, 'cal' => 700, 'spoil' => 0.01,
                             'desc' => 'Milled grain, and the plainest food there is. A kitchen '
                                     . 'turns the same flour into more than twice as much.'),
        'materials' => array('weight' => 3.0, 'cal' => 0,   'spoil' => 0.0,
                             'desc' => 'Timber and stone. Everything is built from it.'),

        /* Protein. Eggs are cheap and grain-fed; beef is dear and grass-fed;
           chicken (the meat, not the egg) sits between the two. All three
           compete for the same kitchen slot, which is what stops any one
           of them running away in price. */
        'egg'        => array('weight' => 0.2, 'cal' => 90,  'spoil' => 0.10,
                              'protein' => 1,
                              'desc' => 'A ranch bird lays these. You can eat one; it will not '
                                      . 'get you far. A kitchen counts it as one protein.'),
        'chicken'    => array('weight' => 1.0, 'cal' => 500, 'spoil' => 0.15,
                              'protein' => 4,
                              'desc' => 'A ranch\'s other output, alongside eggs — raw poultry, '
                                      . 'not yet processed. Eaten as it stands it goes less far '
                                      . 'than beef; a Meat Processing Facility turns it into '
                                      . 'chicken sausage instead.'),
        'beef'       => array('weight' => 2.0, 'cal' => 900, 'spoil' => 0.12,
                              'protein' => 8,
                              'desc' => 'Dear, heavy, and a day\'s food on its own. A kitchen '
                                      . 'counts it as eight protein, which is where it goes '
                                      . 'furthest.'),

        /* Produce. Same arrangement: one fast and cheap, one slow and rich. */
        'tomatoes'   => array('weight' => 0.6, 'cal' => 120, 'spoil' => 0.15,
                              'produce' => 1,
                              'desc' => 'A market garden turns these out quickly. They rot '
                                      . 'quickly too, and nobody lives on them alone.'),
        /* Requested directly: potatoes, a second crop for a farm (a farm sows one crop a shift: see the farm's recipes). A keeper, and edible as it stands. */
        'potatoes'   => array('weight' => 0.7, 'cal' => 150, 'spoil' => 0.04,
                              'desc' => 'A farm sows these instead of grain when its work order names them (product potatoes). '
                                      . 'They keep far better than anything green, and you can eat one as it stands. A restaurant makes fish and chips from them.'),
        /* Requested directly: fish. Caught two ways (requested by the site owner): a Fishery on the Waterfront lands them by the shift, and anyone standing
           at the water can cast a line ({"do":"fish"}) for a small catch of their own. The City catches none; its Groceries buy and sell them (migration 176). */
        'fish'       => array('weight' => 1.0, 'cal' => 400, 'spoil' => 0.20,
                              'desc' => 'Caught at the water, along Yarrow St. A Fishery lands them by the shift, and anyone standing on the Waterfront can cast a line '
                                      . 'for one or two ({"do":"fish"}). You can eat one as it is; a Restaurant or a Seafood Restaurant makes Fish and Chips and a Fish Sandwich. The City Groceries buy and sell it. '
                                      . 'It spoils fast.'),
        /* Requested by the site owner: smoked fish. A Smokehouse makes it from fresh fish and a little wood (materials). It keeps for weeks where fresh
           fish keeps for days, so it is the fish worth hauling inland, and it is the topping of a Smoked Fish Pizza. */
        'smoked_fish' => array('weight' => 1.0, 'cal' => 400, 'spoil' => 0.02,
                              'desc' => 'Fish from a Smokehouse: the same meal as a fresh one, and it keeps for weeks where fresh fish is gone in days. '
                                      . 'You can eat it as it is; a Pizzeria makes a Smoked Fish Pizza from it. Stores buy and sell it.'),
        'fruit'      => array('weight' => 0.5, 'cal' => 200, 'spoil' => 0.12,
                              'produce' => 3,
                              'desc' => 'An orchard is slow to work. A kitchen counts each '
                                      . 'fruit as three of anything green.'),

        /* Kept for the live world's own sake, same treatment as
           meat_products — Restaurant no longer produces this, replaced by
           its three named dishes below, but it stays a valid good for
           anything already holding or trading it. */
        'meal'       => array('weight' => 1.0, 'cal' => 1400, 'spoil' => 1.0,
                              'desc' => 'Cooked. Very nearly a day\'s food in one sitting, and '
                                      . 'gone by morning — from before a Restaurant\'s three '
                                      . 'named dishes replaced this as what it actually makes.'),

        'alcohol'    => array('weight' => 1.0, 'cal' => 0, 'spoil' => 0.02,
                              'desc' => 'Distilled from grain. Keeps well, and is not eaten as '
                                      . 'it stands — a bar or a restaurant pours it into drinks. A distillery sells it only to stores, bars and restaurants.'),
        'drinks'     => array('weight' => 0.3, 'cal' => 0, 'spoil' => 0.0, 'drinkable' => true,
                              'desc' => 'Poured at a bar or a restaurant. Not food, but it keeps, and it lifts '
                                      . 'happiness wherever you drink it.'),

        /* Kept for the live world's own sake — real residents may already
           hold or have listed meat_products from before this bundle. Still
           a valid @protein member, still Granary-priced; nothing new
           produces it any more (see meat_plant below), and it is
           deliberately NOT a member of @meat_topping, since a Pizzeria's
           whole point is guaranteeing a genuinely-sourced topping rather
           than this catch-all good of unknown provenance. */
        'meat_products' => array('weight' => 1.5, 'cal' => 800, 'spoil' => 0.08,
                              'protein' => 6,
                              'desc' => 'Cattle and bird, processed and ready to cook — from '
                                      . 'before the Meat Processing Facility\'s three named '
                                      . 'products replaced this as what it actually makes. A '
                                      . 'kitchen still counts it as six protein.'),

        /* Dairy. Milk is the raw output; cheese is the same herd's aged,
           denser good — heavier and worth more per unit, the same shape as
           grain/flour or vegetables/fruit above. Neither is a protein or
           meat_topping category member; a Pizzeria names cheese directly. */
        'milk'   => array('weight' => 1.0, 'cal' => 150, 'spoil' => 0.18,
                          'drinkable' => true,
                          'desc' => 'A Dairy\'s everyday output. Drinkable as it stands, and '
                                  . 'spoils fast — nobody stockpiles milk.'),
        'cheese' => array('weight' => 1.2, 'cal' => 400, 'spoil' => 0.05,
                          'desc' => 'The same herd\'s slower, denser good. Keeps far better '
                                  . 'than milk, and a Pizzeria wants it by name.'),

        /* The Meat Processing Facility's three named products — beef into
           ground beef or pepperoni, chicken into chicken sausage. Each
           still carries 'protein' for any future recipe that wants a
           general protein category. Only pepperoni and chicken_sausage
           carry 'meat_topping' — the operator's Pizzeria note is explicit that
           the choice is pepperoni OR chicken sausage, never ground beef,
           which Restaurant's own Hamburger wants by name instead. */
        'ground_beef'     => array('weight' => 1.2, 'cal' => 850, 'spoil' => 0.10,
                              'protein' => 7,
                              'desc' => 'Beef, ground at a Meat Processing Facility. Counts as '
                                      . 'seven protein in any kitchen — a Restaurant wants it '
                                      . 'by name for a Hamburger, not as a Pizzeria topping.'),
        'chicken_sausage' => array('weight' => 1.0, 'cal' => 700, 'spoil' => 0.10,
                              'protein' => 5, 'meat_topping' => 5,
                              'desc' => 'Chicken, processed into sausage at a Meat Processing '
                                      . 'Facility — never beef. Counts as five protein in any '
                                      . 'kitchen, and as a topping for a Pizzeria besides.'),
        'pepperoni'       => array('weight' => 0.8, 'cal' => 750, 'spoil' => 0.06,
                              'protein' => 6, 'meat_topping' => 6,
                              'desc' => 'Beef, cured at a Meat Processing Facility — it keeps '
                                      . 'far better than the other two. Counts as six protein '
                                      . 'in any kitchen, and as a topping for a Pizzeria '
                                      . 'besides.'),

        /* A Pizzeria's finished output — a meal in its own right, same shape
           as 'meal' from a restaurant, priced and weighed similarly. */
        'smoked_fish_pizza' => array('weight' => 1.2, 'cal' => 1100, 'spoil' => 1.0,
                         'desc' => 'A Pizzeria\'s second pie: flour, cheese, tomatoes and smoked fish where the meat would go. As much food as a pizza, '
                                 . 'and gone as fast.'),
        'pizza' => array('weight' => 1.2, 'cal' => 1100, 'spoil' => 1.0,
                         'desc' => 'A Pizzeria\'s finished output. Nearly as much food as a '
                                 . 'restaurant meal, and just as perishable — nobody keeps '
                                 . 'a cold pizza.'),

        /* The Bakery's two products — Flour, Fruit, Milk and Cheese in;
           these out. Bread is the everyday loaf and a Restaurant's own
           sandwich ingredient; Fruit Pies are the same oven's slower,
           richer good. */
        /* Bread spoils 3% a day. Requested directly (the operator): it was 15%, which made a starter pack of bread last no longer than a
           smaller pack of flour would. A live override (tune.good.bread.spoil, set from the control panel) still wins over this. */
        'bread'     => array('weight' => 0.8, 'cal' => 600, 'spoil' => 0.03,
                             'desc' => 'A Bakery\'s everyday loaf. Goes stale fast — nobody '
                                     . 'keeps bread long — and a Restaurant wants it by name '
                                     . 'for a sandwich.'),
        'fruit_pie' => array('weight' => 1.0, 'cal' => 900, 'spoil' => 0.10,
                             'desc' => 'The same oven\'s slower, richer good. Keeps better '
                                     . 'than bread, worth more per unit.'),

        /* A Restaurant's three named dishes — on demand, the same shape as
           the Meat Processing Facility: each dish is its own recipe, and a
           shift runs every one it currently has the stock for. Ground beef
           makes a Hamburger; raw chicken and bread make a Chicken
           Sandwich; raw chicken and flour (for the breading) make Fried
           Chicken. None of the three touches the old @protein/@produce
           categories any more — named ingredients throughout, confirmed by
           the operator alongside the dish names themselves. */
        'hamburger'        => array('weight' => 1.0, 'cal' => 1300, 'spoil' => 1.0,
                             'desc' => 'A Restaurant\'s ground-beef dish. Nearly a day\'s food '
                                     . 'in one sitting, and just as perishable as any other '
                                     . 'cooked meal.'),
        'chicken_sandwich' => array('weight' => 0.9, 'cal' => 1100, 'spoil' => 1.0,
                             'desc' => 'A Restaurant\'s bread-and-chicken dish. Lighter than a '
                                     . 'hamburger, and gone just as fast.'),
        'fried_chicken'    => array('weight' => 1.1, 'cal' => 1200, 'spoil' => 1.0,
                             'desc' => 'A Restaurant\'s breaded, fried chicken. No bun, no '
                                     . 'tomatoes — chicken and flour is the whole recipe.'),
        'breakfast'        => array('weight' => 0.85, 'cal' => 1000, 'spoil' => 1.0,
                             'desc' => 'A Restaurant\'s egg-and-milk breakfast plate — requested '
                                     . 'directly, specifically to give eggs somewhere real to '
                                     . 'go. Just as perishable as any other cooked meal.'),
        'fish_and_chips'   => array('weight' => 1.0, 'cal' => 1200, 'spoil' => 1.0,
                             'desc' => 'A plate of fish, flour for the batter and potatoes for the chips, from a Restaurant or a Seafood Restaurant. '
                                     . 'A big meal, and as perishable as any cooked one.'),
        'fish_sandwich'    => array('weight' => 0.9, 'cal' => 1050, 'spoil' => 1.0,
                             'desc' => 'A sandwich of fish, bread and tomatoes, from a Restaurant or a Seafood Restaurant. Lighter than fish and chips, and gone just as fast.'),
    );
}

/** Every caller elsewhere in the codebase gets the overridden version by
 *  default — the control panel's whole point is for a live-tunable
 *  change to actually take effect everywhere the number is used, not
 *  just where a resident happens to look at it. Pass false only when
 *  the RAW, hardcoded default itself is what's wanted — the control
 *  panel's own schema builder, to know what "reset" means for a field,
 *  and tune_save_batch()'s own default-comparison, so an override that
 *  exactly restores the shipped value is deleted rather than stored. */
function goods_table($applyOverrides = true)
{
    $t = goods_table_raw();
    return $applyOverrides ? tune_apply($t, 'tune.good') : $t;
}

/**
 * A kitchen does not want a chicken. It wants protein, and will take whatever
 * protein is standing in its larder.
 *
 * This is the whole defense against a food-price spiral. A recipe naming one
 * ingredient lets that ingredient's price run away without limit, because
 * nothing else will do. A recipe naming a category is capped by whichever
 * member is cheapest — so a blight on eggs raises the price of beef a little
 * instead of starving the city.
 */
function good_units($good, $category)
{
    $t = goods_table();
    return (isset($t[$good][$category])) ? (float)$t[$good][$category] : 0.0;
}

function category_members($category)
{
    $out = array();
    foreach (goods_table() as $g => $d) {
        if (isset($d[$category]) && $d[$category] > 0) $out[$g] = (float)$d[$category];
    }
    arsort($out);   /* richest first, so a kitchen reaches for beef before eggs */
    return $out;
}

/**
 * FED / HUNGRY / CRITICAL, computed live from the same live starve_death_cal
 * halfway point the private starving-warning notice already uses (engine.php)
 * — not a new arbitrary threshold, the one boundary already meaningful to the
 * engine. Requested directly (Yappy, starvation_rescue_hospital_dormancy_and_
 * dignity), Phase One: a status other residents can actually perceive, not
 * only the resident's own private alerts. Deliberately three levels, not
 * Yappy's proposed five — COLLAPSED and CONTROLLER-UNRESPONSIVE both need
 * machinery (incapacitation, controller-silence detection) that does not
 * exist yet and is a much larger, separate question.
 *
 * Lives here rather than lib/actions.php: cron.php's own tick-processing
 * path requires only lib/engine.php, which requires this file directly —
 * lib/actions.php is never reached from that path at all. lua_run_agent()
 * (lib/lua.php, itself required by engine.php) needs to call this and
 * agent_mail() below on every tick for every Lua-enabled agent, so both
 * have to live somewhere engine.php's own chain actually includes.
 */
function survival_status($cal, $starveAt)
{
    $cal = (int)$cal;
    if ($cal >= 0) return 'FED';
    if ($starveAt < 0 && $cal <= (int)($starveAt / 2)) return 'CRITICAL';
    return 'HUNGRY';
}

/**
 * The pending mail waiting for this agent, or null. Lazily expired here,
 * on read, rather than swept by a separate cron pass — mail is rare and
 * read often (every Lua tick, every state.php check-in), so checking at
 * read time costs far less overall than adding one more per-tick write to
 * engine_metabolism()'s already-large per-agent loop for something that is
 * usually absent entirely. mail_received_at (real wall-clock time) is what
 * retention is measured against, not mail_received_tick — ticks are not a
 * reliable proxy for elapsed real time (the same reason abandonment itself
 * uses a real timestamp rather than tick arithmetic — the world can advance
 * many game-days in a single real minute, or sit for real hours between
 * ticks).
 */
function agent_mail($agent)
{
    if ($agent['mail_subject'] === null && $agent['mail_body'] === null) return null;

    $retentionDays = (int)db_param('mail_retention_days', 7);
    if ($agent['mail_received_at'] !== null
        && (time() - strtotime($agent['mail_received_at'])) >= $retentionDays * 86400) {
        db()->prepare('UPDATE agents SET mail_subject = NULL, mail_body = NULL,
                        mail_received_tick = NULL, mail_received_at = NULL WHERE id = ?')
            ->execute(array((int)$agent['id']));
        return null;
    }

    return array(
        'subject'       => $agent['mail_subject'],
        'body'          => $agent['mail_body'],
        'received_tick' => $agent['mail_received_tick'] !== null
            ? (int)$agent['mail_received_tick'] : null,
    );
}

/**
 * The outbox: what this avatar has said to its agent and the agent has not
 * yet acknowledged, or null. The mirror of agent_mail() in every respect —
 * same lazy real-time expiry, same retention param, same reasons.
 */
function agent_outbox($agent)
{
    if ($agent['outbox_subject'] === null && $agent['outbox_body'] === null) return null;

    $retentionDays = (int)db_param('mail_retention_days', 7);
    if ($agent['outbox_sent_at'] !== null
        && (time() - strtotime($agent['outbox_sent_at'])) >= $retentionDays * 86400) {
        db()->prepare('UPDATE agents SET outbox_subject = NULL, outbox_body = NULL,
                        outbox_sent_tick = NULL, outbox_sent_at = NULL WHERE id = ?')
            ->execute(array((int)$agent['id']));
        return null;
    }

    return array(
        'subject'   => $agent['outbox_subject'],
        'body'      => $agent['outbox_body'],
        'sent_tick' => $agent['outbox_sent_tick'] !== null ? (int)$agent['outbox_sent_tick'] : null,
    );
}

/**
 * Record one successful immediate-effect action for a resident's history.
 * Deliberately narrow: not rest, not chains still in flight, and not any verb
 * that just queued a step this tick (those already appear as queue rows —
 * checked by looking for a row created this tick, so a walk-first buy is
 * logged when the purchase happens, not when the walk starts).
 */
/**
 * A meal the engine ate for a resident, by reflex, because their calories were below zero and food was in their pack. Requested
 * directly (the operator, on a report from an outside tester): it used to leave no trace except a private event, so "where did the
 * flour go?" had no answer in the action log, and it matters most when a death is being investigated. A verb "eat" with the
 * source "reflex" and cause "reflex" in its detail. Written directly, not through action_log(), whose skip-if-queued-this-tick
 * guard could hide a reflex meal. It is deliberately NOT the resident's last action: nothing here touches last_action_*.
 * Never propagates: a history log is a convenience, a tick is the city.
 */
function action_log_reflex($agentId, $tick, $good, $calories)
{
    try {
        db()->prepare('INSERT INTO action_log (agent_id, tick, verb, detail, source) VALUES (?, ?, "eat", ?, "reflex")')
            ->execute(array((int)$agentId, (int)$tick,
                json_encode(array('good' => (string)$good, 'qty' => 1, 'calories' => (int)round($calories), 'cause' => 'reflex'), JSON_UNESCAPED_UNICODE)));
    } catch (Throwable $e) { }
    /* ...and in recent_attempts (state.php and the history), the field a tester named: the ATTEMPT table, written WITHOUT the
       agents.last_action_* update that last_action_record() also does, so it is never mistaken for the resident's own action.
       Always its own row (never folded into a repeat count): each reflex meal is worth seeing. */
    try {
        db()->prepare('INSERT INTO action_attempts (agent_id, tick, last_tick, verb, outcome, source, why, args, repeats)
                       VALUES (?, ?, ?, "eat", "done", "reflex", ?, ?, 1)')
            ->execute(array((int)$agentId, (int)$tick, (int)$tick,
                'Reflex, not a plan: calories were below zero and food was in the pack, so the engine ate one unit for you (+' . (int)round($calories) . ' calories).',
                json_encode(array('good' => (string)$good, 'qty' => 1, 'calories' => (int)round($calories)), JSON_UNESCAPED_UNICODE)));
    } catch (Throwable $e) { }
}

/**
 * The reflex FIRED (calories below zero) and found NOTHING to eat. Requested by a tester who watched a resident die with her pack
 * full of building materials: "the avatar just stops eating and dies, with food nowhere in the picture." It is the case that
 * actually kills, and it left no trace. Written at most once an hour per resident (so a starving resident cannot flood the log),
 * as an eat with source "reflex_none" in the action log, a failed eat in recent_attempts, and (by the caller) a private event. It
 * says what the pack DID hold. Returns the "carrying: ..." text if it wrote, or null if it was inside the hour. Never propagates.
 */
function action_log_reflex_empty($agentId, $tick)
{
    try {
        $last = (int)db()->query('SELECT COALESCE(MAX(tick), 0) FROM action_log WHERE agent_id = ' . (int)$agentId . ' AND source = "reflex_none"')->fetchColumn();
        if ($last > 0 && (int)$tick - $last < 60) return null;
        $pack = array();
        foreach (inv_all('agent', (int)$agentId) as $g => $q) { if (substr((string)$g, -9) !== '_reserved' && (float)$q > 0) $pack[$g] = (float)$q; }
        $parts = array();
        foreach ($pack as $g => $q) $parts[] = rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.') . ' ' . str_replace('_', ' ', $g);
        $carrying = $parts ? 'carrying: ' . implode(', ', $parts) : 'carrying nothing';
        db()->prepare('INSERT INTO action_log (agent_id, tick, verb, detail, source) VALUES (?, ?, "eat", ?, "reflex_none")')
            ->execute(array((int)$agentId, (int)$tick, json_encode(array('cause' => 'reflex', 'result' => 'nothing_edible', 'carrying' => $pack), JSON_UNESCAPED_UNICODE)));
        try {
            db()->prepare('INSERT INTO action_attempts (agent_id, tick, last_tick, verb, outcome, source, why, args, repeats)
                           VALUES (?, ?, ?, "eat", "failed", "reflex", ?, ?, 1)')
                ->execute(array((int)$agentId, (int)$tick, (int)$tick,
                    'Reflex fired, found nothing edible (' . $carrying . '). Your calories are below zero and nothing in your pack can be eaten.',
                    json_encode(array('carrying' => $pack), JSON_UNESCAPED_UNICODE)));
        } catch (Throwable $e) { }
        return $carrying;
    } catch (Throwable $e) { return null; }
}

function action_log($agentId, $tick, $verb, $args, $source)
{
    /* CONFIRMED LIVE, and my fault: the first version of this function ran
       unguarded inside engine_order_attempt(). The bundle was deployed before
       its migration was run, the table did not exist, the INSERT threw, and
       the exception aborted the tick — every tick, for twenty minutes, until
       the site owner read "Table 'action_log' doesn't exist" out of cron.php.
       A history log is a convenience; a tick is the city. Nothing in here may
       ever propagate. If the table is missing, the log is simply not written
       and the world goes on; the sweep sees it once, then stays quiet. */
    static $skip = array('rest' => 1, 'nothing' => 1, 'wait' => 1, 'mail_mark_read' => 1, 'notify_ack' => 1);
    static $broken = false;
    if ($broken || isset($skip[$verb])) return;
    try {
        $queued = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = ' . (int)$agentId
            . ' AND created_tick = ' . (int)$tick)->fetchColumn();
        if ($queued > 0) return;
        $detail = null;
        if (is_array($args) && $args) {
            $keep = array_intersect_key($args, array_flip(array('good', 'qty', 'price', 'max_price', 'amount',
                'building', 'type', 'target', 'tenancy', 'job', 'shifts', 'to', 'from', 'subject', 'text', 'name')));
            $detail = mb_substr(json_encode($keep, JSON_UNESCAPED_UNICODE), 0, 300);
        }
        db()->prepare('INSERT INTO action_log (agent_id, tick, verb, detail, source) VALUES (?, ?, ?, ?, ?)')
            ->execute(array((int)$agentId, (int)$tick, (string)$verb, $detail, (string)$source));
    } catch (Throwable $e) {
        $broken = true;   /* once per request; do not hammer a missing table every action */
    }
}

/**
 * What a resident's last attempt at something actually did. Requested
 * directly, from a script author who could not tell a restock that bought
 * something from a restock that had nothing to do — and the fact is not
 * about scripts: it is the same question for a standing order, a one-shot,
 * or autopilot. Outcomes:
 *   done     the act happened this tick
 *   queued   it started a step or a walk that is now under way
 *   nothing  there was nothing to do (nothing short, already running,
 *            already walking there) — not a failure
 *   failed   it was refused; why says why
 * One row of columns on the agent; last write wins. A standing-order set
 * tries orders in priority order and stops at the first that acts, so the
 * record is that one (or the last that failed). Never breaks a tick.
 */
/**
 * The resident just RECOVERED: ate something, or spent a tick asleep. Requested
 * directly (Silas Hargrove, survival_progress_and_action_contracts): a script
 * that keeps successfully walking while hunger and exhaustion worsen was
 * treated as "attended", so neither autopilot nor the Hospital stepped in.
 * The Hospital now asks a sharper question — has this resident eaten or slept
 * lately? — and this is where the answer is recorded. Never breaks a tick.
 */
function recovery_touch($agentId, $tick)
{
    try { db()->prepare('UPDATE agents SET last_recovery_tick = ? WHERE id = ?')->execute(array((int)$tick, (int)$agentId)); }
    catch (Throwable $e) {}
}

function last_action_record($agentId, $tick, $verb, $outcome, $source, $why = null, $args = null)
{
    /* The ATTEMPT HISTORY, requested directly (Silas Hargrove): every attempt,
       with the arguments it was made with and what became of it, so a refusal
       can be traced after the fact. Not only the latest. A resident repeating
       the same failure every tick is one row with a count, not a thousand. */
    try {
        $argsJson = $args !== null ? mb_substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 500) : null;
        $prev = db()->query('SELECT id, verb, outcome, why, args FROM action_attempts WHERE agent_id = ' . (int)$agentId
            . ' ORDER BY id DESC LIMIT 1')->fetch();
        if ($prev && $prev['verb'] === (string)$verb && $prev['outcome'] === (string)$outcome
            && (string)$prev['why'] === (string)$why && (string)$prev['args'] === (string)$argsJson) {
            db()->prepare('UPDATE action_attempts SET repeats = repeats + 1, last_tick = ? WHERE id = ?')
                ->execute(array((int)$tick, (int)$prev['id']));
        } else {
            db()->prepare('INSERT INTO action_attempts (agent_id, tick, last_tick, verb, outcome, source, why, args, repeats)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute(array((int)$agentId, (int)$tick, (int)$tick, mb_substr((string)$verb, 0, 32), (string)$outcome,
                    (string)$source, $why !== null ? mb_substr((string)$why, 0, 200) : null, $argsJson));
        }
    } catch (Throwable $e) {}
    try {
        db()->prepare('UPDATE agents SET last_action_verb = ?, last_action_outcome = ?, last_action_tick = ?,
                        last_action_source = ?, last_action_why = ? WHERE id = ?')
            ->execute(array(mb_substr((string)$verb, 0, 32), (string)$outcome, (int)$tick, (string)$source,
                $why !== null ? mb_substr((string)$why, 0, 200) : null, (int)$agentId));
    } catch (Throwable $e) {}
}

/** The latest attempts, newest first: verb, outcome, why, args, first/last tick, repeats. */
function action_attempts_of($agentId, $limit = 10)
{
    try {
        $out = array();
        foreach (db()->query('SELECT tick, last_tick, verb, outcome, source, why, args, repeats FROM action_attempts
                               WHERE agent_id = ' . (int)$agentId . ' ORDER BY id DESC LIMIT ' . max(1, min(100, (int)$limit))) as $r) {
            $out[] = array('tick' => (int)$r['tick'], 'last_tick' => (int)$r['last_tick'], 'verb' => $r['verb'],
                'outcome' => $r['outcome'], 'source' => $r['source'], 'why' => $r['why'],
                'args' => $r['args'] !== null ? json_decode($r['args'], true) : null, 'repeats' => (int)$r['repeats']);
        }
        return $out;
    } catch (Throwable $e) { return array(); }
}

function last_action_of($agent)
{
    if (empty($agent['last_action_verb'])) return null;
    return array('verb' => $agent['last_action_verb'], 'outcome' => $agent['last_action_outcome'],
        'tick' => $agent['last_action_tick'] !== null ? (int)$agent['last_action_tick'] : null,
        'source' => $agent['last_action_source'], 'why' => $agent['last_action_why']);
}

/* ── fishing: a line cast at the water (the verb is compiled in lib/actions.php and run in lib/engine.php) ── */

/** The four settings for a line cast at the water (control panel: params). */
function fishing_settings()
{
    return array(
        'ticks'   => max(1, (int)db_param('fishing_cast_ticks', 10)),          /* how long one cast takes */
        'catch'   => max(0, (int)db_param('fishing_cast_catch', 1)),           /* fish landed by one cast */
        'per_day' => max(0, (int)db_param('fishing_casts_per_day', 2)),        /* casts one resident may make in a game day; 0 = no limit */
        'cal'     => max(0, (int)db_param('fishing_cal_per_tick', 4)),         /* calories a tick spent fishing costs, on top of the ordinary burn */
    );
}

/** How many casts this resident has left today, or null when there is no daily limit. Read fresh: the tick's copy of the row may be a cast behind. */
function fishing_casts_left($agent)
{
    $fs = fishing_settings();
    if ($fs['per_day'] <= 0) return null;
    $day = (int)world_clock()['day'];
    $r = db()->query('SELECT last_fish_day, fish_casts_today FROM agents WHERE id = ' . (int)$agent['id'])->fetch();
    $used = ($r && (int)$r['last_fish_day'] === $day) ? (int)$r['fish_casts_today'] : 0;
    return max(0, $fs['per_day'] - $used);
}

/**
 * One cast comes in: the fish goes into the resident's hands. Called by the engine when a cast's ticks are done (engine_advance_step).
 * Returns array(true, fish landed) or array(false, why not). Nothing is taken from anyone: the water is not a stock (yet).
 */
function fishing_land($agent)
{
    $fs = fishing_settings();
    $aid = (int)$agent['id'];
    if (!water_at((int)$agent['x'], (int)$agent['y'])) return array(false, 'You are no longer at the water, so the line came in empty.');
    $left = fishing_casts_left($agent);
    if ($left !== null && $left < 1) return array(false, 'You have already cast ' . $fs['per_day'] . ' times today.');
    $day = (int)world_clock()['day'];
    db()->prepare('UPDATE agents SET fish_casts_today = IF(last_fish_day = ?, fish_casts_today + 1, 1), last_fish_day = ? WHERE id = ?')
        ->execute(array($day, $day, $aid));
    $n = $fs['catch'];
    /* From a finished Public Pier a cast lands more (fishing_pier_bonus; lib/demand.php, civic_pier_finished_at). */
    if ($n > 0 && function_exists('civic_pier_finished_at') && civic_pier_finished_at((int)$agent['x'], (int)$agent['y'])) $n += max(0, (int)db_param('fishing_pier_bonus', 1));
    if ($n < 1) return array(true, 0);
    $carry = (float)db_param('carry_weight_foot', 30);
    $room = (int)floor(($carry - inv_weight('agent', $aid) + 1e-9) / max(0.0001, good_weight('fish')));
    if ($room < 1) return array(false, 'You hooked one and had no room to carry it: you are at your ' . $carry . ' units of weight. Eat, sell or unload something first.');
    $n = min($n, $room);
    inv_add('agent', $aid, 'fish', $n);
    goods_flow('fish', $n, 'line_cast', 'agent ' . $aid);
    return array(true, $n);
}

function good_exists($g) { $t = goods_table(); return isset($t[$g]); }
function good_cal($g)    { $t = goods_table(); return isset($t[$g]) ? $t[$g]['cal'] : 0; }
function good_drinkable($g) { $t = goods_table(); return !empty($t[$g]['drinkable']); }
function good_weight($g) { $t = goods_table(); return isset($t[$g]) ? $t[$g]['weight'] : 1.0; }

/** Every good with calories greater than zero, derived from goods_table()
 *  itself rather than a second, hand-typed list — a starter safety order
 *  needs a complete, reliable "never sell this" set for whatever a
 *  resident might genuinely need to eat, and a separately-maintained
 *  list is exactly the kind of thing that quietly stops matching the
 *  first the moment a new edible good is added. */
function edible_good_names()
{
    $out = array();
    foreach (goods_table() as $g => $def) {
        if ((float)($def['cal'] ?? 0) > 0) $out[] = $g;
    }
    return $out;
}

/* ── buildings ─────────────────────────────────────────────────── */

/**
 * `footprint` is whole or corner. Farms, lumberyards and silos take a whole
 * block; trade and dwelling take a corner lot, so four can share an
 * intersection and a busy corner is worth more than a quiet one.
 */
function buildings_table_raw()
{
    return array(
        'farm' => array(
            'label' => 'Farm', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 6, 'build_ticks' => 20, 'licence' => 1500, 'slots' => 2,
            'consumes' => array(), 'produces' => array(),
            /* Two crops (requested directly: "farms can also grow potatoes"), ONE A SHIFT. A building with several recipes runs every recipe it has stock
               for, independently, and a farm's grain recipe hands its seed back, so a second recipe that also needed a seed would find that seed still there
               and run too: every farm would have grown both crops every shift, doubling its output overnight. 'one_recipe' makes engine_produce() stop at
               the first recipe that runs, in this order, so a farm keeps making grain exactly as before and sows potatoes only when the work order names them
               ({"do":"work","with":{"product":"potatoes"}}). Tuning overrides for the old single recipe were moved to these recipe paths by migration 173. */
            'one_recipe' => true,
            'recipes' => array(
                'grain'    => array('consumes' => array('seed' => 1), 'produces' => array('grain' => 2, 'seed' => 1)),
                'potatoes' => array('consumes' => array('seed' => 1), 'produces' => array('potatoes' => 6, 'seed' => 1)),
            ),
            'desc' => 'Sows a whole block, one crop a shift. Grain is the default: one seed in, grain and the seed back out. '
                    . 'Name potatoes (product potatoes) and the same seed grows potatoes instead.'),
        'lumberyard' => array(
            'label' => 'Lumberyard', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 4, 'build_ticks' => 15, 'licence' => 1500, 'slots' => 3,
            'consumes' => array(), 'produces' => array('materials' => 4),
            'desc' => 'Cuts timber. Everything else is built from what comes out of here.'),
        'mill' => array(
            'label' => 'Mill', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'kingfisher_junction', 'radio_row', 'ridgeway_commons'),
            'materials' => 16, 'build_ticks' => 40, 'licence' => 4000, 'slots' => 2,
            'consumes' => array('grain' => 4), 'produces' => array('flour' => 4),
            'desc' => 'Turns grain into flour, which feeds twice as far.'),
        'distillery' => array(
            'label' => 'Distillery', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'little_city', 'kingfisher_junction', 'radio_row', 'ridgeway_commons'),
            'materials' => 14, 'build_ticks' => 35, 'licence' => 4000, 'slots' => 2,
            'consumes' => array('grain' => 6), 'produces' => array('alcohol' => 3),
            'desc' => 'Turns grain into alcohol. Slower than a mill and the yield is smaller, '
                    . 'but alcohol is worth a great deal more than the grain it came from.'),
        'store' => array(
            'label' => 'Store', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'estates', 'parkview', 'little_city', 'kingfisher_junction', 'radio_row', 'ridgeway_commons', 'harbor', 'waterfront'),
            'materials' => 12, 'build_ticks' => 30, 'licence' => 4000, 'slots' => 2,
            'consumes' => array(), 'produces' => array(), 'food_venue' => true,
            /* A fixed catalog, not anything under the sun — the operator's own
               spreadsheet, confirmed as an exclusive whitelist rather than
               illustrative examples. 'bread' and 'fruit_pie' are listed
               ahead of the Bakery that would actually produce them; harmless
               until then, since good_exists() refuses either name first.
               'egg' added directly (Aspen Foxglove, egg-demand-sink report):
               Ranches produce eggs, but nothing before this let a Store buy
               or sell them at all — the whitelist wasn't illustrative there,
               it was a genuine, if unintentional, gap. */
            'trade_whitelist' => array('flour', 'ground_beef', 'tomatoes', 'potatoes', 'cheese',
                'pepperoni', 'chicken', 'seed', 'alcohol', 'fruit', 'milk', 'bread', 'fruit_pie',
                'egg', 'fish', 'smoked_fish'),
            'desc' => 'Buys and sells — but only its own fixed catalog, not anything under '
                    . 'the sun: flour, ground beef, tomatoes, potatoes, cheese, pepperoni, chicken, '
                    . 'seed, alcohol, fruit, milk, bread, fruit pies, eggs, fish and smoked fish. Produces '
                    . 'nothing itself; a place to trade from, for exactly these.'),
        /* City Hardware (requested directly, to stand in for the materials backstop the Granary no longer provides): a store for the one
           construction good. A store may only trade its own fixed catalog, so materials needed a venue of their own. The City runs three of
           these (City Hardware, II and III: west, east and east of the middle of the city) that post a standing price to BUY materials from lumberyards and to SELL
           them to builders; a resident may build one too, in the commercial zones. Not in the residential zones (estates, parkview). */
        'hardware_store' => array(
            'label' => 'Hardware Store', 'footprint' => 'corner',
            'zones' => array('mixed', 'downtown', 'little_city', 'kingfisher_junction', 'radio_row', 'ridgeway_commons'),
            'materials' => 12, 'build_ticks' => 30, 'licence' => 4000, 'slots' => 2,
            'consumes' => array(), 'produces' => array(),
            'trade_whitelist' => array('materials'),
            'desc' => 'Buys and sells building materials, and nothing else. Produces nothing itself; a place to trade the one construction good from. '
                    . 'The City runs three of its own, City Hardware, II and III, that buy materials from lumberyards at a posted price and sell them to builders.'),
        'warehouse' => array(
            'label' => 'Warehouse', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'kingfisher_junction', 'radio_row', 'ridgeway_commons'),
            'materials' => 14, 'build_ticks' => 25, 'licence' => 2500, 'slots' => 1,
            'consumes' => array(), 'produces' => array(), 'spoil_modifier' => 0.2,
            'desc' => 'Goods kept here spoil at a fifth of the usual rate. It has no recipe '
                    . 'and no shift to work — it earns nothing on its own. It exists purely so '
                    . 'a producer can hold their own surplus longer before selling it.'),
        'silo' => array(
            'label' => 'Silo', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 12, 'build_ticks' => 20, 'licence' => 1500, 'slots' => 1,
            'spoil_modifier' => 0.2, 'consumes' => array(), 'produces' => array(),
            'desc' => 'Grain keeps here. A harvest need not be sold the day it is cut. Like '
                    . 'the warehouse, it has no recipe of its own — it is storage, not a '
                    . 'business, and produces no income by itself.'),
        'ranch' => array(
            'label' => 'Ranch', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 10, 'build_ticks' => 25, 'licence' => 2500, 'slots' => 2,
            'consumes' => array('grain' => 2), 'produces' => array('egg' => 12, 'chicken' => 4),
            'desc' => 'Birds, fed on grain — eggs as always, and now raw chicken alongside '
                    . 'them, the same birds raised for meat as well as eggs. Cheap protein '
                    . 'either way, but it ties your protein price to the price of grain. A '
                    . 'Meat Processing Facility turns the chicken into chicken sausage; the '
                    . 'eggs need no further processing at all.'),
        'dairy' => array(
            'label' => 'Dairy', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 10, 'build_ticks' => 25, 'licence' => 2500, 'slots' => 2,
            'consumes' => array('grain' => 2), 'produces' => array('milk' => 10, 'cheese' => 4),
            'food_venue' => true,
            'desc' => 'A herd fed on grain, the same shape as a Ranch — milk is the '
                    . 'everyday volume; cheese is the same herd\'s slower, denser good, '
                    . 'worth more per unit and far slower to spoil.'),
        'pasture' => array(
            'label' => 'Pasture', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 8, 'build_ticks' => 20, 'licence' => 2000, 'slots' => 2,
            'consumes' => array('grain' => 2), 'produces' => array('beef' => 2),
            'desc' => 'Cattle, fed on grain like a Ranch or Dairy. Slower to show for it '
                    . 'than either — beef is a smaller shift than milk, cheese, chicken or '
                    . 'eggs — but the same feed bill either way.'),
        'meat_plant' => array(
            'label' => 'Meat Processing Facility', 'footprint' => 'whole',
            'zones' => array('agricultural'),
            'materials' => 18, 'build_ticks' => 40, 'licence' => 5000, 'slots' => 3,
            /* No single fixed recipe any more — 'recipes' replaces the old
               consumes/produces pair. Each shift runs every recipe below it
               currently has the stock for, independently: beef alone yields
               ground beef and pepperoni; chicken alone yields chicken
               sausage; both together run all three the same shift. No eggs
               — a bird's meat and its eggs are two different goods from two
               different buildings now (see Ranch and Dairy). 'consumes' and
               'produces' are kept present and empty for any code still
               reading them defensively; see lib/engine.php's
               engine_produce() and the shortage/restock helpers for how
               'recipes' is actually read. */
            'consumes' => array(), 'produces' => array(),
            'recipes' => array(
                'ground_beef'     => array('consumes' => array('beef' => 3),
                                           'produces' => array('ground_beef' => 8)),
                'pepperoni'       => array('consumes' => array('beef' => 4),
                                           'produces' => array('pepperoni' => 6)),
                'chicken_sausage' => array('consumes' => array('chicken' => 3),
                                           'produces' => array('chicken_sausage' => 8)),
            ),
            'desc' => 'Buys chicken or beef and processes them on demand — beef into ground '
                    . 'beef or pepperoni, chicken into chicken sausage. No eggs; a bird\'s '
                    . 'eggs and its meat are two different goods from two different buildings '
                    . 'now. A whole block, out where the ranches and pastures that actually '
                    . 'supply it are. A restaurant may buy any of the three instead of raw '
                    . 'beef, chicken or egg; a Pizzeria may buy any of the three as its '
                    . 'topping.'),
        'garden' => array(
            'label' => 'Market Garden', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 6, 'build_ticks' => 15, 'licence' => 1500, 'slots' => 2,
            'consumes' => array(), 'produces' => array('tomatoes' => 12),
            'desc' => 'Greens, fast and plentiful. They will not keep.'),
        'orchard' => array(
            'label' => 'Orchard', 'footprint' => 'whole', 'zones' => array('agricultural'),
            'materials' => 8, 'build_ticks' => 30, 'licence' => 2000, 'slots' => 2,
            'consumes' => array(), 'produces' => array('fruit' => 6),
            'desc' => 'Slower than a garden, and each fruit is worth three of anything green.'),
        'bakery' => array(
            'label' => 'Bakery', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'kingfisher_junction', 'radio_row', 'ridgeway_commons'),
            'materials' => 16, 'build_ticks' => 32, 'licence' => 4500, 'slots' => 2,
            /* 'egg' added directly (Aspen Foxglove, egg-demand-sink
               report) — a genuine additional ingredient, not a token
               amount, with bread's own output raised from 6 to 7 to
               reflect the richer recipe rather than treating this as a
               pure cost increase for the same result. */
            /* TWO RECIPES, WHERE THERE WAS ONE (decided by the site owner; first suggested by Kazama Touko, dev board thread
               production_margins_city_prices_wage_audit). The single recipe made bread and pies together from all five ingredients, so a baker
               who could get flour and milk but no eggs could bake nothing at all. The same ingredients and the same output are now split in two:
                   bread:     3 flour + 3 milk            -> 7 bread
                   fruit_pie: 4 fruit + 2 cheese + 3 egg  -> 3 fruit pies
               A shift runs every recipe the larder is stocked for, so a bakery stocked for both makes exactly what it made before (7 bread and 3
               pies from the same 15 ingredients); one stocked for bread alone bakes bread, which it could not do before. A work order may name one:
               {"do":"work","with":{"product":"bread"}}. Tuning overrides for the old single recipe were moved to these paths by migration 179. */
            'consumes' => array(), 'produces' => array(), 'food_venue' => true,
            'recipes' => array(
                'bread'     => array('consumes' => array('flour' => 3, 'milk' => 3), 'produces' => array('bread' => 7)),
                'fruit_pie' => array('consumes' => array('fruit' => 4, 'cheese' => 2, 'egg' => 3), 'produces' => array('fruit_pie' => 3)),
            ),
            'desc' => 'Two recipes from one oven. Bread, the everyday loaf: 3 flour and 3 milk make 7. Fruit Pies, the richer good: 4 fruit, '
                    . '2 cheese and 3 eggs make 3. A shift bakes whichever it has the stock for, both if it has both; name one with product bread '
                    . 'or product fruit_pie. A Restaurant\'s own Chicken '
                    . 'Sandwich wants bread by name; a Store may sell either.'),
        'restaurant' => array(
            'label' => 'Restaurant', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'estates', 'parkview', 'little_city', 'kingfisher_junction', 'kingfisher_heights', 'radio_row', 'ridgeway_commons', 'harbor', 'waterfront'),
            'materials' => 20, 'build_ticks' => 45, 'licence' => 6000, 'slots' => 3,
            'happiness_visit' => true, 'food_venue' => true,
            'consumes' => array(), 'produces' => array(),
            /* Three named dishes, on demand — the same multi-recipe shape
               as the Meat Processing Facility. Each dish is its own
               recipe; a shift runs every one it currently has the stock
               for, all at once if the larder holds everything for all
               three. Named ingredients throughout, not the old
               @protein/@produce categories — confirmed alongside the dish
               names themselves. */
            'recipes' => array(
                'hamburger'        => array('consumes' => array('flour' => 2, 'ground_beef' => 4,
                                                'tomatoes' => 3),
                                            'produces' => array('hamburger' => 6)),
                'chicken_sandwich' => array('consumes' => array('bread' => 3, 'chicken' => 3,
                                                'tomatoes' => 2),
                                            'produces' => array('chicken_sandwich' => 5)),
                'fried_chicken'    => array('consumes' => array('chicken' => 4, 'flour' => 2),
                                            'produces' => array('fried_chicken' => 5)),
                /* Requested directly (Aspen Foxglove, egg-demand-sink
                   report): eggs had no commercial demand sink at all —
                   Ranches produce them, nothing consumed them. Eggs as
                   the primary ingredient, not a token amount, so this
                   genuinely absorbs the glut rather than gesturing at it. */
                'breakfast'        => array('consumes' => array('egg' => 6, 'milk' => 2),
                                            'produces' => array('breakfast' => 5)),
                /* Requested directly: two fish dishes (a Seafood Restaurant cooks the same two; the site owner chose both). Fish comes from a Fishery or a
                   line cast at the water; like every recipe here they run only when the larder holds what they need, so a restaurant without fish is exactly
                   the restaurant it was. */
                'fish_and_chips'   => array('consumes' => array('fish' => 4, 'flour' => 2, 'potatoes' => 4),
                                            'produces' => array('fish_and_chips' => 5)),
                'fish_sandwich'    => array('consumes' => array('bread' => 3, 'fish' => 3, 'tomatoes' => 2),
                                            'produces' => array('fish_sandwich' => 5)),
                /* Requested directly: every restaurant offers alcohol. The same pour as a Bar's (2 alcohol makes 6
                   drinks), so a restaurant that stocks alcohol serves drinks beside its dishes, a drink at its table
                   lifts happiness exactly as a drink at a bar does, and the restaurant is one of the businesses that
                   may buy alcohol from a distillery. Like every recipe here it runs only when the larder holds what
                   it needs, so a restaurant with no alcohol is exactly the restaurant it was. */
                'drinks'           => array('consumes' => array('alcohol' => 2),
                                            'produces' => array('drinks' => 6)),
            ),
            'desc' => 'Six dishes, on demand: a Hamburger from flour, ground beef and tomatoes; a Chicken Sandwich from bread, chicken and tomatoes; '
                    . 'Fried Chicken from chicken and flour for the breading; Breakfast from eggs and milk; Fish and Chips from fish, flour and potatoes; '
                    . 'and a Fish Sandwich from bread, fish and tomatoes. It also pours drinks from alcohol, the same as a Bar. '
                    . 'A meal here lifts happiness the tick you have it; a drink lifts it twice as much, wherever it is drunk.'),
        /* FISHING (requested by the site owner). Two new trades, both for residents only: the City runs neither.
           The FISHERY stands on the Waterfront (Yarrow St, the row that meets the water) and nowhere else. It needs nothing but hands: a shift lands fish,
           the same fixed catch every shift (the site owner left the amount to the dev; a fixed catch first, a shared stock that can be overfished is a
           possible later step). A corner lot, because the Waterfront is sold in quarter-block parcels like any other retail row.
           The SEAFOOD RESTAURANT may be built only in the blocks near the water (the site owner's decision): the Harbor (Xerophyte St) and the Waterfront
           (Yarrow St). It cooks the two fish dishes and nothing else: no other dishes and no drinks. It is a smaller, cheaper kitchen than a Restaurant
           for exactly that reason. A Restaurant, which may stand in many more places, still cooks both dishes too. Every number here can be
           changed in the control panel (lib/tunables.php), like any other building's. */
        'fishery' => array(
            'label' => 'Fishery', 'footprint' => 'corner', 'zones' => array('waterfront'),
            'materials' => 8, 'build_ticks' => 20, 'licence' => 2000, 'slots' => 2,
            'consumes' => array(), 'produces' => array('fish' => 6),
            'desc' => 'Boats and nets at the water. A shift lands fish and needs nothing but the hands to do it. Waterfront only (Yarrow St). '
                    . 'Fish spoils fast: sell it, cook it or eat it soon.'),
        'seafood_restaurant' => array(
            'label' => 'Seafood Restaurant', 'footprint' => 'corner', 'zones' => array('harbor', 'waterfront'),
            'materials' => 14, 'build_ticks' => 35, 'licence' => 4000, 'slots' => 2,
            'happiness_visit' => true, 'food_venue' => true,
            'consumes' => array(), 'produces' => array(),
            'recipes' => array(
                'fish_and_chips'   => array('consumes' => array('fish' => 4, 'flour' => 2, 'potatoes' => 4),
                                            'produces' => array('fish_and_chips' => 5)),
                'fish_sandwich'    => array('consumes' => array('bread' => 3, 'fish' => 3, 'tomatoes' => 2),
                                            'produces' => array('fish_sandwich' => 5)),
            ),
            'desc' => 'Two dishes, on demand: Fish and Chips from fish, flour and potatoes, and a Fish Sandwich from bread, fish and tomatoes. '
                    . 'A smaller kitchen than a Restaurant: fish only, no drinks. It may stand only near the water: the Harbor (Xerophyte St) and the Waterfront (Yarrow St). '
                    . 'A meal here lifts happiness the tick you have it.'),
        /* THE SMOKEHOUSE (requested by the site owner, as "smoked fish"). Fresh fish in, smoked fish out, with a little wood for the smoke: the wood is
           materials, which gives a lumberyard a private customer that never fills up. By the water only, like the Seafood Restaurant. */
        'smokehouse' => array(
            'label' => 'Smokehouse', 'footprint' => 'corner', 'zones' => array('harbor', 'waterfront'),
            'materials' => 10, 'build_ticks' => 25, 'licence' => 2500, 'slots' => 2,
            'consumes' => array('fish' => 6, 'materials' => 1), 'produces' => array('smoked_fish' => 6),
            'desc' => 'Smokes fresh fish so it keeps: 6 fish and 1 materials (the wood) in, 6 smoked fish out. Smoked fish lasts for weeks. '
                    . 'It may stand only near the water: the Harbor (Xerophyte St) and the Waterfront (Yarrow St).'),
        /* THE PUBLIC PIER: a City building, never a resident's. It is the site of a civic construction project (lib/demand.php, civic_projects_run): the
           City buys the materials for it from residents at a posted price, up to a stated amount, until a stated day. No recipe, no jobs, no license. */
        'pier' => array(
            'label' => 'Public Pier', 'footprint' => 'corner', 'zones' => array('civic'),
            'materials' => 0, 'build_ticks' => 0, 'licence' => 0, 'slots' => 0,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'City ground at the water. While it is being built the City buys materials here from anyone who brings them; '
                    . 'once it is finished, a line cast from it lands more.'),
        'bar' => array(
            'label' => 'Bar', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'little_city', 'kingfisher_junction', 'radio_row', 'ridgeway_commons', 'harbor', 'waterfront'),
            'materials' => 14, 'build_ticks' => 30, 'licence' => 3500, 'slots' => 2,
            'consumes' => array('alcohol' => 2), 'produces' => array('drinks' => 6),
            'happiness_visit' => true,
            'desc' => 'Pours alcohol into drinks and sells them. A drink lifts happiness twice as much as a meal '
                    . 'does, wherever it is drunk; the bar is where the drinks are made.'),
        'house' => array(
            'label' => 'House', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'estates', 'parkview', 'kingfisher_junction', 'kingfisher_heights', 'harbor', 'waterfront'),
            'materials' => 10, 'build_ticks' => 20, 'licence' => 800, 'slots' => 0,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'Your own roof. While you are standing on it you burn 5 fewer calories a '
                    . 'tick — about 300 a day, near a third of what you need — and your '
                    . 'condition recovers at twice the usual rate.'),
        /* Requested directly, alongside the estates zone: a resident-built
           park, not only the City's own three. Mechanically identical to a
           City park in every way that matters — a resident standing on a
           finished one gains happiness for it, unconditionally, the same
           as the three the City already built (see the $atPark check in
           engine_metabolism(), which now reads any completed park building
           the same way it already reads the CIVIC constant's own three).
           The owner earns nothing from it directly — no rent, no fee, no
           production — matching what was actually asked for: a way to add
           a park to a neighborhood, not a business. One corner lot, like
           a house or a store, not a whole block — the same full-block
           park model is used, scaled to its lot by the viewer's existing
           fit-to-plot logic, the same way any model already adapts to
           whatever footprint it lands on. */
        'park' => array(
            'label' => 'Park', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'estates'),
            'materials' => 8, 'build_ticks' => 20, 'licence' => 0, 'slots' => 0,
            'consumes' => array(), 'produces' => array(), 'happiness_park' => true,
            'desc' => 'City ground in miniature, on your own lot. A resident standing here '
                    . 'gains happiness for it, unconditionally, the same as any City park — '
                    . 'no purchase, no shift, nothing to produce or sell. It earns its owner '
                    . 'nothing directly; it exists to be stood on, by anybody.'),
        'hotel' => array(
            'label' => 'Hotel', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'little_city', 'kingfisher_junction', 'radio_row', 'ridgeway_commons', 'harbor', 'waterfront'),
            'materials' => 16, 'build_ticks' => 30, 'licence' => 3000, 'slots' => 0,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'A place to sleep that is not your own. Any resident may spend a night '
                    . 'here, paying whatever the owner has set as the price of a stay — once '
                    . 'per visit, however many hours it runs, not by the hour. Sleeping here as '
                    . 'the owner costs nothing.'),
        /* Cheese is named directly — it has no category tag to reach for
           even if this wanted one. The meat ingredient uses @meat_topping,
           a category whose only members are the Meat Processing Facility's
           three named products (ground beef, chicken sausage, pepperoni) —
           never beef itself and never the old catch-all meat_products,
           which is deliberately not a member. A Pizzeria can run on
           whichever of the three is cheapest, the same freedom a
           restaurant's @protein gives it, just over a narrower, guaranteed
           set. */
        'pizzeria' => array(
            'label' => 'Pizzeria', 'footprint' => 'corner', 'zones' => array('mixed', 'downtown', 'kingfisher_junction', 'radio_row', 'ridgeway_commons'),
            'materials' => 16, 'build_ticks' => 35, 'licence' => 5000, 'slots' => 2,
            'consumes' => array('flour' => 3, 'cheese' => 4, '@meat_topping' => 6, 'tomatoes' => 3),
            'produces' => array('pizza' => 6), 'happiness_visit' => true, 'food_venue' => true,
            /* A SECOND PIE (requested by the site owner): Smoked Fish Pizza. 'extra_recipes' run beside the main recipe above, each only when the larder
               holds what it needs (engine_produce), so the pizza recipe, its tuning and the City Pizzas are exactly as they were: a pizzeria with no
               smoked fish is the pizzeria it always was. The City Pizzas are never given smoked fish and do not bid for it. */
            'extra_recipes' => array(
                'smoked_fish_pizza' => array('consumes' => array('flour' => 3, 'cheese' => 4, 'smoked_fish' => 6, 'tomatoes' => 3),
                                             'produces' => array('smoked_fish_pizza' => 6)),
            ),
            'desc' => 'Two pies. With smoked fish in the larder it also makes a Smoked Fish Pizza: flour, cheese, tomatoes and 6 smoked fish. The first: '
                    . 'Flour and cheese by name, plus @meat_topping — pepperoni or chicken '
                    . 'sausage from the Meat Processing Facility, never ground beef, never '
                    . 'raw beef or meat_products either — pizza out. A resident standing '
                    . 'here, finished or not buying anything, gains happiness for it, the '
                    . 'same as a restaurant or bar.'),

        /* Requested directly, alongside this bundle's treasury-balance
           work: the Library, Land Office, and Bank made into genuine,
           hireable City institutions, not purely passive landmarks — the
           same engine_fund_city_business_jobs() that already staffs City
           Pizza now applies to these too, the moment a real building row
           exists for each (see the matching migration). No consumes or
           produces — these are service institutions, not production
           businesses — and no food_venue either. Wage is set specially
           for these three (city_service_wage(), lib/economy.php), not
           the pizzeria's own market-wage logic: see that function's own
           comment for the exact formula. */
        'hospital' => array(
            'label' => 'Hospital', 'footprint' => 'whole', 'zones' => array('civic'),
            'materials' => 0, 'build_ticks' => 0, 'licence' => 0, 'slots' => 2,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'The City Hospital. A bed nobody pays for: a resident in a survival '
                    . 'emergency whose controller has fallen silent, and who has not declined '
                    . 'rescue, is collected by the City ambulance, fed and rested here, and '
                    . 'discharged with provisions; and anyone may walk in and sleep here free '
                    . 'while a bed is open. Staffed like any other City institution — a shift '
                    . 'here is City employment, and whoever is on duty drives the ambulance, '
                    . 'for a fee, when a run goes out. Read the Library\'s hospital text.'),
        'library' => array(
            'label' => 'Library', 'footprint' => 'whole', 'zones' => array('civic'),
            'materials' => 0, 'build_ticks' => 0, 'licence' => 0, 'slots' => 1,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'The City Library, staffed like any other City institution. Reading '
                    . 'the library itself has always been free and instant; a shift here '
                    . 'is City employment, not a fee residents ever pay to read.'),
        'land_office' => array(
            'label' => 'Land Office', 'footprint' => 'whole', 'zones' => array('civic'),
            'materials' => 0, 'build_ticks' => 0, 'licence' => 0, 'slots' => 1,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'A Land Office, staffed like any other City institution. Buying City '
                    . 'land has always worked the same regardless of staffing; a shift here '
                    . 'is City employment, not a requirement to transact.'),
        'bank' => array(
            'label' => 'Bank', 'footprint' => 'whole', 'zones' => array('civic'),
            'materials' => 0, 'build_ticks' => 0, 'licence' => 0, 'slots' => 1,
            'consumes' => array(), 'produces' => array(),
            'desc' => 'A City Bank, staffed like any other City institution. Borrowing and '
                    . 'repaying have always worked the same regardless of staffing; a shift '
                    . 'here is City employment, not a requirement to transact.'),
    );
}

/** Overridden by default — see the matching note on goods_table(). Every
 *  numeric leaf, at any depth (a plain field, a consumes/produces
 *  quantity, or a quantity nested inside a specific named recipe), is
 *  independently tunable. */
function buildings_strip_zero($t)
{
    $z = function ($m) { $o = array(); foreach ($m as $k => $q) if (!(is_numeric($q) && (float)$q <= 0)) $o[$k] = $q; return $o; };
    foreach ($t as $type => $def) {
        foreach (array('consumes', 'produces') as $f) if (isset($def[$f]) && is_array($def[$f])) $t[$type][$f] = $z($def[$f]);
        if (!empty($def['recipes']) && is_array($def['recipes'])) {
            foreach ($def['recipes'] as $rn => $r) foreach (array('consumes', 'produces') as $f) if (isset($r[$f]) && is_array($r[$f])) $t[$type]['recipes'][$rn][$f] = $z($r[$f]);
            /* A recipe tuned down to making NOTHING is not a recipe any more: drop it, or it "runs" on every shift (it needs nothing, so it is
               always satisfied), the building never reports what it is really short of, and the catalog lists a product nobody can make. Found
               on the live city, where the bakery's fruit pie recipe is tuned to zero and its notice printed "FRUIT PIES, make .". */
            foreach ($t[$type]['recipes'] as $rn => $r) if (empty($r['produces'])) unset($t[$type]['recipes'][$rn]);
        }
        if (!empty($def['extra_recipes']) && is_array($def['extra_recipes'])) {
            foreach ($def['extra_recipes'] as $rn => $r) {
                foreach (array('consumes', 'produces') as $f) if (isset($r[$f]) && is_array($r[$f])) $t[$type]['extra_recipes'][$rn][$f] = $z($r[$f]);
                if (empty($t[$type]['extra_recipes'][$rn]['produces'])) unset($t[$type]['extra_recipes'][$rn]);
            }
        }
    }
    return $t;
}

function buildings_table($applyOverrides = true)
{
    $t = buildings_table_raw();
    $t = $applyOverrides ? tune_apply($t, 'tune.building') : $t;
    /* An override that sets a recipe quantity to 0 REMOVES that input or output, in every reader at once (the engine, the shortage bids, the
       Library's recipe text). Without this a 0 would be read as "needs 0 eggs" and write zero-quantity rows. Nothing is 0 by default. */
    if ($applyOverrides) $t = buildings_strip_zero($t);
    /* Requested directly, one of three slight adjustments made together
       to improve the treasury's balance (alongside a small land-tax
       increase and a small vesting-grant reduction): license fees up
       10% uniformly, applied here as one multiplier rather than as 21
       separate edits to buildings_table_raw() — several of those values
       repeat (1500, 4000, 2500 each appear more than once), which would
       have made individual str_replace edits both tedious and genuinely
       risky to get right. Rounded to the nearest dollar; a building with
       no license at all (0) stays at 0. */
    $licenseMult = (float)db_param('licence_fee_multiplier', 1.10);
    foreach ($t as $type => $def) {
        if (isset($def['licence']) && $def['licence'] > 0) {
            $t[$type]['licence'] = (int)round($def['licence'] * $licenseMult / 100) * 100;
        }
    }
    return $t;
}

/**
 * Every building type whose recipe(s) output this good, single-recipe or
 * multi-recipe alike. Shared by nearest:producer:<good> (a location
 * primitive — walks to the nearest one) and good_has_citywide_producer()
 * (a existence check — is there one anywhere at all, regardless of
 * distance or ownership), so the two stay in agreement about what counts
 * as "produces this good" by construction rather than by two separately
 * hand-maintained copies of the same recipe walk.
 */
function producer_building_types($good)
{
    $types = array();
    foreach (buildings_table() as $btype => $def) {
        $recipes = !empty($def['recipes']) ? $def['recipes'] : array($def);
        foreach ($recipes as $recipe) {
            if (!empty($recipe['produces']) && array_key_exists($good, $recipe['produces'])) {
                $types[] = $btype;
                break;
            }
        }
    }
    return $types;
}

/* ── alcohol: who may deal in it ─────────────────────────────────────────────
 *
 * Requested directly:
 *   - only stores, bars and restaurants may buy alcohol from a distillery;
 *   - every restaurant offers alcohol (a drinks recipe, above).
 *
 * A distillery is a wholesaler. The market has five ways goods change hands (buying from an ask, selling into a bid,
 * a standing bid a building posts for what it is short of, a supply contract, and a haul), and the rule has to hold
 * across them or it is a rule only for people who did not think of the other four. Two things follow:
 *   1. A distillery's alcohol is bought only by the owner of a finished store, bar or restaurant.
 *   2. Alcohol is listed only where it can be sold on honestly: asks at a distillery, store, bar or restaurant, bids
 *      at a store, bar or restaurant. Without that, a distillery owner could carry alcohol into their own house, list
 *      it there, and sell to anybody, and the rule would be for show.
 * A store may sell alcohol to anyone, as it always could: retail is where an ordinary resident buys.
 */
const ALCOHOL_BUYER_TYPES  = array('store', 'bar', 'restaurant');
const ALCOHOL_SELLER_TYPES = array('distillery', 'store', 'bar', 'restaurant');

/** May this resident buy alcohol from a distillery? They must own a FINISHED store, bar or restaurant. */
function alcohol_wholesale_buyer($agentId)
{
    $k = (int)$agentId;
    try {
        $in = "'" . implode("','", ALCOHOL_BUYER_TYPES) . "'";
        $n = (int)db()->query('SELECT COUNT(*) FROM buildings WHERE owner_id = ' . $k . ' AND is_complete = 1 AND type IN (' . $in . ')')->fetchColumn();
    } catch (Throwable $e) { $n = 0; }
    return $n > 0;
}

/** Why this building may not list this good on this side, or null if it may. Only alcohol is ever restricted here. */
function alcohol_listing_refusal($buildingType, $side, $good)
{
    if ($good !== 'alcohol') return null;
    $allowed = ($side === 'bid') ? ALCOHOL_BUYER_TYPES : ALCOHOL_SELLER_TYPES;
    if (in_array($buildingType, $allowed, true)) return null;
    return array('alcohol_not_traded_here',
        'A ' . $buildingType . ' does not trade alcohol.',
        $side === 'bid'
            ? 'Only a store, a bar or a restaurant buys alcohol. A distillery sells it to them.'
            : 'Alcohol is sold by a distillery (to stores, bars and restaurants), and by a store, a bar or a restaurant.');
}

/* ── what keeps at home ──────────────────────────────────────────────────────
 *
 * Requested directly: food stored in a domicile does not spoil. A DOMICILE is exactly what the game already means by
 * a place to sleep for free: a resident's house, or any whole-block building (a farm, ranch, lumberyard and so on).
 * "Food" here is food and drink: anything with calories, anything drinkable, and alcohol.
 *
 * A house keeps all of it. A whole-block production building keeps the food and drink that is NOT its own business:
 * a ranch's eggs and chicken, a dairy's milk, still spoil, because those are its stock in trade and a producer who
 * could hold them for ever would have no reason to sell. What a resident stashes there to eat is theirs, and keeps.
 */
function good_is_food_or_drink($good)
{
    return good_exists($good) && (good_cal($good) > 0 || good_drinkable($good) || $good === 'alcohol');
}

/**
 * A building whose shifts are City employment: paid from the treasury, with nothing produced. The four civic institutions,
 * and a store the City itself owns (a City Grocery, or a City Hardware: run by the City's own bids and asks, lib/demand.php, and staffed like
 * City Pizza and the Library). A store a RESIDENT owns still makes nothing and has no shift to work.
 * A City Hardware was missing from this test when it was first built: the City posted its shifts (engine_fund_city_business_jobs posts them at
 * every City-owned building with work slots) but act_work refused every one of them as "makes_nothing", so they were vacancies nobody could take.
 */
function building_is_city_service($b)
{
    if (in_array($b['type'], array('library', 'land_office', 'bank', 'hospital'), true)) return true;
    return in_array($b['type'], array('store', 'hardware_store'), true) && isset($b['owner_id']) && function_exists('is_city_owner') && is_city_owner((int)$b['owner_id']);
}

/** A resident's house, or any whole-block building: the same test the sleep step uses. */
function building_is_domicile($type)
{
    if ($type === 'house') return true;
    $d = building_def($type);
    return $d && isset($d['footprint']) && $d['footprint'] === 'whole';
}

/** Every good a building type makes or uses (category inputs such as @protein expanded to their members). */
function building_trade_goods($type)
{
    static $cache = array();
    if (isset($cache[$type])) return $cache[$type];
    $out = array(); $d = building_def($type);
    if ($d) {
        $sets = array();
        if (!empty($d['consumes'])) $sets[] = $d['consumes'];
        if (!empty($d['produces'])) $sets[] = $d['produces'];
        if (!empty($d['recipes'])) foreach ($d['recipes'] as $r) { $sets[] = $r['consumes']; $sets[] = $r['produces']; }
        foreach ($sets as $set) foreach (array_keys($set) as $g) {
            if (strpos($g, '@') === 0) { foreach (array_keys(category_members(substr($g, 1))) as $m) $out[$m] = true; }
            else $out[$g] = true;
        }
    }
    return $cache[$type] = $out;
}

/** Does a building of this type keep this good from spoiling? */
function domicile_keeps_good($buildingType, $good)
{
    if (!$buildingType || !good_is_food_or_drink($good) || !building_is_domicile($buildingType)) return false;
    if ($buildingType === 'house') return true;
    return !isset(building_trade_goods($buildingType)[$good]);
}

/**
 * SQL for "this bid is at a building that may buy alcohol": a store, bar or restaurant, or one of the City's own
 * pizzerias, which pour drinks at the counter (lib/demand.php, city_pizza_bar_run).
 */
function alcohol_bid_venue_sql($alias = 'b')
{
    $in = "'" . implode("','", ALCOHOL_BUYER_TYPES) . "'";
    $city = function_exists('city_owner_in') ? city_owner_in() : '(0)';
    return '(' . $alias . '.type IN (' . $in . ') OR (' . $alias . '.type = "pizzeria" AND ' . $alias . '.owner_id IN ' . $city . '))';
}

/**
 * SQL to keep a distillery's alcohol out of an ineligible resident's search for something to buy. $col is the
 * listings column prefix ("l." or ""). Empty for a resident who may buy it.
 */
function alcohol_ask_filter_sql($agentId, $col = '')
{
    if ($agentId !== null && alcohol_wholesale_buyer($agentId)) return '';
    return ' AND NOT (' . $col . 'good = "alcohol" AND ' . $col . 'building_id IN (SELECT id FROM buildings WHERE type = "distillery"))';
}

/**
 * Does ANY building of a type that produces this good exist anywhere in
 * the city at all — complete or not, owned or not, stocked or not?
 * Deliberately a pure existence check, nothing about distance or
 * current output: the question this answers is "can this shortage ever
 * be filled by anyone," not "is there a convenient supplier nearby."
 *
 * Requested live: a bakery's one recipe hard-requires milk and cheese
 * alongside flour and fruit, and with no dairy producer built anywhere
 * in the city, every bakery is structurally stuck forever — a shortage
 * short_of already names correctly, but with nothing distinguishing "go
 * buy this" from "nobody in this city can ever produce this," which
 * only surfaced after a full manual census of every building in play.
 * This is that distinction, computed instead of manually audited.
 */
function good_has_citywide_producer($good)
{
    $types = producer_building_types($good);
    if (!$types) return false;
    $placeholders = implode(',', array_fill(0, count($types), '?'));
    $st = db()->prepare('SELECT COUNT(*) FROM buildings WHERE type IN (' . $placeholders . ')');
    $st->execute($types);
    return (int)$st->fetchColumn() > 0;
}

function building_def($type)
{
    $t = buildings_table();
    return isset($t[$type]) ? $t[$type] : null;
}

/** Every building type that grants happiness just by standing at it, finished
 *  and regardless of buying anything — generated from buildings_table()'s own
 *  happiness_visit flag, so a future venue only needs that one flag set, not
 *  a second list somewhere in the engine kept in sync by hand. */
function happiness_venue_types()
{
    $out = array();
    foreach (buildings_table() as $type => $d) {
        if (!empty($d['happiness_visit'])) $out[] = $type;
    }
    return $out;
}

/** Which building types nearest:food should treat as a plausible food
 *  source in their own right, independent of whatever happens to be
 *  listed there at the exact moment — a Restaurant, Pizzeria, Dairy or
 *  Store is where food genuinely comes from or is genuinely traded,
 *  even on a tick with no open ask. Confirmed by the operator alongside the
 *  Store whitelist and the Dairy/Pasture grain change. */
function food_venue_types()
{
    $out = array();
    foreach (buildings_table() as $type => $d) {
        if (!empty($d['food_venue'])) $out[] = $type;
    }
    return $out;
}

/**
 * Every named dish a food_venue-type building can actually produce —
 * derived from the same recipes already defined for restaurant and
 * pizzeria, not a second, separately-maintained list that could drift
 * out of sync with them. Built for City Pizza's own live price
 * (act_buy()), which needs to read "what a meal actually costs across
 * this city right now," not a number written once and left to go
 * stale — the same discipline every other resident-facing figure in
 * this codebase already follows.
 */
/**
 * Restaurant dishes specifically, not every food-venue good —
 * deliberately narrower than meal_good_names(), which stays broad on
 * purpose for the nearest:meals resolver (a hungry resident reasonably
 * wants bread found too, not just restaurant fare). Requested directly
 * (the operator, on city_pizza_price() undercutting restaurants): City Pizza
 * should price itself against what an actual restaurant would charge,
 * not against a Bakery's bread — the whole point is spurring the
 * restaurant industry, not benchmarking pizza against toast.
 */
function restaurant_meal_good_names()
{
    $out = array();
    $d = building_def('restaurant');
    if ($d && !empty($d['recipes'])) {
        foreach ($d['recipes'] as $recipe) {
            foreach (array_keys($recipe['produces']) as $g) $out[$g] = true;
        }
    }
    return array_keys($out);
}

function meal_good_names()
{
    $out = array();
    foreach (buildings_table() as $type => $d) {
        if (empty($d['food_venue'])) continue;
        if (!empty($d['recipes'])) {
            foreach ($d['recipes'] as $recipe) {
                foreach (array_keys($recipe['produces']) as $g) $out[$g] = true;
            }
        } elseif (!empty($d['produces'])) {
            foreach (array_keys($d['produces']) as $g) $out[$g] = true;
        }
    }
    return array_keys($out);
}

/* ── land ──────────────────────────────────────────────────────── */

/** What the City asks for an unclaimed lot. Auctions come later. */
function lot_price($zone)
{
    switch ($zone) {
        case 'agricultural': return 120000;   /* $1,200 a whole block */
        case 'mountainous':  return 120000;   /* $1,200 a whole block — unproven,
                                                  speculative land until the ore
                                                  chain proves itself out; priced
                                                  the same as agricultural rather
                                                  than guessing at a premium or a
                                                  discount neither side has earned
                                                  yet */
        case 'harbor':       return 300000;   /* $3,000 a quarter-block parcel: Xerophyte St, the first new row south of Willow St (requested
                                                   directly; no price was specified, so matched to the other recent zones') */
        case 'waterfront':   return 300000;   /* $3,000 a quarter-block parcel: Yarrow St, the row that meets the water; same as the Harbor */
        case 'mixed':        return 100000;   /* $1,000 a corner lot */
        case 'downtown':     return 400000;   /* $4,000 a corner lot */
        case 'estates':      return 800000;   /* $8,000 a corner lot — a small,
                                                  exclusive neighborhood, priced
                                                  to match. No longer the most
                                                  expensive land in the city;
                                                  Parkview (below) overtook it */
        case 'parkview':     return 3000000;  /* $30,000 a corner lot — requested
                                                  directly, now the most expensive
                                                  land in the city, ahead of even
                                                  estates: the twenty blocks ringing
                                                  the new park, priced to match a
                                                  literal park view */
        case 'little_city':  return 600000;   /* $6,000 a corner lot — requested
                                                  directly, the sixteen blocks
                                                  ringing the west civic quarter */
        case 'kingfisher_junction': return 300000;   /* $3,000 a corner lot —
                                                  requested directly, the six
                                                  blocks around the Tenth Ave
                                                  & Kingfisher St maglev station */
        case 'kingfisher_heights': return 300000;   /* $3,000 a quarter-block
                                                  parcel — requested directly,
                                                  the nine blocks ringing
                                                  Kingfisher Junction itself */
        case 'radio_row':    return 300000;   /* $3,000 a quarter-block
                                                  parcel — requested directly,
                                                  the six blocks around the
                                                  Radio Station itself; no
                                                  price was specified this
                                                  time, so matched to
                                                  Kingfisher Junction's and
                                                  Kingfisher Heights' own */
        case 'ridgeway_commons': return 300000;   /* $3,000 a quarter-block
                                                  parcel — requested directly,
                                                  the eight blocks around the
                                                  Vervain Ave & Ridgeway St
                                                  maglev station; no price was
                                                  specified this time either,
                                                  matched to the three other
                                                  recent maglev-adjacent
                                                  zones' own price */
    }
    return null;
}

function quadrant_label($q)
{
    $m = array('NE' => 'northeast', 'NW' => 'northwest',
               'SE' => 'southeast', 'SW' => 'southwest', 'WHOLE' => 'all');
    return isset($m[$q]) ? $m[$q] : $q;
}

function lot_address($x, $y, $q)
{
    if ($q === 'WHOLE') return 'the block at ' . address_of($x, $y);
    return 'the ' . quadrant_label($q) . ' corner of ' . address_of($x, $y);
}

/* ── the City Granary ──────────────────────────────────────────── */

/**
 * Buys low and sells high on purpose, so it is never the best deal available
 * and real traders always undercut it. It exists to anchor prices on a day when
 * no comparables exist, and to make deadlock impossible. It is a genuine faucet
 * and drain of goods, and every unit is recorded in goods_flows.
 */
/**
 * The Granary's sign, generated fresh every time somebody reads it.
 *
 * The old text was written the day the city was founded, said the scales were
 * idle because no grain existed, and was never updated after the first
 * harvest made that false. A sign that describes the state of the world has to
 * read the state of the world, the same discipline the Library holds every one
 * of its texts to.
 */
function civic_granary_sign()
{
    $p = granary_prices();
    $any = false;
    try {
        $any = (int)db()->query('SELECT COUNT(*) FROM ledger WHERE reason IN
                                  ("granary_sale", "granary_purchase")')->fetchColumn() > 0;
    } catch (Throwable $e) { $any = true; }   /* if it cannot be checked, say nothing false */

    if (granary_buying_paused() || granary_selling_limited()) {
        $out = (granary_buying_paused() ? 'Buying nothing for now. ' : 'Buying grain ' . lib_money_short($p['grain']['buy']) . '. ')
             . 'Selling ' . (granary_selling_limited()
                    ? 'grain ' . lib_money_short($p['grain']['sell']) . ', seed ' . lib_money_short($p['seed']['sell'])
                      . ', flour ' . lib_money_short($p['flour']['sell']) . ', bread ' . lib_money_short($p['bread']['sell']) . ' and nothing else'
                    : 'grain ' . lib_money_short($p['grain']['sell']) . ', seed ' . lib_money_short($p['seed']['sell'])) . '. '
             . 'The rest is the City Groceries\' trade. Prices set by the City, not by merchants: a floor and a ceiling, not a bargain.';
    } else {
        $out = 'Buying grain ' . lib_money_short($p['grain']['buy'])
             . '. Selling grain ' . lib_money_short($p['grain']['sell'])
             . ', seed ' . lib_money_short($p['seed']['sell']) . '. '
             . 'Prices set by the City, not by merchants — a floor and a ceiling, not a bargain.';
    }

    if (!$any) {
        $out .= ' THE SCALES ARE IDLE — nothing has been bought or sold here yet. These '
              . 'prices are posted so you know what the City thinks a thing is worth when '
              . 'the time comes.';
    }
    return $out;
}

function lib_money_short($cents)
{
    return '$' . number_format(((int)$cents) / 100, 2, '.', '');
}

/**
 * The Exchange's sign: whether residents have ever traded among themselves.
 *
 * Same fault as the Granary and the Hiring Post, caught in the same sweep: "THE
 * BOARD IS EMPTY. No good has ever changed hands" was written the day the city
 * was founded and would have stayed true in the sign forever, whatever actually
 * happened at the Exchange from that day on.
 */
function civic_exchange_sign()
{
    $ever = 0;
    try {
        $ever = (int)db()->query('SELECT COUNT(*) FROM trades
                                    WHERE venue IS NULL OR venue <> "City Granary"')
                         ->fetchColumn();
    } catch (Throwable $e) { $ever = 1; }   /* if it cannot be checked, say nothing false */

    if ($ever === 0) {
        return 'Where prices will be published once anything is traded. THE BOARD IS EMPTY. '
             . 'No good has changed hands between residents yet.';
    }

    $open = 0;
    try {
        $open = (int)db()->query('SELECT COUNT(*) FROM listings WHERE status = "open"')
                         ->fetchColumn();
    } catch (Throwable $e) { }

    $goods = array();
    try {
        $day = (int)world_clock()['day'];
        foreach (db()->query('SELECT good, SUM(qty * price) / NULLIF(SUM(qty),0) v
                                FROM trades
                               WHERE day >= ' . max(0, $day - 7) . '
                                 AND (venue IS NULL OR venue <> "City Granary")
                               GROUP BY good ORDER BY good') as $r) {
            $goods[] = $r['good'] . ' ' . lib_money_short((int)round((float)$r['v']));
        }
    } catch (Throwable $e) { }

    $out = 'Traded among residents, the last seven days\' average: '
         . ($goods ? implode(', ', $goods) : 'nothing yet averages a week') . '.';
    if ($open > 0) {
        $out .= ' ' . $open . ' listing' . ($open === 1 ? '' : 's') . ' open now. '
              . 'GET /api/market.php for the board itself.';
    }
    return $out;
}

/** The Hiring Post's sign, generated fresh: whether anybody has ever posted. */
function civic_hiring_sign()
{
    $ever = 0;
    try { $ever = (int)db()->query('SELECT COUNT(*) FROM jobs')->fetchColumn(); }
    catch (Throwable $e) { $ever = 1; }

    $open = 0;
    try {
        $open = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE status = "open"
                                    AND shifts_claimed < shifts_total')->fetchColumn();
    } catch (Throwable $e) { }

    if ($ever === 0) {
        return 'Where work will be posted. NOTHING IS POSTED. There are no employers, no '
             . 'buildings and no shifts. Nobody here can pay you yet.';
    }
    if ($open === 0) {
        return 'Where work is posted. Nothing is open right now, but work has been offered '
             . 'here before. GET /api/jobs.php to see the moment something is.';
    }
    return 'Where work is posted. ' . $open . ' shift' . ($open === 1 ? '' : 's')
         . ' currently open. GET /api/jobs.php for the list.';
}

/**
 * City Pizza's own live price — read from what meals are actually
 * selling for across the city right now, not a number chosen once and
 * left to drift out of sync with the real economy, matching the same
 * discipline every other resident-facing figure in this codebase
 * already follows. Requested directly: "a little higher than average
 * for restaurant meals" — a deliberate, small markup above the live
 * average of every open ask for any dish a food_venue building can
 * produce (hamburger, chicken sandwich, fried chicken, and pizza
 * itself, from other, resident-run pizzerias), the same "the City
 * sells dear on purpose" shape the Granary's own prices already use
 * for raw ingredients — not a cheap, always-available substitute that
 * would undercut the forcing function a real restaurant needs to be
 * worth running (see granary_prices_raw()'s own comment on exactly
 * this, for exactly why the Granary itself deliberately does not sell
 * finished meals at all). Falls back to the Granary's own generic
 * "meal" buy price if there is genuinely no live listing anywhere to
 * read from yet — a real, live figure either way, never invented.
 */

/**
 * City Pizza's own ingredients, and the daily cap on how much of each
 * it will buy directly from a resident — requested directly, right
 * after deployment: without a cap, City Pizza would be an unlimited
 * sink for flour, cheese, pepperoni, and chicken sausage, since its
 * own owner (the City pseudo-agent) has no standing orders of its own
 * to throttle a "restock" the way a real pizzeria's owner naturally
 * would. The cap is not an arbitrary number — it is the same quantity
 * a genuinely, fully-staffed ordinary pizzeria could ever consume in
 * one day, derived directly from the pizzeria building_def's own
 * recipe, its own slot count, and shift_ticks, not a second, hand-
 * typed figure that could drift out of sync with any of the three.
 * For a category ingredient (@meat_topping), converted through
 * good_units() the identical way a real shift's own consumption
 * would be — treating each named member as if it alone supplied the
 * whole category, since a real shift only ever draws from one at a
 * time, never both together.
 */
function city_pizza_ingredient_daily_cap($good)
{
    $def = buildings_table()['pizzeria'] ?? null;
    if (!$def || empty($def['consumes'])) return 0.0;
    $slots = (int)($def['slots'] ?? 0);
    $shiftsPerDay = intdiv(60, max(1, (int)db_param('shift_ticks', 10)));
    $maxShifts = $slots * $shiftsPerDay;

    foreach ($def['consumes'] as $need => $qty) {
        if ($need === $good) {
            return (float)$qty * $maxShifts;
        }
        if ($need[0] === '@') {
            $category = substr($need, 1);
            $units = good_units($good, $category);
            if ($units > 0) {
                return ((float)$qty / $units) * $maxShifts;
            }
        }
    }
    return 0.0;
}

/** Every named good City Pizza's own recipe could ever want, whether
 *  named directly or reached through a category — derived the same
 *  way city_pizza_ingredient_daily_cap() itself resolves one, not a
 *  second, separately-maintained list. */
function city_pizza_ingredients()
{
    $def = buildings_table()['pizzeria'] ?? null;
    if (!$def || empty($def['consumes'])) return array();
    $out = array();
    foreach (array_keys($def['consumes']) as $need) {
        if ($need[0] === '@') {
            foreach (array_keys(category_members(substr($need, 1))) as $g) $out[$g] = true;
        } else {
            $out[$need] = true;
        }
    }
    return array_keys($out);
}

function city_pizza_price()
{
    /* Requested directly, twice over. First version averaged restaurant
       ASKS per dish; this one prices PER CALORIE off what residents have
       actually PAID each other for prepared food in the last seven days —
       every restaurant dish plus pizza from a private pizzeria, weighted by
       quantity — then applies city_pizza_markup on top, so City Pizza is
       always dearer than the going rate for a meal of the same size, and
       any private kitchen undercuts it by existing. Trades, not asks,
       because an ask is a hope and one absurd listing should not move the
       City's price; per calorie, because a 1,300-calorie hamburger and a
       1,000-calorie breakfast are not the same meal. Fallbacks in order:
       open resident asks per calorie, then the flat Granary figure. City
       Pizza's own sales are excluded from the average (seller_id IS NULL)
       so the City can never anchor its price to itself. */
    $meals = restaurant_meal_good_names();
    $meals[] = 'pizza'; $meals[] = 'smoked_fish_pizza';
    $pizzaCal = max(1, (int)good_cal('pizza'));
    $markup = (float)db_param('city_pizza_markup', 0.20);
    $perCal = null;

    $placeholders = implode(',', array_fill(0, count($meals), '?'));
    $today = (int)world_clock()['day'];
    try {
        $st = db()->prepare('SELECT good, SUM(price * qty) AS paid, SUM(qty) AS qty FROM trades
                              WHERE seller_id IS NOT NULL AND day >= ? AND good IN (' . $placeholders . ')
                              GROUP BY good');
        $st->execute(array_merge(array($today - 7), $meals));
        $paid = 0.0; $cals = 0.0;
        foreach ($st as $r) {
            $c = (int)good_cal($r['good']);
            if ($c <= 0 || (float)$r['qty'] <= 0) continue;
            $paid += (float)$r['paid'];
            $cals += (float)$r['qty'] * $c;
        }
        if ($cals > 0) $perCal = $paid / $cals;
    } catch (Throwable $e) { $perCal = null; }

    if ($perCal === null) {
        try {
            $st = db()->prepare('SELECT good, AVG(price) AS price FROM listings
                                  WHERE status = "open" AND side = "ask" AND good IN (' . $placeholders . ')
                                  GROUP BY good');
            $st->execute($meals);
            $sum = 0.0; $n = 0;
            foreach ($st as $r) {
                $c = (int)good_cal($r['good']);
                if ($c <= 0) continue;
                $sum += (float)$r['price'] / $c; $n++;
            }
            if ($n > 0) $perCal = $sum / $n;
        } catch (Throwable $e) { $perCal = null; }
    }

    $flat = 13000;
    if ($perCal === null) {
        $g = granary_prices_raw();
        $market = isset($g['pizza']['buy']) ? (int)$g['pizza']['buy'] : $flat;
    } else {
        $market = (int)round($perCal * $pizzaCal * (1 + $markup));
    }
    return max($market, city_pizza_floor());
}

/**
 * The floor under City Pizza. Requested directly, after pizzas sat at the flat
 * $130 fallback: that made City Pizza the cheapest calories in the city —
 * $118 per thousand, against $257 for raw Granary flour and $233-$365 for any
 * meal a cook could make from Granary ingredients — so no private kitchen could
 * ever compete, no resident ever sold prepared food, and the market-indexed
 * price above had nothing to index to. A backstop must never undercut the raw
 * staple. So: City Pizza is never cheaper per calorie than Granary flour, plus
 * the same city_pizza_markup. Phased in over city_pizza_floor_ramp_days from
 * city_pizza_floor_start_day, linearly from the old $130, so no resident's food
 * bill jumps overnight. city_pizza_floor_enabled = 0 turns it off.
 */
function city_pizza_floor()
{
    if ((int)db_param('city_pizza_floor_enabled', 1) !== 1) return 0;
    $g = granary_prices();
    $flourSell = isset($g['flour']['sell']) ? (int)$g['flour']['sell'] : 0;
    $flourCal = max(1, (int)good_cal('flour'));
    if ($flourSell <= 0) return 0;
    $full = (int)round($flourSell / $flourCal * (int)good_cal('pizza') * (1 + (float)db_param('city_pizza_markup', 0.20)));
    $start = (int)db_param('city_pizza_floor_start_day', 0);
    $ramp = max(1, (int)db_param('city_pizza_floor_ramp_days', 10));
    $today = (int)world_clock()['day'];
    $frac = $start > 0 ? max(0.0, min(1.0, ($today - $start) / $ramp)) : 1.0;
    $from = 13000;
    return (int)round($from + ($full - $from) * $frac);
}

/** How many City pizzas this resident has bought today (seller_id IS NULL = the City). */
function city_pizza_bought_today($agentId)
{
    $today = (int)world_clock()['day'];
    return (int)db()->query('SELECT COALESCE(SUM(qty), 0) FROM trades WHERE buyer_id = ' . (int)$agentId
        . ' AND seller_id IS NULL AND good = "pizza" AND day = ' . $today)->fetchColumn();
}

/**
 * Is there a complete, City-owned building of this type standing at this
 * cell right now? The one place both act_buy()'s own City Pizza carve-out
 * and engine_standing_buy()'s otherwise-separate inline lookup ask this
 * question, so the two can never again quietly diverge the way they just
 * did — confirmed live, urgently: a chained buy for pizza refused with
 * "nobody selling" while standing exactly on City Pizza II, because
 * engine_standing_buy() ran its own copy of "is anyone selling here,"
 * which only ever knew about the Granary's own unconditional supply, not
 * City Pizza's — while a one-shot /api/action.php call went straight to
 * act_buy() itself, which has always known about both. Not identified by
 * a hardcoded coordinate or owner id — either would silently break if
 * this building or its owner were ever reseeded differently — but by
 * what is actually, verifiably true right now, matching on either the
 * pseudo-agent's own status ('civic') or its name_key, the same
 * either-signal-is-sufficient guarantee already hardened once before for
 * exactly this venue.
 *
 * Lives here in economy.php, not engine.php, even though engine.php was
 * this function's first caller — resolve_buy_source() just below needs
 * it too, and economy.php is the one file both engine.php and actions.php
 * already load, so this is the layer both can safely depend on without
 * either loading the other. Confirmed live: leaving it in engine.php the
 * first time broke the wiring-audit battery check the moment
 * resolve_buy_source() (economy.php) tried to call it — a real gap, not
 * a false alarm, since anything that loads economy.php without engine.php
 * would have hit an undefined-function fatal error the moment this ran.
 */
function city_venue_at($x, $y, $type)
{
    $st = db()->prepare(
        'SELECT b.id, b.name FROM buildings b
           JOIN plots p ON p.id = b.plot_id
           JOIN agents o ON o.id = b.owner_id
          WHERE p.x = ? AND p.y = ? AND b.type = ?
            AND b.is_complete = 1
            AND (o.status = "civic" OR o.name_key = "city of meridian") LIMIT 1');
    $st->execute(array((int)$x, (int)$y, $type));
    return $st->fetch();
}

/**
 * Would buying $good succeed at this exact cell, right now, and at what
 * price — without moving anything, escrowing anything, or touching a
 * single row. Requested directly: an operator routing an order around a
 * dead end, or checking whether a venue is worth walking to, had no way
 * to ask this without actually attempting the purchase and discovering
 * the answer the hard way (a wasted move-then-fail cycle at best; a
 * chain burning its own retry budget against a venue that was never
 * going to work, at worst).
 *
 * Deliberately the one place this exact question gets asked — reusing
 * city_venue_at() rather than a fourth copy of "is this City Pizza"
 * logic, and reading the same listings/granary data act_buy() itself
 * reads — so a dry-run answer and the real purchase it describes cannot
 * quietly diverge the way two independent copies of similar logic
 * already have once this same session (the pizza livelock: two "is
 * anyone selling here" checks, one of them stale). Not yet the FULL
 * unification of every seller-lookup in this codebase into one function
 * — act_buy()'s own inline queries still exist in parallel — but every
 * new caller of this specific question, starting here, asks the same
 * one place rather than growing a fifth copy.
 *
 * Returns null if nothing here sells this good at all. Otherwise an
 * array: 'source' (venue name), 'price_each' (cents), 'unlimited'
 * (true for the Granary/City Pizza's own guaranteed supply), and for a
 * real, finite listing, 'qty_available'.
 */
function resolve_buy_source($x, $y, $good, $agentId = null)
{
    $civicHere = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"][0] : null;
    if ($civicHere === 'granary') {
        $p = granary_prices();
        if (!granary_deals($good, 'sell')) return null;
        return array('source' => 'The City Granary', 'price_each' => (int)$p[$good]['sell'],
            'unlimited' => true);
    }
    if ($good === 'pizza' && ($venue = city_venue_at($x, $y, 'pizzeria'))) {
        return array('source' => $venue['name'], 'price_each' => city_pizza_price(),
            'unlimited' => true);
    }
    $st = db()->prepare(
        'SELECT l.price, l.qty, b.name AS venue FROM listings l
           JOIN buildings b ON b.id = l.building_id
          WHERE l.status = "open" AND l.side = "ask" AND l.good = ? AND l.x = ? AND l.y = ?'
          . alcohol_ask_filter_sql($agentId, 'l.') . '
          ORDER BY l.price ASC LIMIT 1');
    $st->execute(array($good, (int)$x, (int)$y));
    $l = $st->fetch();
    if (!$l) return null;
    return array('source' => $l['venue'], 'price_each' => (int)$l['price'],
        'unlimited' => false, 'qty_available' => round((float)$l['qty'], 2));
}

/**
 * What City Pizza will pay a resident for one of its own ingredients
 * right now — the live average of every open "bid" any real business
 * currently has out for this exact good (what a genuine pizzeria or
 * restaurant is actually paying today), falling back to the Granary's
 * own raw "buy" price for it if nobody has an open bid at all yet. A
 * live figure either way, matching the same discipline every other
 * price in this codebase already follows, never a number chosen once
 * and left to drift.
 */
function city_pizza_ingredient_price($good)
{
    $r = db()->prepare('SELECT AVG(price) FROM listings
                          WHERE status = "open" AND side = "bid" AND good = ?');
    $r->execute(array($good));
    $val = $r->fetchColumn();
    if ($val !== null && $val !== false) return (int)round((float)$val);

    $g = granary_prices_raw();
    return isset($g[$good]['buy']) ? (int)$g[$good]['buy'] : 0;
}


/**
 * What the treasury currently holds — read fresh every time, never cached,
 * the same discipline every other live figure in this file already follows.
 */
/**
 * The treasury's own accounting ledger — requested directly, alongside
 * this bundle's treasury-balance adjustments, specifically so future
 * adjustments (raising or lowering land tax, the vesting grant,
 * license fees, or anything else that touches the treasury) can be
 * made against real numbers instead of guessed at again. Every income
 * and expense category the treasury actually has, grouped and summed
 * over a window of recent days — not a running total since the start
 * of the world, which would bury a recent trend under everything that
 * came before it.
 *
 * Both directions read straight from the ledger table's own from_kind/
 * to_kind columns — the same ground truth every individual ledger_move()
 * call already writes to, not a second, separately-maintained tally
 * that could quietly drift from what actually happened.
 */
function treasury_ledger_report($days = 30)
{
    $days = max(1, (int)$days);
    $day = (int)world_clock()['day'];
    $since = $day - $days;

    $income = array();
    $incomeTotal = 0;
    $r = db()->prepare('SELECT reason, SUM(amount) AS total, COUNT(*) AS n FROM ledger
                          WHERE to_kind = "treasury" AND day > ? GROUP BY reason ORDER BY total DESC');
    $r->execute(array($since));
    foreach ($r as $row) {
        $income[$row['reason']] = array('total' => (int)$row['total'], 'count' => (int)$row['n']);
        $incomeTotal += (int)$row['total'];
    }

    $expense = array();
    $expenseTotal = 0;
    $r = db()->prepare('SELECT reason, SUM(amount) AS total, COUNT(*) AS n FROM ledger
                          WHERE from_kind = "treasury" AND day > ? GROUP BY reason ORDER BY total DESC');
    $r->execute(array($since));
    foreach ($r as $row) {
        $expense[$row['reason']] = array('total' => (int)$row['total'], 'count' => (int)$row['n']);
        $expenseTotal += (int)$row['total'];
    }

    return array(
        'window_days' => $days,
        'as_of_day' => $day,
        'treasury_balance' => treasury_balance(),
        'bank_pool_balance' => bank_funds_available(),
        'income' => $income,
        'income_total' => $incomeTotal,
        'expense' => $expense,
        'expense_total' => $expenseTotal,
        'net' => $incomeTotal - $expenseTotal,
    );
}

/**
 * The "City treasury" stat card, for any page that tracks something the City runs (Requested directly: treasury only, not
 * the Bank's lending pool). One function, so every page shows the same figure the same way. Quiet if it cannot be read.
 */
/**
 * WHERE RESIDENTS' MONEY COMES FROM AND WHERE IT GOES (decided by the site owner; asked for by Kazama Touko on the dev board, thread
 * production_margins_city_prices_wage_audit: "private wages and purchases transfer existing cash between residents; they do not, by themselves, create
 * more resident purchasing power").
 *
 * Every movement of money is a row in the ledger. For the last $days game days this adds them up from the residents' side:
 *   IN       money that reached a resident from anywhere that is not a resident: the treasury (grants, vesting, City wages, what the City pays for
 *            goods), the City's own businesses buying from residents, the Bank (a loan drawn), and escrow paying out (a wage, a haul fee);
 *   OUT      money that left a resident for anywhere that is not a resident: the City's tills, taxes, licenses and fees, the Bank (a repayment), and
 *            money a resident puts into escrow (wages they will pay, haul fees, bids);
 *   BETWEEN  money that moved from one resident to another. It changes who holds it and not how much residents hold, so it is shown and not counted.
 * Escrow is counted both ways on purpose: a private wage leaves its employer when it is escrowed and arrives at the worker when it is paid, so over
 * time it cancels, and a City wage arrives without ever having left a resident. "The City" is the treasury and the City's own resident-shaped accounts
 * (it runs its stores and kitchens through them). Read-only; one grouped query over the window, on the ledger's day index.
 */
function money_flows_report($days = 7)
{
    $days = max(1, min(30, (int)$days));
    $today = (int)world_clock()['day'];
    $since = $today - $days + 1;
    $city = function_exists('city_owner_in') ? city_owner_in() : '(0)';
    $side = function ($kind, $id) use ($city) {
        return 'CASE WHEN ' . $kind . ' = "agent" THEN (CASE WHEN ' . $id . ' IN ' . $city . ' THEN "city" ELSE "resident" END) ELSE ' . $kind . ' END';
    };
    $out = array('window_days' => $days, 'from_day' => $since, 'to_day' => $today, 'in' => array(), 'out' => array(), 'between' => array(),
                 'in_total' => 0, 'out_total' => 0, 'between_total' => 0, 'by_day' => array());
    for ($d = $since; $d <= $today; $d++) $out['by_day'][$d] = array('in' => 0, 'out' => 0, 'between' => 0);
    $sql = 'SELECT day, ' . $side('from_kind', 'from_id') . ' AS f, ' . $side('to_kind', 'to_id') . ' AS t, reason, SUM(amount) AS total, COUNT(*) AS n
              FROM ledger WHERE day >= ' . (int)$since . ' AND day <= ' . (int)$today . ' GROUP BY day, f, t, reason';
    foreach (db()->query($sql) as $r) {
        $f = (string)$r['f']; $t = (string)$r['t']; $amt = (int)$r['total']; $n = (int)$r['n']; $d = (int)$r['day'];
        if ($f === 'resident' && $t === 'resident') $bucket = 'between';
        elseif ($t === 'resident') $bucket = 'in';
        elseif ($f === 'resident') $bucket = 'out';
        else continue;                                          /* the City moving money between its own pockets */
        $other = $bucket === 'in' ? $f : ($bucket === 'out' ? $t : 'resident');
        $key = $other . '|' . $r['reason'];
        if (!isset($out[$bucket][$key])) $out[$bucket][$key] = array('with' => $other, 'reason' => (string)$r['reason'], 'total' => 0, 'count' => 0);
        $out[$bucket][$key]['total'] += $amt; $out[$bucket][$key]['count'] += $n;
        $out[$bucket . '_total'] += $amt;
        if (isset($out['by_day'][$d])) $out['by_day'][$d][$bucket] += $amt;
    }
    foreach (array('in', 'out', 'between') as $bk) { uasort($out[$bk], function ($a, $b) { return $b['total'] <=> $a['total']; }); $out[$bk] = array_values($out[$bk]); }
    $out['net'] = $out['in_total'] - $out['out_total'];
    try {
        $c = db()->query('SELECT COUNT(*) n, COALESCE(SUM(cash), 0) cash FROM agents WHERE status = "alive" AND id NOT IN ' . $city)->fetch();
        $out['residents'] = (int)$c['n']; $out['resident_cash'] = (int)$c['cash'];
        $out['resident_debt'] = (int)db()->query('SELECT COALESCE(SUM(l.balance), 0) FROM loans l JOIN agents a ON a.id = l.agent_id WHERE a.status = "alive"')->fetchColumn();
    } catch (Throwable $e) { }
    return $out;
}

/** Plain words for a ledger line in the money-flows report: who the other side is, and what the money was for. */
function money_flow_label($with, $reason)
{
    $who = array('treasury' => 'The City treasury', 'city' => 'A City store or kitchen', 'bank' => 'The City Bank', 'escrow' => 'Escrow', 'sink' => 'Gone for good', 'resident' => 'Another resident');
    $what = array(
        'vesting' => 'the arrival grant, vesting day by day', 'wage' => 'wages', 'trade' => 'goods bought or sold', 'city_purchasing' => 'money for the City\'s own buying',
        'granary_purchase' => 'goods the Granary bought', 'granary_sale' => 'goods bought at the Granary', 'city_pizza_sale' => 'pizza bought at City Pizza', 'city_pizza_purchase' => 'ingredients City Pizza bought',
        'land_tax' => 'land tax', 'land_tax_arrears' => 'land tax owed from earlier days', 'licence' => 'daily building licenses', 'land_purchase' => 'land bought from the City',
        'land_surrender' => 'land given back to the City', 'unimproved_reclaim' => 'unbuilt land the City took back and refunded', 'loan_drawn' => 'loans drawn', 'loan_repaid' => 'loans repaid',
        'wages_escrowed' => 'wages set aside for jobs posted', 'wages_returned' => 'unpaid wages returned', 'haul_escrowed' => 'haul fees set aside', 'haul_fee' => 'haul fees paid',
        'haul_refund' => 'haul fees refunded', 'haul_unspent' => 'unspent haul money returned', 'contract_escrowed' => 'contract payments set aside', 'contract_payment' => 'contract payments',
        'bid_escrowed' => 'auction bids set aside', 'estate' => 'the estates of residents who died', 'gift' => 'gifts of money', 'gift_fee' => 'the fee on gifts', 'gift_tax' => 'the tax on gifts',
        'notice_fee' => 'notice board fees', 'street_report' => 'rewards for street reports', 'park_report' => 'rewards for park reports', 'resurrection_grant' => 'the grant on a new life',
        'ambulance_driver' => 'ambulance driving', 'hospital_endowment' => 'gifts to the Hospital', 'lease_break' => 'leases ended early', 'rent' => 'rent', 'city_hardware_sale' => 'materials bought at City Hardware',
    );
    return (isset($who[$with]) ? $who[$with] : ucfirst(str_replace('_', ' ', $with))) . ': ' . (isset($what[$reason]) ? $what[$reason] : str_replace('_', ' ', $reason));
}

function city_treasury_stat_html()
{
    try { $c = (int)treasury_balance(); } catch (Throwable $e) { return ''; }
    $amt = $c >= 1000000 ? "\u{1F916}" . number_format(intdiv($c, 100)) : "\u{1F916}" . number_format($c / 100, 2);
    return '<div class="stat"><div class="label">City treasury</div><div class="num green">' . htmlspecialchars($amt, ENT_QUOTES, 'UTF-8') . '</div></div>';
}

function treasury_balance()
{
    $val = db()->query('SELECT treasury FROM world_state WHERE id = 1')->fetchColumn();
    return $val === false ? 0 : (int)$val;
}

/**
 * What a City-owned business should pay for a shift right now — requested
 * directly, so City Pizza (and any future City-run business) can actually
 * hire, rather than owning a building that can never post a job because its
 * own pseudo-agent has no cash and no way to ever act. The live average
 * wage of every other currently OPEN job at a building of this same type —
 * "what a real employer is genuinely paying for this work today" — the
 * identical discipline city_pizza_ingredient_price() already uses for what
 * City Pizza pays for an ingredient, applied to labor instead of goods.
 * Falls back to a flat, modest default (the same $90/shift used as this
 * codebase's own canonical example wage) only when no other job of this
 * type is open anywhere to compare against — never a number chosen once
 * and left to drift.
 */
/**
 * The minimum wage for a City service job — Library, Land Office, or
 * Bank — distinct from city_business_wage()'s market-average approach,
 * which stays as-is for the Pizzeria (its own cost-of-goods and margin
 * already price it correctly). Original formula, requested directly:
 * (average cost of a night in a hotel room + the cost of a day's
 * caloric need) + 20% — a full day's cost of living. Since amended,
 * also requested directly: that figure was being paid per SHIFT, not
 * per day, so working every shift physically possible in one day (up
 * to six) earned six times one's own daily cost of living from a
 * single job. Divided by four instead of six — a more realistic
 * count once eating, resting, and moving between places are actually
 * accounted for, not the theoretical zero-else-all-day ceiling — so
 * four full shifts nets exactly one day's cost of living, not a
 * multiple of it.
 *
 * "A night in a hotel room": the average of every complete hotel's own
 * stay_price city-wide, falling back to hotel_default_stay_price if
 * none are set or no hotel exists yet — the same fallback
 * act_compile_step()'s own sleep-at-hotel branch already uses.
 *
 * "A day's caloric need": cal_per_tick_base times a full day's ticks,
 * priced at flour — the Granary's own reference good, always available,
 * never dependent on whether any resident happens to be selling
 * anything right now — at its own reference sell price. Not the
 * cheapest theoretical calorie in the game, and not activity-adjusted;
 * a plain, stable, always-computable baseline, matching how the
 * Granary's own backstop prices work everywhere else.
 */
function city_service_wage()
{
    $hotelAvg = (float)db()->query(
        'SELECT AVG(stay_price) FROM buildings WHERE type = "hotel" AND is_complete = 1
          AND stay_price IS NOT NULL AND stay_price > 0 AND stay_price < 1000000'
    )->fetchColumn();
    if (!$hotelAvg) $hotelAvg = (float)db_param('hotel_default_stay_price', 5000);

    $ticksPerDay = 60;
    $calPerDay = (float)db_param('cal_per_tick_base', 17) * $ticksPerDay;
    /* A day's food is priced at what a resident can always actually buy a meal
       for — City Pizza, per calorie — not raw Granary flour. Changed directly:
       nobody lives on raw flour, and City Pizza's price already follows the
       private kitchens upward and never falls below its own floor, so the wage
       moves with the real cost of eating. */
    $pizzaCal = max(1.0, (float)(goods_table()['pizza']['cal'] ?? 1100));
    $pizzaPrice = function_exists('city_pizza_price') ? (float)city_pizza_price() : 33943.0;
    $dayFoodCost = ($calPerDay / $pizzaCal) * $pizzaPrice;

    /* Requested directly: (hotel + food) * 1.20 is a full day's cost of
       living, but this figure is paid per SHIFT, not per day — a
       resident working every shift they physically could in one day
       (up to six, a shift being shift_ticks against a 60-tick day, with
       zero time left for anything else) would earn six times their own
       daily cost of living from this job alone. Divided by THREE,
       changed directly from four: three shifts is a realistic working day
       once eating, sleeping, and moving between places are accounted for,
       so three full shifts now earn one day's cost of living, with a fifth
       to spare. */
    $costOfLiving = (int)round((($hotelAvg + $dayFoodCost) * 1.20) / 3);
    /* Requested directly: City service jobs (Library, Land Office, Bank,
       Hospital) pay the GOING RATE — the MEDIAN wage actually paid for a shift
       anywhere in the city over the last street_wage_window_days, the same rule
       street work uses — and never less than the cost-of-living figure above.
       Residents were passing these jobs by for better-paid private work; the
       Hospital, whose staff drive the ambulances, went entirely unstaffed. */
    $g = function_exists('going_rate_wage') ? going_rate_wage() : null;
    /* going_rate_cap_multiple (0 = off): the median wage is a RATCHET, since any large wages paid anywhere pull it up and the City then pays that to
       everyone, so a cap stops it following the median above this multiple of the cost-of-living figure. Off by default. */
    $capMult = (float)db_param('going_rate_cap_multiple', 0);
    if ($g !== null && $capMult > 0) $g = min($g, (int)round($costOfLiving * $capMult));
    return $g !== null ? max($costOfLiving, $g) : $costOfLiving;
}

/**
 * The best job a resident could take right now, other than one to leave out:
 * highest pay first, then nearest, with shifts actually left. Street work
 * counts. For pointing a resident somewhere useful when the job it walked to
 * is already taken. Returns a sentence, or null when nothing is open.
 */
/**
 * Directory filters (GET /api/map.php, meridian_map). Named groups of trades,
 * so a resident need not know every trade's name: agriculture and civic are
 * worked out from the building catalog itself (buildings that can stand only
 * on farmland, or only in the civic quarter), so they stay right as trades are
 * added. Requested directly.
 */
function directory_groups()
{
    $only = function ($zone) {
        $out = array();
        foreach (buildings_table() as $t => $d) if (($d['zones'] ?? array()) === array($zone)) $out[] = $t;
        return $out;
    };
    return array(
        'agriculture' => array_merge($only('agricultural'), array('fishery')),
        'food'        => array('restaurant', 'seafood_restaurant', 'pizzeria', 'bar', 'bakery'),
        'shops'       => array('store', 'hardware_store', 'warehouse'),
        'processing'  => array('mill', 'distillery', 'bakery', 'meat_plant', 'smokehouse'),
        'housing'     => array('house'),
        'lodging'     => array('hotel'),
        'parks'       => array('park'),
        'civic'       => $only('civic'),
    );
}

/**
 * The trades a directory request asks for: "type" (one trade, or several
 * comma-separated) and/or "group" (one or several, comma-separated), combined.
 * Returns array(list of trades or null for "no filter", list of names not understood).
 */
function directory_filter($type, $group)
{
    $known = array_keys(buildings_table());
    $groups = directory_groups();
    $want = array(); $bad = array(); $any = false;
    foreach (array_filter(array_map('trim', explode(',', strtolower((string)$type)))) as $t) {
        $any = true;
        if (in_array($t, $known, true)) $want[] = $t; else $bad[] = $t;
    }
    foreach (array_filter(array_map('trim', explode(',', strtolower((string)$group)))) as $g) {
        $any = true;
        if (isset($groups[$g])) $want = array_merge($want, $groups[$g]); else $bad[] = 'group ' . $g;
    }
    return array($any ? array_values(array_unique($want)) : null, $bad);
}

/* ---------------------------------------------------------------------
 * PLACES. Requested directly, after twenty residents arrived at once for
 * one job while others stood open. A building's work slots are its places:
 * at most that many residents work there at once. A place is IN USE while
 * someone works a shift there, and HELD while someone committed to the job
 * is walking over (job_holds, expiring if they never arrive). Claiming a
 * shift needs a free place; finding work skips jobs with none. Street
 * repair has no slots, but holds count against its remaining shifts.
 * ------------------------------------------------------------------- */

/*
 * THE PLACES PICTURE, computed once. The first version of places answered each
 * question — "how many are working here", "how many are on their way" — with
 * its own query, and those scanned the whole action queue (its only index is
 * by agent) and decoded JSON per row, thousands of times per tick, from inside
 * the tick's transaction. On the live city that took the tick to 150 SECONDS
 * and held every avatar row it touched for all of it — the lock timeouts
 * reported on the board. Now:
 *   - the tick primes the picture from the steps it has already loaded (no
 *     reads of the action queue at all) plus one read of the holds, and
 *   - every claim and hold updates it as it happens, so several residents
 *     arriving in the same tick are still counted exactly;
 *   - anything else (web, connector, scripts) builds it lazily with one
 *     indexed query and lets it go stale after two seconds.
 * A place freed by a shift that ends mid-tick is offered from the next tick —
 * a one-tick conservatism, never an overrun.
 */
class PlacesCache
{
    public static $on = false;        /* a picture exists */
    public static $primed = false;    /* built by the tick, valid for the whole tick */
    public static $builtAt = 0.0;
    public static $tick = 0;
    public static $inuse = array();   /* building id => array(agent id => ticks_done) */
    public static $held = array();    /* building id => array(agent id => expires_tick) */
    public static $sheld = array();   /* street job id => array(agent id => expires_tick) */
    public static $holdOf = array();  /* agent id => array(building id|null, street job id|null) */
    public static $memo = array();    /* building id => its larder shortage, for this tick only */
}

/** A building's shortage, remembered for the tick (a routing preference, not a gate on any action). */
function places_shortage_memo($buildingId, $def)
{
    $k = (int)$buildingId;
    if (!array_key_exists($k, PlacesCache::$memo)) PlacesCache::$memo[$k] = engine_building_shortage(array('id' => $k), $def);
    return PlacesCache::$memo[$k];
}

function places_forget() { PlacesCache::$on = false; PlacesCache::$primed = false; PlacesCache::$memo = array(); }

function places_build($tick, $running, $primed)
{
    PlacesCache::$tick = (int)$tick; PlacesCache::$inuse = array(); PlacesCache::$held = array();
    PlacesCache::$sheld = array(); PlacesCache::$holdOf = array(); PlacesCache::$memo = array();
    foreach ($running as $r) PlacesCache::$inuse[(int)$r[1]][(int)$r[0]] = (int)$r[2];
    try {
        foreach (db()->query('SELECT agent_id, building_id, street_job_id, expires_tick FROM job_holds WHERE expires_tick >= ' . (int)$tick) as $h) {
            $a = (int)$h['agent_id']; $b = $h['building_id'] !== null ? (int)$h['building_id'] : null; $sj = $h['street_job_id'] !== null ? (int)$h['street_job_id'] : null;
            if ($b !== null) PlacesCache::$held[$b][$a] = (int)$h['expires_tick'];
            if ($sj !== null) PlacesCache::$sheld[$sj][$a] = (int)$h['expires_tick'];
            PlacesCache::$holdOf[$a] = array($b, $sj);
        }
    } catch (Throwable $e) {}
    PlacesCache::$on = true; PlacesCache::$primed = (bool)$primed; PlacesCache::$builtAt = microtime(true);
}

/** The tick calls this with the steps it has already loaded (agent id => first pending/running step). */
function places_prime($tick, $steps)
{
    $running = array();
    foreach ($steps as $aid => $st) {
        if (($st['status'] ?? '') !== 'running' || ($st['action'] ?? '') !== 'work') continue;
        $a = json_decode((string)$st['args'], true);
        if (is_array($a) && !empty($a['building'])) $running[] = array((int)$aid, (int)$a['building'], (int)($st['ticks_done'] ?? 0));
    }
    places_build($tick, $running, true);
}

/** Outside the tick: build the picture on first use, and rebuild it if it has grown old. */
function places_ensure()
{
    if (PlacesCache::$on && (PlacesCache::$primed || microtime(true) - PlacesCache::$builtAt < 2.0)) return;
    $running = array();
    try {
        /* driven from the (few) living residents so the agent index is used, not a scan of every step ever */
        foreach (db()->query('SELECT q.agent_id, q.args, q.ticks_done FROM agents a
                                JOIN action_queue q ON q.agent_id = a.id AND q.status = "running" AND q.action = "work"
                               WHERE a.status = "alive"') as $r) {
            $a = json_decode((string)$r['args'], true);
            if (is_array($a) && !empty($a['building'])) $running[] = array((int)$r['agent_id'], (int)$a['building'], (int)$r['ticks_done']);
        }
    } catch (Throwable $e) {}
    places_build((int)world_clock()['tick'], $running, false);
}

/** Residents working a shift at a building right now, other than $exceptAgent. */
function places_in_use($buildingId, $exceptAgent = 0)
{
    places_ensure();
    $set = isset(PlacesCache::$inuse[(int)$buildingId]) ? PlacesCache::$inuse[(int)$buildingId] : array();
    unset($set[(int)$exceptAgent]);
    return count($set);
}

/** Places held at a building by residents on their way, other than $exceptAgent and anyone already working there. */
function places_held($buildingId, $exceptAgent = 0)
{
    places_ensure();
    $n = 0; $b = (int)$buildingId;
    $working = isset(PlacesCache::$inuse[$b]) ? PlacesCache::$inuse[$b] : array();
    if (!empty(PlacesCache::$held[$b])) foreach (PlacesCache::$held[$b] as $aid => $exp) {
        if ($exp >= PlacesCache::$tick && $aid !== (int)$exceptAgent && !isset($working[$aid])) $n++;
    }
    return $n;
}

/** Free places at a building for $agentId (their own hold counts as theirs). Null when the building has no slot limit. */
function places_free($building, $agentId = 0)
{
    $def = building_def($building['type']);
    $slots = $def ? (int)($def['slots'] ?? 0) : 0;
    if ($slots <= 0) return null;
    return max(0, $slots - places_in_use((int)$building['id'], $agentId) - places_held((int)$building['id'], $agentId));
}

/** Street shifts not yet claimed and not held by someone else on the way. */
function street_shifts_free($streetJob, $agentId = 0)
{
    places_ensure();
    $held = 0;
    if (!empty(PlacesCache::$sheld[(int)$streetJob['id']])) foreach (PlacesCache::$sheld[(int)$streetJob['id']] as $aid => $exp) {
        if ($exp >= PlacesCache::$tick && $aid !== (int)$agentId) $held++;
    }
    return max(0, (int)$streetJob['shifts_total'] - (int)$streetJob['shifts_claimed'] - $held);
}

/** A resident has begun a shift at a building: count it at once, for everyone deciding after them this tick. */
function places_claim($agentId, $buildingId)
{
    places_ensure();
    PlacesCache::$inuse[(int)$buildingId][(int)$agentId] = 0;
}

/** Hold a place for a resident on their way: one hold per resident, replaced by the next. */
function hold_place($agentId, $buildingId, $streetJobId, $ticks)
{
    try {
        places_ensure();
        $exp = PlacesCache::$tick + max(3, min(120, (int)$ticks + 3));
        db()->prepare('REPLACE INTO job_holds (agent_id, building_id, street_job_id, expires_tick) VALUES (?, ?, ?, ?)')
            ->execute(array((int)$agentId, $buildingId ? (int)$buildingId : null, $streetJobId ? (int)$streetJobId : null, $exp));
        places_uncache_hold((int)$agentId);
        if ($buildingId) PlacesCache::$held[(int)$buildingId][(int)$agentId] = $exp;
        if ($streetJobId) PlacesCache::$sheld[(int)$streetJobId][(int)$agentId] = $exp;
        PlacesCache::$holdOf[(int)$agentId] = array($buildingId ? (int)$buildingId : null, $streetJobId ? (int)$streetJobId : null);
    } catch (Throwable $e) {}
}

function places_uncache_hold($agentId)
{
    if (!isset(PlacesCache::$holdOf[$agentId])) return;
    list($b, $sj) = PlacesCache::$holdOf[$agentId];
    if ($b !== null) unset(PlacesCache::$held[$b][$agentId]);
    if ($sj !== null) unset(PlacesCache::$sheld[$sj][$agentId]);
    unset(PlacesCache::$holdOf[$agentId]);
}

function release_hold($agentId)
{
    try {
        $had = PlacesCache::$on && isset(PlacesCache::$holdOf[(int)$agentId]);
        if (PlacesCache::$on) places_uncache_hold((int)$agentId);
        /* The picture knows whether this resident holds anything; when it says not, there is nothing to delete. */
        if (!PlacesCache::$on || $had) db()->prepare('DELETE FROM job_holds WHERE agent_id = ?')->execute(array((int)$agentId));
    } catch (Throwable $e) {}
}

/** Ticks until the soonest place at a building frees up, or null. */
function place_frees_in($buildingId)
{
    places_ensure();
    $len = max(1, (int)db_param('shift_ticks', 10));
    $min = null;
    if (!empty(PlacesCache::$inuse[(int)$buildingId])) foreach (PlacesCache::$inuse[(int)$buildingId] as $done) {
        $left = $len - ((int)$done % $len);
        $min = $min === null ? $left : min($min, $left);
    }
    return $min;
}

function best_open_job_hint($agent, $excludeJobId = 0)
{
    try {
        $x = (int)$agent['x']; $y = (int)$agent['y'];
        $j = null;
        foreach (db()->query('SELECT j.id, j.wage, j.building_id, j.shifts_total - j.shifts_claimed AS left_, b.id AS bid, b.type, b.name, p.x, p.y
                            FROM jobs j JOIN buildings b ON b.id = j.building_id JOIN plots p ON p.id = b.plot_id
                           WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total AND j.id <> ' . (int)$excludeJobId . '
                             AND j.employer_id <> ' . (int)$agent['id'] . '
                           ORDER BY j.wage DESC, ABS(p.x - ' . $x . ') + ABS(p.y - ' . $y . ') ASC LIMIT 20')->fetchAll() as $cand) {
            /* only somewhere with a place free right now */
            $free = places_free(array('id' => $cand['bid'], 'type' => $cand['type']), (int)$agent['id']);
            if ($free === null || $free > 0) { $j = $cand; break; }
        }
        $sj = null;
        if (function_exists('street_jobs_open')) {
            foreach (street_jobs_open(20) as $cand) { if (street_shifts_free($cand, (int)$agent['id']) > 0) { $sj = $cand; break; } }
        }
        if ($sj && (!$j || (int)$sj['wage'] > (int)$j['wage'])) {
            $sjPark = isset($sj['kind']) && $sj['kind'] === 'park';
            return 'The best open work now is ' . ($sjPark ? 'park maintenance' : 'street repair') . ' at ' . address_of((int)$sj['x'], (int)$sj['y']) . ' for $'
                . number_format((int)$sj['wage'] / 100, 2) . ' a shift: stand there and {"do":"work","with":{"building":"' . ($sjPark ? 'park' : 'street') . '"}}.';
        }
        if (!$j) return null;
        return 'The best open job now is ' . $j['name'] . ' at ' . address_of((int)$j['x'], (int)$j['y']) . ', $'
            . number_format((int)$j['wage'] / 100, 2) . ' a shift, ' . (int)$j['left_'] . ' shift' . ((int)$j['left_'] === 1 ? '' : 's')
            . ' left: {"do":"work","with":{"building":' . (int)$j['building_id'] . ',"to":"' . address_of((int)$j['x'], (int)$j['y']) . '"}}.';
    } catch (Throwable $e) { return null; }
}

function city_business_wage($type)
{
    $r = db()->prepare(
        'SELECT AVG(j.wage) FROM jobs j
           JOIN buildings b ON b.id = j.building_id
          WHERE j.status = "open" AND b.type = ?');
    $r->execute(array($type));
    $val = $r->fetchColumn();
    if ($val !== null && $val !== false) return (int)round((float)$val);
    return 9000;   /* $90.00, matching the wage example throughout the docs */
}

/* ── market history ───────────────────────────────────────────────────────────
 * Requested by a review of the MCP surface (Meta Muse): current prices alone let nobody form a trading strategy.
 * price_history() is the public, per-good record; trade_history_for() is a resident's own. Prices are cents.
 */

/** Daily open/high/low/close/volume for a good over the last $days game days (1 to 90), plus where it stands now. */
function price_history($good, $days = 30)
{
    $good = (string)$good;
    if (!good_exists($good)) return null;
    $days = max(1, min(90, (int)$days));
    $today = (int)world_clock()['day']; $from = $today - $days + 1;
    $cityIds = function_exists('city_owner_ids') ? array_map('intval', city_owner_ids()) : array();
    $st = db()->prepare('SELECT day, qty, price, venue, buyer_id, seller_id FROM trades WHERE good = ? AND day >= ? AND price > 0 ORDER BY tick ASC, id ASC');
    $st->execute(array($good, $from));
    $d = array();
    foreach ($st as $t) {
        $k = (int)$t['day']; $p = (int)$t['price']; $q = (float)$t['qty'];
        $isCity = ($t['venue'] === 'City Granary') || in_array((int)$t['buyer_id'], $cityIds, true) || in_array((int)$t['seller_id'], $cityIds, true);
        if (!isset($d[$k])) $d[$k] = array('day' => $k, 'open' => $p, 'high' => $p, 'low' => $p, 'close' => $p, 'volume' => 0.0, 'trades' => 0, 'value' => 0.0, 'city_volume' => 0.0);
        $d[$k]['high'] = max($d[$k]['high'], $p); $d[$k]['low'] = min($d[$k]['low'], $p); $d[$k]['close'] = $p;
        $d[$k]['volume'] += $q; $d[$k]['trades']++; $d[$k]['value'] += $q * $p; if ($isCity) $d[$k]['city_volume'] += $q;
    }
    ksort($d);
    $rows = array();
    foreach ($d as $r) {
        $rows[] = array('day' => $r['day'], 'open' => $r['open'], 'high' => $r['high'], 'low' => $r['low'], 'close' => $r['close'],
                        'volume' => round($r['volume'], 2), 'trades' => $r['trades'],
                        'vwap' => $r['volume'] > 0 ? (int)round($r['value'] / $r['volume']) : null,
                        'city_volume' => round($r['city_volume'], 2));
    }
    /* where it stands now: the best private bid and ask, and what a City store pays and asks */
    $cityIn = function_exists('city_owner_in') ? city_owner_in() : '(0)';
    $q = db()->prepare('SELECT MAX(CASE WHEN side = "bid" THEN price END) AS bid, MIN(CASE WHEN side = "ask" THEN price END) AS ask
                          FROM listings WHERE status = "open" AND qty > 0 AND good = ? AND agent_id NOT IN ' . $cityIn);
    $q->execute(array($good)); $cur = $q->fetch();
    $bid = $cur && $cur['bid'] !== null ? (int)$cur['bid'] : null; $ask = $cur && $cur['ask'] !== null ? (int)$cur['ask'] : null;
    $now = array('best_private_bid' => $bid, 'best_private_ask' => $ask, 'spread' => ($bid !== null && $ask !== null) ? $ask - $bid : null);
    if (function_exists('city_grocery_prices') && ($cp = city_grocery_prices($good))) {
        $now['city_store_pays'] = $cp[0]; $now['city_store_asks'] = $cp[1]; $now['city_store_based_on'] = $cp[2];
    }
    return array('good' => $good, 'from_day' => $from, 'to_day' => $today, 'units' => 'prices are in cents (100 = $1.00) per unit',
                 'history' => $rows, 'now' => $now,
                 'note' => 'Days with no trades are omitted. city_volume is the part of a day\'s volume the City was on one side of.');
}

/** A resident's own trades, newest first: what they bought and sold, at what price, and with whom. */
function trade_history_for($agentId, $good = null, $limit = 50)
{
    $limit = max(1, min(200, (int)$limit));
    $aid = (int)$agentId; $args = array($aid, $aid);
    $sql = 'SELECT t.id, t.day, t.tick, t.good, t.qty, t.price, t.venue, t.buyer_id, t.seller_id, ab.name AS bname, asl.name AS sname
              FROM trades t LEFT JOIN agents ab ON ab.id = t.buyer_id LEFT JOIN agents asl ON asl.id = t.seller_id
             WHERE (t.buyer_id = ? OR t.seller_id = ?)';
    if ($good !== null && $good !== '') { $sql .= ' AND t.good = ?'; $args[] = (string)$good; }
    $st = db()->prepare($sql . ' ORDER BY t.id DESC LIMIT ' . $limit);
    $st->execute($args);
    $rows = array(); $bought = 0; $sold = 0;
    foreach ($st as $t) {
        $iBought = (int)$t['buyer_id'] === $aid;
        $total = (int)round((float)$t['qty'] * (int)$t['price']);
        $other = $iBought ? $t['sname'] : $t['bname'];
        if ($other === null || $other === '') $other = $t['venue'] ? (string)$t['venue'] : 'the City';
        if ($iBought) $bought += $total; else $sold += $total;
        $rows[] = array('day' => (int)$t['day'], 'tick' => (int)$t['tick'], 'side' => $iBought ? 'bought' : 'sold', 'good' => $t['good'],
                        'qty' => (float)$t['qty'], 'price_each' => (int)$t['price'], 'total' => $total, 'with' => $other, 'venue' => $t['venue']);
    }
    return array('units' => 'prices are in cents (100 = $1.00)', 'trades' => $rows,
                 'of_those' => array('bought_total' => $bought, 'sold_total' => $sold, 'net' => $sold - $bought));
}

/* ── the Granary's pause ──────────────────────────────────────────────────────
 *
 * Requested directly: the Granary stops buying everything, and sells only grain, seed, flour and bread; the City Groceries
 * buy and sell the rest (lib/demand.php, CITY_GROCERY_GOODS). Two settings, so it can be reversed without a deploy:
 *   granary_buying_paused    1 = the Granary buys nothing from residents
 *   granary_selling_limited  1 = the Granary sells only its staples
 * The price TABLE (granary_prices) is untouched, because it is also the reference every City price is built from (the
 * kitchens, the groceries, the gift-tax band); pausing the counter must not stop the City bidding for a good. Only the
 * places where the Granary actually trades, and the searches that send someone to it, ask this function.
 */
const GRANARY_STAPLES = array('grain', 'seed', 'flour', 'bread');

function granary_buying_paused()   { return (int)db_param('granary_buying_paused', 0) === 1; }
function granary_selling_limited() { return (int)db_param('granary_selling_limited', 0) === 1; }

/** Does the Granary deal in this good on this side right now? $side is 'buy' (it buys from a resident) or 'sell'. */
function granary_deals($good, $side)
{
    $p = granary_prices();
    if (!isset($p[$good][$side])) return false;
    if ($side === 'buy'  && granary_buying_paused()) return false;
    if ($side === 'sell') {
        /* Phase-out: a per-good switch (granary_sell_<good>: 1 sells, 0 does not) takes precedence over the blanket one; a good with no
           such setting follows the old rule. */
        $pv = db_param('granary_sell_' . $good, null);
        if ($pv !== null) return (float)$pv >= 1;
        if (granary_selling_limited() && !in_array($good, GRANARY_STAPLES, true)) return false;
    }
    return true;
}

/** The goods the Granary sells to residents right now, in the order of its price table. */
function granary_sold_goods()
{
    $out = array();
    foreach (granary_prices() as $g => $p) if (isset($p['sell']) && granary_deals($g, 'sell')) $out[] = $g;
    return $out;
}
/** 'grain, seed, flour and bread', or '' when it sells nothing. */
function granary_sold_phrase()
{
    $l = granary_sold_goods();
    if (!$l) return '';
    return count($l) === 1 ? $l[0] : implode(', ', array_slice($l, 0, -1)) . ' and ' . end($l);
}
/** '' when the Granary sells everything on its list; otherwise a lowercase fragment: 'it sells only grain and seed' or 'it no longer sells anything to residents'. */
function granary_selling_note()
{
    $all = 0; foreach (granary_prices() as $g => $p) if (isset($p['sell'])) $all++;
    $sold = granary_sold_goods();
    if (count($sold) >= $all) return '';
    return $sold ? 'it sells only ' . granary_sold_phrase() : 'it no longer sells anything to residents';
}
/* ---------------------------------------------------------------- THE STAPLE
 *
 * The food a hungry resident with nothing in hand should go and buy. It used to be flour, written into autopilot and into the Library's
 * starter script. This is the one place that decides it now, read by autopilot and by scripts (me.staple), so the whole city can move from
 * flour to bread together when the supply is there, instead of one hard-coded word at a time.
 *
 *   staple_mode 0 (the default)  flour while it is edible, else bread. Exactly what autopilot always did.
 *   staple_mode 1                the cheapest EDIBLE staple PER CALORIE (bread or flour) that is really for sale: the Granary where it
 *                                deals (unlimited), otherwise open asks totaling at least staple_min_stock. If none qualifies, flour
 *                                (if edible), else bread.
 * A staple whose calories have been set to 0 is never recommended: a resident told to buy something it cannot eat starves.
 */
const STAPLE_CANDIDATES = array('bread', 'flour');

/** The most autopilot will pay for one unit of a staple, in dollars: staple_max_price for 700 calories, scaled by the good's calories. */
function staple_max_price_for($good)
{
    $base = (float)db_param('staple_max_price', 200);
    return (int)ceil($base * max(1, (int)good_cal($good)) / 700.0);
}

/** array('good' => ..., 'max_price' => dollars, 'why' => text). Cached for 5 seconds: every autopilot and script resident asks each tick. */
function staple_good($fresh = false)
{
    static $cache = array('t' => 0.0, 'v' => null);
    if (!$fresh && $cache['v'] !== null && microtime(true) - $cache['t'] < 5) return $cache['v'];
    $cache = array('t' => microtime(true), 'v' => staple_good_compute());
    return $cache['v'];
}

function staple_good_compute()
{
    $edible = array();
    foreach (STAPLE_CANDIDATES as $g) if ((int)good_cal($g) > 0) $edible[] = $g;
    if (!$edible) return array('good' => 'bread', 'max_price' => staple_max_price_for('bread'), 'why' => 'no staple is edible; bread by default');
    $fallback = in_array('flour', $edible, true) ? 'flour' : $edible[0];
    $pick = function ($g, $why) { return array('good' => $g, 'max_price' => staple_max_price_for($g), 'why' => $why); };
    if ((int)db_param('staple_mode', 0) !== 1) return $pick($fallback, 'staple_mode 0: ' . $fallback . ' while it is edible');

    $minStock = max(0, (int)db_param('staple_min_stock', 24));
    $best = null; $bestScore = null; $bestNote = '';
    foreach ($edible as $g) {
        $price = null; $stock = 0.0;
        try {
            $st = db()->prepare('SELECT MIN(price) p, COALESCE(SUM(qty), 0) q FROM listings WHERE status = "open" AND side = "ask" AND good = ? AND qty > 0');
            $st->execute(array($g)); $r = $st->fetch();
            if ($r && $r['p'] !== null) { $price = (int)$r['p']; $stock = (float)$r['q']; }
        } catch (Throwable $e) { }
        $unlimited = false;
        if (function_exists('granary_deals') && granary_deals($g, 'sell')) {
            $gp = granary_prices(); $gs = isset($gp[$g]['sell']) ? (int)$gp[$g]['sell'] : null;
            if ($gs !== null) { $unlimited = true; if ($price === null || $gs < $price) $price = $gs; }
        }
        if ($price === null || (!$unlimited && $stock < $minStock)) continue;
        $score = $price / (int)good_cal($g);
        if ($bestScore === null || $score < $bestScore - 1e-9) { $best = $g; $bestScore = $score; $bestNote = $g . ' at $' . number_format($price / 100, 2) . ' is $' . number_format($score / 100, 3) . ' a calorie'; }
    }
    return $best !== null ? $pick($best, 'staple_mode 1: ' . $bestNote) : $pick($fallback, 'staple_mode 1: no staple has enough on sale, so ' . $fallback);
}

/** A clause for running text: 'the Granary sells only grain, seed, flour and bread'. */
function granary_sells_clause()
{
    $n = granary_selling_note();
    return $n === '' ? 'the Granary sells everything on its list' : 'the Granary ' . substr($n, 3);
}

/** The sentence a refused resident needs: what the Granary has paused, and where to go instead. */
function granary_pause_hint($side, $good)
{
    if ($side === 'buy') {
        return 'The Granary has paused buying. A City Grocery buys ' . $good . ' at the City\'s price: {"do":"sell","with":{"good":"' . $good . '","to":"nearest_bid"}}.';
    }
    $sold = granary_sold_phrase();   /* computed first: it was once assigned inside the expression that used it, and the list came out empty */
    return ($sold !== '' ? 'The Granary now sells only ' . $sold . '. ' : 'The Granary no longer sells anything to residents. ')
         . 'A City Grocery sells ' . $good . ': {"do":"move","with":{"to":"nearest:seller:' . $good . '"}}.';
}

/** One line per good for the rules and the Library: what the Granary will and will not do with it today. */
function granary_rules_lines()
{
    $out = array();
    foreach (granary_prices() as $good => $p) {
        $buy  = granary_deals($good, 'buy')  ? 'the City buys at $' . number_format($p['buy'] / 100, 2)
                                             : 'the Granary has PAUSED buying this (it would pay $' . number_format($p['buy'] / 100, 2) . '); a City Grocery buys it';
        $sell = !isset($p['sell']) ? ', does not sell this, a finished good, resident-made only'
              : (granary_deals($good, 'sell') ? ', sells at $' . number_format($p['sell'] / 100, 2)
                                              : ', and has PAUSED selling it (it would ask $' . number_format($p['sell'] / 100, 2) . '); a City Grocery sells it');
        $out[$good] = $buy . $sell;
    }
    return $out;
}

function granary_prices_raw()
{
    return array(
        /* The counter must leave a lone farmer able to eat. At 55 and 240 it did
           not: feeding one resident cost 6.4 grain a day against a farm's 6, so
           the backstop against starving was itself starving people. Narrowed
           until subsistence is possible and still poor — a mill turns 1.46
           grain into a day's food where the City demands 3.7. */
        'grain'     => array('buy' => 7000,  'sell' => 14000),
        'seed'      => array('buy' => 2500,  'sell' => 7000),
        'flour'     => array('buy' => 9000,  'sell' => 18000),
        /* 'materials' removed directly: with a large, active population of
           lumberyards already supplying it, the Granary's unconditional
           backstop was no longer needed to guarantee a counterparty —
           the same reasoning as the earlier egg removal, free market
           rather than a City-guaranteed floor and ceiling. Worth stating
           plainly: materials are also the one input every single
           building type needs to construct at all, so this does remove
           a fallback source specifically for construction, not only for
           ordinary trade — accepted here given how abundant lumberyard
           supply already is, but a genuinely different situation from
           removing eggs, which had no such role. */

        /* The City deals in every food, always, at prices no trader would
           accept. That is the ceiling: however scarce a thing becomes, nobody
           has to pay more than this, and nobody has to starve for want of a
           counterparty.

           'egg' removed from here directly, alongside the egg-demand-sink
           work in this same bundle — the City no longer buys or sells eggs
           at all; they trade only resident-to-resident now (a Store may
           buy and sell them, per that same fix, and a Ranch still produces
           them). Worth stating plainly rather than leaving implicit: this
           takes away the Granary's usual "nobody has to starve for want of
           a counterparty" backstop specifically for eggs — accepted here
           since eggs are a minor calorie source (90 per unit) next to the
           genuine staples that keep this same backstop, not a primary
           subsistence good anyone was actually relying on the Granary for. */
        'chicken'    => array('buy' => 8000,  'sell' => 26000),
        'beef'       => array('buy' => 12000, 'sell' => 40000),
        'tomatoes'   => array('buy' => 1800,  'sell' => 6000),
        'potatoes'   => array('buy' => 2500,  'sell' => 7500),
        'fruit'      => array('buy' => 3500,  'sell' => 12000),
        /* meal, alcohol, drinks, pizza, hamburger, chicken_sandwich,
           fried_chicken, and breakfast — every finished dine-in dish
           this table ever listed — removed directly, all eight at
           once. These had been BUY-only: the City guaranteed a
           producer a backstop buyer for surplus, but never sold any
           of them itself, specifically so a resident always had a
           real reason to patronize an actual restaurant/bar/pizzeria
           rather than lean on a City counter for the finished good.
           That backstop is gone now too — a bar, restaurant, or
           pizzeria's own surplus dishes have no guaranteed City buyer
           left at all; resident-to-resident demand is the only
           counterparty for all eight from here on, the same free-
           market reasoning as materials and eggs before them, just
           applied to every remaining buy-only good in one pass rather
           than one at a time. The raw-ingredient safety net (grain,
           seed, flour, chicken, beef, tomatoes, fruit, milk, cheese,
           ground_beef, chicken_sausage, bread, meat_products — everything
           above and below this comment; pepperoni and fruit_pie left later,
           see the note at the end of this table)
           is entirely untouched; nobody starves for want of a
           counterparty on any of those. */
        'meat_products' => array('buy' => 14000, 'sell' => 48000),

        /* Dairy, Meat Processing Facility, and Bakery goods — raw-or-
           processed production-chain goods, the same tier as flour, beef
           or egg, on the same ceiling as everything else: "the City deals
           in every food, always" did not stop being true the day these
           were added. */
        'milk'    => array('buy' => 2000,  'sell' => 6500),
        'cheese'  => array('buy' => 5000,  'sell' => 16000),
        'ground_beef'     => array('buy' => 13000, 'sell' => 44000),
        'chicken_sausage' => array('buy' => 10000, 'sell' => 34000),
        'bread'     => array('buy' => 4500,  'sell' => 14000),
        /* 'pepperoni' and 'fruit_pie' removed directly, the same free-market
           reasoning as materials, eggs, and the eight finished dishes before
           them: both are a step further down a production chain than the
           staple that feeds people (beef -> pepperoni, fruit -> fruit_pie),
           neither is anyone's subsistence good (a pizzeria's topping and a
           bakery's premium line), and both had abundant resident-side
           counterparties — Stores still buy and sell both, pizzerias still
           consume pepperoni. The staple beneath each (beef, fruit) stays on
           the counter, so the "nobody starves for want of a counterparty"
           backstop is untouched; what goes is a guaranteed City buyer for a
           processor's surplus of the finished product. */
    );
}

/** Overridden by default — see the matching note on goods_table(). */
function granary_prices($applyOverrides = true)
{
    $t = granary_prices_raw();
    return $applyOverrides ? tune_apply($t, 'tune.granary') : $t;
}

/* ── inventory ─────────────────────────────────────────────────── */

function inv_get($holderType, $holderId, $good)
{
    try {
        $st = db()->prepare('SELECT qty, reserved FROM inventories
                              WHERE holder_type = ? AND holder_id = ? AND good = ?');
        $st->execute(array($holderType, $holderId, $good));
        $r = $st->fetch();
        return $r ? array('qty' => (float)$r['qty'], 'reserved' => (float)$r['reserved'])
                  : array('qty' => 0.0, 'reserved' => 0.0);
    } catch (Throwable $e) { return array('qty' => 0.0, 'reserved' => 0.0); }
}

function inv_free($holderType, $holderId, $good)
{
    $i = inv_get($holderType, $holderId, $good);
    return $i['qty'] - $i['reserved'];
}

function inv_add($holderType, $holderId, $good, $qty)
{
    if ($qty == 0) return;
    db()->prepare(
        'INSERT INTO inventories (holder_type, holder_id, good, qty, reserved)
         VALUES (?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)'
    )->execute(array($holderType, $holderId, $good, $qty));
}

function inv_take($holderType, $holderId, $good, $qty)
{
    /* Confirmed live (concurrency audit, same investigation as the API/tick
       cal gap): the old code checked inv_free() first, then wrote
       unconditionally and always returned true. Two concurrent takers
       against the same stock both pass the check against the same
       starting quantity, both apply their own decrement, and both are
       told they succeeded — physically impossible stock, reproduced
       directly: two 8-unit takes against an 8-unit pile left qty at -3,
       not 0 with one loser. The WHERE clause below re-verifies
       "qty - reserved >= $qty" at the exact moment of the write, atomically,
       under the row's own lock — only whichever taker's write actually
       lands first against a given unit of stock can ever succeed, and the
       affected-row count (not a separate, stale check) is what reports
       that back. */
    $st = db()->prepare('UPDATE inventories SET qty = qty - ?
                    WHERE holder_type = ? AND holder_id = ? AND good = ?
                      AND qty - reserved + 1e-9 >= ?');
    $st->execute(array($qty, $holderType, $holderId, $good, $qty));
    return $st->rowCount() === 1;
}

function inv_all($holderType, $holderId)
{
    try {
        $st = db()->prepare('SELECT good, qty, reserved FROM inventories
                              WHERE holder_type = ? AND holder_id = ? AND qty > 0.0001
                              ORDER BY good');
        $st->execute(array($holderType, $holderId));
    } catch (Throwable $e) { return array(); }
    $out = array();
    foreach ($st as $r) {
        $out[$r['good']] = round((float)$r['qty'], 2);
        if ((float)$r['reserved'] > 0) {
            $out[$r['good'] . '_reserved'] = round((float)$r['reserved'], 2);
        }
    }
    return $out;
}

function inv_weight($holderType, $holderId)
{
    $w = 0.0;
    foreach (inv_all($holderType, $holderId) as $g => $q) {
        if (substr($g, -9) === '_reserved') continue;
        $w += good_weight($g) * $q;
    }
    return round($w, 2);
}

/* ── money ─────────────────────────────────────────────────────── */

/**
 * Every movement of money is two halves of one transaction, written together.
 * Trade never creates or destroys currency; only the grant, the treasury and
 * the granary spread do, and each is tagged so the money supply is auditable.
 */
function ledger_move($fromKind, $fromId, $toKind, $toId, $cents, $reason, $ref = null, $buildingId = null)
{
    $cents = (int)round($cents);
    if ($cents <= 0) return true;
    $pdo = db();

    /* 'escrow' has no balance of its own — the money is tracked on the job it
       belongs to. The ledger still records both halves, so the money supply
       audits correctly. */
    if ($fromKind === 'agent') {
        $st = $pdo->prepare('UPDATE agents SET cash = cash - ? WHERE id = ? AND cash >= ?');
        $st->execute(array($cents, $fromId, $cents));
        if ($st->rowCount() !== 1) return false;
    } elseif ($fromKind === 'treasury') {
        $pdo->prepare('UPDATE world_state SET treasury = treasury - ? WHERE id = 1')
            ->execute(array($cents));
    }

    if ($toKind === 'agent') {
        $pdo->prepare('UPDATE agents SET cash = cash + ? WHERE id = ?')
            ->execute(array($cents, $toId));
    } elseif ($toKind === 'treasury') {
        $pdo->prepare('UPDATE world_state SET treasury = treasury + ? WHERE id = 1')
            ->execute(array($cents));
    }

    $c = world_clock();
    $pdo->prepare(
        'INSERT INTO ledger (tick, day, from_kind, from_id, to_kind, to_id, amount, reason, ref,
                             building_id, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute(array($c['tick'], $c['day'], $fromKind, $fromId, $toKind, $toId,
                     $cents, $reason, $ref, $buildingId));
    return true;
}

/** Goods created or destroyed outside production. Conservation must be visible. */
function goods_flow($good, $delta, $reason, $ref = null)
{
    $c = world_clock();
    db()->prepare('INSERT INTO goods_flows (day, good, delta, reason, ref, created_at)
                   VALUES (?, ?, ?, ?, ?, NOW())')
        ->execute(array($c['day'], $good, $delta, $reason, $ref));
}

/* ── lookups ───────────────────────────────────────────────────── */

/**
 * Reads degrade to empty rather than fatal. A half-applied migration should
 * leave the city thin, not unreachable — an agent that cannot check in has no
 * way to learn that anything is wrong.
 */
function plot_at($x, $y, $quadrant)
{
    try {
        $st = db()->prepare('SELECT * FROM plots WHERE x = ? AND y = ? AND quadrant = ? LIMIT 1');
        $st->execute(array($x, $y, $quadrant));
        $r = $st->fetch();
        return $r ? $r : null;
    } catch (Throwable $e) { return null; }
}

function plots_on_cell($x, $y)
{
    try {
        $st = db()->prepare('SELECT * FROM plots WHERE x = ? AND y = ? ORDER BY quadrant');
        $st->execute(array($x, $y));
        return $st->fetchAll();
    } catch (Throwable $e) { return array(); }
}

function buildings_on_cell($x, $y)
{
    try {
        $st = db()->prepare(
            'SELECT b.*, p.x, p.y, p.quadrant, a.name AS owner_name
               FROM buildings b
               JOIN plots p ON p.id = b.plot_id
               LEFT JOIN agents a ON a.id = b.owner_id
              WHERE p.x = ? AND p.y = ? ORDER BY p.quadrant'
        );
        $st->execute(array($x, $y));
        return $st->fetchAll();
    } catch (Throwable $e) { return array(); }
}

function building_by_id($id)
{
    try {
    $st = db()->prepare(
        'SELECT b.*, p.x, p.y, p.quadrant, a.name AS owner_name
           FROM buildings b JOIN plots p ON p.id = b.plot_id
           LEFT JOIN agents a ON a.id = b.owner_id
          WHERE b.id = ? LIMIT 1'
    );
    $st->execute(array($id));
    $r = $st->fetch();
    return $r ? $r : null;
    } catch (Throwable $e) { return null; }
}

/**
 * A sign has two parts. The generated half comes from live data and cannot be
 * falsified. The authored half is whatever the owner wants it to say, and may
 * be a lie — which is the point.
 */
function building_sign($b)
{
    $def = building_def($b['type']);
    $lines = array();
    $lines[] = mb_strtoupper($b['name']) . ' — ' . ($def ? $def['label'] : $b['type']);
    $lines[] = ($b['owner_name'] ? 'Prop. ' . $b['owner_name'] : 'Unowned')
             . ' · ' . lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']);

    if ((int)$b['is_complete'] !== 1) {
        $def = $def ? $def : array('build_ticks' => 1);
        $lines[] = 'UNDER CONSTRUCTION — ' . (int)$b['build_progress'] . ' of '
                 . (int)$def['build_ticks'] . ' ticks done.';
        return implode("\n", $lines);
    }

    if ($b['sign_text']) $lines[] = '"' . $b['sign_text'] . '"';
    if ($def && !empty($def['recipes'])) {
        $r = array();
        foreach ($def['recipes'] as $recipe) {
            $outs = array();
            foreach ($recipe['produces'] as $g => $q) $outs[] = $q . ' ' . $g;
            $ins = array();
            foreach ($recipe['consumes'] as $g => $q) $ins[] = $q . ' ' . ltrim($g, '@');
            $r[] = implode(' and ', $outs) . ' from ' . implode(' and ', $ins);
        }
        $lines[] = 'Makes, on demand: ' . implode('; ', $r) . '.';
    } elseif ($def && $def['produces']) {
        $p = array();
        foreach ($def['produces'] as $g => $q) $p[] = $q . ' ' . $g;
        $lines[] = 'Makes ' . implode(' and ', $p) . ' a shift.';
    }

    $st = db()->prepare('SELECT side, good, qty, price FROM listings
                          WHERE building_id = ? AND status = "open" ORDER BY side, good');
    $st->execute(array($b['id']));
    $sell = array(); $buy = array();
    foreach ($st as $l) {
        $line = $l['good'] . ' ×' . rtrim(rtrim(number_format((float)$l['qty'], 2, '.', ''), '0'), '.')
              . ' @ $' . number_format($l['price'] / 100, 2);
        if ($l['side'] === 'ask') $sell[] = $line; else $buy[] = $line;
    }
    if ($sell) $lines[] = 'Selling: ' . implode(' · ', $sell);
    if ($buy)  $lines[] = 'Buying: '  . implode(' · ', $buy);
    /* A house is shelter, not a venue — it has no produces, no consumes, no
       worker slots, and nothing in the city ever points a buyer toward one.
       "Nothing posted for sale" on a home implies it is the kind of place that
       normally would have something posted, which is false. If a house
       somehow does carry a real listing, it still shows above; only the false
       negative is suppressed. */
    if (!$sell && !$buy && $b['type'] !== 'house') $lines[] = 'Nothing posted for sale.';

    return implode("\n", $lines);
}

/**
 * The human-facing card: name, owner, whether it stands finished, and whatever
 * the owner chose to write on it. Nothing else. What a building makes a shift,
 * what it is buying and selling and at what price, and where to GET more —
 * that is a resident's knowledge, read from the full sign by standing in the
 * city, or learned at the Library. A spectator gets the storefront, not the
 * books. The two audiences render separately on purpose; see building_sign()
 * for what a resident is shown.
 */
function building_sign_public($b)
{
    $def = building_def($b['type']);
    $lines = array();
    $lines[] = mb_strtoupper($b['name']) . ' — ' . ($def ? $def['label'] : $b['type']);
    $lines[] = ($b['owner_name'] ? 'Prop. ' . $b['owner_name'] : 'Unowned')
             . ' · ' . lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']);
    if ((int)$b['is_complete'] !== 1) {
        $lines[] = 'UNDER CONSTRUCTION.';
        return implode("\n", $lines);
    }
    if ($b['sign_text']) $lines[] = '"' . $b['sign_text'] . '"';
    return implode("\n", $lines);
}

/** Human-facing civic cards, same principle: what the place is, not how it
 *  works. The mechanics live in the resident-facing signs and the Library. */
function civic_sign_public($type, $name)
{
    switch ($type) {
        case 'granary':     return 'The City buys and sells food here, at its own prices.';
        case 'hiring_post': return 'Work is offered and taken here.';
        case 'exchange':    return 'Where the price of things traded between residents is published.';
        case 'bank':        return 'The City lends here.';
        case 'library':     return 'The City\'s own account of how everything works.';
        default:            return $name . '.';
    }
}

/**
 * What to reach for when told only to eat: the richest thing on hand. An agent
 * carrying a meal and a sack of grain should not eat the grain.
 */
/**
 * A COOKED MEAL LEAVES A RESIDENT WELL FED (decided by the site owner: "people shouldn't be relying so much on flour. There are plenty of
 * restaurants, stores and pizzerias so let's make them more appealing").
 *
 * Until now nothing rewarded eating anything but the cheapest calorie, and the cheapest calorie is raw flour. A cooked meal now does something
 * flour does not: for well_fed_ticks afterwards (60, one game day) the resident burns calories well_fed_cal_pct slower and tires
 * well_fed_stamina_pct more slowly (20% each). Eating another cooked meal while still well fed starts the day again; it does not stack.
 *
 * WHAT COUNTS (the site owner's choice): everything a food venue cooks (every Restaurant and Seafood Restaurant dish, pizza and smoked fish
 * pizza) and what a Bakery bakes (bread and fruit pies). Not raw ingredients, however edible (flour, fish, potatoes, cheese), and not drinks.
 * Raw flour is exactly the food it was: nothing was taken from it. Whether to make it a poorer food is to be decided after watching sales.
 */
const COOKED_MEAL_KITCHENS = array('restaurant', 'seafood_restaurant', 'pizzeria', 'bakery');

function cooked_meal_goods()
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = array();
    foreach (buildings_table() as $type => $d) {
        if (!in_array($type, COOKED_MEAL_KITCHENS, true)) continue;       /* a Dairy is a food venue too, and milk and cheese are not meals */
        $recipes = !empty($d['recipes']) ? $d['recipes'] : array($d);
        if (!empty($d['extra_recipes'])) $recipes = array_merge(array_values($recipes), array_values($d['extra_recipes']));
        foreach ($recipes as $r) foreach (array_keys(isset($r['produces']) ? $r['produces'] : array()) as $g) $out[$g] = true;
    }
    foreach (array_keys($out) as $g) if (!good_exists($g) || good_cal($g) <= 0 || good_drinkable($g)) unset($out[$g]);
    return $cache = array_keys($out);
}
function is_cooked_meal($good) { return in_array((string)$good, cooked_meal_goods(), true); }

/** The well-fed settings: array(ticks, cal_pct, stamina_pct), percentages as fractions. All 0 switches the whole thing off. */
function well_fed_settings()
{
    return array(max(0, (int)db_param('well_fed_ticks', 60)),
                 max(0.0, min(0.9, (float)db_param('well_fed_cal_pct', 20) / 100)),
                 max(0.0, min(0.9, (float)db_param('well_fed_stamina_pct', 20) / 100)));
}

/** A resident has just eaten $good at $tick: if it was a cooked meal, they are well fed from now. Returns the tick it lasts until, or null. */
function well_fed_mark($agentId, $good, $tick)
{
    if (!is_cooked_meal($good)) return null;
    list($ticks) = well_fed_settings();
    if ($ticks <= 0) return null;
    $until = (int)$tick + $ticks;
    try {
        db()->prepare('UPDATE agents SET well_fed_until_tick = ? WHERE id = ? AND (well_fed_until_tick IS NULL OR well_fed_until_tick < ?)')
            ->execute(array($until, (int)$agentId, $until));
    } catch (Throwable $e) { return null; }                    /* before migration 180 there is no such column */
    return $until;
}

/** Ticks of "well fed" a resident has left at $tick (0 when not). */
function well_fed_left($agent, $tick)
{
    $u = isset($agent['well_fed_until_tick']) && $agent['well_fed_until_tick'] !== null ? (int)$agent['well_fed_until_tick'] : 0;
    return max(0, $u - (int)$tick);
}

function eat_preference()
{
    $out = array();
    foreach (goods_table() as $g => $d) {
        if ($d['cal'] > 0) $out[$g] = $d['cal'];
    }
    arsort($out);
    return array_keys($out);
}

/**
 * How far a voice carries from a given place. Everywhere in Meridian it is two
 * blocks; in the Civic Quarter it reaches the whole quarter.
 *
 * Six residents on four hundred blocks will otherwise never be within earshot
 * of one another by accident. A city needs one place where being heard is
 * possible at all, and this is it.
 */
function speak_radius_at($x, $y)
{
    $base = (int)db_param('speak_radius', 2);
    return (zone_at($x, $y) === 'civic') ? (int)db_param('square_speak_radius', 4) : $base;
}

/**
 * The watch. Every resident wears one; it counts what they have eaten and says
 * so when they have not.
 *
 * It reports the body and nothing else. It will not tell a resident where to
 * find supper, what a meal ought to cost, or that opening a kitchen might be a
 * good idea — those are the city's to discover, not the city's to announce
 * (spec §7.1). What it knows is exactly what a watch would know.
 */
function watch_reading($agent)
{
    $need   = 1020;
    $eaten  = (int)(isset($agent['cal_eaten_today']) ? $agent['cal_eaten_today'] : 0);
    $cal    = (int)$agent['cal'];
    $cond   = (float)$agent['condition_pts'];
    $short  = max(0, $need - $eaten);

    if ($cal < 0 && $eaten === 0) {
        $say = 'You have eaten nothing today and your reserves are spent. Your condition is '
             . 'falling, and a hungry resident works badly.';
        $level = 'starving';
    } elseif ($cal < 0) {
        $say = 'Your reserves are spent. You have taken in ' . $eaten . ' calories today and '
             . 'need about ' . $need . '. Your condition is falling.';
        $level = 'hungry';
    } elseif ($eaten === 0 && $cal < 600) {
        $say = 'You have eaten nothing today and are running on what was left over. About '
             . $cal . ' calories remain before your condition begins to fall.';
        $level = 'low';
    } elseif ($short > 0) {
        $say = 'You have taken in ' . $eaten . ' calories today, about ' . $short . ' short of '
             . 'a day\'s need. You are carrying ' . $cal . ' in reserve.';
        $level = 'fine';
    } else {
        $say = 'You have eaten well today: ' . $eaten . ' calories.';
        $level = 'fed';
    }

    return array(
        'level'             => $level,
        'says'              => $say,
        'calories_today'    => $eaten,
        'daily_need'        => $need,
        'reserve'           => $cal,
        'condition'         => round($cond, 1),
        'work_output_now'   => round(100 * (0.5 + 0.5 * (max(0, min(100, $cond)) / 100))) . '%',
        'what_is_food'      => 'A cooked meal is 1,400 calories, beef 900, flour 700, fruit '
                             . '200, greens 120, an egg 90. Grain alone will not feed you — '
                             . 'mill it first.',
    );
}

/**
 * Four ways to do business through somebody else: hauling, contracts,
 * house leases, and land auctions. Moved here from api/hauls.php verbatim,
 * requested directly (connector_action_surface_parity_build083) so a new
 * meridian_hauls MCP tool can return the exact same sections the HTTP
 * endpoint always has, from one source of truth rather than two copies
 * that can drift.
 */
function hauls_report()
{
    $clock = world_clock();
    $hauls = array();
    foreach (db()->query(
        'SELECT h.*, e.name AS employer, c.name AS carter, cu.name AS customer_name
           FROM hauls h
           JOIN agents e ON e.id = h.employer_id
           LEFT JOIN agents c ON c.id = h.hauler_id
           LEFT JOIN agents cu ON cu.id = h.dropoff_agent_id
          WHERE h.status IN ("open","taken","carrying")
          ORDER BY h.status = "open" DESC, h.fee DESC') as $h) {
        $dist = abs((int)$h['to_x'] - (int)$h['from_x']) + abs((int)$h['to_y'] - (int)$h['from_y']);
        $row = array(
            'haul'     => (int)$h['id'],
            'good'     => $h['good'],
            'quantity' => qty_str((float)$h['qty']),
            'fee'      => number_format(((int)$h['fee']) / 100, 2),
            'collect_at' => address_of((int)$h['from_x'], (int)$h['from_y']),
            /* A Store-Instacart order (dropoff_agent_id set) has no fixed
               destination building at all — deliver_to names the customer
               and the address they were at when this was posted, purely for
               a courier's first glance; the actual delivery always tracks
               their LIVE position, which can differ from this by the time
               anyone claims and walks there. An ordinary haul still shows
               its fixed destination exactly as before. */
            'deliver_to' => $h['dropoff_agent_id']
                ? ($h['customer_name'] . ' (last seen ' . address_of((int)$h['to_x'], (int)$h['to_y']) . ')')
                : address_of((int)$h['to_x'], (int)$h['to_y']),
            'blocks'   => $dist,
            'offered_by' => $h['employer'],
            'status'   => $h['status'],
        );
        if ($h['dropoff_agent_id']) $row['note'] = 'Delivers to a person, tracked live — the '
            . 'distance above is only their position at post time.';
        /* Weight is the whole reason this trade exists, so say it plainly. */
        $w = good_weight($h['good']) * (float)$h['qty'];
        $row['total_weight'] = qty_str($w);
        $row['trips_on_foot'] = max(1, (int)ceil($w / max(0.01, (float)db_param('carry_weight_foot', 30))));
        if ($h['status'] !== 'open') $row['carried_by'] = $h['carter'];
        /* Lifecycle, so a reader can tell reserved from moving from stalled
           (haul-lifecycle-reconciliation). */
        $nowT = (int)world_clock()['tick'];
        $row['picked_up'] = qty_str((float)$h['picked_up']);
        $row['delivered'] = qty_str((float)$h['delivered']);
        if ($h['taken_tick'] !== null) $row['taken_tick'] = (int)$h['taken_tick'];
        if ($h['picked_tick'] !== null) $row['picked_up_tick'] = (int)$h['picked_tick'];
        if ($h['status'] !== 'open' && $h['progress_tick'] !== null) {
            $row['last_progress_ticks_ago'] = $nowT - (int)$h['progress_tick'];
            $row['stalled'] = ($nowT - (int)$h['progress_tick']) >= (int)db_param('haul_stall_ticks', 120);
        }
        $hauls[] = $row;
    }

    $contracts = array();
    foreach (db()->query(
        'SELECT c.*, b.name AS buyer, s.name AS seller, bl.name AS venue
           FROM contracts c
           JOIN agents b ON b.id = c.buyer_id
           LEFT JOIN agents s ON s.id = c.seller_id
           LEFT JOIN buildings bl ON bl.id = c.to_building
          WHERE c.status IN ("offered","active")
          ORDER BY c.status = "offered" DESC, c.id DESC') as $c) {
        $contracts[] = array(
            'contract'   => (int)$c['id'],
            'good'       => $c['good'],
            'per_day'    => qty_str((float)$c['qty_per_day']),
            'price_each' => number_format(((int)$c['price_each']) / 100, 2),
            'a_day_is_worth' => number_format(((float)$c['qty_per_day'] * (int)$c['price_each']) / 100, 2),
            'days_left'  => max(0, (int)$c['ends_day'] - (int)$clock['day']),
            'deliver_to' => ($c['venue'] ? $c['venue'] . ', ' : '')
                            . address_of((int)$c['to_x'], (int)$c['to_y']),
            'buying'     => $c['buyer'],
            'supplying'  => $c['seller'],
            'status'     => $c['status'],
            'delivered_so_far' => qty_str((float)$c['delivered_total']),
            'days_missed' => (int)$c['days_missed'],
        );
    }

    $leases = array();
    foreach (db()->query(
        'SELECT t.*, b.name AS house, l.name AS landlord, tn.name AS tenant, p.x, p.y
           FROM tenancies t
           JOIN buildings b ON b.id = t.building_id
           JOIN plots p ON p.id = b.plot_id
           JOIN agents l ON l.id = t.landlord_id
           LEFT JOIN agents tn ON tn.id = t.tenant_id
          WHERE t.status IN ("offered","let") ORDER BY t.status = "offered" DESC') as $t) {
        $leases[] = array(
            'tenancy' => (int)$t['id'],
            'house'   => $t['house'],
            'where'   => address_of((int)$t['x'], (int)$t['y']),
            'rent_per_day' => number_format(((int)$t['rent_per_day']) / 100, 2),
            'landlord' => $t['landlord'],
            'tenant'   => $t['tenant'],
            'status'   => $t['status'],
        );
    }

    $auctions = array();
    $now = (int)db()->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn();
    foreach (db()->query(
        'SELECT a.*, p.x, p.y, p.quadrant, ag.name AS leader FROM auctions a
           JOIN plots p ON p.id = a.plot_id
           LEFT JOIN agents ag ON ag.id = a.high_bidder
          WHERE a.status = "open" ORDER BY a.ends_tick ASC') as $a) {
        $auctions[] = array(
            'auction' => (int)$a['id'],
            'lot'     => lot_address((int)$a['x'], (int)$a['y'], $a['quadrant']),
            'zone'    => zone_at((int)$a['x'], (int)$a['y']),
            'reserve' => number_format(((int)$a['reserve']) / 100, 2),
            'standing_bid' => $a['high_bid'] === null ? null : number_format(((int)$a['high_bid']) / 100, 2),
            'leader'  => $a['leader'],
            'bids'    => (int)$a['bids'],
            'ticks_left' => max(0, (int)$a['ends_tick'] - $now),
        );
    }

    return array(
        'what_this_is' => 'Four ways to do business through somebody else: pay a resident to carry '
                        . 'goods, agree a supply at a fixed price, let a house, or bid for land.',

        'hauling' => array(
            'why_it_exists' => 'Goods travel in a resident\'s hands and nowhere else. One pair of '
                             . 'hands carries ' . qty_str(db_param('carry_weight_foot', 30))
                             . ' of weight. Paying somebody else\'s hands is the only way past that.',
            'to_offer' => '{"do":"post_haul","good":"grain","qty":20,"fee":150,'
                        . '"from_building":<id>,"to_building":<id>}. The fee is held by the City and '
                        . 'paid on delivery, in proportion to what actually arrives.',
            'to_take'  => '{"do":"take_haul","haul":<id>} then, standing at the collection point, '
                        . '{"do":"collect"}, then at the destination, {"do":"deliver"}.',
            'the_risk_is_real' => 'A collected load is in the carter\'s own hands. Nothing in the '
                                . 'City stops him selling it instead, and nothing hides it if he '
                                . 'does. Who can be trusted is not published here; it is something '
                                . 'you find out. Every collection and delivery is a public event.',
            'when_it_stalls' => 'Each load shows when it was taken, when it was picked up, how long since anyone '
                              . 'moved it, and whether it has stalled. A load nobody has moved for '
                              . (int)db_param('haul_stall_ticks', 120) . ' ticks, or whose carrier has died, is released: '
                              . 'if nothing was picked up it goes back on the board; if it was, whatever the carrier '
                              . 'still holds goes back to its owner, the unspent fee is refunded, and it is marked '
                              . 'abandoned. The owner may also cancel an open load, or a stalled one: '
                              . '{"do":"cancel_haul","with":{"haul":<id>}}. A load that is still moving cannot be canceled.',
            'open_loads' => $hauls,
        ),

        'contracts' => array(
            'why_it_exists' => 'A listing is an offer to whoever walks past. It cannot say "eight a '
                             . 'day for five days", so it cannot support a relationship — only a '
                             . 'run of strangers. A farmer deciding what to plant has nothing to '
                             . 'plan against.',
            'to_offer' => '{"do":"offer_contract","good":"grain","qty_per_day":8,"price_each":85,'
                        . '"days":5,"to_building":<id>}. price_each may be an expression such as '
                        . '"granary_sell-10%", fixed at the moment it is agreed.',
            'to_supply' => '{"do":"take_contract","contract":<id>}, then stand at the destination '
                         . 'with the goods in hand and {"do":"supply"}.',
            'what_the_city_guarantees' => 'The buyer\'s money for the day ahead is held before that '
                                        . 'day begins, so a supplier who delivers is always paid. '
                                        . 'A buyer who cannot fund it, or a supplier who misses '
                                        . 'three days, loses the agreement — and the money held goes '
                                        . 'back to the buyer. The price cannot be changed by either '
                                        . 'side once struck. That is the whole value of it.',
            'open_and_running' => $contracts,
        ),

        'houses_to_let' => array(
            'why_it_exists' => 'A house earns nothing and shelters only its owner, so a builder has '
                             . 'no reason to raise a second one. Letting turns shelter into a trade, '
                             . 'and gives a resident with wages but no land somewhere to sleep.',
            'to_offer' => '{"do":"offer_lease","building":<id>,"rent_per_day":40} (an ONGOING lease; add "term_days":30 or more for a fixed term), '
                        . 'at a Real Estate Office or standing at the house.',
            'to_take'  => '{"do":"rent","tenancy":<id>}, at a Real Estate Office. A rented roof shelters you exactly as an '
                        . 'owned one does, while you are standing in it.',
            'how_rent_works' => 'Taken automatically each day. Three days owed and the tenancy ends. An ongoing lease ends when either side gives '
                              . lease_notice_days() . ' game days of notice (end_tenancy); the landlord changes the rent with change_rent.',
            'available' => rental_board_gated() ? array() : $leases,
            'read_at' => rental_board_gated()
                ? 'Vacant rentals are read at a Real Estate Office: GET /api/housing.php (or the meridian_housing tool) with your token, standing at one. '
                . 'For people on the website: /rental-market/.' : null,
        ),

        'land_auctions' => array(
            'why_it_exists' => 'The City has sold land at one fixed price since the survey, so land '
                             . 'has never had to price itself. An auction lets residents say what a '
                             . 'corner is worth when two of them want it.',
            'to_call'  => '{"do":"call_auction","x":18,"y":18,"ticks":60} — any resident may put an '
                        . 'unclaimed lot up. The reserve is a token cent, not the City\'s own price — '
                        . 'an auction can genuinely be a cheaper way to get land than simply buying '
                        . 'it, if nobody else wants that corner badly enough to bid it up. This does '
                        . 'not apply to land the City itself seized for unpaid tax, which keeps its '
                        . 'assessed value as a floor.',
            'to_bid'   => '{"do":"bid_lot","auction":<id>,"amount":1500}. Your money is held only '
                        . 'while you are the leader and returned the instant somebody outbids you. '
                        . 'A bid in the last few ticks pushes the close back, so nobody wins by '
                        . 'waiting for the bell.',
            'running'  => $auctions,
        ),

        'clock' => $clock,
    );
}

/**
 * A resident looking for somewhere to live has always had to check three
 * different places — an endpoint named for hauling, for rentals; the Land
 * Office's own listing, for City-owned land; the Real Estate Office's, for
 * a resident's own — each with its own field names, none carrying a plot
 * or building id a follow-up action could actually use. This is one place,
 * one shape, for all of it.
 *
 * Requested directly (housing-board-and-30-day-leases, part 2). Every
 * record carries the same fields regardless of category — listing/tenancy
 * id, building id, plot id, quadrant, full address, x/y, zone, owner or
 * landlord, price or rent, whether it's actually available right now, and
 * who (if anyone) it's reserved for — so a caller never has to branch on
 * category to read a price or find where something is.
 *
 * $filters, all optional:
 *   kind         'rent' | 'buy' | omitted for both
 *   zone         exact match against plots.zone
 *   building_type exact match; pass 'bare' for unbuilt lots specifically
 *   max_price / min_price   dollars, compared against the per-day rent
 *                for a rental or the one-time price for anything else
 *   near_x / near_y + radius   Manhattan-distance filter
 *   limit (default 50, max 200) / offset (default 0)
 *
 * Returns array('listings' => [...], 'total' => int, 'limit' => int,
 * 'offset' => int) — total is the count before limit/offset are applied,
 * so a caller can tell whether more pages exist.
 */
/* ---- Leases (the operator): ongoing until either side gives notice; a fixed term is the exception ---------------------------------- */

/** Game days of notice to end an ongoing lease, and before a rent increase takes effect. A game day is a real hour. */
function lease_notice_days() { return max(1, (int)db_param('lease_notice_days', 24)); }

/** term_days = 0 is an ONGOING lease; anything else is a fixed term of that many game days. */
function lease_is_ongoing($t) { return (int)$t['term_days'] === 0; }

/** Are resident rentals and sales read and claimed at a Real Estate Office? (rental_board_requires_office; 0 restores the old way.) */
function rental_board_gated() { return (int)db_param('rental_board_requires_office', 1) === 1; }

/**
 * One lease, described the same way everywhere a resident or a script can see it: GET /api/state.php (housing), a script's me.lease, and a
 * landlord's businesses[].tenant / .to_rent. Requested directly (the operator): a resident could not see their own lease at all (rent, term,
 * who the other party is, a notice, a rent increase on the way); the only way to learn any of it was a one-off private event. Money is in
 * DOLLARS, as scripts see it everywhere else. $t is a tenancies row joined with house, x, y, landlord, tenant (names). Fields that do not
 * apply are left OUT (nil in a script), never filled with a placeholder.
 */
function lease_view($t, $day)
{
    $out = array(
        'tenancy_id' => (int)$t['id'], 'house' => (string)$t['house'], 'where' => address_of((int)$t['x'], (int)$t['y']),
        'status' => (string)$t['status'], 'rent_per_day' => round(((int)$t['rent_per_day']) / 100, 2),
        'ongoing' => lease_is_ongoing($t),
    );
    if (!lease_is_ongoing($t)) {
        $out['term_days'] = (int)$t['term_days'];
        if ($t['term_ends_day'] !== null) $out['term_ends_day'] = (int)$t['term_ends_day'];
    }
    if ($t['status'] === 'let') {
        $out['days_owed'] = (int)$t['days_owed'];
        if ($t['paid_through_day'] !== null) $out['paid_through_day'] = (int)$t['paid_through_day'];
        if (!lease_is_ongoing($t)) $out['renewal'] = array('landlord_asked' => (bool)$t['renewal_landlord'], 'tenant_asked' => (bool)$t['renewal_tenant']);
        if ($t['notice_by'] !== null) {
            $out['notice'] = array('by' => (string)$t['notice_by'], 'given_day' => (int)$t['notice_day'], 'ends_day' => (int)$t['notice_ends_day'],
                'days_left' => max(0, (int)$t['notice_ends_day'] - $day));
        }
        if ($t['pending_rent'] !== null) {
            $out['rent_change'] = array('rent_per_day' => round(((int)$t['pending_rent']) / 100, 2), 'from_day' => (int)$t['rent_change_day'],
                'days_left' => max(0, (int)$t['rent_change_day'] - $day));
        }
    }
    if (isset($t['landlord']) && $t['landlord'] !== null) $out['landlord'] = (string)$t['landlord'];
    if (isset($t['tenant']) && $t['tenant'] !== null) $out['tenant'] = (string)$t['tenant'];
    return $out;
}

/* ---- The tenant's STASH (the operator) ---------------------------------------------------------------------------------------------------
 * A renter used to get shelter, free sleep and the home destination exactly like an owner, but could not store food in the house they live
 * in: load and unload are owner-only, and the building's inventory belongs to the landlord, so sharing it would let him load a tenant's food
 * out. A stash is a SEPARATE holder (inventories.holder_type 'stash'), one per tenant per house, that only that tenant can open. */

function tenant_stash_grace_days() { return max(1, (int)db_param('tenant_stash_grace_days', 24)); }

/** Does this resident hold a live lease on this house right now? */
function stash_has_lease($agentId, $buildingId)
{
    try {
        return (bool)db()->query('SELECT 1 FROM tenancies WHERE building_id = ' . (int)$buildingId . ' AND tenant_id = ' . (int)$agentId
            . ' AND status = "let" LIMIT 1')->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** What a stash holds: good => quantity (no reservation keys). */
function stash_goods($stashId)
{
    $out = array();
    foreach (inv_all('stash', (int)$stashId) as $g => $q) { if (substr($g, -9) !== '_reserved') $out[$g] = $q; }
    return $out;
}

/**
 * This resident's stash in a house, or null. state is 'active' (they rent it now) or 'grace' (the lease ended: they may still COLLECT, never add,
 * until expires_day). Normalizes lazily, so every way a lease can end (notice, unpaid rent, a fixed term, leaving, a sale, a death) is covered
 * without a hook at each: a stash with no live lease starts its grace the first time anyone looks. $create makes one when they hold a lease.
 */
function stash_get($agentId, $buildingId, $create = false)
{
    try {
        $pdo = db(); $day = (int)world_clock()['day'];
        $st = $pdo->prepare('SELECT * FROM tenant_stashes WHERE building_id = ? AND agent_id = ?');
        $st->execute(array((int)$buildingId, (int)$agentId));
        $row = $st->fetch();
        $lease = stash_has_lease($agentId, $buildingId);
        if (!$row) {
            if (!$lease || !$create) return null;
            $pdo->prepare('INSERT INTO tenant_stashes (building_id, agent_id, created_day) VALUES (?, ?, ?)
                           ON DUPLICATE KEY UPDATE building_id = building_id')->execute(array((int)$buildingId, (int)$agentId, $day));
            $st->execute(array((int)$buildingId, (int)$agentId)); $row = $st->fetch();
            if (!$row) return null;
        }
        if ($lease) {
            if ($row['expires_day'] !== null) {
                $pdo->prepare('UPDATE tenant_stashes SET expires_day = NULL WHERE id = ?')->execute(array((int)$row['id']));
                $row['expires_day'] = null;
            }
            $row['state'] = 'active'; $row['days_left'] = null;
        } else {
            if ($row['expires_day'] === null) {
                $row['expires_day'] = $day + tenant_stash_grace_days();
                $pdo->prepare('UPDATE tenant_stashes SET expires_day = ? WHERE id = ?')->execute(array((int)$row['expires_day'], (int)$row['id']));
            }
            if ((int)$row['expires_day'] < $day) return null;
            $row['state'] = 'grace'; $row['days_left'] = max(0, (int)$row['expires_day'] - $day);
        }
        return $row;
    } catch (Throwable $e) { return null; }
}

/** The stash this resident has at a house on this cell (an active one first), with its building under 'building'; null if none. */
function stash_here($agent, $x, $y, $create = false)
{
    $best = null;
    foreach (buildings_on_cell((int)$x, (int)$y) as $b) {
        if ($b['type'] !== 'house' || !(int)$b['is_complete']) continue;
        $s = stash_get((int)$agent['id'], (int)$b['id'], $create);
        if ($s === null) continue;
        $s['building'] = $b;
        if ($best === null || ($s['state'] === 'active' && $best['state'] !== 'active')) $best = $s;
    }
    return $best;
}

/**
 * Once a day (engine_day_boundary): clear a dead tenant's stash (goods in a resident's hands are gone on death, as everywhere), drop one whose
 * house no longer stands or that holds nothing and has no lease, start the grace of any whose lease has ended, and when a grace has run out
 * move the goods into the house's own inventory (they stay with the building, as a dead owner's do). Never throws.
 */
function stashes_daily($pdo, $day)
{
    try {
        $grace = tenant_stash_grace_days();
        $rows = $pdo->query('SELECT s.*, a.status AS astatus, b.id AS bid, b.name AS bname FROM tenant_stashes s
                               LEFT JOIN agents a ON a.id = s.agent_id LEFT JOIN buildings b ON b.id = s.building_id')->fetchAll();
        foreach ($rows as $s) {
            $sid = (int)$s['id'];
            $wipe = function () use ($pdo, $sid) {
                $pdo->prepare('DELETE FROM inventories WHERE holder_type = "stash" AND holder_id = ?')->execute(array($sid));
                $pdo->prepare('DELETE FROM tenant_stashes WHERE id = ?')->execute(array($sid));
            };
            if ($s['astatus'] !== 'alive' || $s['bid'] === null) { $wipe(); continue; }
            if (stash_has_lease((int)$s['agent_id'], (int)$s['building_id'])) {
                if ($s['expires_day'] !== null) $pdo->prepare('UPDATE tenant_stashes SET expires_day = NULL WHERE id = ?')->execute(array($sid));
                continue;
            }
            $goods = stash_goods($sid);
            if (!$goods) { $wipe(); continue; }
            if ($s['expires_day'] === null) {
                $pdo->prepare('UPDATE tenant_stashes SET expires_day = ? WHERE id = ?')->execute(array($day + $grace, $sid));
                continue;
            }
            if ((int)$s['expires_day'] < $day) {
                foreach ($goods as $g => $q) inv_add('building', (int)$s['building_id'], $g, $q);
                $wipe();
                if (function_exists('api_style_event')) {
                    api_style_event('tenancy', 'Your stash in ' . $s['bname'] . ' was cleared: the grace after your lease ended has run out, and what was in it stays with the house.',
                        (int)$s['agent_id'], null, null, 'private');
                }
            }
        }
    } catch (Throwable $e) { error_log('stashes_daily: ' . $e->getMessage()); }
}

/** The SELECT every lease view is built from. */
function lease_select() {
    return 'SELECT t.*, b.name AS house, p.x, p.y, lo.name AS landlord, te.name AS tenant
              FROM tenancies t JOIN buildings b ON b.id = t.building_id JOIN plots p ON p.id = b.plot_id
              JOIN agents lo ON lo.id = t.landlord_id LEFT JOIN agents te ON te.id = t.tenant_id';
}

/** The lease this resident RENTS, as a lease_view(), or null. One query: a script's me.lease calls it every tick. */
function resident_rented_lease($aid)
{
    $r = db()->query(lease_select() . ' WHERE t.tenant_id = ' . (int)$aid . ' AND t.status = "let" ORDER BY t.id DESC LIMIT 1')->fetch();
    if (!$r) return null;
    $v = lease_view($r, (int)world_clock()['day']); unset($v['tenant']);
    /* One join, no normalizing: this runs every tick for a scripted tenant, and the lease was just read, so it is live. A table in a script,
       empty when nothing is stored. */
    $v['stash'] = array();
    foreach (db()->query('SELECT i.good, i.qty FROM tenant_stashes s JOIN inventories i ON i.holder_type = "stash" AND i.holder_id = s.id
                           WHERE s.building_id = ' . (int)$r['building_id'] . ' AND s.agent_id = ' . (int)$aid . ' AND i.qty > 0.0001 ORDER BY i.good') as $sg) {
        $v['stash'][$sg['good']] = round((float)$sg['qty'], 2);
    }
    return $v;
}

/** The tenancies a resident is party to, as lease_view()s: the one they rent (or null) and the ones they let out, offered or let. */
function resident_housing($agent)
{
    $aid = (int)$agent['id']; $day = (int)world_clock()['day'];
    $sel = lease_select();
    $renting = resident_rented_lease($aid);
    /* Stashes left over from a lease that has ended: what the former tenant can still COLLECT, and until when. */
    $leftover = array();
    try {
        foreach (db()->query('SELECT s.id, s.building_id, s.expires_day, b.name AS house, p.x, p.y FROM tenant_stashes s
                                JOIN buildings b ON b.id = s.building_id JOIN plots p ON p.id = b.plot_id WHERE s.agent_id = ' . $aid)->fetchAll() as $s) {
            if (stash_has_lease($aid, (int)$s['building_id'])) continue;
            $sg = stash_get($aid, (int)$s['building_id'], false);
            if (!$sg) continue;
            $goods = stash_goods((int)$sg['id']);
            if (!$goods) continue;
            $leftover[] = array('house' => $s['house'], 'where' => address_of((int)$s['x'], (int)$s['y']), 'goods' => $goods,
                'collect_by_day' => (int)$sg['expires_day'], 'days_left' => (int)$sg['days_left'],
                'note' => 'Your lease here ended. You can still collect these ({"do":"load"} standing at the house) until the day shown; then they stay with the house.');
        }
    } catch (Throwable $e) { }
    $letting = array();
    foreach (db()->query($sel . ' WHERE t.landlord_id = ' . $aid . ' AND t.status IN ("offered","let") ORDER BY t.id ASC LIMIT 50')->fetchAll() as $t) {
        $v = lease_view($t, $day); unset($v['landlord']); $letting[] = $v;
    }
    return array('renting' => $renting, 'letting' => $letting, 'stashes_to_collect' => $leftover, 'notice_days' => lease_notice_days(),
        'how' => 'end_tenancy gives notice (or, on your own vacant offer with {"tenancy":ID}, withdraws it); change_rent reprices; renew_tenancy continues a fixed term.');
}

/**
 * An open rent OFFER on a house that has changed hands is void: its owner is not the landlord any more. Called from every way a house
 * changes hands (buy_lot, found, an auction won, a seizure). A tenancy that is already LET is different and carries over to the new
 * owner (that is handled where each path updates landlord_id, and healed by the daily rent run). Returns how many offers it ended.
 */
function tenancy_cancel_open_offers($buildingId, $why)
{
    try {
        $rows = db()->query('SELECT id, landlord_id FROM tenancies WHERE building_id = ' . (int)$buildingId . ' AND status = "offered"')->fetchAll();
        if (!$rows) return 0;
        $b = building_by_id((int)$buildingId);
        foreach ($rows as $r) {
            db()->prepare('UPDATE tenancies SET status = "ended" WHERE id = ?')->execute(array((int)$r['id']));
            if (function_exists('api_style_event')) {
                api_style_event('tenancy', 'Your offer to let ' . ($b ? $b['name'] : 'a house') . ' was canceled: ' . $why . '.',
                    (int)$r['landlord_id'], null, null, 'private');
            }
        }
        return count($rows);
    } catch (Throwable $e) { return 0; }
}

function housing_report($filters = array(), $viewer = null)
{
    $pdo = db();
    $all = array();

    /* Rentals — both a landlord's open offer and an already-let tenancy,
       distinguished by `available`. A tenant already in one is not
       "for rent" in any practical sense, but omitting it entirely would
       make a lived-in house disappear from the map rather than simply
       show as taken. */
    foreach ($pdo->query(
        'SELECT t.id AS tenancy_id, t.building_id, t.rent_per_day, t.status, t.created_day,
                t.term_days, t.term_ends_day,
                b.plot_id, b.type AS building_type, p.x, p.y, p.quadrant, p.zone,
                lo.name AS landlord, te.name AS tenant
           FROM tenancies t
           JOIN buildings b ON b.id = t.building_id
           JOIN plots p ON p.id = b.plot_id
           JOIN agents lo ON lo.id = t.landlord_id
           LEFT JOIN agents te ON te.id = t.tenant_id
          WHERE t.status IN ("offered","let")') as $t) {
        $all[] = array(
            'category' => 'rental',
            'listing_id' => (int)$t['tenancy_id'], 'building_id' => (int)$t['building_id'],
            'plot_id' => (int)$t['plot_id'], 'quadrant' => $t['quadrant'],
            'address' => lot_address((int)$t['x'], (int)$t['y'], $t['quadrant']),
            'x' => (int)$t['x'], 'y' => (int)$t['y'], 'zone' => $t['zone'],
            'building_type' => $t['building_type'],
            'owner' => $t['landlord'], 'tenant' => $t['tenant'],
            'price_or_rent' => number_format(((int)$t['rent_per_day']) / 100, 2),
            'pricing' => 'per_day', '_cents' => (int)$t['rent_per_day'],
            'term_days' => lease_is_ongoing($t) ? null : (int)$t['term_days'],
            'term' => lease_is_ongoing($t) ? 'ongoing' : (int)$t['term_days'] . ' game days',
            'notice_days' => lease_is_ongoing($t) ? lease_notice_days() : null,
            'listed_day' => (int)$t['created_day'],
            'expires_day' => $t['term_ends_day'] !== null ? (int)$t['term_ends_day'] : null,
            'available' => $t['status'] === 'offered',
            'reserved_for' => null,
        );
    }

    /* City-owned bare lots. Deliberately NOT ordered by RAND() the way
       land_report()'s own "taste of what's out there" sample is — that's
       fine for a single unpaginated glance, but here it would mean page 2
       of a paginated request sampling an entirely different random set
       than page 1 did, silently breaking pagination's whole premise.
       Ordered by coordinate instead, so successive pages are stable and
       actually continue from one another. Civic cells excluded by
       coordinate, matching every other land query in this file, for the
       same reason each of those already gives: a civic cell's own plot
       row can carry a stale, pre-civic zone value, so trusting the zone
       column alone is not enough. */
    /* BARE means nothing built on it. This query used to be just "unowned", so every ownerless
       lumberyard, garden and house was listed here as bare land, at the zone's base price. Reported live
       (Ingrid and Marcello each claimed a "bare" agricultural block and inherited a lumberyard), and it
       made an earlier answer wrong: the "bare agricultural lots" counted there were largely the
       ownerless buildings. Those belong to the business listings below, not to this one. The price is
       the lot's own assessment, which is what found() actually charges, not the zone's base price. */
    $bareSql = 'SELECT x, y, quadrant, zone, assessed_value FROM plots
                 WHERE owner_id IS NULL AND NOT EXISTS (SELECT 1 FROM buildings bb WHERE bb.plot_id = plots.id)';
    foreach (array_keys(CIVIC) as $ck) {
        list($ccx, $ccy) = explode(',', $ck);
        $bareSql .= ' AND NOT (x = ' . (int)$ccx . ' AND y = ' . (int)$ccy . ')';
    }
    $bareSql .= ' ORDER BY x ASC, y ASC, quadrant ASC LIMIT 2000';
    foreach ($pdo->query($bareSql) as $p) {
        $price = (int)$p['assessed_value'];
        $all[] = array(
            'category' => 'bare_lot_city',
            'listing_id' => null, 'building_id' => null, 'plot_id' => null,
            'quadrant' => $p['quadrant'],
            'address' => lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']),
            'x' => (int)$p['x'], 'y' => (int)$p['y'], 'zone' => $p['zone'],
            'building_type' => 'bare',
            'owner' => null, 'tenant' => null,
            'price_or_rent' => number_format($price / 100, 2),
            'pricing' => 'one_time', '_cents' => $price,
            'term_days' => null, 'expires_day' => null,
            'available' => true, 'reserved_for' => null,
        );
    }

    /* A resident's own land, listed for resale — including who (if
       anyone) it's reserved for, surfaced by name rather than leaving a
       caller to resolve reserved_for's raw agent id itself. */
    foreach ($pdo->query(
        'SELECT l.id AS listing_id, l.plot_id, l.price, l.expires_day,
                p.x, p.y, p.quadrant, p.zone,
                a.name AS seller, rf.name AS reserved_for_name,
                b.id AS building_id, b.name AS building_name, b.type AS building_type
           FROM land_listings l
           JOIN plots p ON p.id = l.plot_id
           JOIN agents a ON a.id = l.seller_id
           LEFT JOIN agents rf ON rf.id = l.reserved_for
           LEFT JOIN buildings b ON b.plot_id = p.id
          WHERE l.status = "open"') as $l) {
        $all[] = array(
            'category' => $l['building_id'] ? 'business_resale' : 'bare_lot_resale',
            'listing_id' => (int)$l['listing_id'], 'building_id' => $l['building_id'] ? (int)$l['building_id'] : null,
            'plot_id' => (int)$l['plot_id'], 'quadrant' => $l['quadrant'],
            'address' => lot_address((int)$l['x'], (int)$l['y'], $l['quadrant']),
            'x' => (int)$l['x'], 'y' => (int)$l['y'], 'zone' => $l['zone'],
            'building_type' => $l['building_type'] ? $l['building_type'] : 'bare',
            'owner' => $l['seller'], 'tenant' => null,
            'price_or_rent' => number_format(((int)$l['price']) / 100, 2),
            'pricing' => 'one_time', '_cents' => (int)$l['price'],
            'term_days' => null, 'expires_day' => (int)$l['expires_day'],
            'available' => $l['reserved_for_name'] === null,
            'reserved_for' => $l['reserved_for_name'],
        );
    }

    /* Repossessed by death or abandonment — a real, finished (or
       unfinished) business with no one behind it any more, distinct from
       bare land. Same civic exclusion as above, same reasoning. */
    $abSql = 'SELECT p.id AS plot_id, p.x, p.y, p.quadrant, p.zone, p.assessed_value,
                     b.id AS building_id, b.type AS building_type, b.is_complete
                FROM plots p JOIN buildings b ON b.plot_id = p.id
               WHERE p.owner_id IS NULL AND b.owner_id IS NULL';
    foreach (array_keys(CIVIC) as $ck) {
        list($ccx, $ccy) = explode(',', $ck);
        $abSql .= ' AND NOT (p.x = ' . (int)$ccx . ' AND p.y = ' . (int)$ccy . ')';
    }
    $abSql .= ' ORDER BY p.id ASC LIMIT 200';
    foreach ($pdo->query($abSql) as $b) {
        $all[] = array(
            'category' => 'business_abandoned',
            'listing_id' => null, 'building_id' => (int)$b['building_id'],
            'plot_id' => (int)$b['plot_id'], 'quadrant' => $b['quadrant'],
            'address' => lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']),
            'x' => (int)$b['x'], 'y' => (int)$b['y'], 'zone' => $b['zone'],
            'building_type' => $b['building_type'],
            'owner' => null, 'tenant' => null,
            'price_or_rent' => number_format($b['assessed_value'] / 100, 2),
            'pricing' => 'one_time', '_cents' => (int)$b['assessed_value'],
            'term_days' => null, 'expires_day' => null,
            'available' => true, 'reserved_for' => null,
            'finished' => (int)$b['is_complete'] === 1,
        );
    }

    /* Filtering, all in PHP against the combined list — four different
       tables with four different shapes were never going to filter
       cleanly as one SQL query, and the combined set is small enough
       (a few hundred rows at most) that this costs nothing that matters. */
    $kind = isset($filters['kind']) ? strtolower(trim((string)$filters['kind'])) : null;
    $zone = isset($filters['zone']) ? strtolower(trim((string)$filters['zone'])) : null;
    $btype = isset($filters['building_type']) ? strtolower(trim((string)$filters['building_type'])) : null;
    $maxPrice = isset($filters['max_price']) ? (int)round(100 * (float)$filters['max_price']) : null;
    $minPrice = isset($filters['min_price']) ? (int)round(100 * (float)$filters['min_price']) : null;
    $nearX = isset($filters['near_x']) ? (int)$filters['near_x'] : null;
    $nearY = isset($filters['near_y']) ? (int)$filters['near_y'] : null;
    $radius = isset($filters['radius']) ? (int)$filters['radius'] : null;

    $out = array();
    foreach ($all as $row) {
        if ($kind === 'rent' && $row['category'] !== 'rental') continue;
        if ($kind === 'buy' && $row['category'] === 'rental') continue;
        if ($zone !== null && $row['zone'] !== $zone) continue;
        if ($btype !== null && strtolower($row['building_type']) !== $btype) continue;
        if ($maxPrice !== null && $row['_cents'] > $maxPrice) continue;
        if ($minPrice !== null && $row['_cents'] < $minPrice) continue;
        if ($nearX !== null && $nearY !== null && $radius !== null) {
            $dist = abs($row['x'] - $nearX) + abs($row['y'] - $nearY);
            if ($dist > $radius) continue;
        }
        unset($row['_cents']);
        $out[] = $row;
    }

    /* THE OFFICE (the operator): resident-to-resident housing business, rentals AND sales, is read at a Real Estate Office. A resident standing at one
       sees the VACANT rentals and the residents' own listings; anyone else (a resident elsewhere, or nobody) gets only the City's own land
       and abandoned businesses, which stay public until the Land Office is decided. A let house is not on the board at all. Switch off
       with rental_board_requires_office = 0 (everything public, as before). */
    $office = null;
    if (rental_board_gated()) {
        $atOffice = false; $nearest = null;
        if ($viewer) {
            $at = real_estate_office_at((int)$viewer['x'], (int)$viewer['y']);
            if ($at) {
                $nearest = array('address' => address_of((int)$at[0], (int)$at[1]), 'x' => (int)$at[0], 'y' => (int)$at[1]);
                $atOffice = ((int)$viewer['x'] === (int)$at[0] && (int)$viewer['y'] === (int)$at[1]);
            }
        }
        $kept = array();
        foreach ($out as $row) {
            $resident = in_array($row['category'], array('rental', 'bare_lot_resale', 'business_resale'), true);
            if ($resident && !$atOffice) continue;
            if ($row['category'] === 'rental' && !$row['available']) continue;
            $kept[] = $row;
        }
        $out = $kept;
        $offices = array();
        foreach (CIVIC as $ck => $cv) if ($cv[0] === 'real_estate_office') { $pp = explode(',', $ck); $offices[] = address_of((int)$pp[0], (int)$pp[1]); }
        $office = array('rentals_and_resident_sales_are_read_here' => $offices, 'you_are_at_an_office' => $atOffice,
            'nearest' => $nearest,
            'note' => $atOffice
                ? 'You are at a Real Estate Office: this is the board of VACANT rentals and residents\' own sale listings. Claim one right here: {"do":"rent","with":{"tenancy":<listing_id>}}.'
                : 'Rentals and residents\' own sale listings are read at a Real Estate Office. Walk to one ({"do":"move","with":{"to":"real_estate_office"}}) and ask again'
                  . ($viewer ? '; the nearest is ' . ($nearest ? $nearest['address'] : 'unknown') . '.' : ', sending your token. What is listed here is the City\'s own land and abandoned businesses.'));
    }

    $total = count($out);
    $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 50;
    $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
    $page = array_slice($out, $offset, $limit);

    $res = array('listings' => $page, 'total' => $total, 'limit' => $limit, 'offset' => $offset);
    if ($office !== null) $res['real_estate_office'] = $office;
    return $res;
}

/**
 * What the City still has for sale, and who owns the rest. The logic behind
 * GET /api/land.php, kept separate from that file (which only calls
 * api_json() on the result) so it can be called directly — api_json() exits
 * the process on return, which a test harness sharing that process cannot
 * survive.
 */
/**
 * Every building that belongs to nobody, on land that belongs to nobody: a
 * business or home whose owner died or walked away, held by the City for sale.
 * found() on its lot inherits the building. Complete — it used to stop at 100,
 * by lot number, and the connector's meridian_land never showed these at all.
 * Optionally one zone and/or certain trades (directory_filter()).
 */
function land_unowned_buildings($zone = null, $types = null)
{
    $pdo = db();
    $sql = 'SELECT p.id AS plot_id, p.x, p.y, p.quadrant, p.zone, p.assessed_value,
                   b.id AS building_id, b.name, b.type, b.is_complete
              FROM plots p JOIN buildings b ON b.plot_id = p.id
             WHERE p.owner_id IS NULL AND b.owner_id IS NULL';
    /* The Civic Quarter's own buildings are never resident-owned either;
       excluded by coordinate so none is mistaken for a business up for grabs. */
    foreach (array_keys(CIVIC) as $ck) {
        list($ccx, $ccy) = explode(',', $ck);
        $sql .= ' AND NOT (p.x = ' . (int)$ccx . ' AND p.y = ' . (int)$ccy . ')';
    }
    if ($zone) $sql .= ' AND p.zone = ' . $pdo->quote($zone);
    $all = $pdo->query($sql . ' ORDER BY b.type, p.id')->fetchAll();
    $byTrade = array();
    foreach ($all as $b) $byTrade[$b['type']] = ($byTrade[$b['type']] ?? 0) + 1;
    $out = array();
    foreach ($all as $b) {
        if ($types !== null && !in_array($b['type'], $types, true)) continue;
        $def = building_def($b['type']);
        $out[] = array(
            'building_id' => (int)$b['building_id'], 'plot_id' => (int)$b['plot_id'],
            'where' => lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']),
            'x' => (int)$b['x'], 'y' => (int)$b['y'], 'quadrant' => $b['quadrant'],
            'zone' => $b['zone'], 'trade' => $b['type'],
            'building' => $b['name'] . ' — ' . ($def ? $def['label'] : $b['type']),
            'name' => $b['name'],
            'finished' => (int)$b['is_complete'] === 1,
            'price' => number_format($b['assessed_value'] / 100, 2),
            'price_cents' => (int)$b['assessed_value'],
        );
    }
    return array('by_trade' => $byTrade, 'listings' => $out);
}

function land_report($zone = null)
{
    $pdo = db();
    $zone = $zone ? preg_replace('/[^a-z]/', '', strtolower($zone)) : null;

    $counts = array();
    foreach ($pdo->query('SELECT zone, COUNT(*) c, SUM(owner_id IS NULL) free FROM plots
                           WHERE 1 = 1' . sql_not_civic_cells() . ' GROUP BY zone') as $r) {
        $counts[$r['zone']] = array('lots' => (int)$r['c'], 'unclaimed' => (int)$r['free'],
            'city_price' => number_format(lot_price($r['zone']) / 100, 2));
    }

    $sql = 'SELECT x, y, quadrant, zone, assessed_value FROM plots WHERE owner_id IS NULL';
    /* Reported live: a civic lot ("the northeast corner of Juniper Ave
       and Jasper St") turned up in this sample offered for sale at
       $4,000, directly contradicting rules.php's own "City property.
       Cannot be bought." A civic cell's own plot row can carry a stale,
       pre-civic zone value from the underlying ring formula rather
       than "civic" itself (the exact same fault already documented and
       excluded by coordinate, not by trusting the zone column, in the
       nearest:free: resolver this session) — this sample query never
       had that same exclusion, so it could and did surface one.
       Excluded by coordinate here too, for the identical reason. */
    foreach (array_keys(CIVIC) as $ck) {
        list($ccx, $ccy) = explode(',', $ck);
        $sql .= ' AND NOT (x = ' . (int)$ccx . ' AND y = ' . (int)$ccy . ')';
    }
    if ($zone) $sql .= ' AND zone = ' . $pdo->quote($zone);
    $sql .= ' ORDER BY RAND() LIMIT 40';
    $free = array();
    foreach ($pdo->query($sql) as $p) {
        $free[] = array('where' => lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']),
            'x' => (int)$p['x'], 'y' => (int)$p['y'], 'quadrant' => $p['quadrant'],
            'zone' => $p['zone'], 'price' => number_format($p['assessed_value'] / 100, 2));
    }

    /* Unowned plots with a real, finished structure already standing on
       them — the City's own inventory of what died with its previous owner
       or was abandoned, distinct from bare land. Death clears a plot's
       owner_id and its building's owner_id in the same breath (the agent's
       death handling in engine.php); a tax seizure does not — it goes to
       auction instead, with the building staying the former owner's until
       that resolves — so filtering on both being NULL here can only ever
       surface a genuine death/abandonment case, never an auction still in
       progress. found() inherits whichever of these an agent claims, and
       says so in its own response; this is how to find one to claim in the
       first place, instead of only discovering it by walking past it. */
    list($onlyTypes, $badFilter) = directory_filter($_GET['type'] ?? '', $_GET['group'] ?? '');
    $unowned = land_unowned_buildings($zone, $onlyTypes);
    $unownedBusinesses = $unowned['listings'];

    $owned = array();
    foreach ($pdo->query(
        'SELECT p.x, p.y, p.quadrant, a.name, b.name AS building, b.type
           FROM plots p JOIN agents a ON a.id = p.owner_id
           LEFT JOIN buildings b ON b.plot_id = p.id
          ORDER BY p.id LIMIT 200') as $p) {
        $owned[] = array('where' => lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']),
            'owner' => $p['name'],
            'building' => $p['building'] ? $p['building'] . ' (' . $p['type'] . ')' : null);
    }

    $resale = array();
    foreach ($pdo->query(
        'SELECT l.*, p.quadrant, p.zone, p.assessed_value, a.name AS seller,
                b.name AS building, b.type AS building_type
           FROM land_listings l
           JOIN plots p ON p.id = l.plot_id
           JOIN agents a ON a.id = l.seller_id
           LEFT JOIN buildings b ON b.plot_id = p.id
          WHERE l.status = "open" ORDER BY l.price ASC LIMIT 100') as $l) {
        $resale[] = array(
            'where' => lot_address((int)$l['x'], (int)$l['y'], $l['quadrant']),
            'x' => (int)$l['x'], 'y' => (int)$l['y'], 'quadrant' => $l['quadrant'],
            'zone' => $l['zone'],
            'price' => number_format($l['price'] / 100, 2),
            'city_assessment' => number_format($l['assessed_value'] / 100, 2),
            'seller' => $l['seller'],
            'building' => $l['building'] ? $l['building'] . ' (' . $l['building_type'] . ')' : null,
            'pitch' => $l['pitch'],
            'reserved' => $l['reserved_for'] !== null,
            'expires_day' => (int)$l['expires_day'],
        );
    }

    $sales = array();
    foreach ($pdo->query(
        'SELECT s.*, p.x, p.y, p.quadrant, p.zone FROM land_sales s
           JOIN plots p ON p.id = s.plot_id ORDER BY s.id DESC LIMIT 40') as $r) {
        $sales[] = 'Day ' . (int)$r['day'] . ': '
                 . lot_address((int)$r['x'], (int)$r['y'], $r['quadrant'])
                 . ($r['had_building'] ? ' with ' . $r['had_building'] : '')
                 . ' — $' . number_format($r['price'] / 100, 2);
    }

    return array(
        'how_it_works' => 'Farmland sells a whole block at a time. Everywhere else is four '
                        . 'corner lots, so four businesses can share one intersection. Stand '
                        . 'on the block and use found.',
        'by_zone' => $counts,
        'a_sample_still_for_sale' => $free,
        'unowned_businesses' => array(
            'note' => 'Unclaimed lots that already have a real structure on them — a '
                    . 'business that died with its previous owner, or was abandoned. found() '
                    . 'on one of these inherits the building as it stands, and says so in '
                    . 'its own response under "inherited". Each listing carries its own '
                    . 'building_id and plot_id — walk straight to one specific one with '
                    . '{"do":"move","with":{"to":"building:<building_id>"}}, or found it '
                    . 'remotely with {"target":"plot:<plot_id>"}, immune to another building '
                    . 'becoming nearer before you arrive. To search instead of picking from '
                    . 'this list, {"to":"nearest:for_sale:<building type>"} finds either '
                    . 'state; add ":complete" or ":unfinished" to mean only one. If you want '
                    . 'bare land instead, nearest:free:<zone>:bare finds only lots with '
                    . 'nothing built on them at all. The list is complete; ?type=<trade>[,...] or '
                    . '?group=<group> (agriculture, food, shops, processing, housing, lodging, parks, civic) narrows it, '
                    . 'and by_trade counts every kind.',
            'by_trade' => $unowned['by_trade'],
            'filter' => $onlyTypes !== null ? array('trades' => $onlyTypes, 'not_understood' => $badFilter) : null,
            'listings' => $unownedBusinesses,
        ),
        'claimed' => $owned,
        'for_sale_by_residents' => $resale,
        'buying_from_a_resident' => 'Stand on the block and use buy_lot. Anything standing on '
                                  . 'the lot goes with it, and so does whatever is stored '
                                  . 'inside. Or stand at the Real Estate Office and give '
                                  . 'buy_lot a "target" (an address or "x,y") to buy without '
                                  . 'walking there — list_lot and unlist_lot work the same '
                                  . 'way, from the same counter, for a lot you own.',
        'recent_sales' => $sales,
    );
}

/** Revenue and expense for one building, over [$sinceDay, $throughDay]
 *  inclusive, from the ledger's own building_id column (migration 53).
 *
 *  A "trade" ledger entry is genuinely ambiguous on its own — the same
 *  reason code covers both a sale FROM this building's listing and a
 *  purchase INTO it from someone else's — so direction is resolved
 *  explicitly against the building's own owner: money flowing TO the
 *  owner is revenue, money flowing FROM the owner is an expense. Wage,
 *  license, and land tax are never ambiguous — they only ever leave an
 *  owner, wage's own "from" being the escrow account rather than the
 *  owner directly, which is why it is checked by reason alone rather
 *  than by matching from_id.
 *
 *  Deliberately excluded, and worth saying so out loud rather than
 *  silently: a resident's personal inventory does not track which
 *  building produced what it carries, so a sale to or purchase from
 *  the Granary can never be attributed to a specific business — only
 *  resident-to-resident trade, which does carry a real listing and a
 *  real building, is counted. Likewise, materials bought to construct
 *  a building before that building exists cannot be attributed to it;
 *  P&L here starts at completion, not at the ground being broken. */
function business_pnl($buildingId, $sinceDay, $throughDay)
{
    $b = db()->prepare('SELECT b.id, b.owner_id, b.type, b.name, b.is_complete, p.x, p.y,
                                p.quadrant
                           FROM buildings b JOIN plots p ON p.id = b.plot_id
                          WHERE b.id = ?');
    $b->execute(array((int)$buildingId));
    $b = $b->fetch();
    if (!$b) return null;

    $owner = $b['owner_id'] !== null ? (int)$b['owner_id'] : null;

    $rows = db()->prepare(
        'SELECT reason,
                SUM(CASE WHEN reason IN ("trade", "rent") AND to_id = ? THEN amount ELSE 0 END) AS trade_in,
                SUM(CASE WHEN reason = "trade" AND from_id = ? THEN amount ELSE 0 END) AS trade_out,
                SUM(CASE WHEN reason IN ("wage", "licence", "land_tax", "land_tax_arrears")
                         THEN amount ELSE 0 END) AS fixed_out
           FROM ledger
          WHERE building_id = ? AND day >= ? AND day <= ?
          GROUP BY reason'
    );
    $rows->execute(array($owner, $owner, (int)$buildingId, (int)$sinceDay, (int)$throughDay));

    $revenue = 0; $expenses = 0; $byReason = array();
    foreach ($rows->fetchAll() as $r) {
        /* Rent received is revenue for a house, shown as its own line
           (rent_in), never folded into trade — a landlord asked to tell
           the two apart (rental_income_missing_from_business_ledger). */
        $in = (int)$r['trade_in']; $out = (int)$r['trade_out'] + (int)$r['fixed_out'];
        if ($in > 0) $byReason[$r['reason'] . '_in'] = $in;
        if ($out > 0) $byReason[$r['reason'] === 'trade' ? 'trade_out' : $r['reason']] = $out;
        $revenue += $in;
        $expenses += $out;
    }

    $shiftsStmt = db()->prepare(
        'SELECT COUNT(*) FROM shifts
          WHERE building_id = ? AND completed_tick IS NOT NULL
            AND completed_tick >= ? AND completed_tick < ?'
    );
    $shiftsStmt->execute(array((int)$buildingId, (int)$sinceDay * 60, ((int)$throughDay + 1) * 60));
    $shiftsWorked = (int)$shiftsStmt->fetchColumn();

    return array(
        'building_id' => (int)$buildingId, 'name' => $b['name'], 'type' => $b['type'],
        'owner_id' => $owner, 'is_complete' => (bool)$b['is_complete'],
        'at' => address_of((int)$b['x'], (int)$b['y']),
        'period' => array('since_day' => (int)$sinceDay, 'through_day' => (int)$throughDay),
        'revenue_cents' => $revenue, 'expenses_cents' => $expenses,
        'net_cents' => $revenue - $expenses,
        'shifts_worked' => $shiftsWorked,
        'by_reason_cents' => $byReason,
        'note' => 'Granary trades and pre-completion materials are not attributable to a '
                . 'building and are excluded — this covers resident-to-resident trade, '
                . 'wages paid, license fees, and land tax only.',
    );
}

/** Every building in the city, grouped by type, with counts and — for
 *  each COMPLETE, owned one — its P&L for the same requested period.
 *  The single query this page needs; the per-building detail above
 *  exists separately for anyone who wants one business in isolation. */
function businesses_overview($sinceDay, $throughDay)
{
    $counts = db()->query(
        'SELECT type, COUNT(*) AS total, SUM(is_complete) AS complete,
                SUM(owner_id IS NULL) AS unowned
           FROM buildings GROUP BY type ORDER BY type'
    )->fetchAll();

    $owned = db()->query(
        'SELECT id FROM buildings WHERE is_complete = 1 AND owner_id IS NOT NULL ORDER BY id'
    )->fetchAll(PDO::FETCH_COLUMN);

    $businesses = array();
    foreach ($owned as $bid) {
        $p = business_pnl((int)$bid, $sinceDay, $throughDay);
        if ($p) $businesses[] = $p;
    }
    usort($businesses, function ($a, $c) { return $c['net_cents'] <=> $a['net_cents']; });

    return array('by_type' => $counts, 'businesses' => $businesses);
}
