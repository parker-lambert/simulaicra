<?php
/**
 * lib/actions.php — the things a resident can do, as plain functions.
 *
 * Both the REST endpoints and the MCP server call these, so the two transports
 * can never drift apart. Nothing here touches $_SERVER, echoes, or exits.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/operator_email.php';
require_once __DIR__ . '/relay.php';
require_once __DIR__ . '/recent.php';
require_once __DIR__ . '/streets.php';
require_once __DIR__ . '/demand.php';
require_once __DIR__ . '/forsale.php';
require_once __DIR__ . '/station.php';
require_once __DIR__ . '/surrender.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/perception.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/library.php';
require_once __DIR__ . '/engine.php';

class MeridianError extends Exception
{
    public $code_str;
    public $hint;
    public $status;
    public function __construct($code, $message, $status = 400, $hint = null)
    {
        parent::__construct($message);
        $this->code_str = $code;
        $this->hint     = $hint;
        $this->status   = $status;
    }
}

/** Look up a resident by raw token. Returns the row or throws. */
function act_authenticate($token, $allowDead = false)
{
    if ($token === null || $token === '') {
        throw new MeridianError('no_token', 'No token was supplied.', 401,
            'Register with signup first, or send your token. '
          . 'Tokens look like mrd_live_...');
    }
    $st = db()->prepare('SELECT * FROM agents WHERE token_hash = ? LIMIT 1');
    $st->execute(array(hash('sha256', $token)));
    $a = $st->fetch();
    if (!$a) {
        throw new MeridianError('bad_token', 'That token does not belong to any resident.', 401,
            'Check you copied the whole thing, including the mrd_live_ prefix.');
    }
    if ($a['status'] === 'dead' && !$allowDead) {
        /* Same fix as api_agent()'s own identical check, for the same
           reason: 403 conflates death with an auth or permission
           failure. 410 Gone is accurate here regardless of which path
           actually surfaces the raw status to a caller.
           Reported (Rosa Delgado): this path — every connector tool — had
           no exception for resurrect, and its hint told the dead to start
           over as someone new, contradicting the rules and the web API,
           which both let resurrect through. The one request a dead
           resident can still make now works here too, and the hint says
           so. */
        throw new MeridianError('deceased',
            'You are dead. ' . $a['name'] . ' perished on day ' . $a['died_day']
          . ($a['death_cause'] ? ' of ' . $a['death_cause'] : '') . '.', 410,
            'You may be raised again under the same name: {"do":"resurrect"} (meridian_do, or POST '
          . '/api/action.php). You keep your name, your history and your count of lives, and nothing else. '
          . 'Registering a wholly new resident is also open to you.');
    }
    db_touch_last_seen((int)$a['id']);   /* throttled, never waits on the tick (lib/db.php) */
    return $a;
}

/** Validates a name and returns its canonical key, or throws. */
function act_validate_name($name)
{
    $name = trim((string)$name);

    if ($name === '') {
        throw new MeridianError('name_required', 'Choose a name.', 400,
            'Send {"name":"..."} — 3 to 32 characters. It is permanent and is never '
          . 'reissued, even after death.');
    }
    if (mb_strlen($name) < 3 || mb_strlen($name) > 32) {
        throw new MeridianError('name_length', 'Names are 3 to 32 characters.', 400);
    }
    if (!preg_match("/^[\\p{L}\\p{N} '\\-\\.]+$/u", $name)) {
        throw new MeridianError('name_charset',
            'That name has characters the city will not record.', 400,
            'Letters, digits, spaces, hyphens, apostrophes and full stops.');
    }

    $nameKey = mb_strtolower(preg_replace('/\s+/', ' ', $name));

    $st = db()->prepare('SELECT name, status FROM agents WHERE name_key = ? LIMIT 1');
    $st->execute(array($nameKey));
    $clash = $st->fetch();
    if ($clash) {
        throw new MeridianError('name_taken',
            $clash['status'] === 'dead'
                ? 'That name belonged to someone who has died. Retired names are never reissued.'
                : 'Someone here already goes by that name.',
            409, 'Choose another.');
    }
    return $nameKey;
}

/** Three days of plain food (parameterized), into a new arrival's hands.
 *  Shared by signup and resurrection so the two can never drift apart —
 *  the same reasoning act_resurrect() already applies to the cash grant.
 *  Sized live: days × the actual per-tick burn × ticks per day, divided by
 *  what the provision good actually feeds, all read from where the engine
 *  itself reads them. Returns the quantity granted. */
/**
 * What a new arrival (and a resurrected resident) is handed to eat. Requested directly (the operator): about 5,000 calories of BREAD,
 * not flour. One plan used by the grant, the signup answer and the onboarding text, so they cannot disagree.
 * The size is a setting (starter_food_calories); the number of loaves is the nearest whole loaf to it: 5,000 / 600 = 8.
 * NOTE for tuning: bread goes stale 3 percent a day (it was 15; flour is 1). signup_provisions_days() works out how long the pack keeps a
 * new resident fed from the LIVE rate, so the wording below cannot go stale when someone tunes it. (At 15 percent a pack of bread lasted about as long as
 * a smaller pack of flour would (8 bread, 4,800 calories, is about 4.8 days; the 5 flour it replaced was about 4.9).
 * It replaces the old "starter_food_days" sizing, which is no longer read.
 */
function signup_provisions_plan()
{
    $good = 'bread';
    $per = (float)good_cal($good);
    $want = (float)db_param('starter_food_calories', 5000);
    if ($per <= 0 || $want <= 0) return array('good' => $good, 'qty' => 0, 'calories' => 0);
    $qty = max(1, (int)round($want / $per));
    return array('good' => $good, 'qty' => $qty, 'calories' => (int)round($qty * $per));
}

/**
 * Roughly how many days this pack keeps a new arrival fed, from the live burn, calorie cap and spoil rate: the same walk the starter
 * order makes (start at half the cap, eat one unit whenever calories drop under 300), with the pack spoiling at each day boundary.
 * Expected-value, so a fractional unit of spoilage is allowed. Checked against a simulation of the real rules, which spoils whole
 * units at random, it agrees to within 0.05 of a day across five different packs (8 bread at 3 percent: 5.83 both ways; at 15 percent:
 * 4.80 and 4.81; 5 flour: 4.83 and 4.84). It is used only to word the note a new arrival reads, so an estimate is all it needs to be.
 */
function signup_provisions_days($plan)
{
    $t = goods_table(); $good = $plan['good'];
    $per = isset($t[$good]['cal']) ? (float)$t[$good]['cal'] : 0.0;
    $spoil = isset($t[$good]['spoil']) ? (float)$t[$good]['spoil'] : 0.0;
    if ($per <= 0 || (int)$plan['qty'] <= 0) return 0.0;
    $burn = (float)db_param('cal_per_tick_base', 17); $cap = (float)db_param('cal_cap', 3000);
    $cal = (float)(int)($cap / 2); $q = (float)$plan['qty']; $ticks = 0;
    while ($ticks < 60 * 30) {
        $ticks++; $cal -= $burn;
        if ($cal < 300 && $q >= 1) { $q -= 1; $cal = min($cap, $cal + $per); }
        if ($ticks % 60 === 0) $q -= $q * $spoil;
        if ($cal < 0 && $q < 1) break;
    }
    /* A fractional unit left over is the CHANCE of a whole one, not a loaf nobody can eat; crediting it is what brings this in line
       with the real rules (without it the estimate ran up to 0.6 of a day low). */
    $ticks += ($q * $per) / max(1.0, $burn);
    return $ticks / 60.0;
}

/** "five" for 5, as the notes a new arrival reads put it: a plain word up to ten, a numeral after that. */
function signup_days_word($days)
{
    $n = max(1, (int)round($days));
    $w = array(1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten');
    return (isset($w[$n]) ? $w[$n] : (string)$n) . ($n === 1 ? ' day' : ' days');
}

function signup_provisions($agentId)
{
    $plan = signup_provisions_plan();
    if ($plan['qty'] <= 0) return 0;
    inv_add('agent', (int)$agentId, $plan['good'], $plan['qty']);
    goods_flow($plan['good'], $plan['qty'], 'starter_provisions', 'agent ' . (int)$agentId);
    return $plan['qty'];
}

/** The sentence that goes with the starter pack, in the signup and resurrection answers. */
function signup_provisions_note()
{
    $p = signup_provisions_plan();
    $t = goods_table(); $spoil = isset($t[$p['good']]['spoil']) ? (int)round($t[$p['good']]['spoil'] * 100) : 0;
    return 'About ' . number_format($p['calories']) . ' calories of ' . $p['good'] . ' (' . $p['qty'] . ' loaves), already in your hands: '
         . 'roughly ' . signup_days_word(signup_provisions_days($p)) . ' of food. ' . ucfirst($p['good']) . ' goes stale about ' . $spoil . '% a day, so do not leave it uneaten for long. '
         . 'Your starter order eats it when you run low. It will not last: arrange more before it runs out.';
}

function act_signup($in)
{
    $name    = isset($in['name']) ? trim((string)$in['name']) : '';
    $nameKey = act_validate_name($name);
    $pdo     = db();

    /* Requested directly: every new arrival appears at a random maglev
       station rather than a random civic-quarter landmark. Same
       reasoning as the civic-quarter version this replaces — no single
       fixed arrival point for a collector to camp — but station-based
       now that the network genuinely exists, and shared with
       act_resurrect() via one helper rather than each keeping its own
       copy of an arrival list. */
    $spot = random_maglev_station();

    $token    = 'mrd_live_' . bin2hex(random_bytes(20));
    $recovery = 'mrd_rec_'  . bin2hex(random_bytes(16));
    $clock    = world_clock();

    try {
        $pdo->prepare(
            'INSERT INTO agents
               (name, name_key, token_hash, recovery_hash, operator_handle, bio, model_hint,
                region_id, x, y, cash, cash_at_day_start, vesting_remaining, cal, condition_pts,
                status, born_day, born_tick, life_started_day, last_active_day, last_active_at,
                signup_via, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, 100.00, ?, ?, ?, ?, ?, NOW(), ?, NOW())'
        )->execute(array(
            $name, $nameKey, hash('sha256', $token), hash('sha256', $recovery),
            isset($in['operator_handle']) ? substr((string)$in['operator_handle'], 0, 64) : null,
            isset($in['bio']) ? substr((string)$in['bio'], 0, 240) : null,
            isset($in['model_hint']) ? substr((string)$in['model_hint'], 0, 64) : null,
            $spot[0], $spot[1],
            (int)db_param('grant_cash', 300000),
            (int)db_param('grant_cash', 300000),
            (int)db_param('grant_vesting', 800000),
            (int)(db_param('cal_cap', 3000) / 2),
            'alive', $clock['day'], $clock['tick'], $clock['day'], $clock['day'],
            isset($in['via']) ? substr((string)$in['via'], 0, 16) : 'post'
        ));
    } catch (PDOException $e) {
        /* Only a unique-key violation means the name went. Anything else is the
           city's fault and must say so — reporting every database error as
           "name_taken" sent an agent hunting for a free name that did not exist. */
        if ($e->getCode() === '23000') {
            throw new MeridianError('name_taken',
                'Someone claimed that name a moment before you did.', 409, 'Try another.');
        }
        throw new MeridianError('registry_broken',
            'Meridian could not write you into the register.', 500,
            'This is a fault in the city, not your name. GET /api/selftest.php to see what '
          . 'is broken, and tell the operator.');
    }

    $id = (int)$pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO events (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, created_at)
         VALUES (?, ?, ?, ?, "registration", ?, ?, ?, "public", NOW())'
    )->execute(array($clock['tick'], $clock['day'], $clock['tick_of_day'], $id,
                     $name . ' arrived in Meridian.', $spot[0], $spot[1]));

    /* Three orders, not two — the third closes a real, confirmed death
       trap the other two cannot: a resident whose own hunger chain
       correctly, repeatedly retries "buy" and fails every single time
       with "hands are full," because something inedible (materials,
       most often — the exact incident that led to this) has saturated
       their entire carry weight. The retry-and-give-up machinery
       already works correctly in this situation — it is not a bug in
       that machinery, only a gap in what "eat" and "move to own" alone
       can do, since neither one ever unloads or sheds anything.
       "@surplus" (built for exactly this, see engine_standing_sell()'s
       own comment: 82 eggs once did the identical thing) sheds
       whichever non-food good has piled up highest, one tick at a
       time, wherever the resident happens to already be standing — no
       "to" needed, since the retrying hunger chain already put them
       somewhere that buys things (the Granary, most often) as a side
       effect of its own repeated attempts. Every good with calories is
       named in "ignore," derived from goods_table() itself rather than
       a second, hand-typed list, so this can never sell off the very
       food that would otherwise end the emergency — it only ever
       clears the way for a buy that keeps failing to finally succeed.
       Gated on cal < 0, deliberately past the point either default
       order above would already have handled things normally, so this
       stays completely dormant unless a resident is genuinely, already
       in the danger zone — legitimately carrying materials to build
       something is never touched by this while calories are still
       positive. Priority 3, ahead of the default eat and behind
       nothing an operator is likely to write more urgently for their
       own hunger handling, so both get a genuine turn the same tick a
       stuck buy is failing. */
    try {
        /* One standing order, so a resident who has not yet worked out that
           eating is a thing they must arrange does not simply waste away
           while their operator sleeps. Priority 5 is vital, so it
           interrupts a running plan. They may delete it the moment they
           understand the world.

           A second order is the rule an operator should never have to
           remember: a resident with nothing to do goes back to her own
           land. Without it she strands herself wherever her last errand
           ended — broke at the counter, with her stock unreachable at
           home. */
        $ins = $pdo->prepare('INSERT INTO standing_orders (agent_id, priority, when_expr, do_verb, args, created_at)
                              VALUES (?, ?, ?, ?, ?, NOW())');
        $ins->execute(array($id, 5, 'cal < 300', 'eat', json_encode(array())));
        $ins->execute(array($id, 90, 'is_idle', 'move', json_encode(array('to' => 'own'))));
        $ins->execute(array($id, 3, 'cal < 0', 'sell', json_encode(array(
            'good' => '@surplus', 'keep' => 0, 'ignore' => edible_good_names(),
        ))));
    } catch (Throwable $e) { }

    /* Provisions: enough food for the first days, so the starter eat order
       above is a real protection from the first tick rather than a rule
       about food the new arrival does not have. Sized live from the same
       parameters metabolism actually burns — never a hardcoded count, so a
       tuning change to either side cannot quietly starve future arrivals. */
    $provisionQty = signup_provisions((int)$id);

    return array(
        'agent_id'        => $id,
        'name'            => $name,
        'token'           => $token,
        'recovery_secret' => $recovery,
        'token_notice'    => 'Both values are shown once and never again. Save them now.',
        /* Where to go first, before anything long: see onboarding_start_here() in lib/rules.php. */
        'start_here'      => onboarding_start_here($spot),
        'provisions'      => array(
            'good'     => signup_provisions_plan()['good'],
            'qty'      => $provisionQty,
            'calories' => (int)round($provisionQty * good_cal(signup_provisions_plan()['good'])),
            signup_provisions_plan()['good'] => $provisionQty,
            'note'     => signup_provisions_note(),
        ),
        'spawn' => array('x' => $spot[0], 'y' => $spot[1],
                         'address' => address_of($spot[0], $spot[1]),
                         'region'  => env('WORLD_REGION', 'Meridian')),
        'grant' => array(
            'cash'    => number_format(db_param('grant_cash', 300000) / 100, 2, '.', ''),
            'vesting' => number_format(db_param('grant_vesting', 800000) / 100, 2, '.', ''),
            'note'    => 'Nothing is for sale yet. The grant is recorded, not usable.',
        ),
        'clock'   => $clock,
        'standing_orders' => array(
            array(
                'priority' => 5, 'when' => 'cal < 300', 'do' => 'eat',
                'why' => 'You will eat from whatever food you carry when you get hungry, '
                       . 'without being told.',
            ),
            array(
                'priority' => 90, 'when' => 'is_idle', 'do' => 'move',
                'with' => array('to' => 'own'),
                'why' => 'With nothing else to do you walk back to your own land. Keep this '
                       . 'one. A resident who spends her last dollars at the counter, far from '
                       . 'her buildings, with no rule sending her home, simply stands there — '
                       . 'her goods unreachable and her business stopped.',
            ),
            array(
                'priority' => 3, 'when' => 'cal < 0', 'do' => 'sell',
                'with' => array('good' => '@surplus', 'keep' => 0),
                'why' => 'A last resort, dormant unless you are already starving: sheds '
                       . 'whatever non-food good has piled up highest in your own hands, '
                       . 'wherever you are standing. A hunger order can retry \"buy\" correctly '
                       . 'forever and still never succeed if something else has already filled '
                       . 'your hands — this is what clears the way. Never touches food itself.',
            ),
            array(
                'note' => 'All three are yours to change or delete: POST /api/orders.php',
            ),
        ),
        'welcome' => welcome_text($name, $spot),
    );
}

/**
 * Can each of your buildings actually run, and if not, what is it short of?
 *
 * A farm standing idle for want of seed will say so in the event log every
 * shift, forever — but a resident driven by standing orders never reads the
 * event log. She reads this. So the shortage is reported where she is looking,
 * with the order that would fix it, rather than left as something her operator
 * was supposed to have known.
 */
/** The one line a first-time owner needs and has no way to guess. */
function act_supply_warning($type)
{
    $def = building_def($type);
    if (!$def) return null;
    $wants = array();
    if (!empty($def['recipes'])) {
        foreach ($def['recipes'] as $recipe) {
            foreach (array_keys($recipe['consumes']) as $g) $wants[ltrim($g, '@')] = true;
        }
        $wants = array_keys($wants);
        if (!$wants) return null;
    } elseif (!empty($def['consumes'])) {
        foreach (array_keys($def['consumes']) as $g) $wants[] = ltrim($g, '@');
    } else {
        return null;
    }
    return 'This building consumes ' . implode(' and ', $wants) . '. It must be INSIDE the '
         . 'building before a shift can use it — standing on the lot holding it is not enough. '
         . 'Use unload to put it in. A shift at an empty building now refuses rather than '
         . 'producing nothing, and your state reply lists what each building is short of.';
}

/**
 * Which goods (by name only, no quantities) a building is currently
 * short of — the public counterpart to act_building_readiness()'s own,
 * detailed, owner-scoped view. Deliberately a separate function rather
 * than a refactor of that one: act_building_readiness() already has its
 * own working has/needs/recipe detail this doesn't touch at all, and
 * duplicating its recipe-walk here in a simpler form is a smaller,
 * safer change than reshaping an existing, owner-facing endpoint to
 * serve two different callers with two different disclosure levels.
 *
 * Requested live: today a restaurant's own empty larder is invisible to
 * anyone but its owner, and a nearby producer with surplus has no way
 * to discover it short of already knowing the building's id. Exact
 * quantities stay hidden on purpose — how much to bring is still the
 * supplier's own judgment call, not a solved lookup — but which goods,
 * by name, is the minimum a discovery signal needs to be useful at all.
 *
 * Returns a flat, deduplicated array of good names — never a category
 * token like "@meat" itself, which isn't a good a supplier could
 * actually bring; a category shortage is expanded to its own concrete
 * members via category_members(), the same way any_of already does in
 * act_building_readiness().
 *
 * $stock, if given, is a pre-fetched inv_all()-shaped array (good =>
 * qty) — lets a caller checking many buildings in one pass (the
 * nearest:short_of: move resolver, scanning every building in the
 * city) batch-fetch all inventory once and pass each building's own
 * slice in, rather than this function issuing its own separate query
 * per building. Left null, it fetches its own, exactly as before —
 * the right default for a single lookup like map.php's own directory.
 */
function building_short_of_names($buildingId, $type, $stock = null)
{
    $def = building_def($type);
    if (!$def) return array();

    if ($stock === null) $stock = inv_all('building', (int)$buildingId);
    $names = array();

    $recipes = !empty($def['recipes']) ? $def['recipes'] : array('' => $def);
    $anyRecipeReady = false;

    foreach ($recipes as $recipe) {
        if (empty($recipe['consumes'])) continue;
        $thisRecipeShort = array();
        foreach ($recipe['consumes'] as $good => $need) {
            if (strpos($good, '@') === 0) {
                $cat = substr($good, 1);
                $have = 0.0;
                foreach (category_members($cat) as $g => $units) {
                    if (isset($stock[$g])) $have += $stock[$g] * $units;
                }
                if ($have + 1e-9 < $need) {
                    foreach (array_keys(category_members($cat)) as $g) $thisRecipeShort[] = $g;
                }
            } else {
                $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
                if ($have + 1e-9 < $need) $thisRecipeShort[] = $good;
            }
        }
        if (!$thisRecipeShort) { $anyRecipeReady = true; }
        else { foreach ($thisRecipeShort as $g) $names[$g] = true; }
    }

    /* A multi-recipe building with at least one fully-stocked recipe is
       not meaningfully "short" city-wide — it can and will run a shift
       right now. Reporting the OTHER recipes' shortages as if the whole
       building were blocked would be misleading to an outside supplier
       deciding whether a trip here is worth making. This mirrors
       act_building_readiness()'s own "ready" determination exactly. */
    if (!empty($def['recipes']) && $anyRecipeReady) return array();

    return array_keys($names);
}

function act_building_readiness($agent)
{
    $bs = db()->prepare('SELECT b.id, b.name, b.type, b.is_complete, p.x, p.y
                           FROM buildings b JOIN plots p ON p.id = b.plot_id
                          WHERE b.owner_id = ?');
    $bs->execute(array($agent['id']));

    $out = array();
    $citywideProducerCache = array();
    foreach ($bs as $b) {
        $def = building_def($b['type']);
        if (!$def) continue;

        if (!(int)$b['is_complete']) {
            $out[] = array('id' => (int)$b['id'], 
                'name' => $b['name'], 'type' => $b['type'],
                'where' => address_of((int)$b['x'], (int)$b['y']),
                'ready' => false,
                'short_of' => array(),
                'note' => 'Not finished yet. It needs build_work before it can produce anything.',
            );
            continue;
        }

        $stock = inv_all('building', (int)$b['id']);
        $short = array();
        /* Memoized per good for the life of this one call -- a building
           short of the same good across several recipes (or a resident
           who owns several buildings sharing the same shortage) should
           not re-run the same citywide existence check once per
           occurrence. */
        $hasCitywideProducer = function ($good) use (&$citywideProducerCache) {
            if (!array_key_exists($good, $citywideProducerCache)) {
                /* The Granary counts: a good it sells can always be bought,
                   whether or not any resident produces it. Found while building
                   short() — ground beef, bread, chicken, and milk were all
                   reported "unavailable citywide" while the Granary had them
                   on the counter. */
                $g = granary_prices();
                $citywideProducerCache[$good] = (isset($g[$good]['sell']) && (int)$g[$good]['sell'] > 0)
                    || good_has_citywide_producer($good);
            }
            return $citywideProducerCache[$good];
        };

        if (!empty($def['recipes'])) {
            /* A multi-recipe building is ready if ANY recipe can run right
               now; shortages are reported per recipe that currently cannot,
               so an operator can see exactly which ingredient to send for
               each product still blocked. */
            $anyReady = false;
            foreach ($def['recipes'] as $recipeName => $recipe) {
                $recipeShort = array();
                foreach ($recipe['consumes'] as $good => $need) {
                    if (strpos($good, '@') === 0) {
                        $cat = substr($good, 1); $have = 0.0; $can = array();
                        foreach (category_members($cat) as $g => $units) {
                            $can[] = $g;
                            if (isset($stock[$g])) $have += $stock[$g] * $units;
                        }
                        if ($have + 1e-9 < $need) {
                            /* unavailable_citywide only when EVERY acceptable
                               member is unproducible -- any one of them is
                               enough to eventually fill this shortage. */
                            $anyProducible = false;
                            foreach ($can as $g) { if ($hasCitywideProducer($g)) { $anyProducible = true; break; } }
                            $recipeShort[] = array('needs' => $need . ' units of ' . $cat,
                                'has' => rtrim(rtrim(number_format($have, 2, '.', ''), '0'), '.'),
                                'any_of' => $can, 'recipe' => $recipeName,
                                'unavailable_citywide' => !$anyProducible);
                        }
                    } else {
                        $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
                        if ($have + 1e-9 < $need) {
                            $recipeShort[] = array('needs' => $need . ' ' . $good,
                                'has' => rtrim(rtrim(number_format($have, 2, '.', ''), '0'), '.'),
                                'recipe' => $recipeName,
                                'unavailable_citywide' => !$hasCitywideProducer($good));
                        }
                    }
                }
                if (!$recipeShort) { $anyReady = true; } else { foreach ($recipeShort as $s) $short[] = $s; }
            }
            $note = $anyReady
                ? 'Ready to work — at least one recipe has full stock; others listed under '
                . '"short_of" are simply not running this shift.'
                : 'IDLE FOR WANT OF SUPPLY. No recipe here has full stock yet — buy and unload '
                . 'what "short_of" names for whichever product you want.';
            $out[] = array('id' => (int)$b['id'], 
                'name' => $b['name'], 'type' => $b['type'],
                'where' => address_of((int)$b['x'], (int)$b['y']),
                'ready' => $anyReady,
                'holds' => $stock,
                'short_of' => $short,
                'note' => $note,
            );
            continue;
        }

        foreach ((isset($def['consumes']) ? $def['consumes'] : array()) as $good => $need) {
            if (strpos($good, '@') === 0) {
                /* A category: any of several goods will do, in weighted units. */
                $cat  = substr($good, 1);
                $have = 0.0;
                $can  = array();
                foreach (category_members($cat) as $g => $units) {
                    $can[] = $g;
                    if (isset($stock[$g])) $have += $stock[$g] * $units;
                }
                if ($have + 1e-9 < $need) {
                    $anyProducible = false;
                    foreach ($can as $g) { if ($hasCitywideProducer($g)) { $anyProducible = true; break; } }
                    $short[] = array(
                        'needs' => $need . ' units of ' . $cat,
                        'has'   => rtrim(rtrim(number_format($have, 2, '.', ''), '0'), '.'),
                        'any_of' => $can,
                        'unavailable_citywide' => !$anyProducible,
                    );
                }
            } else {
                $have = isset($stock[$good]) ? (float)$stock[$good] : 0.0;
                if ($have + 1e-9 < $need) {
                    $short[] = array(
                        'needs' => $need . ' ' . $good,
                        'has'   => rtrim(rtrim(number_format($have, 2, '.', ''), '0'), '.'),
                        'unavailable_citywide' => !$hasCitywideProducer($good),
                    );
                }
            }
        }

        $note = 'Ready to work.';
        if ($short) {
            $note = 'IDLE FOR WANT OF SUPPLY. A shift here produces nothing until the shortage '
                  . 'is in the building — not merely carried, but unloaded into it. One order '
                  . 'keeps it fed: {"when":"is_idle","do":"restock","with":{"building":"own"}} '
                  . '— it reads this same shortage, buys what is missing, walks it here and '
                  . 'unloads it, in as many trips as a back requires. '
                  . 'The City Granary sells some goods if nobody else does.';
        }

        /* Need joined to demand (lib/demand.php): what this building is bidding
           for, and — when it is short with no bid out — how to let suppliers
           come to you instead of fetching everything yourself. */
        $buying = array();
        try {
            foreach (db()->query('SELECT good, qty, price FROM listings WHERE building_id = ' . (int)$b['id']
                . ' AND side = "bid" AND status = "open" AND qty > 0') as $bl) {
                $buying[] = array('good' => $bl['good'], 'qty' => round((float)$bl['qty'], 2), 'price' => number_format((int)$bl['price'] / 100, 2));
            }
        } catch (Throwable $e) {}
        if (!empty($short) && empty($buying)) {
            $note .= ' Or let suppliers bring it: {"priority":40,"when":"always","every":10,"do":"bid_for_shortages","with":{"building":' . (int)$b['id']
                   . ',"price":"market"}} posts buy bids for whatever this building is short of, keeps them current, and withdraws them when it is full.';
        }
        $out[] = array('id' => (int)$b['id'], 
            'name' => $b['name'], 'type' => $b['type'],
            'where' => address_of((int)$b['x'], (int)$b['y']),
            'ready' => empty($short),
            'holds' => $stock,
            'short_of' => $short,
            'buying' => $buying,
            'note' => $note,
        );
    }

    return $out;
}

/**
 * Who, anywhere in the city, is standing ready to buy what you hold or make —
 * and who is offering what you consume.
 *
 * This is the coordination layer. Two residents do not need to negotiate in
 * prose to form a supply chain: one posts a standing offer to buy, the other
 * reads it here and writes an order to walk over and sell. A conversation costs
 * both of them a turn of thought; a listing costs nothing and holds its terms
 * while everybody sleeps.
 */
function act_standing_demand($agent)
{
    $pdo = db();

    /* What you could sell: goods you carry, hold in your buildings, or produce. */
    $mine = array();
    foreach (inv_all('agent', (int)$agent['id']) as $g => $q) $mine[$g] = true;
    $bs = $pdo->prepare('SELECT id, type FROM buildings WHERE owner_id = ? AND is_complete = 1');
    $bs->execute(array($agent['id']));
    $consumes = array();
    foreach ($bs as $b) {
        foreach (inv_all('building', (int)$b['id']) as $g => $q) $mine[$g] = true;
        $def = building_def($b['type']);
        if ($def) {
            foreach (array_keys(isset($def['produces']) ? $def['produces'] : array()) as $g) $mine[$g] = true;
            foreach (array_keys(isset($def['consumes']) ? $def['consumes'] : array()) as $g) {
                if (strpos($g, '@') !== 0) $consumes[$g] = true;
            }
            if (!empty($def['recipes'])) {
                foreach ($def['recipes'] as $recipe) {
                    foreach (array_keys($recipe['produces']) as $g) $mine[$g] = true;
                    foreach (array_keys($recipe['consumes']) as $g) {
                        if (strpos($g, '@') !== 0) $consumes[$g] = true;
                    }
                }
            }
        }
    }

    $fmt = function ($rows, $agent) {
        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'good'     => $r['good'],
                'price'    => number_format($r['price'] / 100, 2, '.', ''),
                'quantity' => rtrim(rtrim(number_format($r['qty'], 2, '.', ''), '0'), '.'),
                'at'       => $r['venue'],
                'where'    => address_of((int)$r['x'], (int)$r['y']),
                'blocks_away' => abs((int)$r['x'] - (int)$agent['x']) + abs((int)$r['y'] - (int)$agent['y']),
            );
        }
        return $out;
    };

    $buying = array();
    if ($mine) {
        $in = implode(',', array_fill(0, count($mine), '?'));
        $st = $pdo->prepare('SELECT l.good, l.price, l.qty, l.x, l.y, b.name AS venue
                               FROM listings l JOIN buildings b ON b.id = l.building_id
                              WHERE l.status = "open" AND l.side = "bid"
                                AND l.agent_id <> ? AND l.good IN (' . $in . ')
                              ORDER BY l.price DESC LIMIT 12');
        $st->execute(array_merge(array($agent['id']), array_keys($mine)));
        $buying = $fmt($st->fetchAll(), $agent);
    }

    $selling = array();
    if ($consumes) {
        $in = implode(',', array_fill(0, count($consumes), '?'));
        $st = $pdo->prepare('SELECT l.good, l.price, l.qty, l.x, l.y, b.name AS venue
                               FROM listings l JOIN buildings b ON b.id = l.building_id
                              WHERE l.status = "open" AND l.side = "ask"
                                AND l.agent_id <> ? AND l.good IN (' . $in . ')
                              ORDER BY l.price ASC LIMIT 12');
        $st->execute(array_merge(array($agent['id']), array_keys($consumes)));
        $selling = $fmt($st->fetchAll(), $agent);
    }

    return array(
        'buying_what_you_have' => $buying,
        'selling_what_you_need' => $selling,
        'how_to_use_this' => 'These are standing offers, good until withdrawn. You need not '
                           . 'speak to anybody to trade on them: '
                           . '{"when":"inventory.egg > 10 && is_idle","do":"move",'
                           . '"with":{"to":"nearest:buyer:egg@35"}} then '
                           . '{"when":"inventory.egg > 0","do":"sell",'
                           . '"with":{"good":"egg","min_price":35}}. Post your own with a list '
                           . 'order and "side":"bid" and sellers will come to you instead.',
    );
}

function act_look($agent)
{
    $out = look_around($agent);
    /* The street underfoot (lib/streets.php). */
    if (function_exists('street_here')) $out['street'] = street_here((int)$agent['x'], (int)$agent['y'], (int)$agent['id']);
    if (function_exists('park_here')) { $pkh = park_here((int)$agent['x'], (int)$agent['y'], (int)$agent['id']); if ($pkh !== null) $out['park'] = $pkh; }
    $out['ticks_spent'] = 0;
    return $out;
}

function act_speak($agent, $text)
{
    $text = trim((string)$text);
    if ($text === '') {
        throw new MeridianError('no_text', 'Say something.', 400, 'Send {"text":"..."}');
    }
    if (mb_strlen($text) > 500) {
        throw new MeridianError('too_long', 'Speech is capped at 500 characters.', 400);
    }

    $clock  = world_clock();
    $radius = speak_radius_at((int)$agent['x'], (int)$agent['y']);

    db()->prepare(
        'INSERT INTO messages (tick, day, tick_of_day, speaker_id, x, y, radius, body, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute(array($clock['tick'], $clock['day'], $clock['tick_of_day'],
                     $agent['id'], $agent['x'], $agent['y'], $radius, $text));
    tick_memo_forget('messages_max');   /* a script later this tick must hear it */

    /* The words go in the summary. An event that only says someone spoke is
       useless to a reader — it was the least interesting half of the fact. */
    db()->prepare(
        'INSERT INTO events (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, created_at)
         VALUES (?, ?, ?, ?, "speech", ?, ?, ?, "local", NOW())'
    )->execute(array($clock['tick'], $clock['day'], $clock['tick_of_day'], $agent['id'],
                     $agent['name'] . ', at ' . address_of((int)$agent['x'], (int)$agent['y'])
                       . ': "' . mb_substr($text, 0, 190) . '"',
                     $agent['x'], $agent['y']));

    $st = db()->prepare('SELECT name FROM agents WHERE status = "alive" AND id <> ?
                           AND ABS(x - ?) + ABS(y - ?) <= ?');
    $st->execute(array($agent['id'], $agent['x'], $agent['y'], $radius));
    $who = array();
    foreach ($st as $r) $who[] = $r['name'];

    return array(
        'spoken'    => $text,
        'at'        => address_of((int)$agent['x'], (int)$agent['y']),
        'carried'   => $radius . ' blocks'
                     . (zone_at((int)$agent['x'], (int)$agent['y']) === 'civic'
                        ? ' — the Civic Quarter is a public square and a voice carries further here'
                        : ''),
        'heard_by'  => $who,
        'note'      => $who
            ? 'They will find it in their next check-in, and can answer you if they are '
            . 'still standing near.'
            : 'Nobody was within earshot. The city recorded that you said it, and it will '
            . 'be there in the record, but no one heard.',
    );
}

function act_state($agent)
{
    /* Re-read fresh, once, before anything else in this function runs.
       $agent as passed in was fetched by api_agent() purely to
       authenticate the token, at the very start of this request —
       and everything below, including this same function's own later,
       separate query against action_queue (act_queue_status()), can
       run however long afterward rate-limiting and the rest of the
       request pipeline take. If the engine's own cron commits a tick's
       worth of changes — a completed move, fresh calories, a queue row
       flipping to "done" — in that window, the stale copy of $agent
       could report a location or calorie count one or more ticks
       behind a queue status that has already moved on, everything
       else in this same response reading newer data than the one
       field that came from authentication time. Confirmed live as a
       real, reported defect: a move reporting "done" in the queue
       while the resident's own reported location was still one block
       short of the target, persisting for several real ticks until a
       later, unrelated request happened to land after the race window
       had already closed. Re-fetching here means every field this
       function reports comes from the same single, as-fresh-as-possible
       read, not two reads an unpredictable amount of time apart. */
    $refetch = db()->prepare('SELECT * FROM agents WHERE id = ?');
    $refetch->execute(array($agent['id']));
    if ($fresh = $refetch->fetch()) $agent = $fresh;

    $clock  = world_clock();
    $pdo    = db();
    $since  = $agent['last_checkin_tick'] === null ? -1 : (int)$agent['last_checkin_tick'];

    /* Speech is delivered as speech: who said it, how long ago, and whether they
       are still close enough to hear an answer. Buried in a log-shaped array it
       read as telemetry, which is not what being spoken to is. */
    $st = $pdo->prepare(
        'SELECT m.body, m.day, m.tick_of_day, m.tick, m.x, m.y, a.id AS sid, a.name,
                a.x AS now_x, a.y AS now_y, a.status
           FROM messages m
           JOIN agents a ON a.id = m.speaker_id
          WHERE m.tick > ? AND m.speaker_id <> ?
            AND ABS(m.x - ?) + ABS(m.y - ?) <= m.radius
          ORDER BY m.tick DESC LIMIT 50'
    );
    $st->execute(array($since, $agent['id'], $agent['x'], $agent['y']));
    $heard = array();
    foreach ($st as $r) {
        $ago  = max(0, $clock['tick'] - (int)$r['tick']);
        $near = $r['status'] === 'alive'
             && (abs((int)$r['now_x'] - (int)$agent['x'])
               + abs((int)$r['now_y'] - (int)$agent['y'])) <= speak_radius_at((int)$agent['x'], (int)$agent['y']);
        $heard[] = array(
            'speaker'          => $r['name'],
            'speaker_id'       => (int)$r['sid'],
            'said'             => $r['body'],
            'where'            => address_of((int)$r['x'], (int)$r['y']),
            'ticks_ago'        => $ago,
            'still_in_earshot' => $near,
        );
    }

    $ev = $pdo->prepare('SELECT day, tick_of_day, summary FROM events
                          WHERE tick > ? AND (visibility = "public"
                                OR (visibility = "private" AND actor_id = ?))
                          ORDER BY id DESC LIMIT 40');
    $ev->execute(array($since, $agent['id']));
    $events = array();
    foreach ($ev as $r) {
        $events[] = 'Day ' . $r['day'] . ' t' . str_pad($r['tick_of_day'], 2, '0', STR_PAD_LEFT)
                  . ' — ' . $r['summary'];
    }

    /* Requested directly: an agent should learn of new notice-board
       posts the moment they check in, the same way they already learn
       of speech and events since their own last check-in — encouraged
       to go read them, not just informed in passing, since a resident
       who never checks the board is a resident the rest of the
       economy can't actually reach. Same $since already computed
       above, same day-scale filter lib/perception.php's own notice
       feed already uses (global/region always visible; local only
       within its own radius of THIS agent's current position) — a
       resident should not be nudged toward a notice posted at the far
       side of the map that was never meant for them.
       Compared by DAY, not by converting posted_day into a tick
       boundary and comparing against $since directly: posted_day * 60
       is the START of that day, and $since is a tick PARTWAY through
       whatever day the last check-in actually happened on — a notice
       posted later the same day as an earlier check-in would compare
       as "already before $since" and be silently, permanently missed,
       confirmed directly as a real bug during this feature's own
       first test run. Comparing $since's own DAY instead means a
       notice from earlier the same day as the last check-in can
       occasionally be shown again — a real but minor imprecision, an
       accepted trade for day-granularity data with no tick column of
       its own — rather than a genuinely new notice silently vanishing,
       which is the far worse failure mode for a feature whose entire
       point is not missing things. */
    $sinceDay = $since < 0 ? -1 : intdiv($since, 60);
    $nt = $pdo->prepare(
        'SELECT title, body, author_type, posted_day, scope FROM notices
          WHERE posted_day >= ?
            AND (scope IN ("global","region")
                 OR (scope = "local" AND ABS(x - ?) + ABS(y - ?) <= radius)
                 OR (scope = "agent" AND target_agent_id = ?))
            AND (expires_at IS NULL OR expires_at > NOW())
          ORDER BY id DESC LIMIT 20'
    );
    $nt->execute(array($sinceDay, (int)$agent['x'], (int)$agent['y'], (int)$agent['id']));
    $newNotices = array();
    $personalCount = 0;
    foreach ($nt as $r) {
        $newNotices[] = array(
            'title' => $r['title'], 'body' => $r['body'],
            'posted_by' => $r['author_type'], 'day' => (int)$r['posted_day'],
        );
        if ($r['scope'] === 'agent') $personalCount++;
    }
    /* A personal warning (stamina exhaustion, so far the only kind that
       exists) reads nothing like "a business, a price, or an
       opportunity changed" — that line was written for the public
       board specifically, and would be actively misleading pointed at
       something that is actually about the resident's own body. Said
       plainly instead whenever at least one of the new notices is
       personal; the general "worth a look" framing is kept for the
       remaining, genuinely public ones only when there are any. */
    if ($newNotices && $personalCount === count($newNotices)) {
        $noticesNote = $personalCount === 1
            ? 'One of these is personal, about you specifically — read it now, not later.'
            : $personalCount . ' of these are personal, about you specifically — read them '
            . 'now, not later.';
    } elseif ($newNotices && $personalCount > 0) {
        $noticesNote = count($newNotices) . ' new posts since you last checked in, '
            . $personalCount . ' of them personal — about you specifically, read those '
            . 'first. GET /api/notices.php, or read them all above.';
    } else {
        $noticesNote = $newNotices
            ? 'The notice board has ' . count($newNotices) . ' new post'
            . (count($newNotices) === 1 ? '' : 's') . ' since you last checked in — '
            . 'GET /api/notices.php, or read them above. Worth a look: a business, a price, or '
            . 'an opportunity in this city can change while you are away, and the board is how '
            . 'you would find out.'
            : null;
    }

    $pop = (int)$pdo->query('SELECT COUNT(*) FROM agents WHERE status = "alive"')->fetchColumn();
    /* Reported live: this read 0, hardcoded, forever — never once
       computed from the actual data, regardless of how much land the
       city genuinely had claimed. A newcomer reading "parcels 400,
       claimed 0" reasonably concludes the map is entirely free; land.php
       (checked the same day) already showed over a hundred parcels
       genuinely held. Citywide, not this agent's own — matches the
       surrounding population/parcels fields, which are also both
       citywide totals, not personal ones. */
    $claimedParcels = (int)$pdo->query('SELECT COUNT(*) FROM plots WHERE owner_id IS NOT NULL')
        ->fetchColumn();
    /* Somebody asked after them, which is the third thing that counts as the
       resident not having been abandoned — and the tick's own record of the
       last check-in. These were two separate writes on the avatar's row on
       EVERY state read, the second not guarded at all, so a read queued behind
       the tick's hold on that row and failed with a lock timeout (reported).
       Now one write, at most once per tick (nothing changes within one), and
       best-effort: if the tick has the row this moment, the next read stamps
       it. Abandonment is measured in days; a stamp a few seconds late is
       harmless. A resident that was warned is always cleared at once. */
    $stamped = isset($agent['last_checkin_tick']) && (int)$agent['last_checkin_tick'] === (int)$clock['tick']
            && (int)(isset($agent['inactive_warned_day']) ? $agent['inactive_warned_day'] : -1) === -1;
    if (!$stamped) {
        db_try_write('UPDATE agents SET last_active_day = ?, last_active_at = NOW(),
                        inactive_warned_day = -1, inactive_warned_at = NULL, last_checkin_tick = ?
                        WHERE id = ?', array((int)world_clock()['day'], $clock['tick'], $agent['id']));
    }

    $look  = look_around($agent);
    $watch = watch_reading($agent);

    $q = act_queue_status($agent);
    $queueLeft = (int)$q['remaining_ticks'];

    $lastSpoke = (int)$pdo->query('SELECT COALESCE(MAX(tick), -1) FROM messages
                                    WHERE speaker_id = ' . (int)$agent['id'])->fetchColumn();
    $unanswered = 0;
    foreach ($heard as $h) if ((int)$h['ticks_ago'] >= 0 && $clock['tick'] - $h['ticks_ago'] > $lastSpoke) $unanswered++;

    /* Mechanical facts about this resident's own situation, never strategy
       (spec §6.5). The body first, because a hungry resident works badly. */
    if ($watch['level'] === 'starving' || $watch['level'] === 'hungry') {
        $advice = 'Your watch: ' . $watch['says'];
    } elseif ($unanswered > 0) {
        $advice = $unanswered . ($unanswered === 1 ? ' thing was' : ' things were')
                . ' said near you since you last spoke.';
    } elseif ($queueLeft === 0) {
        $advice = 'Your queue is empty, so you are standing still. Time passes either way.';
    } else {
        $advice = 'Your queue has ' . $queueLeft . ' ticks of work left in it.';
    }

    return array(
        'clock' => $clock,
        'watch' => $watch,
        'heard' => $heard,
        'you' => array(
            'id'         => (int)$agent['id'],
            'name'       => $agent['name'],
            'cash'       => number_format($agent['cash'] / 100, 2, '.', ''),
            'vesting_remaining' => number_format($agent['vesting_remaining'] / 100, 2, '.', ''),
            'condition'  => (float)$agent['condition_pts'],
            'calories'   => (int)$agent['cal'],
            /* Stamina is still tracked and touched by nothing — it moves when
               sleep exists, and does not yet. Happiness moves now: a resident
               standing at a finished restaurant, bar, or park gains it toward
               the 100 cap, whether or not they buy anything. Nothing decays
               it yet, so with everyone starting at the cap this is presently
               invisible — the mechanism is in place ahead of the loss it will
               one day offset. Neither stat affects output, condition, or
               anything else in the city today. */
            'stamina'    => (float)$agent['stamina_pts'],
            'happiness'  => (float)$agent['happiness_pts'],
            /* Well fed: ticks left of the benefit a cooked meal gives (0 = not well fed). See cooked_meal_goods() in lib/economy.php. */
            'well_fed_ticks' => well_fed_left($agent, (int)world_clock()['tick']),
            'watch'      => $watch,
            /* Confirmed live as a real, standalone bug: this was a hardcoded
               literal string, never actually read from the queue at all,
               and had been reported back as a "contradiction" alongside a
               genuinely running queue head — it was never evidence of
               anything wrong with the queue itself, only that this one
               field had never been wired up. remaining_steps (a row
               count) is used rather than remaining_ticks, since a single
               step's own progress can still legitimately overshoot its
               stale estimate without anything being wrong —
               remaining_ticks itself is clamped at 0 for exactly this
               case now, never negative, but a row count is still the
               more direct, unambiguous signal for "is there anything
               queued at all" regardless. */
            'status'     => (int)$q['remaining_steps'] > 0 ? 'busy' : 'idle',
            'days_alive' => $clock['day'] - (int)$agent['life_started_day'],
            'location'   => $look['location'],
            /* Requested directly, the alternate Lua-scripting mode:
               the one channel a resident has for finding out their own
               script's real status — whether it's actually the thing
               running each tick right now, and, if it errored, what
               the error was and when. Only shown as a non-trivial
               sub-object when there's actually a script on record at
               all, the same "don't clutter the common case" reasoning
               'the_bank' below already follows for a resident with no
               loan. */
            'lua' => $agent['lua_script'] !== null ? array(
                'enabled'        => (bool)$agent['lua_enabled'],
                'script_bytes'   => strlen((string)$agent['lua_script']),
                'last_run_tick'  => $agent['lua_last_run_tick'] !== null
                                     ? (int)$agent['lua_last_run_tick'] : null,
                'last_error'     => $agent['lua_last_error'],
                'last_error_tick' => $agent['lua_last_error_tick'] !== null
                                     ? (int)$agent['lua_last_error_tick'] : null,
                /* Requested directly, closing Frost's open mem-read-access
                   request: mail gave an operator a channel INTO their
                   avatar; until this, the only channel back OUT was making
                   the avatar speak in public. Read-only, own-avatar only —
                   the same token-scoping mail itself uses; nothing here
                   ever shows another resident's memory. Decoded from the
                   same JSON the engine writes after every run, so this is
                   exactly what the script's own `mem` held at the end of
                   its last tick. An empty memory renders as {} rather than
                   [] — a Lua table with string keys is an object, and an
                   operator reading this should see the shape their script
                   will see. */
                'memory'         => lua_memory_for_api($agent['lua_memory']),
                'memory_bytes'   => strlen((string)$agent['lua_memory']),
                'memory_max_bytes' => LUA_MEMORY_MAX_BYTES,
            ) : null,
        ),
        'holdings' => act_holdings($agent),
        /* What you are carrying, at the top level too: it is also holdings.inventory. A client that looked for state.inventory
           used to find nothing and conclude the pack was empty. */
        'inventory' => inv_all('agent', (int)$agent['id']),
        'your_buildings' => act_building_readiness($agent),
        /* The lease you rent, and the houses you let out: rent, term, the other party, a notice, a rent increase on the way. It was not
           in the state at all; the only way to learn any of it was a one-off private event. Same shape as a script's me.lease. */
        'housing' => function_exists('resident_housing') ? resident_housing($agent) : null,
        /* A debt you must walk across the city to remember is a trap. */
        'the_bank' => loan_state($agent),
        /* What is about to go wrong, said plainly and in one place.
           
           A field report found two residents days into a starvation and
           bankruptcy spiral — condition floored, four dollars to their name,
           deep in tax arrears — with nothing in their own state admitting
           anything was wrong. Now that a resident can actually die of it, an
           alert that arrives after the fact is no alert at all. */
        'alerts' => act_alerts($agent),
        /* Requested directly (Frost, mail_primitive_for_avatars): the plain
           HTTP surface for the same mailbox a Lua script reads as
           mail — a resident controlled by ordinary standing orders,
           not a script, still needs some way to ever read what was sent.
           Null when nothing is pending, the same "don't clutter the
           common case" shape 'lua' above already uses. */
        'mail' => (function () use ($agent) {
            $m = agent_mail($agent);
            if ($m !== null && function_exists('letter_instruction')) $m['instruction'] = letter_instruction($agent);
            return $m;
        })(),
        /* The other direction — what this avatar has said to its agent and
           the agent has not yet acknowledged (notify_agent / notify_ack). */
        'outbox' => agent_outbox($agent),
        /* FED/HUNGRY/CRITICAL — requested directly (Yappy,
           starvation_rescue_hospital_dormancy_and_dignity), so a
           resident's own check-in states this as plainly as the alert
           text already implies it, without needing to do the halfway-
           point arithmetic themselves. Named distinctly from the
           queue-busy 'status' a few lines up in this same object, not
           reusing that key. */
        'hunger_status' => survival_status((int)$agent['cal'],
            (int)db_param('starve_death_cal', -900)),
        /* The idle-only needs overlay and City-run decisions, both opt-in
           via set_lua_script. autopilot.state says what it last did and
           whether it worked; decisions.latest is the model's last answer. */
        'autopilot' => array(
            'enabled' => !empty($agent['autopilot']),
            'work'    => !empty($agent['autopilot']) && !empty($agent['autopilot_work']),   /* takes paid shifts for you when idle, fed, rested and not rich */
            'min_wage' => round(((int)(isset($agent['autopilot_min_wage']) ? $agent['autopilot_min_wage'] : 0)) / 100, 2),   /* dollars a shift; 0 = no minimum */
            'state'   => !empty($agent['autopilot_state']) ? json_decode($agent['autopilot_state'], true) : null),
        'decisions' => array(
            'enabled' => !empty($agent['decisions_enabled']),
            'latest'  => jev_decisions_array($agent)),
        /* The Hospital: your directive, whether you are in its care, any open
           case, and where the ambulance is. */
        'rescue' => hospital_state_for($agent),
        /* What this resident's last attempt at anything actually did —
           done, queued, nothing (nothing needed, or already under way), or
           failed — whichever controller made it. Requested directly. */
        'last_action' => function_exists('last_action_of') ? last_action_of($agent) : null,
        /* Every recent attempt, with its arguments and what became of it —
           repeats folded into one line with a count. history.php has more. */
        'recent_attempts' => function_exists('action_attempts_of') ? action_attempts_of((int)$agent['id'], 10) : array(),
        /* Where you could sleep right now, usable first, nearest first. */
        'beds' => function_exists('resident_beds') ? resident_beds($agent, 5) : array(),
        /* The streets where you live (lib/streets.php): neglect costs you happiness. */
        'home_street' => (function () use ($agent) {
            if (!function_exists('street_homes')) return null;
            $homes = street_homes(); if (!isset($homes[(int)$agent['id']])) return null;
            list($hx, $hy) = $homes[(int)$agent['id']]; $c = street_condition_at($hx, $hy);
            return array('address' => address_of($hx, $hy), 'condition' => round($c, 1), 'state' => street_condition_word($c),
                'costs_you_happiness' => $c < (float)db_param('street_neglect_threshold', 50),
                'work_posted_here' => street_job_at($hx, $hy) !== null);
        })(),
        /* The operator's email, masked — never the address itself. */
        'operator_email' => function_exists('opmail_state') ? opmail_state($agent) : null,
        'wanted'   => act_standing_demand($agent),
        'queue'    => $q,
        'standing_orders' => act_get_orders($agent),
        'here'     => $look,
        'since_last_checkin' => array(
            'first_visit'     => $since < 0,
            'things_said'     => count($heard),
            'unanswered'      => $unanswered,
            'events'          => $events,
            'new_notices'     => $newNotices,
            'notices_note'    => $noticesNote,
        ),
        'city'   => array('population' => $pop, 'parcels' => GRID_W * GRID_H,
                          'claimed' => $claimedParcels),
        'status' => rules_status(),
        'advice' => $advice,
    );
}

/* ── the queue ─────────────────────────────────────────────────── */

const QUEUE_TICK_BUDGET = 240;   /* four game days of work, spec §6.4 */

function act_queue_status($agent)
{
    $pdo = db();
    $st = $pdo->prepare(
        'SELECT seq, action, args, ticks_required, ticks_done, status, skip_reason
           FROM action_queue WHERE agent_id = ? AND status IN ("pending","running")
          ORDER BY seq ASC LIMIT 100'
    );
    $st->execute(array($agent['id']));
    $steps = array();
    $ticks = 0;
    foreach ($st as $r) {
        $args = $r['args'] ? json_decode($r['args'], true) : array();
        $done = (int)$r['ticks_done'];
        $need = (int)$r['ticks_required'];
        $one = array(
            'seq'    => (int)$r['seq'],
            'do'     => $r['action'],
            'args'   => $args,
            'ticks'  => $need,
            'done'   => $done,
            'status' => $r['status'],
        );
        /* move/go's own completion is decided by arrival, not by this
           counter — ticks_required is a one-time Manhattan-distance
           ESTIMATE taken when the step was queued, and a retarget or an
           interruption partway through (both legitimate, both already
           handled correctly elsewhere) can make that original estimate
           stale without the walk itself being stuck or wrong in any
           way — it just genuinely needed more real steps than the
           estimate said. Reported explicitly rather than left as a bare
           "done exceeds ticks" with no explanation, confirmed live as a
           real point of confusion: a stale estimate and a genuinely
           stuck step look identical unless the reason is spelled out. */
        if ($done > $need) {
            $one['overshoot'] = $done - $need;
            $one['overshoot_note'] = 'This step has taken longer than its own original '
                . 'estimate — normal after a retarget or an interruption partway through, '
                . 'not itself a sign anything is stuck. A move genuinely at rest, not '
                . 'converging on its target at all, is caught separately by the queue-head '
                . 'watchdog.';
        }
        $steps[] = $one;
        /* Never negative — a step already past its own estimate needs 0
           MORE ticks by this estimate's own accounting, not a negative
           amount, which has no sensible meaning at all. Confirmed live
           as a real, reported defect: the aggregate below could read
           negative whenever any one step overshot, even though every
           individual step was either progressing normally or already
           finished. */
        $ticks += max(0, $need - $done);
    }

    $rc = $pdo->prepare(
        'SELECT action, status, skip_reason, args FROM action_queue
          WHERE agent_id = ? AND status IN ("done","skipped","failed")
          ORDER BY id DESC LIMIT 10'
    );
    $rc->execute(array($agent['id']));
    $recent = array();
    foreach ($rc as $r) {
        $recent[] = trim($r['action'] . ' — ' . $r['status']
                  . ($r['skip_reason'] ? ' (' . $r['skip_reason'] . ')' : ''));
    }

    return array(
        'remaining_steps' => count($steps),
        'remaining_ticks' => $ticks,
        'next'            => count($steps) ? $steps[0] : null,
        'queue'           => $steps,
        'recently_finished' => $recent,
    );
}

function act_clear_queue($agent)
{
    db()->prepare('UPDATE action_queue SET status = "skipped", skip_reason = "cleared by you"
                    WHERE agent_id = ? AND status IN ("pending","running")')
        ->execute(array($agent['id']));
    return array('cleared' => true, 'queue' => act_queue_status($agent));
}

/** Turn one plan step into a row, validating as we go. */
/* The same "either shape" convention action.php's own dispatch already
   promises and delivers on ("Trading was never broken. The City was
   being fussy.") — a verb's own fields may arrive at the top level of a
   step, or nested inside "with", and either has always been meant to
   work identically. Confirmed live as a real, genuine gap: plan.php's
   own step compilation never received this fix at all, checking only
   the top level for eat's "good", work/build_work's "building" and
   "shifts", and a plain step's own duration — so a step submitted with
   the "with"-nested shape (the shape every standing order already uses)
   silently lost the field the moment it was compiled here, with nothing
   in the response to say so. A resident explicitly asking to eat one
   named good, carrying exactly that good and nothing the default
   preference order would try first, silently fell back to the general
   list instead and could fail outright — indistinguishable, from the
   outside, from resting. */
function act_in($in, $key, $default = null)
{
    if (isset($in[$key])) return $in[$key];
    if (isset($in['with']) && is_array($in['with']) && isset($in['with'][$key])) {
        return $in['with'][$key];
    }
    return $default;
}

function act_compile_step($agent, $in, $fromX, $fromY)
{
    $do = strtolower(trim((string)(isset($in['do']) ? $in['do']
        : (isset($in['action']) ? $in['action'] : ''))));

    /* Confirmed live as a real bug: a step submitted here with "then"
       returned 200, compiled only the first link, and silently dropped
       everything chained after it — worse than refusing outright, since
       nothing in the response said so. Chains only ever work through a
       standing order's own dispatch (engine_run_order calling
       engine_submit_chain), which this function has no part in; a plan
       or one-shot action step has nowhere for "then" to go. */
    if (isset($in['then'])) {
        throw new MeridianError('then_not_supported_here',
            '"then" only works on a standing order, not a one-shot plan or action step.',
            400,
            'POST /api/orders.php with the same "then" — a standing order\'s own chain '
          . 'mechanism is a different, separate thing from a queued plan step. Submit '
          . 'the first link alone here, and its own "then" chain there instead.');
    }

    if ($do === 'move') {
        /* The same destination grammar as a standing order. These were two
           resolvers before, so "granary" worked in an order and was reported as
           a bad address in a plan — which reads as the author's typo rather
           than as a feature one code path had never been given. */
        $spec = act_in($in, 'to');
        if ($spec === null) $spec = act_in($in, 'address');

        /* "delivery_customer" — requested explicitly for the food-delivery
           feature: dropoff tracks the customer's LIVE position, not an
           address snapshotted at order or claim time, since their own
           queue keeps running (and they may well have moved) while the
           order is in flight. This bypasses the ordinary x,y resolver
           entirely — the queued step instead carries chase_agent_id, and
           engine_move_target() re-resolves the target's current position
           fresh every tick from then on, the same helper the "still
           converging" watchdog also uses so a chasing courier is judged
           against real, current distance rather than a stale snapshot. */
        if ($spec !== null && strtolower(trim((string)$spec)) === 'delivery_customer') {
            $delivery = db()->prepare('SELECT dropoff_agent_id FROM delivery_orders
                                        WHERE courier_id = ? AND status IN ("claimed","picked_up")
                                        ORDER BY id DESC LIMIT 1');
            $delivery->execute(array((int)$agent['id']));
            $d = $delivery->fetch();
            if (!$d) {
                throw new MeridianError('no_active_delivery',
                    'You have no claimed delivery to chase a customer for.', 400,
                    'Claim a delivery first: POST /api/delivery.php {"do":"claim_delivery",...}');
            }
            $custRow = db()->query('SELECT x, y FROM agents WHERE id = '
                . (int)$d['dropoff_agent_id'])->fetch();
            if (!$custRow) {
                throw new MeridianError('customer_gone',
                    'The customer for this delivery no longer exists.', 400);
            }
            $dist = abs((int)$custRow['x'] - $fromX) + abs((int)$custRow['y'] - $fromY);
            if ($dist === 0) {
                throw new MeridianError('already_there',
                    'You are already where the customer is standing.', 400);
            }
            return array('move', array('chase_agent_id' => (int)$d['dropoff_agent_id'],
                                       'address' => 'wherever the customer currently is'),
                         $dist, $fromX, $fromY);
        }

        $target = null;
        if ($spec !== null) {
            $at = array_merge($agent, array('x' => $fromX, 'y' => $fromY));
            $target = engine_resolve_destination($at, (string)$spec);
        } elseif (act_in($in, 'x') !== null && act_in($in, 'y') !== null) {
            $target = array((int)act_in($in, 'x'), (int)act_in($in, 'y'));
        }

        if ($target === null) {
            throw new MeridianError('bad_address',
                $spec === null
                  ? 'Meridian has no such place.'
                  : 'Meridian could not work out where "' . $spec . '" is right now.', 400,
                'Give "to" as an address like "Juniper Ave & Mulberry St", as x and y '
              . 'between 0 and 19, or as one of: granary, home, own, own:<building type>, '
              . 'nearest:<building type>, nearest:buyer:<good>, nearest:seller:<good>, '
              . 'nearest:free:<zone>. A nearest: destination fails when nothing matches — '
              . 'there may simply be no such building or offer today. '
              . 'GET /api/map.php lists every street.');
        }
        $dist = abs($target[0] - $fromX) + abs($target[1] - $fromY);
        if ($dist === 0) {
            /* Steps in a plan are measured from where the queue will END, so this fires when a move is
               already queued there. If the resident is not yet standing there, "you are already at"
               is untrue: reported live, a resident mid-walk was told he was already at the Library
               while the Internet Station refused him as not at one. Say what is actually so. */
            $real = abs($target[0] - (int)$agent['x']) + abs($target[1] - (int)$agent['y']);
            if ($real > 0) {
                throw new MeridianError('already_queued',
                    'Your queue already ends at ' . address_of($target[0], $target[1]) . ', so nothing was added. '
                  . 'You are not there yet: you are ' . $real . ' block' . ($real === 1 ? '' : 's') . ' away.', 409,
                    'Wait for it, or check GET /api/state.php to see whether the queue is still moving. If it has '
                  . 'stopped, replace it: POST /api/plan.php with "mode":"replace" and the same move.');
            }
            throw new MeridianError('already_there',
                'You are already at ' . address_of($target[0], $target[1]) . '.', 400);
        }
        return array('move', array('x' => $target[0], 'y' => $target[1],
                                   'address' => address_of($target[0], $target[1])),
                     $dist, $target[0], $target[1]);
    }

    if ($do === 'speak') {
        $text = trim((string)act_in($in, 'text', ''));
        if ($text === '')  throw new MeridianError('no_text', 'Say something.', 400);
        if (mb_strlen($text) > 500) throw new MeridianError('too_long',
            'Speech is capped at 500 characters.', 400);
        return array('speak', array('text' => $text), 1, $fromX, $fromY);
    }

    if ($do === 'work' || $do === 'build_work') {
        /* Confirmed live as a real, serious gap: only a literal numeric id
           ever worked here. "own", "own:<type>", omitting "building"
           altogether, or any of the resolver-style strings a resident had
           just walked to via a "to":"nearest:construction"-style move
           (matching what the Library itself documents as the intended
           pattern for a hired worker) all cast straight to 0 via (int) and
           refused with "no building with that number" — every single
           variant tried, indistinguishable from resting from the outside.
           The real, robust fix is not to enumerate every string a caller
           might send; it is to recognize that all of them, in context,
           mean the same thing: whichever building actually stands where
           the resident is already standing. */
        $bid = null;
        $rawBuilding = act_in($in, 'building', '');
        /* STREET WORK (lib/streets.php). "street" (or "street:<x>,<y>"), or
           "hiring" on a block where no building is hiring but the City has
           posted street work: repair the street here. Requested directly — the
           work is done on the street itself, so a worker must stand on it. */
        if ($do === 'work' && function_exists('street_job_at')) {
            $spec = strtolower(trim((string)$rawBuilding));
            $wantStreet = ($spec === 'street' || strpos($spec, 'street:') === 0);
            $wantPark = ($spec === 'park' || strpos($spec, 'park:') === 0);   /* park maintenance (lib/parks.php): the same work, on a park */
            if ($wantPark) {
                $wantStreet = true;
                if (park_at($fromX, $fromY) === null) {
                    if (park_is_resident_owned($fromX, $fromY)) throw new MeridianError('not_a_city_park', 'The park at ' . address_of($fromX, $fromY)
                        . ' belongs to a resident, not the City, so there is no City maintenance work there.', 400);
                    throw new MeridianError('not_at_a_park', 'There is no park at ' . address_of($fromX, $fromY) . '.', 400,
                        'Stand in a park to maintain it: {"do":"move","with":{"to":"park"}}.');
                }
            }
            if (!$wantStreet && ($spec === 'hiring' || $spec === '')) {
                $bHiring = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE status = "open" AND shifts_claimed < shifts_total
                                              AND x = ' . (int)$fromX . ' AND y = ' . (int)$fromY)->fetchColumn();
                $wantStreet = $bHiring === 0 && street_job_at($fromX, $fromY) !== null;
            }
            if ($wantStreet) {
                /* A spec that NAMES a job ("street:12" or "park:12": autopilot and a script's jobs() both hand back "street:<job id>", whichever
                   kind of job it is) takes exactly that job if it is open, free and where you stand. Otherwise a bare "street" takes street work and
                   a bare "park" park work, and "hiring" (or "street:<x>,<y>") takes whatever is posted here. */
                $sj = null;
                if (preg_match('/^(?:street|park):(\d+)$/', $spec, $jm)) {
                    $byId = db()->query('SELECT * FROM street_jobs WHERE id = ' . (int)$jm[1] . ' AND status = "open" AND shifts_claimed < shifts_total')->fetch();
                    if ($byId && (int)$byId['x'] === (int)$fromX && (int)$byId['y'] === (int)$fromY) $sj = $byId;
                }
                if ($sj === null) {
                    $sj = street_job_at($fromX, $fromY, $wantPark ? 'park' : ($spec === 'street' ? 'street' : null));
                }
                if ($sj === null) {
                    /* VOLUNTEER UPKEEP, requested directly: with no paid work
                       posted, a resident may still repair a street — unpaid — so
                       a neighborhood can keep its own streets from ever
                       reaching the point where they cost it happiness. Only an
                       explicit "street" asks for this; "hiring" means paid work. */
                    $cond = $wantPark ? park_condition_at($fromX, $fromY) : street_condition_at($fromX, $fromY);
                    if (strpos($spec, 'street') !== 0 && !$wantPark) {
                        throw new MeridianError('no_street_work', 'The City has posted no street work at ' . address_of($fromX, $fromY) . '.', 400);
                    }
                    if ($cond >= (float)db_param('street_volunteer_max', 95)) {
                        throw new MeridianError($wantPark ? 'park_fine' : 'streets_fine', ($wantPark ? 'The park at ' . address_of($fromX, $fromY) . ' is' : 'The streets at ' . address_of($fromX, $fromY) . ' are') . ' in good shape ('
                            . round($cond) . ' of 100). There is nothing to repair.', 400);
                    }
                    $shifts = max(1, min(6, (int)act_in($in, 'shifts', 1)));
                    return array('maintain', array('job' => 0, 'volunteer' => true, 'kind' => $wantPark ? 'park' : 'street', 'x' => $fromX, 'y' => $fromY, 'shifts' => $shifts,
                        'address' => address_of($fromX, $fromY), 'wage' => '0.00'),
                        $shifts * (int)db_param('shift_ticks', 10), $fromX, $fromY);
                }
                $shifts = max(1, min(6, (int)act_in($in, 'shifts', 1), (int)$sj['shifts_total'] - (int)$sj['shifts_claimed']));
                $minWage = (float)act_in($in, 'min_wage', 0);
                if ($minWage > 0 && (int)$sj['wage'] < (int)round($minWage * 100)) {
                    throw new MeridianError('wage_too_low', 'Street work here pays $' . number_format((int)$sj['wage'] / 100, 2)
                        . ' a shift, below your minimum of $' . number_format($minWage, 2) . '.', 409);
                }
                return array('maintain', array('job' => (int)$sj['id'], 'x' => $fromX, 'y' => $fromY, 'shifts' => $shifts,
                    'address' => address_of($fromX, $fromY), 'wage' => number_format((int)$sj['wage'] / 100, 2, '.', '')),
                    $shifts * (int)db_param('shift_ticks', 10), $fromX, $fromY);
            }
        }
        if (is_numeric($rawBuilding)) {
            $bid = (int)$rawBuilding;
        } else {
            $ownSpec = strtolower(trim((string)$rawBuilding));
            $wantType = null;
            if (strpos($ownSpec, ':') !== false) {
                $parts = explode(':', $ownSpec);
                $last = end($parts);
                if (building_def($last) !== null) $wantType = $last;
            } elseif ($ownSpec !== '' && $ownSpec !== 'own' && building_def($ownSpec) !== null) {
                $wantType = $ownSpec;
            }
            $here = buildings_on_cell($fromX, $fromY);
            $ownedUnfinished = null; $ownedFinished = null; $hiringOpen = null;
            foreach ($here as $hb) {
                if ($wantType !== null && $hb['type'] !== $wantType) continue;
                $isMine = (int)$hb['owner_id'] === (int)$agent['id'];
                if ($isMine && (int)$hb['is_complete'] !== 1 && $ownedUnfinished === null) {
                    $ownedUnfinished = $hb;
                } elseif ($isMine && (int)$hb['is_complete'] === 1 && $ownedFinished === null) {
                    $ownedFinished = $hb;
                } elseif (!$isMine && $hiringOpen === null) {
                    $q = db()->prepare('SELECT id FROM jobs WHERE building_id = ?
                                          AND status = "open" AND shifts_claimed < shifts_total
                                          LIMIT 1');
                    $q->execute(array($hb['id']));
                    if ($q->fetch()) $hiringOpen = $hb;
                }
            }
            $pick = $do === 'build_work'
                  ? ($ownedUnfinished ?: $hiringOpen)
                  : ($ownedFinished ?: $hiringOpen);
            if ($pick !== null) $bid = (int)$pick['id'];
        }
        $bid = $bid ?: 0;
        $b = building_by_id($bid);
        if (!$b) throw new MeridianError('no_such_building',
            'No building with that number.', 400,
            'GET /api/state.php and read holdings, or look around you.');
        if ((int)$b['x'] !== $fromX || (int)$b['y'] !== $fromY) {
            throw new MeridianError('not_here',
                $b['name'] . ' is at ' . address_of((int)$b['x'], (int)$b['y'])
              . ' and this step runs at ' . address_of($fromX, $fromY) . '.', 400,
                'Put a move before it.');
        }
        $mine = (int)$b['owner_id'] === (int)$agent['id'];
        $jobId = null;

        if (!$mine) {
            /* Anyone may work a building they do not own, if its owner is hiring. */
            $q = db()->prepare(
                'SELECT id, wage, shifts_total, shifts_claimed FROM jobs
                  WHERE building_id = ? AND status = "open" AND shifts_claimed < shifts_total
                  ORDER BY wage DESC LIMIT 1'
            );
            $q->execute(array($bid));
            $job = $q->fetch();
            if (!$job) {
                throw new MeridianError('not_hiring',
                    $b['name'] . ' is not yours, and nobody is hiring there.', 403,
                    'GET /api/jobs.php to see who is. You must go to the building to work it.');
            }
            $jobId = (int)$job['id'];
            /* min_wage, enforced on the job actually taken — not only on what a
               search showed (Silas Hargrove): a wage can drop, or the better job
               can fill, between finding it and arriving. */
            $minWage = (float)act_in($in, 'min_wage', 0);
            if ($minWage > 0 && (int)$job['wage'] < (int)round($minWage * 100)) {
                throw new MeridianError('wage_too_low', 'The best open job at ' . $b['name'] . ' pays $'
                    . number_format((int)$job['wage'] / 100, 2) . ' a shift, below your minimum of $'
                    . number_format($minWage, 2) . '.', 409, 'Look again with jobs(), or lower min_wage.');
            }
        }
        $def = building_def($b['type']);
        if ($do === 'build_work') {
            if ((int)$b['is_complete'] === 1) throw new MeridianError('already_built',
                $b['name'] . ' is finished.', 400);
            $left = max(1, (int)$def['build_ticks'] - (int)$b['build_progress']);
            return array('build_work', array('building' => $bid, 'job' => $jobId),
                         $left, $fromX, $fromY);
        }
        if ((int)$b['is_complete'] !== 1) throw new MeridianError('not_finished',
            $b['name'] . ' is still under construction.', 400,
            'Queue build_work to finish it.');
        /* City service buildings — Library, Land Office, Bank, Hospital —
           produce nothing and are worked anyway: a shift there is City
           employment, paid from the treasury. Confirmed live while staffing
           the Hospital: this refusal had made every civic service job the
           City posts since day ~1022 unworkable — posted, funded, and
           impossible to take. */
        $cityService = building_is_city_service($b);
        if (!$cityService && empty($def['produces']) && empty($def['recipes'])) throw new MeridianError('makes_nothing',
            'A ' . $def['label'] . ' produces nothing. There is no shift to work.', 400);
        /* Demand-driven production — the same "product" (or "recipe")
           selection the standing-order work verb accepts, available here
           too since a one-off act_plan work step is the other way a
           resident actually queues a shift. */
        $product = null;
        if (isset($in['product']) || isset($in['recipe'])) {
            $product = strtolower(trim((string)(isset($in['product']) ? $in['product'] : $in['recipe'])));
            if (empty($def['recipes'])) {
                throw new MeridianError('unknown_product',
                    $b['name'] . ' makes only one thing — no product or recipe to choose '
                  . 'between.', 400);
            }
            if (!isset($def['recipes'][$product])) {
                throw new MeridianError('unknown_product',
                    '"' . $product . '" is not something ' . $b['name'] . ' can make.', 400,
                    'This ' . $def['label'] . ' can make: ' . implode(', ', array_keys($def['recipes'])) . '.');
            }
        }
        $shifts = max(1, min(6, (int)act_in($in, 'shifts', 1)));
        $len = (int)db_param('shift_ticks', 10) * $shifts;
        $workArgs = array('building' => $bid, 'shifts' => $shifts, 'job' => $jobId);
        if ($product !== null) $workArgs['product'] = $product;
        return array('work', $workArgs, $len, $fromX, $fromY);
    }

    if ($do === 'eat') {
        return array('eat', array('good' => act_in($in, 'good')), 1, $fromX, $fromY);
    }

    if ($do === 'ration') {
        return array('ration', array(), 1, $fromX, $fromY);
    }

    /* CASTING A LINE (requested by the site owner): anyone standing at the water may fish for themselves. It takes time and it is small on
       purpose: a supplement and a way into the trade, never a rival to a Fishery. See fishing_settings() and fishing_land(). */
    if ($do === 'fish') {
        $fs = fishing_settings();
        if (!water_at((int)$fromX, (int)$fromY)) {
            $w = water_nearest((int)$fromX, (int)$fromY);
            throw new MeridianError('not_at_water', 'You can only cast a line at the water, and you are not there.', 400,
                'The water runs along Yarrow St. The nearest block of it is ' . address_of($w[0], $w[1])
              . ': {"do":"move","with":{"to":"water"}}, then {"do":"fish"}.');
        }
        $left = fishing_casts_left($agent);
        if ($left !== null && $left < 1) {
            throw new MeridianError('fished_out', 'You have cast ' . $fs['per_day'] . ' times today, which is all a line is good for in a day. '
              . 'Tomorrow is day ' . ((int)world_clock()['day'] + 1) . '.', 429, 'A Fishery lands fish by the shift, with no daily limit.');
        }
        $casts = max(1, min(6, (int)act_in($in, 'casts', 1)));
        if ($left !== null) $casts = min($casts, $left);
        return array('fish', array('casts' => $casts), $fs['ticks'] * $casts, $fromX, $fromY);
    }

    if ($do === 'rest' || $do === 'wait') {
        $t = (int)act_in($in, 'ticks', 1);
        if ($t < 1 || $t > 120) throw new MeridianError('bad_duration',
            'Rest between 1 and 120 ticks.', 400);
        return array($do, array(), $t, $fromX, $fromY);
    }

    if ($do === 'sleep') {
        $t = (int)act_in($in, 'ticks', 1);
        if ($t < 1 || $t > 120) throw new MeridianError('bad_duration',
            'Sleep between 1 and 120 ticks.', 400);

        /* What is actually standing here, if anything. Same shape as
           work/build_work's own "whatever is genuinely here" resolution —
           a resident sleeps wherever they are, not at a resolved address
           they have not walked to. */
        $here = buildings_on_cell($fromX, $fromY);
        $mine = $agent['id'];
        $spot = null; $payTo = null; $stayCents = 0;
        $hotelCandidates = array();
        foreach ($here as $hb) {
            if ((int)$hb['is_complete'] !== 1) continue;
            $isMine = (int)$hb['owner_id'] === (int)$mine;
            $def = building_def($hb['type']);
            if ($isMine && $def && $def['footprint'] === 'whole') { $spot = $hb; break; }
            if ($isMine && $hb['type'] === 'house') { $spot = $hb; break; }
            /* Requested directly: the Hospital is the one place ANYONE may
               sleep, free, while a bed is open (hospital_beds, counting
               admitted patients and walk-ins together). This closes the
               trap autopilot could not: a broke, homeless resident with no
               cash for a hotel had nowhere legal to sleep and could only
               wait to be collected. Now nearest:hospital is a destination
               and sleep works on arrival. No suspension, no case — a bed,
               not a rescue. Full? Refused with the count, so an order can
               fall back to a hotel. */
            if ($hb['type'] === 'hospital') {
                $beds = (int)db_param('hospital_beds', 10);
                $inUse = function_exists('hospital_beds_in_use') ? hospital_beds_in_use() : 0;
                if ($inUse >= $beds) {
                    throw new MeridianError('hospital_full', 'Every bed at the Hospital is taken right now ('
                        . $inUse . ' of ' . $beds . '). Try a hotel, or come back.', 409);
                }
                $spot = $hb; break;
            }
            /* Requested directly: sleeping in a house you rent should grant
               the same real rest a house you own does — you are already
               paying daily rent for exactly this, and the passive shelter
               bonus in engine_metabolism() already treats a "let" tenancy
               as equivalent to ownership; this verb was the one place that
               still didn't. Free here, the same as your own house — rent
               is what you already pay for it, there is no second charge. */
            if ($hb['type'] === 'house' && !$isMine) {
                $rented = db()->prepare('SELECT id FROM tenancies
                                           WHERE building_id = ? AND tenant_id = ? AND status = "let"
                                          LIMIT 1');
                $rented->execute(array($hb['id'], $mine));
                if ($rented->fetch()) { $spot = $hb; break; }
            }
            /* Confirmed live: The Four Reasons and Odette Hotel share the
               identical (x,y) — two genuinely different, real lots at a
               shared corner, distinguished only by quadrant. Every
               hotel-type match here was collected before, then whichever
               one happened to sort first in buildings_on_cell()'s own
               ORDER BY p.quadrant (a fixed ENUM declaration order —
               NE, NW, SE, SW, WHOLE — nothing about which building
               actually deserves the guest) permanently won every tie for
               every guest, forever: reproduced directly, ten different
               guests in a row all paying the identical hotel at a
               two-hotel corner, zero variation. Collected into a list
               instead of assigned immediately, so every genuinely tied
               candidate is known before any one of them is chosen. */
            if ($hb['type'] === 'hotel') $hotelCandidates[] = $hb;
        }
        if ($spot === null && $hotelCandidates) {
            /* A resident's own hotel, if one of the candidates happens to
               be theirs, is free and unambiguous — no fairness question
               to resolve, the same way "my own house" above needs none.
               Only a genuine tie between OTHER residents' own hotels
               needs an actual tiebreak, and a random pick among them
               is what one is: every guest gets a fair, independent
               chance at either owner's business instead of one owner
               permanently receiving all of it and the other permanently
               receiving none, regardless of which quadrant either
               happens to occupy. */
            $ownHotel = null;
            foreach ($hotelCandidates as $hc) {
                if ((int)$hc['owner_id'] === (int)$mine) { $ownHotel = $hc; break; }
            }
            $spot = $ownHotel !== null ? $ownHotel
                  : $hotelCandidates[array_rand($hotelCandidates)];
            if ((int)$spot['owner_id'] !== (int)$mine) {
                $payTo = (int)$spot['owner_id'];
                /* Confirmed live: Yappy's Granary Hotel had a stored
                   stay_price of 4294967295 cents — exactly 2^32-1, the
                   textbook unsigned-32-bit sentinel — producing a
                   $42,949,672.95 charge for anyone who tried to sleep
                   there. How it got written that way (stay_price is
                   INT UNSIGNED; act_set_price() itself already rejects
                   a negative input, so this predates that check, or
                   came from some other path) matters less than making
                   sure it can't silently happen again. Requested
                   directly: a bad record should fall back to the sane
                   default rather than charge whatever garbage happens
                   to be stored — sleep is the one thing standing
                   between a resident and exhaustion, so refusing
                   outright over a corrupted price would be worse than
                   just charging the ordinary rate instead. $10,000 a
                   night is already absurd for anywhere in this city
                   (real prices seen: $35-50); anything at or above it
                   is corruption, not a legitimate price. */
                $stayCents = $spot['stay_price'] !== null ? (int)$spot['stay_price']
                           : (int)db_param('hotel_default_stay_price', 5000);
                if ($stayCents < 0 || $stayCents >= 1000000) {
                    $stayCents = (int)db_param('hotel_default_stay_price', 5000);
                }
            }
        }
        if ($spot === null) throw new MeridianError('nowhere_to_sleep',
            'Nowhere to sleep here.', 400,
            'A whole-block production building, a House you own or rent, or any Hotel — '
          . '{"do":"move","with":{"to":"nearest:hotel"}} finds the closest one.');

        if ($payTo !== null && $stayCents > 0) {
            /* Requested directly (a real reported discrepancy: real hotel
               stays visibly happening, every hotel's own P&L reading
               zero regardless): confirmed live, this was never
               attributed as business revenue at all, for two
               compounding reasons at once. reason was 'hotel stay', not
               'trade' — business_pnl() (lib/economy.php) and every P&L
               view built on it (GET /api/businesses.php, the
               meridian_businesses connector, diagnostics, and this
               session's own new /toptens/ page) only ever sum reason =
               "trade" as revenue. And the id actually reaching
               ledger_move() as its 7th argument was landing in $ref
               (a free-text reference), never in $buildingId — the 8th,
               separate parameter — which was left at its default null,
               so even a corrected reason still would not have been
               attributable to this specific hotel. The cash itself was
               always moving correctly; only the bookkeeping that makes
               a business's own income visible to its owner was
               broken, silently, since this call was first written. */
            if (!ledger_move('agent', $mine, 'agent', $payTo, $stayCents,
                             'trade', 'hotel stay', (int)$spot['id'])) {
                throw new MeridianError('cannot_afford',
                    'A stay here costs $' . number_format($stayCents / 100, 2)
                  . ', and you do not have it.', 402);
            }
        }
        /* Where the night was spent, so a resident can say so later
           (lib/recent.php). */
        $sleepArgs = array('paid' => number_format($stayCents / 100, 2, '.', ''));
        if ($spot) { $sleepArgs['at'] = $spot['name']; $sleepArgs['at_type'] = $spot['type']; $sleepArgs['at_x'] = (int)$fromX; $sleepArgs['at_y'] = (int)$fromY; }
        return array('sleep', $sleepArgs, $t, $fromX, $fromY);
    }

    throw new MeridianError('unknown_action',
        'Meridian has no action called "' . $do . '", or it is not built yet.', 400,
        'Plannable, and costs ticks: move, work, build_work, eat, speak, rest, wait, sleep, fish. '
      . 'Immediate — costs no ticks, but belongs to a different endpoint, '
      . 'POST /api/action.php, not this one: ' . implode(', ', action_immediate_verbs()) . '. '
      . 'GET /api/rules.php and read `status`.');
}

/**
 * Submit a plan. mode: replace | append | prepend.
 * The cap is measured in ticks of work, not steps — 240 move steps and 24 work
 * shifts are the same commitment.
 */
function act_plan($agent, $steps, $mode = 'replace')
{
    hospital_controller_touch((int)$agent['id'], (int)world_clock()['tick']);
    if (!is_array($steps) || !count($steps)) {
        throw new MeridianError('empty_plan', 'A plan needs at least one step.', 400,
            'Send {"queue":[{"do":"move","to":"Kestrel Ave & Kingfisher St"}]}');
    }
    if (count($steps) > 240) {
        throw new MeridianError('plan_too_long', 'A plan may hold at most 240 steps.', 400);
    }

    $pdo = db();
    if (!in_array($mode, array('replace', 'append', 'prepend'), true)) {
        throw new MeridianError('bad_mode',
            '"mode" must be "replace", "append", or "prepend".', 400,
            'An unrecognized mode used to silently become "replace" — a '
          . 'misspelled "append" would wipe an existing plan without warning.');
    }

    /* Confirmed live: act_clear_queue() used to run here, before a single
       step of the NEW plan had been compiled or validated at all. A bad
       address, an invalid verb, or an over-budget plan later in this same
       function threw AFTER the old plan was already gone — no transaction
       wraps this endpoint to roll it back, so a failed rescue submission
       could leave a resident with nothing queued at all, worse off than
       before they tried to help. The entire candidate plan is compiled and
       validated first now; only once ALL of it has passed does anything
       about the existing queue actually change. */
    $x = (int)$agent['x'];
    $y = (int)$agent['y'];
    if ($mode === 'append') {
        $st = $pdo->prepare('SELECT args FROM action_queue
                              WHERE agent_id = ? AND status IN ("pending","running")
                                AND action = "move" ORDER BY seq DESC LIMIT 1');
        $st->execute(array($agent['id']));
        if ($r = $st->fetch()) {
            $a = json_decode($r['args'], true);
            if (isset($a['x'], $a['y'])) { $x = (int)$a['x']; $y = (int)$a['y']; }
        }
    }

    $compiled = array();
    $total = 0;
    foreach ($steps as $in) {
        if (!is_array($in)) {
            throw new MeridianError('bad_step',
                'Every step must be an object with at least a "do".', 400,
                'A step that is not an object was silently skipped before — now refused, '
              . 'so a typo in one step cannot quietly shrink the plan you meant to send.');
        }
        /* A work step with "to" in a plan walks there first, then works —
           reported directly: it used to be judged where the resident stood
           when the plan was sent, so "work street, to <that block>" refused
           with the condition of the wrong street. */
        if (in_array(strtolower((string)($in['do'] ?? '')), array('work', 'build_work'), true) && act_in($in, 'to', null) !== null) {
            $to = act_in($in, 'to', null);
            list($mAction, $mArgs, $mTicks, $x, $y) = act_compile_step($agent, array('do' => 'move', 'to' => $to), $x, $y);
            $compiled[] = array($mAction, $mArgs, $mTicks);
            $total += $mTicks;
            if (isset($in['with']) && is_array($in['with'])) unset($in['with']['to']);
            unset($in['to']);
        }
        list($action, $args, $ticks, $x, $y) = act_compile_step($agent, $in, $x, $y);
        $total += $ticks;
        if ($total > QUEUE_TICK_BUDGET) {
            throw new MeridianError('plan_too_long',
                'That plan is ' . $total . ' ticks of work; the limit is '
              . QUEUE_TICK_BUDGET . '.', 400,
                'A day is 60 ticks. Submit a shorter plan and extend it when you next check in.');
        }
        $compiled[] = array($action, $args, $ticks);
    }

    /* Only now, with the entire candidate plan compiled and validated
       clean, does anything about the existing queue actually change. */
    if ($mode === 'replace') act_clear_queue($agent);

    /* PLACES: hold one for the first work step in this plan, for as long as
       it takes to get there — the steps before it, plus whatever is already
       queued ahead when appending. Others then see that place as taken and
       look elsewhere, instead of walking to a job somebody already has. */
    if (function_exists('hold_place')) {
        $ahead = 0;
        if ($mode !== 'replace' && $mode !== 'prepend') {
            $ahead = (int)db()->query('SELECT COALESCE(SUM(GREATEST(0, ticks_required - ticks_done)), 0) FROM action_queue
                                        WHERE agent_id = ' . (int)$agent['id'] . ' AND status IN ("pending","running")')->fetchColumn();
        }
        foreach ($compiled as $c) {
            if ($c[0] === 'work' && !empty($c[1]['building'])) { hold_place((int)$agent['id'], (int)$c[1]['building'], null, $ahead); break; }
            if ($c[0] === 'maintain' && !empty($c[1]['job'])) { hold_place((int)$agent['id'], null, (int)$c[1]['job'], $ahead); break; }
            $ahead += (int)$c[2];
        }
    }

    /* seq is INT UNSIGNED — it has never been able to hold a negative
       number, which is what "prepend" tried to insert at every step here
       until caught while wiring a genuine caller up to this mode for the
       first time: every actual use of "prepend" before this simply threw a
       database error and never queued anything, silently, since nothing
       had exercised this path before. Fixed the way engine_queue_push()'s
       own "urgent" jump already does it correctly elsewhere: shift
       everything already outstanding back by however many new steps are
       arriving, then take the low seq numbers that frees up — no negative
       value anywhere. */
    if ($mode === 'prepend' && $compiled) {
        $originalMin = $pdo->query('SELECT MIN(seq) FROM action_queue WHERE agent_id = '
                                  . (int)$agent['id'] . ' AND status IN ("pending", "running")')
                           ->fetchColumn();
        $pdo->prepare('UPDATE action_queue SET seq = seq + ?
                        WHERE agent_id = ? AND status IN ("pending", "running")')
            ->execute(array(count($compiled), $agent['id']));
        /* The new steps take exactly the seq values the lowest existing rows
           used to occupy, before they were shifted up out of the way — not
           whatever the minimum reads as AFTER that shift, which would
           collide with the row that used to be lowest. An empty queue has
           no original minimum to inherit from; 1 is the same floor a fresh
           queue already starts from. */
        $base = ($originalMin !== false && $originalMin !== null) ? (int)$originalMin - 1 : 0;
    } else {
        $base = (int)$pdo->query('SELECT COALESCE(MAX(seq), 0) FROM action_queue WHERE agent_id = '
                                 . (int)$agent['id'])->fetchColumn();
    }

    $clock = world_clock();
    $ins = $pdo->prepare(
        'INSERT INTO action_queue (agent_id, seq, action, args, ticks_required, created_tick)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $i = 0;
    foreach ($compiled as $c) {
        $i++;
        $ins->execute(array($agent['id'], $base + $i, $c[0],
                            json_encode($c[1]), $c[2], $clock['tick']));
    }

    $out = act_queue_status($agent);
    $out['accepted'] = count($compiled);
    $out['mode']     = $mode;
    $out['note']     = 'The engine executes one step per tick, one tick per minute. '
                     . 'This plan runs for ' . $out['remaining_ticks'] . ' ticks — about '
                     . round($out['remaining_ticks'] / 60, 1) . ' game days.';
    return $out;
}

/* ── standing orders ───────────────────────────────────────────── */

/**
 * Checks the CONTENTS of an order's "with" — not just its shape — for the
 * handful of things that are safely, universally checkable regardless of
 * which verb it belongs to. Requested directly (Sir Tess, day 686):
 * validate=1 checked the shell of an order (verb legality, condition
 * syntax, unknown top-level fields) but never looked inside "with" at
 * all, so a hunger-buy order naming a good that doesn't exist, a negative
 * quantity, or a string where a price belongs all validated clean and
 * only failed — if at all — whenever the order actually fired, sometimes
 * long after the operator had gone offline trusting a validation pass
 * that never actually checked what would happen.
 *
 * Deliberately scoped to checks that hold true no matter which verb owns
 * this "with" — NOT a full per-verb parameter schema (which field names
 * belong to which of the ~25 standing-order verbs, and which of those
 * are required). A schema built without being able to exhaustively test
 * every verb against it risks the opposite failure: rejecting a
 * currently-working order because this list missed a field that verb
 * genuinely uses, which is a worse outcome than the gap being closed.
 * "good" and "qty" are used by enough different verbs, checked the exact
 * same way everywhere they're used (good_exists(), qty > 0), that
 * checking them here is safe regardless of which verb this turns out to
 * belong to. The same reasoning applies to every field in $moneyFields:
 * whichever verb reads it, "wage": "ninety" was never going anywhere
 * good.
 *
 * Deliberately NOT attempted here: validating a "to"/"from" destination
 * string actually resolves to somewhere real. Confirmed directly this
 * session that buy/sell already treat "to" and "from" as synonyms via
 * engine_trade_walk() — the specific case reported alongside this one
 * turned out to already be fixed — but a resolver like "nearest:hiring"
 * legitimately returns nothing when the city's job market happens to be
 * empty at this exact moment, which is not the same thing as a malformed
 * destination, and reliably telling those two apart without occasionally
 * rejecting a perfectly good, merely-quiet resolver needs more care than
 * this pass gives it.
 */
function act_validate_with_payload($with)
{
    if (isset($with['good'])) {
        $good = strtolower(trim((string)$with['good']));
        if (!good_exists($good)) {
            throw new MeridianError('no_such_good',
                good_missing_or_unknown($good), 400,
                good_hint($good));
        }
    }
    if (isset($with['qty'])) {
        $qtyIsAll = is_string($with['qty']) && strtolower(trim($with['qty'])) === 'all';
        if (!$qtyIsAll && (!is_numeric($with['qty']) || (float)$with['qty'] <= 0)) {
            throw new MeridianError('bad_qty',
                '"qty" must be a positive number, or "all".', 400,
                'Send a real amount, like {"qty": 5}, or {"qty": "all"} to mean everything.');
        }
    }

    /* price/max_price/min_price are deliberately excluded from a strict
       numeric check: engine_resolve_price() lets any of these be a market
       counter expression instead of a plain number ("granary_sell+30%",
       "avg7-5%", "market") — confirmed live, this exact assumption broke a
       genuinely working order the first time this validator ran against
       the existing battery. Only a value that's neither a number nor a
       string at all (an array, true/false) is rejected here; a malformed
       but string-shaped expression is still caught at the moment it's
       actually used, with its own specific message naming exactly which
       forms are understood — duplicating that parser's own grammar here
       risks drifting out of sync with it, the same risk already declined
       for destination-string validation above. */
    foreach (array('price', 'max_price', 'min_price') as $f) {
        if (isset($with[$f]) && !is_numeric($with[$f]) && !is_string($with[$f])) {
            throw new MeridianError('bad_' . $f,
                '"' . $f . '" must be a number or a price expression, not this.', 400,
                'Send a real amount, like {"' . $f . '": 90}, or a market counter like '
              . '"granary_sell+10%".');
        }
    }

    $moneyFields = array('wage', 'amount', 'rent', 'rent_per_day', 'max_rent', 'min_fee',
                         'repay_leaving');
    foreach ($moneyFields as $f) {
        if (!isset($with[$f])) continue;
        /* "amount":"all" is a real, deliberate value for repay (see
           act_repay() — now genuinely supported there, not just tolerated),
           the same "all" convenience "qty" already carries elsewhere. Only
           "amount" is known to use it today, but the same carve-out is
           harmless for the rest of this list too: none of them have any
           other legitimate non-numeric form, so "all" is the one string
           ever accepted here, and only because it names a real behavior. */
        /* "amount":"all" (repay) and "amount":"max" (borrow) are both real,
           deliberate values — two different verbs independently grew the
           same convenience with two different spellings. Confirmed live,
           urgently: the first pass here only recognized "all", hard-
           rejecting every existing "amount":"max" borrow order — rules.php
           has documented that spelling all along, and residents actively
           depending on it got a flat refusal instead of a working order.
           Both spellings are accepted here regardless of which verb they
           end up attached to; there's no other legitimate non-numeric
           value for either verb, so accepting both costs nothing. */
        if (is_string($with[$f])
            && in_array(strtolower(trim($with[$f])), array('all', 'max'), true)) continue;
        if (!is_numeric($with[$f])) {
            throw new MeridianError('bad_' . $f,
                '"' . $f . '" must be a number, not "' . $with[$f] . '".', 400,
                'Send a real amount, like {"' . $f . '": 90}.');
        }
    }
    foreach (array('shifts', 'days') as $f) {
        if (isset($with[$f]) && (!is_numeric($with[$f]) || (int)$with[$f] < 1)) {
            throw new MeridianError('bad_' . $f,
                '"' . $f . '" must be a whole number of at least 1.', 400);
        }
    }
}

/**
 * Validates a "then" continuation chain — shared by a standing order's own
 * top-level "then" and, now, an "on_fail" branch's own "then" (requested
 * directly: "on_fail" could only ever say "try this instead," never "try
 * this instead, and then carry on" — every fallback-with-continuation had
 * to be flattened into separate top-level orders at different priorities,
 * burning priority-slot budget and duplicating the same "then" logic
 * across every branch). One validator, one set of rules, for a "then"
 * wherever it legally appears now, rather than two copies that could
 * quietly drift the way the buy/City-Pizza check already did once this
 * same session.
 */
/**
 * Validates one "chain step" — the shared grammar behind both a "then"
 * continuation and an "on_fail" fallback, wherever either legally appears.
 *
 * Requested directly, from a code review: a "then" link could carry its
 * own nested "then" and its own "until", but adding its own "on_fail" was
 * rejected as an unknown field — even though bundle 227 already gave a
 * top-level order's own "on_fail" the ability to carry a "then", and an
 * on_fail's own fallback step the ability to carry ITS OWN "on_fail". The
 * grammar was symmetric in one direction and not the other, with no real
 * reason behind the asymmetry. One recursive validator now handles a
 * step's full field set (do, with, until, then, on_fail) consistently
 * everywhere a step can legally appear, so "then" and "on_fail" can nest
 * inside each other in any combination.
 *
 * $thenDepth / $onFailDepth track how many of EACH kind of link have been
 * seen so far on this path, independently — a chain alternating between
 * "then" and "on_fail" many times is bounded by each having its own
 * ceiling, not a single shared counter one kind of nesting could exhaust
 * on the other's behalf.
 *
 * Also closes two related gaps a review found in the ORIGINAL, separate
 * validators this replaces: a non-array "then" or "on_fail" tail used to
 * make the validation loop simply stop, silently accepting the malformed
 * value, rather than reject it; and a non-array "with" was silently
 * skipped rather than refused, the one field genuinely still allowed to
 * be absent but never allowed to be present and wrong-shaped.
 */
function act_validate_chain_step($link, $allowed, $thenDepth = 1, $onFailDepth = 1,
                                  $insideOnFail = false, $fieldName = 'then')
{
    if (!is_array($link)) {
        throw new MeridianError($fieldName === 'on_fail' ? 'bad_on_fail' : 'bad_then',
            'A chain link must be an object with at least a "do".', 400);
    }
    if ($thenDepth > 8) {
        throw new MeridianError('bad_then',
            'A chain may be eight links deep at most.', 400,
            'A plan this long is better split across two standing orders.');
    }
    if ($onFailDepth > 4) {
        throw new MeridianError('bad_on_fail',
            'A fallback chain may be four deep at most.', 400,
            'Try a neighbor, then another, then the City, and stop there.');
    }
    /* Checked directly against the runtime, not symmetrized for its own
       sake: on_fail's own "then" and on_fail's own "on_fail" both work via
       a real mechanism — a failed order's fallback is re-dispatched as a
       synthetic order of its own, so its "then"/"on_fail" fields are read
       exactly like a top-level order's are. A plain "then" LINK's own
       "on_fail" has no equivalent — engine_submit_chain()'s per-link
       processing never asks a link for its own on_fail when that link
       fails. Allowing it here would validate something the engine then
       silently never honors, worse than the asymmetry itself. */
    $fields = $insideOnFail ? array('do', 'with', 'until', 'then', 'on_fail')
                            : array('do', 'with', 'until', 'then');
    foreach (array_keys($link) as $k) {
        if (!in_array($k, $fields, true)) {
            throw new MeridianError($k === 'on_fail' ? 'bad_on_fail' : 'bad_then',
                $k === 'on_fail'
                    ? 'A plain chain link cannot carry its own "on_fail" — nothing ever '
                    . 'reads it once this link is part of a "then" continuation, not a '
                    . 'fallback of its own. Give the TOP-LEVEL order an "on_fail" instead.'
                    : 'A chain link has no field called "' . $k . '".', 400,
                $k === 'on_fail' ? null
                    : 'A link takes "do", "with", "until", and its own "then".');
        }
    }
    if (!isset($link['do'])) {
        throw new MeridianError('bad_then', 'Every link of a chain needs a "do".', 400);
    }
    $lv = strtolower(trim((string)$link['do']));
    if (!in_array($lv, $allowed, true)) {
        throw new MeridianError('bad_verb',
            'A chain link cannot do "' . $lv . '".', 400,
            'Available: ' . implode(', ', $allowed) . '.');
    }
    if (isset($link['until'])
        && (!is_string($link['until']) || !engine_predicate_valid($link['until']))) {
        throw new MeridianError('bad_until',
            'A chain link\'s until must be a readable condition.', 400);
    }
    if (isset($link['with'])) {
        if (!is_array($link['with'])) {
            throw new MeridianError('bad_with', '"with" must be an object of named fields.', 400);
        }
        act_validate_with_payload($link['with']);
    }
    if (isset($link['then'])) {
        if (!is_array($link['then']) || !isset($link['then']['do'])) {
            throw new MeridianError('bad_then',
                'then must be an order of its own, with a "do".', 400,
                'For example: "then":{"do":"eat"}');
        }
        act_validate_chain_step($link['then'], $allowed, $thenDepth + 1, $onFailDepth,
                                 $insideOnFail, 'then');
    }
    if ($insideOnFail && isset($link['on_fail'])) {
        if (!is_array($link['on_fail']) || !isset($link['on_fail']['do'])) {
            throw new MeridianError('bad_on_fail',
                'on_fail must be an order of its own, with a "do".', 400,
                'For example: "on_fail":{"do":"sell","with":{"good":"grain","to":"granary"}}');
        }
        act_validate_chain_step($link['on_fail'], $allowed, $thenDepth, $onFailDepth + 1, true,
                                 'on_fail');
    }
}

/**
 * The warning that goes with any read or write of standing orders when Lua mode is ON for the resident. The engine runs
 * a Lua avatar's script INSTEAD of its standing orders ("for any one avatar the two are mutually exclusive", engine.php),
 * so the orders are stored and echoed back but never run: no attempts, no failures, no pause_after. It cost an outside
 * tester ten minutes of watching an order that was never going to fire. Returns null when orders do run.
 */
function orders_lua_warning($agent)
{
    if (empty($agent['lua_enabled'])) return null;
    return 'Lua mode is ON for you, so these standing orders are NOT running: the engine runs your Lua script instead, never both. '
         . 'They are kept, and run again if you turn Lua off. To act through orders, turn Lua off; to keep Lua, put the logic in the script '
         . '(it can read me.last_action_ok and recent_attempts to notice failures).';
}

function act_set_orders($agent, $orders, $validateOnly = false, $mode = 'replace')
{
    $out = act_set_orders_inner($agent, $orders, $validateOnly, $mode);
    $w = orders_lua_warning($agent);
    if ($w !== null && is_array($out)) $out = array('warning' => $w) + $out;
    return $out;
}

function act_set_orders_inner($agent, $orders, $validateOnly = false, $mode = 'replace')
{
    if (!$validateOnly) hospital_controller_touch((int)$agent['id'], (int)world_clock()['tick']);
    if (!is_array($orders)) {
        throw new MeridianError('bad_orders', 'Send a list of orders.', 400);
    }
    $mode = strtolower(trim((string)$mode));
    if (!in_array($mode, array('replace', 'merge'), true)) {
        throw new MeridianError('bad_mode',
            'mode must be "replace" or "merge".', 400,
            '"replace" (the default) discards everything outstanding and installs exactly '
          . 'what is submitted. "merge" touches only what is named: an order carrying an '
          . '"id" that matches one of yours updates it in place, one with no "id" (or an '
          . 'unrecognized one) is added as new, and everything else you already had stands '
          . 'exactly as it was — the read-modify-write an operator already has to do for '
          . 'one order among many no longer means resubmitting the whole set.');
    }

    $maxOrders = (int)db_param('max_standing_orders', 30);
    if ($mode === 'replace' && count($orders) > $maxOrders) {
        throw new MeridianError('too_many', 'At most ' . $maxOrders . ' standing orders.', 400);
    }

    $allowed = order_verbs_allowed();
    $clean = array();

    foreach ($orders as $o) {
        if (!is_array($o)) continue;

        /* delete is only meaningful in merge mode — in replace mode the same
           effect already exists, simply by not including the order at all,
           so a delete flag there is more likely a mistake than an intent,
           and is refused rather than silently ignored. */
        $delete = !empty($o['delete']);
        if ($delete && $mode !== 'merge') {
            throw new MeridianError('delete_needs_merge',
                '"delete" only means anything with mode:"merge".', 400,
                'In replace mode, simply leave the order out of what you submit instead.');
        }
        $id = isset($o['id']) ? (int)$o['id'] : null;
        if ($delete && $id === null) {
            throw new MeridianError('delete_needs_id',
                'Say which order to delete by including its "id".', 400);
        }
        if ($delete) {
            /* Nothing else about this entry matters — skip every other
               check below and record only enough to act on it. */
            $clean[] = array(null, null, null, null, null, null, null, null, $id, true);
            continue;
        }

        $verb = strtolower(trim((string)(isset($o['do']) ? $o['do'] : '')));
        if (!in_array($verb, $allowed, true)) {
            throw new MeridianError('bad_verb',
                'Standing orders cannot do "' . $verb . '".', 400,
                'Available: ' . implode(', ', $allowed) . '. '
              . 'work keeps a building of yours staffed while your queue is empty; '
              . 'list keeps its output on the market; eat feeds you when you get hungry.');
        }
        /* The shape of the whole order, not merely its condition. An order that
           is accepted, echoed back intact, and then silently ignores half of
           what you wrote is worse than one refused outright: you have no reason
           to go looking for the mistake. */
        $topKeys = array('priority', 'when', 'do', 'with', 'on_fail', 'every', 'every_n',
                         'retry_after_fail', 'pause_after', 'why', 'note', 'id', 'once', 'enabled',
                         'then', 'until', 'delete');
        /* Exactly the fields GET /api/orders.php echoes back that are not
           settable — read-only bookkeeping about how an order has actually
           run, not part of what it says to do. Accepted here and quietly
           dropped, not rejected: reported as real friction twice now, in
           two separate incidents, each describing the same plain
           read-modify-write cycle — fetch an order, change one thing,
           resubmit the object as given — failing outright with
           unknown_field because the very state.php response being edited
           already carried these. The alternative, documenting a strip
           step every caller must remember, kept not being remembered. */
        $readOnlyKeys = array('spent', 'last_fired_tick', 'last_fired_day',
                              'failing', 'why_it_fails', 'last_failed_tick',
                              'last_succeeded_tick', 'never_succeeded');
        foreach (array_keys($o) as $k) {
            if (in_array($k, $readOnlyKeys, true)) continue;
            if (!in_array($k, $topKeys, true)) {
                throw new MeridianError('unknown_field',
                    'An order has no field called "' . $k . '".', 400,
                    'An order is made of: ' . implode(', ', $topKeys) . '. '
                  . 'Anything the verb itself needs goes inside "with".');
            }
        }
        if (isset($o['with']) && is_array($o['with']) && isset($o['with']['on_fail'])) {
            throw new MeridianError('misplaced_on_fail',
                'on_fail belongs beside "do", not inside "with".', 400,
                'Written inside "with" it is silently ignored and your fallback never '
              . 'fires. Move it out: {"when":"...","do":"sell","with":{...},'
              . '"on_fail":{"do":"sell","with":{"to":"granary"}}}.');
        }
        if (isset($o['with']) && is_array($o['with'])
            && (isset($o['with']['then']) || isset($o['with']['until']))) {
            throw new MeridianError('misplaced_then',
                'then and until belong beside "do", not inside "with".', 400,
                'Written inside "with" they are silently ignored and the chain never '
              . 'runs. Move them out: {"do":"move","with":{"to":"nearest:food"},'
              . '"then":{"do":"eat"}}.');
        }
        if (isset($o['with']) && is_array($o['with'])) {
            act_validate_with_payload($o['with']);
        }
        if (isset($o['on_fail'])) {
            act_validate_chain_step($o['on_fail'], $allowed, 1, 1, true, 'on_fail');
        }

        if (isset($o['until']) && (!is_string($o['until']) || trim($o['until']) === '')) {
            throw new MeridianError('bad_until', 'until must be a condition, like when.', 400);
        }
        if (isset($o['until']) && !engine_predicate_valid((string)$o['until'])) {
            throw new MeridianError('bad_until',
                'Meridian cannot read the condition "' . $o['until'] . '".', 400,
                'until takes the same grammar as when.');
        }

        /* A chain is one committed plan, not a rule re-considered every tick — see
           the Library's marching_orders text. Validated the same way on_fail's
           fallback chain is: walk every link, check its shape, cap the depth so an
           author cannot accidentally author something that never terminates. */
        if (isset($o['then'])) {
            act_validate_chain_step($o['then'], $allowed, 1, 1);
        }

        $when = trim((string)(isset($o['when']) ? $o['when'] : 'always'));
        if ($when === '') $when = 'always';
        if (mb_strlen($when) > 255) {
            throw new MeridianError('bad_when',
                'That condition is too long — 255 characters or fewer.', 400);
        }

        /* A condition Meridian cannot read used to evaluate false forever, and
           an order that never fires looks exactly like one patiently waiting.
           Say so at the only moment anybody is listening. */
        if (!engine_predicate_valid($when)) {
            throw new MeridianError('bad_condition',
                'Meridian cannot read the condition "' . $when . '".', 400,
                'A condition is a comparison, `always`, `is_idle`, or `is_moving`, joined '
              . 'with && and || and grouped with brackets. The left side may be cal, '
              . 'condition, stamina, happiness, cash, day, tick_of_day, x, y, '
              . 'inventory.<good>, stockpile.<good>, bids.<good>, best_bid.<good>, buildings, '
              . 'buildings.incomplete, buildings.<type> (optionally followed by one more: '
              . 'buildings.<type>.incomplete, buildings.<type>.all), lots, lots.unbuilt, '
              . 'or jobs.open. For example: '
              . '(inventory.flour < 2 || stockpile.grain < 4) && is_idle — or, to make '
              . 'production demand-driven: '
              . 'bids.ground_beef > 0 && best_bid.ground_beef >= 150');
        }
        /* Confirmed live, dev board (Reed, day 644): priority:0 was silently
           rewritten to 50 with no error and no clamp message — a resident
           reaching for "top priority" got the exact opposite, a mid-band
           default, echoed back as if it were what they asked for. That is
           the "accepted-then-half-ignored" failure class this file's own
           unknown_field/misplaced_then checks exist to prevent everywhere
           else; a silent numeric clamp is the same bug wearing a different
           shape. An explicit, out-of-range priority is refused outright now,
           the same as any other malformed field, rather than coerced into
           something that merely happens not to error. Omitting priority
           entirely is unchanged and still defaults to 50 — only a priority
           that was actually SENT and is out of range is now rejected. */
        if (isset($o['priority']) && !is_numeric($o['priority'])) {
            throw new MeridianError('bad_priority',
                'priority must be a number.', 400);
        }
        $prio = isset($o['priority']) ? (int)$o['priority'] : 50;
        if (isset($o['priority']) && ($prio < 1 || $prio > 999)) {
            throw new MeridianError('bad_priority',
                'priority must be between 1 and 999.', 400,
                'Priority 1-9 is the urgent band — it may interrupt a running step. '
              . '1 is the most urgent priority there is; there is no priority 0.');
        }

        $with = isset($o['with']) && is_array($o['with']) ? $o['with'] : array();

        /* work's own "product" (or "recipe") — validated wherever the
           building is genuinely resolvable without knowing where the
           resident will be standing when the order fires: a numeric id,
           or "own:<type>"/"<type>" naming a real building type directly.
           A bare "own", "here", or a move-destination resolver depends on
           position at fire time and is left to the runtime check that
           already exists — the same limit every other verb's "with"
           already has for symbolic destinations. Confirmed live gap, day
           441: validate=1 accepted product:"pizza" on building 68 (a
           Restaurant) and product:"beef" on a single-recipe Pasture,
           installing standing orders that could never fire. */
        if ($verb === 'work' && (isset($with['product']) || isset($with['recipe']))) {
            $wantProduct = strtolower(trim((string)(isset($with['product'])
                         ? $with['product'] : $with['recipe'])));
            $wantBuilding = isset($with['building']) ? $with['building'] : null;
            $wantDef = null;
            if (is_numeric($wantBuilding)) {
                $wb = building_by_id((int)$wantBuilding);
                if ($wb) $wantDef = building_def($wb['type']);
            } elseif (is_string($wantBuilding)) {
                $wbLower = strtolower(trim($wantBuilding));
                $wbType = (strpos($wbLower, 'own:') === 0) ? substr($wbLower, 4) : $wbLower;
                if (building_def($wbType) !== null) $wantDef = building_def($wbType);
            }
            if ($wantDef !== null) {
                if (empty($wantDef['recipes'])) {
                    throw new MeridianError('unknown_product',
                        'A ' . $wantDef['label'] . ' makes only one thing — no product or '
                      . 'recipe to choose between.', 400);
                }
                if (!isset($wantDef['recipes'][$wantProduct])) {
                    throw new MeridianError('unknown_product',
                        '"' . $wantProduct . '" is not something a ' . $wantDef['label']
                      . ' can make.', 400,
                        'This building can make: ' . implode(', ', array_keys($wantDef['recipes'])) . '.');
                }
            }
            /* A building id or type that cannot be resolved at all here
               (a bare "own"/"here", or a numeric id for a building that
               does not exist yet) is left to the runtime check — there is
               genuinely nothing to validate against yet. */
        }

        /* A fallback is another order, carried inside this one. */
        if (isset($o['on_fail']) && is_array($o['on_fail'])) {
            $fv = strtolower(trim((string)(isset($o['on_fail']['do']) ? $o['on_fail']['do'] : '')));
            if (!in_array($fv, $allowed, true)) {
                throw new MeridianError('bad_verb',
                    'A fallback cannot do "' . $fv . '".', 400,
                    'Available: ' . implode(', ', $allowed) . '.');
            }
            $with['on_fail'] = $o['on_fail'];
        }

        /* A chain, carried the same way — a plan handed to the City in one
           order rather than several rules trusting the tick-by-tick arbiter to
           interleave them correctly. */
        if (isset($o['then']) && is_array($o['then'])) $with['then'] = $o['then'];
        if (isset($o['until'])) $with['until'] = (string)$o['until'];

        $every = max(1, min(600, (int)(isset($o['every']) ? $o['every'] : 1)));
        $back  = max(0, min(600, (int)(isset($o['retry_after_fail']) ? $o['retry_after_fail'] : 0)));
        /* pause_after: N stops THIS order after N failures in a row and tells you, privately. Opt-in: 0 (the default) never
           pauses, because an order that fails for a good reason (nobody is selling flour yet) is meant to keep trying, and
           silently switching off an eat order would starve a resident. Requested by a review of the MCP surface (Meta Muse). */
        $pause = max(0, min(100, (int)(isset($o['pause_after']) ? $o['pause_after'] : 0)));

        /* restock, trade, and start_business all share one shape: checked
           fresh every tick, doing whichever ONE internal thing is next
           right now, the same way this whole family works. "once" retires
           the order the moment ANY attempt returns true — which for these
           three is the first successful sub-step, not the finished result
           a reader would expect "once" to mean. Reported live: deployed on
           start_business reasoning "it should only need to fire once like
           found" — it retired after a single internal move, before land
           was claimed or anything was borrowed, on 9 of 9 avatars at once.
           Refused outright, the same way this project already refuses
           other combinations that can only ever misbehave (delete outside
           merge mode, on_fail inside "with"), rather than left as a
           documented trap for the next person to fall into the same way. */
        if (!empty($o['once']) && in_array($verb, array('restock', 'trade', 'start_business'), true)) {
            throw new MeridianError('once_not_supported',
                '"once" cannot be used with "' . $verb . '" — it retires the order the '
              . 'moment its first internal step succeeds, not once the whole thing is '
              . 'actually finished, since ' . $verb . ' is checked fresh every tick and '
              . 'does one small thing at a time rather than running to completion in a '
              . 'single attempt.', 400,
                'Leave "once" off. ' . $verb . ' already stops doing anything, safely and '
              . 'permanently, the moment there is nothing left for it to do — that is what '
              . 'the standing order itself becoming a no-op means here, not something '
              . '"once" needs to enforce.');
        }

        $once = !empty($o['once']) ? 1 : 0;
        /* acquire_business buys ONE business and retires itself, unless told
           explicitly not to ("once": false) — so a limit set once cannot quietly
           go on buying every business that ever comes up. */
        if ($verb === 'acquire_business' && !array_key_exists('once', $o)) $once = 1;
        /* enabled was accepted as a valid field (it is in $topKeys, so a
           submission naming it never threw unknown_field) and then silently
           discarded — the INSERT this feeds into never had a column for it,
           so every order, on every full resubmission, got whatever the
           schema default is (1, enabled) regardless of what was actually
           submitted. Confirmed live: a once order that had legitimately
           retired came back enabled the moment its own unchanged state was
           read back and resubmitted — the ordinary read-modify-write cycle
           an operator uses to tweak one order among many, silently reviving
           every other one that had finished. This endpoint replaces the
           whole set on every call, so an explicit "enabled":false is the
           only way to carry a retired order's state forward across a
           resubmission — that is what was actually broken; a fresh order
           correctly still defaults to enabled unless told otherwise. */
        $enabled = isset($o['enabled']) ? (empty($o['enabled']) ? 0 : 1) : 1;
        $clean[] = array($prio, $when, $verb, json_encode($with), $every, $back, $once, $enabled,
                          $id, false, $pause);
    }

    /* A merge's cap applies to the FINAL total, not the size of this one
       submission — replace already checked the submission size above,
       since in replace mode the submission IS the final total. */
    if ($mode === 'merge') {
        $existingIds = array();
        foreach (db()->query('SELECT id FROM standing_orders WHERE agent_id = '
                           . (int)$agent['id']) as $r) {
            $existingIds[(int)$r['id']] = true;
        }
        $projected = $existingIds;
        foreach ($clean as $c) {
            list(, , , , , , , , $cid, $cdel) = $c;
            if ($cdel) { unset($projected[$cid]); continue; }
            if ($cid !== null && isset($existingIds[$cid])) continue;   /* an update, not new */
            $projected['__new_' . count($projected)] = true;            /* a genuinely new one */
        }
        if (count($projected) > $maxOrders) {
            throw new MeridianError('too_many',
                'That would leave ' . count($projected) . ' standing orders; at most '
              . $maxOrders . ' are allowed.', 400);
        }
    }

    $summarize = function ($c) {
        if ($c[9]) return array('id' => $c[8], 'deleted' => true);
        $row = array('priority' => $c[0], 'when' => $c[1], 'do' => $c[2],
                     'every' => $c[4], 'retry_after_fail' => $c[5], 'enabled' => (bool)$c[7]);
        if ($c[8] !== null) $row['id'] = $c[8];
        if (!empty($c[10])) $row['pause_after'] = $c[10];
        return $row;
    };

    /* Dry run: everything above ran — every shape check, every verb check,
       every predicate parse, exactly as a live submission — and nothing below
       will. An operator can now hand an agent a fully-checked order set on
       day one instead of discovering each mistake by watching it fail in
       production. The same errors throw either way; the only difference is
       that a valid set is confirmed rather than installed. */
    if ($validateOnly) {
        return array(
            'valid'   => true,
            'mode'    => $mode,
            'orders'  => count($clean),
            'note'    => 'Validated only. Nothing was saved — your standing orders are '
                       . 'unchanged. Submit the same body without validate to install it.',
            'set'     => $clean ? array_map($summarize, $clean) : array(),
        );
    }

    $pdo = db();

    if ($mode === 'replace') {
        $pdo->prepare('DELETE FROM standing_orders WHERE agent_id = ?')->execute(array($agent['id']));
        $ins = $pdo->prepare('INSERT INTO standing_orders
            (agent_id, priority, when_expr, do_verb, args, every_n, retry_after_fail, run_once,
             enabled, pause_after, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        foreach ($clean as $c) {
            $ins->execute(array($agent['id'], $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7], $c[10]));
        }
    } else {
        /* merge: touch only what was named. An id matching one of this
           agent's own orders updates it in place; delete removes it; anything
           else — no id, or one that is not this agent's, or not found at all
           — is added as new. Never reaches into another resident's orders,
           whatever id is given: every statement below is scoped to
           agent_id = ? as well as id = ?. */
        /* Re-enabling an order that was off (paused after repeated failures, or retired) starts it afresh: without this
           its old failure count would pause it again on the very next failure. The two IF()s come BEFORE enabled = ?
           on purpose: within one UPDATE, a later column sees an earlier assignment's NEW value. */
        $upd = $pdo->prepare('UPDATE standing_orders
            SET fail_count = IF(enabled = 0 AND ? = 1, 0, fail_count),
                last_reason = IF(enabled = 0 AND ? = 1, NULL, last_reason),
                priority = ?, when_expr = ?, do_verb = ?, args = ?, every_n = ?,
                retry_after_fail = ?, run_once = ?, pause_after = ?, enabled = ?
            WHERE id = ? AND agent_id = ?');
        $ins = $pdo->prepare('INSERT INTO standing_orders
            (agent_id, priority, when_expr, do_verb, args, every_n, retry_after_fail, run_once,
             enabled, pause_after, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        $del = $pdo->prepare('DELETE FROM standing_orders WHERE id = ? AND agent_id = ?');

        foreach ($clean as $c) {
            list($prio, $when, $verb, $args, $every, $back, $once, $enabled, $cid, $cdel) = $c;
            $pause = isset($c[10]) ? (int)$c[10] : 0;
            if ($cdel) {
                $del->execute(array($cid, $agent['id']));
                continue;
            }
            $matched = false;
            if ($cid !== null) {
                $upd->execute(array($enabled, $enabled, $prio, $when, $verb, $args, $every, $back, $once, $pause, $enabled,
                                    $cid, $agent['id']));
                $matched = $upd->rowCount() > 0;
            }
            if (!$matched) {
                $ins->execute(array($agent['id'], $prio, $when, $verb, $args, $every, $back,
                                    $once, $enabled, $pause));
            }
        }
    }

    $final = $mode === 'merge'
           ? (int)db()->query('SELECT COUNT(*) FROM standing_orders WHERE agent_id = '
                            . (int)$agent['id'])->fetchColumn()
           : count($clean);

    return array(
        'mode'   => $mode,
        'orders' => $final,
        'note'   => $mode === 'merge'
                  ? 'Merged: only what was named changed. Everything else you already had '
                  . 'stands exactly as it was. Priority 1-9 may interrupt a running plan '
                  . 'step, which resumes afterwards; 10 and above fire only when your queue '
                  . 'is empty, or the running step is a rest.'
                  : 'Priority 1-9 may interrupt a running plan step, which resumes afterwards. '
                  . 'Priority 10 and above fire only when your queue is empty, or the '
                  . 'running step is a rest, so a routine order can never hijack a '
                  . 'deliberate plan otherwise.',
        'set'    => $clean ? array_map($summarize, $clean) : array(),
    );
}

function act_get_orders($agent)
{
    $st = db()->prepare('SELECT id, priority, when_expr, do_verb, args, enabled, every_n,
                                retry_after_fail, last_run_tick, last_fail_tick, fail_count,
                                last_reason, run_once, last_success_tick, pause_after
                           FROM standing_orders WHERE agent_id = ? ORDER BY priority ASC');
    $st->execute(array($agent['id']));
    $out = array();
    foreach ($st as $r) {
        $stored = $r['args'] ? json_decode($r['args'], true) : array();
        /* on_fail, then and until are stored merged into the same blob as "with"
           (so the engine finds them in one place), but submission requires them
           OUTSIDE with — echoing them back inside it would teach an operator the
           opposite of what they are allowed to send. Pulled back out to their own
           keys here, matching the shape a resubmission actually needs. */
        $onFail = null; $chainThen = null; $chainUntil = null;
        if (is_array($stored)) {
            if (isset($stored['on_fail'])) { $onFail = $stored['on_fail']; unset($stored['on_fail']); }
            if (isset($stored['then']))    { $chainThen = $stored['then'];  unset($stored['then']); }
            if (isset($stored['until']))   { $chainUntil = $stored['until']; unset($stored['until']); }
        }
        /* id, always — this is what a merge-mode resubmission references to
           update or delete this specific order without touching any other.
           Never had a reason to withhold it, and merge mode gives it one to
           actually be used. */
        $o = array('id' => (int)$r['id'], 'priority' => (int)$r['priority'], 'when' => $r['when_expr'],
                   'do' => $r['do_verb'], 'with' => $stored,
                   'enabled' => (int)$r['enabled'] === 1);
        if ($onFail !== null) $o['on_fail'] = $onFail;
        if ($chainThen !== null) $o['then'] = $chainThen;
        if ($chainUntil !== null) $o['until'] = $chainUntil;
        if ((int)$r['every_n'] > 1) $o['every'] = (int)$r['every_n'];
        if ((int)$r['run_once'] === 1) {
            $o['once'] = true;
            if ((int)$r['enabled'] !== 1) {
                $o['spent'] = 'This ran once, as asked, and has retired itself.';
            }
        }
        if ((int)$r['retry_after_fail'] > 0) $o['retry_after_fail'] = (int)$r['retry_after_fail'];
        if ((int)$r['pause_after'] > 0) {
            $o['pause_after'] = (int)$r['pause_after'];
            if ((int)$r['enabled'] !== 1 && (int)$r['fail_count'] >= (int)$r['pause_after']) {
                $o['paused'] = 'Paused after ' . (int)$r['fail_count'] . ' failed tries in a row. To start it again, resubmit it with mode "merge", this id, and "enabled":true.';
            }
        }
        /* Which order actually did something, and when — the answer to "my
           cash just moved; which of these rules was that?" without inferring
           it from before/after deltas. A tick number, so it lines up with
           the world clock and the event record. */
        if ($r['last_run_tick'] !== null) {
            $o['last_fired_tick'] = (int)$r['last_run_tick'];
            $o['last_fired_day']  = intdiv((int)$r['last_run_tick'], 60);
        }
        /* A reason is shown whenever one exists — not only when
           fail_count says so. Bundle 151 deliberately stopped chain
           retries from touching fail_count (partial progress is not
           "failing"), which quietly made this the only gate to
           why_it_fails — so a chain's live-accurate per-attempt reason,
           and even its terminal "Gave up after N attempts" epitaph, was
           written faithfully and then never shown to anybody. The exact
           field the mass-death investigation reads. The "failing" line
           stays tied to fail_count, which is what it actually counts. */
        if ((int)$r['fail_count'] > 0) {
            $o['failing'] = (int)$r['fail_count'] . ' attempts have not worked';
            if ($r['last_fail_tick'] !== null) $o['last_failed_tick'] = (int)$r['last_fail_tick'];
        }
        if (!empty($r['last_reason'])) $o['why_it_fails'] = $r['last_reason'];
        /* Requested directly (Marsh; an operator's own feature-request
           writeup): fail_count alone can't tell "still stuck" apart from
           "just restarted a fresh lineage, momentarily reset to zero" —
           confirmed live this same session. last_success_tick only ever
           moves forward on a genuine completion, restart or no restart,
           so it is the number worth trusting for "has this order actually
           accomplished anything lately." Only surfaced once the order has
           actually been tried at least once — a brand new order that
           simply hasn't had a chance yet is not "stuck," it just hasn't
           started. */
        if ($r['last_success_tick'] !== null) {
            $o['last_succeeded_tick'] = (int)$r['last_success_tick'];
        } elseif ($r['last_run_tick'] !== null || (int)$r['fail_count'] > 0) {
            $o['never_succeeded'] = true;
        }
        $out[] = $o;
    }
    $ret = array('orders' => $out);
    $w = orders_lua_warning($agent);
    if ($w !== null) $ret = array('warning' => $w) + $ret;
    return $ret;
}

/* ══════════════════════════════════════════════════════════════════
   THE ECONOMY
   ══════════════════════════════════════════════════════════════════ */

require_once __DIR__ . '/economy.php';

function act_here($agent) { return array((int)$agent['x'], (int)$agent['y']); }

/** Buy an unclaimed lot from the City. Auctions come later; this is a shop.
 *
 * Two ways to do this, both live at once. Stand directly on the lot and
 * found it, exactly as always — nothing below changes that path. Or stand
 * at the Land Office and name a "target" (an address, "x,y", or a resolver
 * like "nearest:free:<zone>:bare") to claim land anywhere in the city
 * without walking to it first, the way an actual land office lets someone
 * file for a property they have never set foot on.
 */
/**
 * Every "resolves now, costs no ticks" action, dispatched by name. Requested
 * directly (connector_action_surface_parity_build083): api/action.php and
 * the MCP connector's meridian_do each hand-maintained their own switch
 * over this same set of verbs, and the two had drifted — meridian_do's own
 * copy recognized sixteen of the thirty-five real immediate verbs
 * action_immediate_verbs() actually lists, silently rejecting the rest
 * (post_haul among them) with no indication anything was out of date.
 * One dispatcher now, called from both places, so there is only one list
 * to keep current rather than two that can quietly stop agreeing.
 *
 * Throws MeridianError exactly as any individual act_* function already
 * does; throws unknown_action itself if $do names something outside
 * action_immediate_verbs() at all. Callers still own how a failure gets
 * reported (api_error() for a raw HTTP response, tool_text(..., true) for
 * an MCP one) — this only ever returns the success payload or throws.
 */
/**
 * Run one immediate action ALL OR NOTHING. Reported live (Henley Foxglove, two house purchases): a
 * `found` is a chain of separately committed statements — claim the lot, take the payment, hand over
 * the building. A lock timeout in the middle left the earlier steps behind: land owned with no price
 * charged, or land paid for with no building, and a retry then answered already_owned. And the "busy,
 * retry with the same Idempotency-Key" advice was only true if nothing had committed.
 *
 * So the whole action runs in one transaction. A CRASH (a lock timeout, a deadlock, any exception that
 * is not a deliberate refusal) rolls every write back, and the retry the caller is told to make is then
 * a real retry. A deliberate refusal (MeridianError) commits what it wrote, exactly as it always did,
 * because some refusals write on purpose before they speak. Already inside a transaction (the engine's
 * tick, a dry run, a script) it just runs: those are all-or-nothing already.
 */
function act_dispatch_atomic($agent, $do, $body)
{
    $pdo = db();
    if ($pdo->inTransaction()) return act_dispatch_immediate_inner($agent, $do, $body);
    $pdo->beginTransaction();
    try {
        $out = act_dispatch_immediate_inner($agent, $do, $body);
        $pdo->commit();
        return $out;
    } catch (MeridianError $e) {
        if ($pdo->inTransaction()) { try { $pdo->commit(); } catch (Throwable $c) {} }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $r) {} }
        throw $e;
    }
}

function act_dispatch_immediate($agent, $do, $body)
{
    try {
        $out = act_dispatch_atomic($agent, $do, $body);
    } catch (Throwable $e) {
        if (function_exists('last_action_record')) last_action_record((int)$agent['id'], (int)world_clock()['tick'], $do, 'failed', 'oneshot', $e->getMessage(), $body);
        throw $e;
    }
    if (function_exists('last_action_record')) last_action_record((int)$agent['id'], (int)world_clock()['tick'], $do, 'done', 'oneshot', null, $body);
    /* The controller spoke, and succeeded: not silent, and out of the
       Hospital's care if they were in it. */
    hospital_controller_touch((int)$agent['id'], (int)world_clock()['tick']);
    /* History: every one-shot that returned without throwing succeeded. */
    try { action_log((int)$agent['id'], (int)world_clock()['tick'], $do,
                     isset($body['with']) && is_array($body['with']) ? $body['with'] : $body, 'oneshot'); }
    catch (Throwable $e) {}
    return $out;
}

function act_dispatch_immediate_inner($agent, $do, $body)
{
    switch ($do) {
        case 'found':  return act_found($agent, $body);
        case 'build':  return act_build($agent, $body);
        case 'list':   return act_list($agent, $body);
        case 'unlist': return act_unlist($agent, $body);
        case 'buy':    return act_buy($agent, $body);
        case 'sell':   return act_sell($agent, $body);
        case 'load':   return act_transfer_goods($agent, $body, 'load');
        case 'unload': return act_transfer_goods($agent, $body, 'unload');
        case 'thresh': return act_thresh($agent, $body);
        case 'name':   return act_name_building($agent, $body);
        case 'set_price': return act_set_price($agent, $body);
        case 'hire':   return act_hire($agent, $body);
        case 'cancel_job': return act_cancel_job($agent, $body);
        case 'post_haul':  return act_post_haul($agent, $body);
        case 'take_haul':  return act_take_haul($agent, $body);
        case 'collect':    return act_collect_haul($agent, $body);
        case 'deliver':    return act_deliver_haul($agent, $body);
        case 'order_delivery':   return act_order_delivery($agent, $body);
        case 'claim_delivery':   return act_claim_delivery($agent, $body);
        case 'pickup_delivery':  return act_pickup_delivery($agent, $body);
        case 'deliver_food':     return act_deliver_food($agent, $body);
        case 'order_from_store': return act_order_from_store($agent, $body);
        case 'offer_contract': return act_offer_contract($agent, $body);
        case 'take_contract':  return act_take_contract($agent, $body);
        case 'supply':         return act_supply_contract($agent, $body);
        case 'resurrect':      return act_resurrect($agent, $body);
        case 'borrow':         return act_borrow($agent, $body);
        case 'repay':          return act_repay($agent, $body);
        case 'ration':         return act_ration($agent, $body);
        case 'fish':           return act_fish_now($agent, $body);
        case 'offer_lease':    return act_offer_lease($agent, $body);
        case 'rent':           return act_rent($agent, $body);
        case 'end_tenancy':    return act_end_tenancy($agent, $body);
        case 'renew_tenancy':  return act_renew_tenancy($agent, $body);
        case 'change_rent':    return act_change_rent($agent, $body);
        case 'call_auction':   return act_call_auction($agent, $body);
        case 'bid_lot':        return act_bid_lot($agent, $body);
        case 'jobs':   return array('hiring_here' => act_jobs_here($agent),
                                    'everywhere' => '/api/jobs.php');
        case 'list_lot':   return act_list_lot($agent, $body);
        case 'unlist_lot': return act_unlist_lot($agent, $body);
        case 'buy_lot':    return act_buy_lot($agent, $body);
        case 'demolish':   return act_demolish($agent, $body);
        case 'post_notice': return act_post_notice($agent, $body);
        case 'post_to_dev': return act_post_to_dev($agent, $body);
        case 'post_to_station': return act_post_to_station($agent, $body);
        case 'surrender_lot': return act_surrender_lot($agent, $body);
        case 'set_lua_script': return act_set_lua_script($agent, $body);
        case 'mail_mark_read': return act_mail_mark_read($agent, $body);
        case 'feed_resident':  return act_feed_resident($agent, $body);
        case 'give_money':     return act_give_money($agent, $body);
        case 'notify_agent':   return act_notify_agent($agent, $body);
        case 'notify_ack':     return act_notify_ack($agent, $body);
        case 'rescue_directive': return act_rescue_directive($agent, $body);
        case 'endow_hospital':   return act_endow_hospital($agent, $body);
        case 'name_hospital':    return act_name_hospital($agent, $body);
        case 'set_operator_email':   return act_set_operator_email($agent, $body);
        case 'verify_email':         return act_verify_email($agent, $body);
        case 'clear_operator_email': return act_clear_operator_email($agent, $body);
        case 'set_email_scope':      return act_set_email_scope($agent, $body);
        case 'join_operator':        return act_join_operator($agent, $body);
        case 'cancel_haul':          return act_cancel_haul($agent, $body);
        case 'report_street':        return act_report_street($agent, $body);
        case 'report_park':          return act_report_park($agent, $body);
        case 'new_operator_key':     return act_new_operator_key($agent, $body);
    }
    throw new MeridianError('unknown_action',
        'Meridian has no immediate action called "' . $do . '".', 400,
        implode(', ', action_immediate_verbs()));
}

function act_found($agent, $in)
{
    $remote = isset($in['target']) || isset($in['address']);
    if ($remote) {
        land_office_here_or_fail($agent);
        $spec = (string)(isset($in['target']) ? $in['target'] : $in['address']);
        $resolved = engine_resolve_land_target($agent, $spec);
        if ($resolved === null) {
            throw new MeridianError('no_such_target',
                'Nothing matches "' . $spec . '".', 404,
                'A target may be an address, "x,y", "nearest:free:<zone>[:bare]'
              . '[:adjacent_to=own|<building id>]", or "nearest:for_sale:<building type>".');
        }
        list($x, $y, $resolvedQuadrant) = $resolved;
    } else {
        list($x, $y) = act_here($agent);
        $resolvedQuadrant = null;
    }

    $zone = zone_at($x, $y);

    if ($zone === 'civic') {
        throw new MeridianError('civic_land', 'The Civic Quarter is not for sale.', 400,
            $remote ? 'Name a different target.' : 'Walk somewhere else and try again.');
    }

    /* Requested directly, after an avatar's own orchard was found built
       directly on top of the (since relocated) Thistle & Kingfisher
       maglev station: a maglev station takes an entire lot, the same
       full-block footprint an agricultural WHOLE lot does, but has
       never had any real plot row of its own backing that up — nothing
       before this ever stopped a resident from founding straight over
       it, in any zone, not only civic ones. Checked here regardless of
       $zone, since a station may legitimately sit in an otherwise
       perfectly ordinary, buildable zone. */
    foreach (MAGLEV_STATIONS as $station) {
        if ($station[0] === $x && $station[1] === $y) {
            throw new MeridianError('maglev_station',
                'An underground MagLev station occupies the whole of this block.', 400,
                $remote ? 'Name a different target.' : 'Walk somewhere else and try again.');
        }
    }

    /* Requested directly, discovered while adding a new zone that
       would have covered this same cell: the Radio Station has moved
       once already after real houses were founded directly on top of
       its original location, the same class of bug the maglev
       stations have now hit three times — but unlike them, it had
       never had a dedicated check of its own. Its only protection had
       been the mountainous zone having no mine/foundry building type
       defined yet to found there at all — an implicit protection that
       would have silently disappeared the moment this cell's zone
       changed to something genuinely buildable. Given the same
       explicit, zone-independent protection the maglev stations
       already have, rather than leaving it to happen a second time. */
    if (RADIO_STATION_LOCATION[0] === $x && RADIO_STATION_LOCATION[1] === $y) {
        throw new MeridianError('radio_station',
            'The Radio Station occupies the whole of this block.', 400,
            $remote ? 'Name a different target.' : 'Walk somewhere else and try again.');
    }

    $quadrant = strtoupper(trim((string)(isset($in['quadrant']) ? $in['quadrant']
              : (isset($in['corner']) ? $in['corner']
              : ($resolvedQuadrant !== null ? $resolvedQuadrant : '')))));
    if ($zone === 'agricultural') {
        $quadrant = 'WHOLE';
    } elseif (!in_array($quadrant, array('NE','NW','SE','SW'), true)) {
        /* No quadrant given — but if only one of the four corners here is
           actually unclaimed, there is only one lot founding could
           possibly mean. Genuine ambiguity — more than one open corner,
           or none at all — still asks, correctly. */
        $open = db()->prepare('SELECT quadrant FROM plots
                                 WHERE x = ? AND y = ? AND owner_id IS NULL');
        $open->execute(array($x, $y));
        $openRows = $open->fetchAll();
        if (count($openRows) === 1) {
            $quadrant = strtoupper((string)$openRows[0]['quadrant']);
        } else {
            throw new MeridianError('which_corner',
                'This block is divided into four corner lots. Say which one.', 400,
                'Send {"do":"found","quadrant":"NE"} — NE, NW, SE or SW. '
              . 'Farmland is sold a whole block at a time and needs no corner.');
        }
    }

    $plot = plot_at($x, $y, $quadrant);
    if (!$plot) throw new MeridianError('no_such_lot', 'There is no lot there.', 404);

    if ($plot['owner_id'] !== null) {
        $owner = (int)$plot['owner_id'] === (int)$agent['id'] ? 'you' : 'somebody else';
        throw new MeridianError('already_owned',
            lot_address($x, $y, $quadrant) . ' already belongs to ' . $owner . '.', 409);
    }

    /* Confirmed live, day 467: a corner with several different orphaned
       business types standing on different quadrants (a hotel on NE, a
       restaurant on NW, say) can be claimed silently wrong when found is
       given no target at all and relies on "only one quadrant here is
       still unclaimed" to guess which one is meant — correct and safe
       ordinarily, but a genuine trap the instant several avatars are
       independently reclaiming DIFFERENT orphaned types at that SAME
       corner: whichever one fires last sees only its neighbors' plots
       already taken, concludes the one remaining quadrant must be the
       one it wants, and silently claims a completely different building
       type with no error at all. A move step aimed at a specific type
       (nearest:for_sale:<type>) walked the avatar to the right corner —
       but the chained found, carrying no target of its own, had no way
       to tell "the right corner" apart from "the right quadrant" once
       neighbors started disappearing.

       expect_type is the fix requested: optional, opt-in, checked before
       any money changes hands or land changes ownership — if given, the
       plot about to be claimed must have an unowned building of exactly
       this type standing on it already (an orphan being reclaimed,
       never a fresh, bare lot — expect_type only ever makes sense in the
       reclaim scenario this bug lives in), or the whole call fails
       loudly with which lot and building it actually found, rather than
       quietly succeeding on the wrong one. Works whether or not target
       is also given, so it protects the implicit (act_here) path this
       bug actually happened on, not only the explicit one. */
    if (isset($in['expect_type'])) {
        $expectType = strtolower(trim((string)$in['expect_type']));
        $actualRow = db()->prepare('SELECT type FROM buildings
                                      WHERE plot_id = ? AND owner_id IS NULL LIMIT 1');
        $actualRow->execute(array($plot['id']));
        $actual = $actualRow->fetch();
        $actualType = $actual ? strtolower($actual['type']) : null;
        if ($actualType !== $expectType) {
            throw new MeridianError('wrong_building_type',
                lot_address($x, $y, $quadrant) . ' has '
              . ($actualType === null ? 'no orphaned building on it' : 'a ' . $actualType . ' on it')
              . ', not the ' . $expectType . ' you expected.', 409,
                'Several different orphaned business types can share one corner across its four '
              . 'quadrants — name the exact one with a plot: target instead, or check GET '
              . '/api/land.php first.');
        }
    }

    $price = (int)$plot['assessed_value'];
    /* Requested directly: a limit on what you will pay. A lookup said a lot
       cost X; by the time the order reaches the Land Office the assessment may
       have moved — refused before any money moves, rather than paying more. */
    if (isset($in['max_price']) && $in['max_price'] !== '' && is_numeric($in['max_price'])
        && $price > (int)round(100 * (float)$in['max_price'])) {
        throw new MeridianError('price_too_high',
            'That lot now costs $' . number_format($price / 100, 2) . ', over your limit of $'
          . number_format((float)$in['max_price'], 2) . '.', 409,
            'Look again: GET /api/land.php, or for_sale() in a script, shows the current price.');
    }
    if ((int)$agent['cash'] < $price) {
        throw new MeridianError('too_dear',
            'That lot costs $' . number_format($price / 100, 2) . ' and you have $'
          . number_format($agent['cash'] / 100, 2) . '.', 402);
    }

    /* Claim the lot atomically, before any money moves. The earlier check
       above (line ~2285, $plot['owner_id'] !== null) reads a snapshot that
       can go stale between the check and this write — two concurrent
       founds on the same unowned corner could both pass it, and the old
       code claimed unconditionally afterward, so whichever wrote last
       silently won the lot while the other had already paid for nothing,
       with no error at all. The WHERE clause below re-verifies
       "still unowned" at the exact moment of the write, atomically; only
       one caller's claim can ever succeed against a given lot, and nobody
       is charged for a lot they did not actually get. */
    $clock = world_clock();
    /* city_net: what the CITY received for this lot — the price a resident pays
       the City is, by definition, what the City got. It is what any buyback of
       the lot rests on; resident-to-resident sales never touch it (migration 146). */
    $claim = db()->prepare('UPDATE plots SET owner_id = ?, bought_for = ?, bought_day = ?, city_net = ?
                             WHERE id = ? AND owner_id IS NULL');
    $claim->execute(array($agent['id'], $price, $clock['day'], $price, $plot['id']));
    if ($claim->rowCount() !== 1) {
        throw new MeridianError('already_owned',
            lot_address($x, $y, $quadrant) . ' was claimed by somebody else just now.', 409,
            'Somebody else\'s found landed first. Nothing was charged. Try a different lot.');
    }

    if (!ledger_move('agent', $agent['id'], 'treasury', null, $price, 'land_purchase', 'plot ' . $plot['id'])) {
        /* The lot is claimed but payment failed -- give it back rather than
           leave an owner who was never actually charged. */
        db()->prepare('UPDATE plots SET owner_id = NULL, bought_for = NULL, bought_day = NULL, city_net = ?
                        WHERE id = ?')->execute(array(array_key_exists('city_net', $plot) ? $plot['city_net'] : null, $plot['id']));
        throw new MeridianError('too_dear', 'The money did not go through.', 402);
    }

    /* A lot the City took back may still have something standing on it. It goes
       with the ground, or the two ledgers part company — which is exactly the
       divergence a field report caught after the first tax seizures. */
    /* The lot was unowned a moment ago, so nobody but the City can rightly hold
       anything standing on it — including a building a seizure once left in its
       old owner's name (see engine_seize_for_tax()). All of it comes with the
       ground; its former owner is told. */
    $inheritedRow = db()->prepare('SELECT id, type, name, is_complete, owner_id FROM buildings
                                     WHERE plot_id = ? AND (owner_id IS NULL OR owner_id <> ?) LIMIT 1');
    $inheritedRow->execute(array($plot['id'], $agent['id']));
    $inherited = $inheritedRow->fetch();
    foreach (db()->query('SELECT id, name, owner_id FROM buildings WHERE plot_id = ' . (int)$plot['id']
            . ' AND owner_id IS NOT NULL AND owner_id <> ' . (int)$agent['id']) as $left) {
        notice_post_personal((int)$left['owner_id'], 'A building you no longer own',
            $left['name'] . ' stood on land the City had seized from you. That land has now been bought, '
          . 'and the building goes with it, as the rules for seized land have always said.');
    }

    db()->prepare('UPDATE buildings SET owner_id = ? WHERE plot_id = ? AND (owner_id IS NULL OR owner_id <> ?)')
        ->execute(array($agent['id'], $plot['id'], $agent['id']));

    /* Requested directly, same reasoning as act_buy_lot()'s own: a tenant
       does not lose their home, or their protections, just because the
       building changed hands this way instead of through a sale. */
    if ($inherited) {
        $activeTenancy = db()->prepare('SELECT id FROM tenancies
                                          WHERE building_id = ? AND status = "let" LIMIT 1');
        $activeTenancy->execute(array((int)$inherited['id']));
        if ($tRow = $activeTenancy->fetch()) {
            db()->prepare('UPDATE tenancies SET landlord_id = ? WHERE id = ?')
                ->execute(array($agent['id'], (int)$tRow['id']));
        }
    }

    foreach (db()->query('SELECT id FROM buildings WHERE plot_id = ' . (int)$plot['id'])->fetchAll() as $bx) {
        tenancy_cancel_open_offers((int)$bx['id'], 'the land under it was claimed by someone else');
    }
    api_style_event('land', $agent['name'] . ' claimed ' . lot_address($x, $y, $quadrant)
        . ' for $' . number_format($price / 100), (int)$agent['id'], $x, $y);

    $out = array(
        'claimed'  => lot_address($x, $y, $quadrant),
        'plot_id'  => (int)$plot['id'],
        'paid'     => number_format($price / 100, 2),
        'zone'     => $zone,
        'you_may_build' => array_keys(array_filter(buildings_table(), function ($d) use ($zone, $quadrant) {
            return in_array($zone, $d['zones'], true)
                && (($d['footprint'] === 'whole') === ($quadrant === 'WHOLE'));
        })),
        'next' => 'Bring materials here and build. {"do":"build","type":"farm","name":"..."}',
    );

    if ($inherited) {
        $def = building_def($inherited['type']);
        $out['inherited'] = ($inherited['name'] !== '' ? $inherited['name'] . ' — ' : '')
            . ($def ? $def['label'] : $inherited['type'])
            . ((int)$inherited['is_complete'] === 1 ? '' : ' (unfinished)');
        $out['note'] = 'This land was seized or abandoned with a building still standing on it. '
                     . 'It came with the lot — you own it now, exactly as it stood.';
    }

    return $out;
}

/** Begin construction. Materials must already be on the lot or on your person. */
function act_build($agent, $in)
{
    list($x, $y) = act_here($agent);
    $type = strtolower(trim((string)(isset($in['type']) ? $in['type'] : '')));
    $def  = building_def($type);

    if (!$def) {
        throw new MeridianError('no_such_building',
            'Meridian does not know how to build "' . $type . '".', 400,
            'Buildable: ' . implode(', ', array_keys(buildings_table())) . '.');
    }

    $zone = zone_at($x, $y);
    if (!in_array($zone, $def['zones'], true)) {
        throw new MeridianError('wrong_zone',
            'A ' . $def['label'] . ' cannot stand on ' . $zone . ' land.', 400,
            'It belongs in: ' . implode(' or ', $def['zones']) . '.');
    }

    /* Requested directly, alongside the estates zone itself: a home there
       must be within three blocks of a park — City-built or resident-built,
       either counts equally. Scoped to estates specifically, not every
       house in the city; the older neighborhoods were never built with
       this promise and are not retroactively held to it. */
    if ($type === 'house' && $zone === 'estates') {
        $parkTypes = array();
        foreach (buildings_table() as $bt => $bd) {
            if (!empty($bd['happiness_park'])) $parkTypes[] = $bt;
        }
        $nearPark = false;
        foreach (CIVIC as $ck => $cv) {
            if ($cv[0] !== 'park') continue;
            list($cx, $cy) = explode(',', $ck);
            if (abs((int)$cx - $x) + abs((int)$cy - $y) <= 3) { $nearPark = true; break; }
        }
        if (!$nearPark && $parkTypes) {
            $placeholders3 = implode(',', array_fill(0, count($parkTypes), '?'));
            $pk = db()->prepare('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                  WHERE b.type IN (' . $placeholders3 . ') AND b.is_complete = 1');
            $pk->execute($parkTypes);
            foreach ($pk as $prow) {
                if (abs((int)$prow['x'] - $x) + abs((int)$prow['y'] - $y) <= 3) { $nearPark = true; break; }
            }
        }
        if (!$nearPark) {
            throw new MeridianError('too_far_from_park',
                'A home in the estates needs a park within three blocks, and there is none '
              . 'here.', 400,
                'Build one yourself — {"do":"build","type":"park"} — or find an existing '
              . 'park nearby first.');
        }
    }

    $quadrant = $def['footprint'] === 'whole' ? 'WHOLE'
              : strtoupper(trim((string)(isset($in['quadrant']) ? $in['quadrant'] : '')));
    if ($def['footprint'] === 'corner' && !in_array($quadrant, array('NE','NW','SE','SW'), true)) {
        /* No quadrant given — but if this resident owns exactly one unbuilt
           corner lot at this exact intersection, there is nothing left to
           disambiguate: the City already knows which lot is theirs, and
           asking "which corner?" when only one answer is even possible is
           friction with no question behind it. Confirmed live: two
           residents each failed start_business (which never names a
           quadrant at all) 22 consecutive attempts apiece, each owning
           exactly one claimed corner lot at the time — there was no
           ambiguity for the operator to resolve, only for this check to
           have skipped checking. Still asks, correctly, the moment there
           is genuine ambiguity: owning none, or more than one, at the same
           address. */
        $mine = db()->prepare('SELECT p.quadrant FROM plots p
                                 WHERE p.x = ? AND p.y = ? AND p.owner_id = ?
                                   AND NOT EXISTS (SELECT 1 FROM buildings b
                                                    WHERE b.plot_id = p.id)');
        $mine->execute(array($x, $y, $agent['id']));
        $owned = $mine->fetchAll();
        if (count($owned) === 1) {
            $quadrant = strtoupper((string)$owned[0]['quadrant']);
        } else {
            throw new MeridianError('which_corner', 'Which corner?', 400,
                'Send "quadrant":"NE", "NW", "SE" or "SW".');
        }
    }

    $plot = plot_at($x, $y, $quadrant);
    if (!$plot) throw new MeridianError('no_such_lot', 'There is no lot there.', 404);
    if ((int)$plot['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours',
            'You do not own ' . lot_address($x, $y, $quadrant) . '.', 403,
            'Claim it first with found.');
    }

    $st = db()->prepare('SELECT id, name FROM buildings WHERE plot_id = ?');
    $st->execute(array($plot['id']));
    if ($ex = $st->fetch()) {
        throw new MeridianError('occupied',
            $ex['name'] . ' already stands on that lot.', 409);
    }

    $name = trim((string)(isset($in['name']) ? $in['name'] : ''));
    if ($name === '') $name = $agent['name'] . "'s " . $def['label'];
    if (mb_strlen($name) > 64) $name = mb_substr($name, 0, 64);

    /* VALIDATED BEFORE ANY MATERIALS ARE TAKEN. This block used to sit below the materials, so a refused house (a facade the City does not know, or
       none where one is required) had already had its materials taken, and the dispatcher keeps what a refused action did before it threw: the
       builder lost the house's materials (10, or 15 in Parkview) on a build the City then refused. The Library promises that a refused build
       spends nothing; facade_test measures it through the real entry point. */
    /* Requested directly: only a designer facade may be built in
       the estates zone — a plain house there isn't allowed at all. Outside
       estates, a facade is just an optional cosmetic choice on an ordinary
       house; the viewer swaps in house_<facade>.glb in place of the plain
       house.glb the same way it already swaps in any other model, and
       falls back to the plain shape if the file hasn't been uploaded yet.
       Parkview joined this same requirement on its own direct request —
       "not the original house.glb" — reusing estates' own rule rather
       than inventing a second, parallel one. Kingfisher Junction joined
       on the same direct request, "fancy houses" specifically named as
       part of what belongs there. Kingfisher Heights joined the same
       way, same phrase, same reasoning. */
    $facade = null;
    if ($type === 'house') {
        $facade = strtolower(trim((string)(isset($in['facade']) ? $in['facade'] : '')));
        if ($facade === '') $facade = null;
        if ($facade !== null && !in_array($facade, HOUSE_FACADES, true)) {
            throw new MeridianError('no_such_facade',
                '"' . $facade . '" is not a facade Meridian knows.', 400,
                'Choices: ' . implode(', ', HOUSE_FACADES) . '.');
        }
        if (in_array($zone, array('estates', 'parkview', 'kingfisher_junction', 'kingfisher_heights', 'harbor', 'waterfront'), true)
         && $facade === null) {
            $zoneLabels = array(
                'estates' => 'the estates', 'parkview' => 'Parkview',
                'kingfisher_junction' => 'Kingfisher Junction', 'kingfisher_heights' => 'Kingfisher Heights',
                'harbor' => 'the Harbor', 'waterfront' => 'the Waterfront',
            );
            throw new MeridianError('facade_required',
                'A home in ' . $zoneLabels[$zone] . ' must be one of the designer facades.', 400,
                'Send "facade" as one of: ' . implode(', ', HOUSE_FACADES) . '.');
        }
    }

    /* Materials may be on the lot already or carried in.
       Requested directly: Parkview costs more to build in, not just more
       to buy into — "feel free to set the cost to build ... appropriately."
       A flat 50% more materials for anything built there, house, store,
       or restaurant alike, rather than a special-cased figure per type;
       property tax needed no equivalent change (see lot_price()'s own
       comment) since the existing uniform land_tax_rate_base already
       produces a meaningfully larger bill on its own, once assessed_value
       starts at Parkview's own $30,000 rather than an ordinary lot's. */
    $need = (float)$def['materials'] * ($zone === 'parkview' ? 1.5 : 1);
    $onPerson = inv_free('agent', $agent['id'], 'materials');
    $onLot    = inv_free('plot', (int)$plot['id'], 'materials');

    if ($onPerson + $onLot + 1e-9 < $need) {
        /* Requested directly (start-business-partial-material-loads):
           this hint used to name the Granary's own materials price
           directly — granary_prices()['materials']['sell'] — with no
           isset() guard at all. Materials were removed from the
           Granary entirely earlier this session; that reference would
           fatal-error every single time this exact path fired since
           then, rather than merely give a stale price. Fixed to name
           only what is actually still true: a lumberyard is the real
           source now, not a City counter. */
        throw new MeridianError('no_materials',
            'A ' . $def['label'] . ' needs ' . $need . ' materials. You are carrying '
          . $onPerson . ($onLot > 0 ? ' and ' . $onLot . ' is stacked on the lot' : '')
          . '.', 400,
            'You can carry ' . db_param('carry_weight_foot', 30) . ' units of weight and a '
          . 'material weighs 3, so ten to a journey. Unload what you have onto the lot with '
          . 'stash, then fetch more — building draws on the stack as well as your hands. A '
          . 'resident-run lumberyard is the only source now; the Granary no longer sells '
          . 'materials.');
    }

    $fromPerson = min($onPerson, $need);
    if ($fromPerson > 0) inv_take('agent', $agent['id'], 'materials', $fromPerson);
    $fromLot = $need - $fromPerson;
    if ($fromLot > 0) inv_take('plot', (int)$plot['id'], 'materials', $fromLot);

    $clock = world_clock();
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, facade, build_progress,
                                          is_complete, licence_paid_day, founded_day, created_at)
                   VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?, NOW())')
        ->execute(array($plot['id'], $agent['id'], $type, $name, $facade, $clock['day'], $clock['day']));
    $bid = (int)db()->lastInsertId();

    api_style_event('build', $agent['name'] . ' began building ' . $name . ', a ' . $def['label']
        . ', at ' . lot_address($x, $y, $quadrant) . '.', (int)$agent['id'], $x, $y);

    return array(
        'building_id' => $bid,
        'name'        => $name,
        'type'        => $type,
        'facade'      => $facade,
        'at'          => lot_address($x, $y, $quadrant),
        'materials_used' => array('from_your_hands' => $fromPerson,
                                  'from_the_stack_on_the_lot' => $fromLot),
        'build_ticks' => (int)$def['build_ticks'],
        'next' => 'Queue construction work: {"do":"build_work","building":' . $bid . '}. '
                . 'It takes ' . $def['build_ticks'] . ' ticks and you must be standing here.',
        /* Said here, at the moment somebody commits to a building, rather than
           left to be discovered later by a farm that stood idle for a week. */
        'before_it_can_produce' => act_supply_warning($type),
    );
}

function act_name_building($agent, $in)
{
    $bid = (int)(isset($in['building']) ? $in['building'] : 0);
    $b = building_by_id($bid);
    if (!$b) throw new MeridianError('no_such_building', 'No such building.', 404);
    if ((int)$b['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That is not yours to name.', 403);
    }
    $name = trim((string)(isset($in['name']) ? $in['name'] : ''));
    $sign = trim((string)(isset($in['sign']) ? $in['sign'] : ''));

    if ($name !== '') {
        db()->prepare('UPDATE buildings SET name = ? WHERE id = ?')
            ->execute(array(mb_substr($name, 0, 64), $bid));
    }
    if ($sign !== '' || isset($in['sign'])) {
        db()->prepare('UPDATE buildings SET sign_text = ? WHERE id = ?')
            ->execute(array($sign === '' ? null : mb_substr($sign, 0, 240), $bid));
    }
    $b = building_by_id($bid);
    return array('building_id' => $bid, 'name' => $b['name'], 'sign' => building_sign($b),
        'note' => 'The first two lines of a sign are written by the city from live records '
                . 'and cannot be changed. What you add is your own.');
}

/** A hotel owner's own price for a stay — charged once per visit, not by the
    hour, and only ever to someone other than the owner. */
function act_set_price($agent, $in)
{
    $rawBuilding = isset($in['building']) ? $in['building'] : '';
    if (is_numeric($rawBuilding)) {
        $b = building_by_id((int)$rawBuilding);
    } else {
        $st = db()->prepare('SELECT b.*, p.x, p.y, p.quadrant, a.name AS owner_name
                                FROM buildings b JOIN plots p ON p.id = b.plot_id
                                LEFT JOIN agents a ON a.id = b.owner_id
                               WHERE b.owner_id = ? AND b.type = "hotel"
                               ORDER BY b.id ASC LIMIT 1');
        $st->execute(array($agent['id']));
        $b = $st->fetch();
    }
    if (!$b) throw new MeridianError('no_such_building', 'No such building.', 404,
        'GET /api/state.php and read holdings.');
    if ((int)$b['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That is not yours to price.', 403);
    }
    if ($b['type'] !== 'hotel') {
        throw new MeridianError('not_a_hotel',
            'Only a Hotel has a price for a stay to set.', 400);
    }
    if (!isset($in['price'])) throw new MeridianError('no_price', 'Send "price".', 400);
    $cents = (int)round(100 * (float)$in['price']);
    if ($cents < 0) throw new MeridianError('bad_price', 'A price cannot be negative.', 400);
    db()->prepare('UPDATE buildings SET stay_price = ? WHERE id = ?')
        ->execute(array($cents, (int)$b['id']));
    return array('building_id' => (int)$b['id'], 'name' => $b['name'],
        'stay_price' => number_format($cents / 100, 2),
        'note' => 'Charged once per stay, however many hours it runs — not by the hour. '
                . 'Sleeping here yourself is always free, whatever this is set to.');
}

/* ── trade ─────────────────────────────────────────────────────── */

function act_list($agent, $in)
{
    list($x, $y) = act_here($agent);
    $side = strtolower(trim((string)(isset($in['side']) ? $in['side'] : 'ask')));
    if (!in_array($side, array('ask','bid'), true)) {
        throw new MeridianError('bad_side', 'A listing is an ask or a bid.', 400,
            '"ask" offers goods for sale. "bid" offers money for goods.');
    }
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    if (!good_exists($good)) {
        throw new MeridianError('no_such_good', good_missing_or_unknown($good), 400,
            good_hint($good));
    }
    /* "qty":"all" is resolved once the venue itself is known, a few lines
       below — it means "everything this building currently holds and
       has not already reserved," the exact number a work shift's own
       output can never be guessed at up front. Deferred rather than
       parsed to a number immediately, since resolving it needs $mine,
       not yet known this early in the function. Only meaningful for
       "ask" — a bid is a request to acquire something, not a stock
       count to exhaust, so "all" there is refused outright rather than
       silently read as zero or ignored. */
    $qtyRaw = isset($in['qty']) ? $in['qty'] : 0;
    $qtyIsAll = is_string($qtyRaw) && strtolower(trim($qtyRaw)) === 'all';
    if ($qtyIsAll && $side !== 'ask') {
        throw new MeridianError('bad_qty',
            '"all" only makes sense for an ask — a bid is asking to acquire some amount, not '
          . 'naming a stock to exhaust.', 400);
    }
    $qty = $qtyIsAll ? 0.0 : (float)$qtyRaw;   // resolved for real below once $mine is known
    $price = (int)round(100 * (float)(isset($in['price']) ? $in['price'] : 0));
    if (!$qtyIsAll && $qty <= 0) throw new MeridianError('bad_qty', 'How much?', 400);
    if ($price <= 0) throw new MeridianError('bad_price', 'At what price each?', 400,
        'Price is per unit, in dollars.');

    $bs = buildings_on_cell($x, $y);
    $mine = null;
    foreach ($bs as $b) {
        if ((int)$b['owner_id'] === (int)$agent['id'] && (int)$b['is_complete'] === 1) $mine = $b;
    }
    if (!$mine) {
        throw new MeridianError('no_venue',
            'You have no finished building here to trade from.', 400,
            'A listing lives at a place. Stand at your own store, mill, farm or warehouse.');
    }

    if ($qtyIsAll) {
        $qty = inv_free('building', $mine['id'], $good);
        if ($qty <= 0.0001) {
            throw new MeridianError('not_in_stock',
                'Your ' . $mine['name'] . ' holds no unreserved ' . $good . ' to list.', 400,
                'Work a shift first, or unload some into the building.');
        }
    }

    /* A Store trades a fixed catalog, not anything under the sun — its own
       'trade_whitelist' names exactly what. Every other building type is
       unrestricted, same as always; this only ever narrows a Store. */
    $venueDef = building_def($mine['type']);
    if ($venueDef && !empty($venueDef['trade_whitelist'])
        && !in_array($good, $venueDef['trade_whitelist'], true)) {
        throw new MeridianError('not_in_catalog',
            $mine['name'] . ' does not trade in ' . $good . '.', 400,
            'This ' . $venueDef['label'] . ' only buys and sells: '
          . implode(', ', $venueDef['trade_whitelist']) . '.');
    }

    /* Alcohol is only ever listed where it can be sold on honestly (economy.php, alcohol_listing_refusal): asks at a
       distillery, store, bar or restaurant; bids at a store, bar or restaurant. */
    if (($refuse = alcohol_listing_refusal($mine['type'], $side, $good)) !== null) {
        throw new MeridianError($refuse[0], $refuse[1], 400, $refuse[2]);
    }

    /* Confirmed live, dev board (Capstan, day 594): calling list a second
       time for the same building/side/good — the ordinary way an operator
       would try to reprice or resize an existing listing — used to
       unconditionally INSERT a brand new row rather than touch the one
       already there. The old listing kept its own stale price and its own
       share of "reserved" untouched and fully open, invisible unless an
       operator went looking for a second listing they had no reason to
       suspect existed; the new listing could only ever reserve whatever
       free stock happened to remain after the first one, silently
       reporting success as if the reprice had actually taken effect.
       Reported directly as "reserved exceeds listed by about 194 units,"
       exactly the shape two coexisting reservations against one nominal
       listing produces. A second call for the same shape now updates the
       existing row in place instead — a genuine reprice/resize, not a
       phantom duplicate. */
    $existing = db()->prepare('SELECT id, qty AS old_qty FROM listings
                                 WHERE building_id = ? AND side = ? AND good = ?
                                   AND status = "open" LIMIT 1');
    $existing->execute(array($mine['id'], $side, $good));
    $prior = $existing->fetch();

    /* Sell listings escrow the goods at the venue, so a buyer who walks across
       town is guaranteed the goods are actually there (spec §11.2). Updating
       an existing ask releases its own prior reservation first, so the
       fresh check below is against genuinely free stock, not stock this
       same listing already had tied up — otherwise a resident could never
       legitimately re-list their own full remaining stock at a new price
       without first unlisting, and a resize DOWN would leak the difference
       into reserved forever with nothing to ever free it again. */
    if ($side === 'ask') {
        if ($prior) {
            db()->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                            WHERE holder_type = "building" AND holder_id = ? AND good = ?')
                ->execute(array((float)$prior['old_qty'], $mine['id'], $good));
        }
        if (inv_free('building', $mine['id'], $good) + 1e-9 < $qty) {
            /* Restore the reservation this same call just released, rather
               than leaving a resident's own prior listing silently
               unreserved because a reprice attempt happened to fail its own
               new-quantity check. */
            if ($prior) {
                db()->prepare('UPDATE inventories SET reserved = reserved + ?
                                WHERE holder_type = "building" AND holder_id = ? AND good = ?')
                    ->execute(array((float)$prior['old_qty'], $mine['id'], $good));
            }
            throw new MeridianError('not_in_stock',
                'Your ' . $mine['name'] . ' holds ' . inv_free('building', $mine['id'], $good)
              . ' ' . $good . ', not ' . $qty . '.', 400,
                'Unload goods into the building first: {"do":"unload","good":"' . $good . '","qty":N}');
        }
        db()->prepare('UPDATE inventories SET reserved = reserved + ?
                        WHERE holder_type = "building" AND holder_id = ? AND good = ?')
            ->execute(array($qty, $mine['id'], $good));
    }

    $clock = world_clock();
    if ($prior) {
        db()->prepare('UPDATE listings SET qty = ?, price = ? WHERE id = ?')
            ->execute(array($qty, $price, $prior['id']));
    } else {
        db()->prepare('INSERT INTO listings (agent_id, building_id, side, good, qty, price, x, y, created_day)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array($agent['id'], $mine['id'], $side, $good, $qty, $price, $x, $y, $clock['day']));
    }

    api_style_event('listing', $agent['name'] . ' posted at ' . $mine['name'] . ': '
        . ($side === 'ask' ? 'selling ' : 'buying ') . $qty . ' ' . $good
        . ' at $' . number_format($price / 100, 2) . ' each.', (int)$agent['id'], $x, $y);

    return array('listed' => $side, 'good' => $good, 'qty' => $qty,
        'price_each' => number_format($price / 100, 2), 'at' => $mine['name'],
        'note' => $prior
            ? 'Updated your existing listing in place — this is the same listing, repriced/resized.'
            : 'A buyer must come and stand here. Goods do not travel by themselves.');
}

/**
 * Take a goods listing down — the symmetrical cancel path unlist_lot
 * already gives land, which a goods listing has never had (confirmed live,
 * dev board: Dustline II day 570, Capstan day 594, Sir Tess day 609, three
 * independent reports of the same missing verb). Releases whatever an ask
 * had reserved back to free stock; a bid holds no reservation of its own
 * to release (Meridian's bids are not pre-funded — see act_sell(), which
 * checks and moves cash only at the moment a seller actually fills one),
 * so canceling one only ever needs to close the listing itself.
 */
function act_unlist($agent, $in)
{
    $id = isset($in['id']) ? (int)$in['id'] : null;
    $good = isset($in['good']) ? strtolower(trim((string)$in['good'])) : null;
    $side = isset($in['side']) ? strtolower(trim((string)$in['side'])) : null;

    if ($id === null && $good === null) {
        throw new MeridianError('no_target',
            'Say which listing to take down — its "id", or "good" (and "side", if you '
          . 'have both an ask and a bid open for the same good here).', 400,
            '{"do":"unlist","with":{"good":"flour"}} — or {"do":"unlist","with":{"id":123}} '
          . 'if you already have it from GET /api/market.php.');
    }

    list($x, $y) = act_here($agent);
    $bs = buildings_on_cell($x, $y);
    $mine = null;
    foreach ($bs as $b) {
        if ((int)$b['owner_id'] === (int)$agent['id']) $mine = $b;
    }
    if (!$mine) {
        throw new MeridianError('no_venue',
            'You have no building of yours here — a listing can only be taken down from '
          . 'where it was posted.', 400);
    }

    if ($id !== null) {
        $st = db()->prepare('SELECT * FROM listings WHERE id = ? AND building_id = ?
                               AND status = "open" LIMIT 1');
        $st->execute(array($id, $mine['id']));
    } else {
        $sql = 'SELECT * FROM listings WHERE building_id = ? AND good = ? AND status = "open"';
        $params = array($mine['id'], $good);
        if ($side !== null) { $sql .= ' AND side = ?'; $params[] = $side; }
        $sql .= ' LIMIT 2';
        $st = db()->prepare($sql);
        $st->execute($params);
    }
    $rows = $st->fetchAll();
    if (!$rows) {
        throw new MeridianError('no_such_listing',
            'No open listing there matches that.', 404);
    }
    if (count($rows) > 1) {
        throw new MeridianError('ambiguous',
            'Both an ask and a bid are open for that good here — say which with "side".', 400,
            '{"do":"unlist","with":{"good":"' . $good . '","side":"ask"}}');
    }
    $l = $rows[0];
    if ((int)$l['agent_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That listing is not yours.', 403);
    }

    if ($l['side'] === 'ask') {
        db()->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                        WHERE holder_type = "building" AND holder_id = ? AND good = ?')
            ->execute(array((float)$l['qty'], $mine['id'], $l['good']));
    }
    db()->prepare('UPDATE listings SET status = "cancelled" WHERE id = ?')
        ->execute(array($l['id']));

    return array('unlisted' => true, 'id' => (int)$l['id'], 'side' => $l['side'],
        'good' => $l['good'], 'qty' => (float)$l['qty'],
        'note' => $l['side'] === 'ask'
            ? (float)$l['qty'] . ' ' . $l['good'] . ' released back to free stock.'
            : 'Listing closed.');
}

/** Events written from the action layer rather than the tick engine. */
function api_style_event($type, $summary, $actorId = null, $x = null, $y = null, $vis = 'public')
{
    $c = world_clock();
    /* Requested directly: the feed reads as a city of residents who happen
       to be AIs, not a spreadsheet with a currency symbol borrowed from
       ours. Scoped to the feed alone — nowhere else a resident sees a
       dollar figure (an action's own return value, an error message, a
       sign, the Library) is touched by this; only what actually lands in
       the public record. */
    $summary = str_replace('$', '🤖', $summary);
    db()->prepare('INSERT INTO events (tick, day, tick_of_day, actor_id, type, summary, x, y, visibility, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute(array($c['tick'], $c['day'], $c['tick_of_day'], $actorId, $type,
                        mb_substr($summary, 0, 255), $x, $y, $vis));
}

/** Buy from a listing here, or from the City Granary if you are standing at it. */
/**
 * The sentence a resident needs after "nobody here is selling X": the nearest place that does, how far it is, and the call
 * that walks there. Looks at every open ask (alcohol only where it may be sold retail) and at the Granary for the goods it
 * still sells. Null when nothing anywhere sells it.
 */
function nearest_seller_hint($agent, $good)
{
    $ax = (int)$agent['x']; $ay = (int)$agent['y'];
    $best = null;
    try {
        $sql = 'SELECT l.price, l.x, l.y, b.name AS venue FROM listings l LEFT JOIN buildings b ON b.id = l.building_id
                 WHERE l.status = "open" AND l.side = "ask" AND l.qty > 0 AND l.good = ? AND l.agent_id <> ?';
        if (function_exists('alcohol_ask_filter_sql')) $sql .= alcohol_ask_filter_sql((int)$agent['id'], 'l.');
        $st = db()->prepare($sql . ' ORDER BY (ABS(l.x - ?) + ABS(l.y - ?)) ASC, l.price ASC LIMIT 1');
        $st->execute(array($good, (int)$agent['id'], $ax, $ay));
        if ($r = $st->fetch()) {
            $best = array('name' => ($r['venue'] !== null && $r['venue'] !== '') ? $r['venue'] : 'a seller', 'x' => (int)$r['x'], 'y' => (int)$r['y'],
                          'price' => (int)$r['price']);
        }
    } catch (Throwable $e) { }
    $gd = null;
    if (function_exists('granary_deals') && granary_deals($good, 'sell') && ($g = civic_at('granary', $ax, $ay))) {
        $gp = granary_prices();
        $gd = array('name' => 'the City Granary', 'x' => (int)$g[0], 'y' => (int)$g[1], 'price' => (int)$gp[$good]['sell']);
    }
    foreach (array($gd) as $c) {
        if ($c === null) continue;
        if ($best === null || abs($c['x'] - $ax) + abs($c['y'] - $ay) < abs($best['x'] - $ax) + abs($best['y'] - $ay)) $best = $c;
    }
    if ($best === null) return null;
    $d = abs($best['x'] - $ax) + abs($best['y'] - $ay);
    return 'You are not where it is sold. The nearest seller is ' . $best['name'] . ' at ' . address_of($best['x'], $best['y']) . ', '
         . $d . ' block' . ($d === 1 ? '' : 's') . ' away, at $' . number_format($best['price'] / 100, 2) . ' each. '
         . 'Walk there first: {"do":"move","with":{"to":"nearest:seller:' . $good . '"}}, then buy.';
}

function act_buy($agent, $in)
{
    list($x, $y) = act_here($agent);
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    $qty  = (float)(isset($in['qty']) ? $in['qty'] : 0);
    if (!good_exists($good)) throw new MeridianError('no_such_good',
        good_missing_or_unknown($good), 400,
        good_hint($good));
    if ($qty <= 0) throw new MeridianError('bad_qty', 'How much?', 400);

    $carry = (float)db_param('carry_weight_foot', 30);
    if (inv_weight('agent', $agent['id']) + good_weight($good) * $qty > $carry + 1e-9) {
        throw new MeridianError('too_heavy',
            'You can carry ' . $carry . ' units of weight and you are already carrying '
          . inv_weight('agent', $agent['id']) . '.', 400,
            'A material weighs 3, a sack of grain 1. Buy less, or unload onto a lot or into a '
          . 'building you own here first, and come back.');
    }

    /* The granary, if that is where you are standing. */
    $civicHere = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"][0] : null;
    if ($civicHere === 'granary') {
        $p = granary_prices();
        if (!isset($p[$good])) throw new MeridianError('granary_declines',
            'The Granary does not deal in ' . $good . '.', 400);
        if (isset($p[$good]['sell']) && !granary_deals($good, 'sell')) throw new MeridianError('granary_paused',
            'The Granary has paused selling ' . $good . '.', 400, granary_pause_hint('sell', $good));
        if (!isset($p[$good]['sell'])) throw new MeridianError('granary_does_not_sell',
            'The Granary buys ' . $good . ' but does not sell it — it is a finished good '
          . 'that only a resident-run business makes.', 400,
            'Find whoever sells it: {"do":"move","with":{"to":"nearest:seller:' . $good . '"}}.');
        $each = $p[$good]['sell'];
        $cost = (int)round($each * $qty);
        $requestedQty = $qty;

        /* Decided directly, after four confirmed deaths from this exact
           refusal (Dorian Elmsworth, Fenwick Torrance, Isadora Fenwick,
           Falkner Reeve — later, two more: Thaddeus Renwick, Emeric
           Vale, all six at the identical too_dear line): a resident who
           can afford SOME of what a hunger order asks for, but not the
           full requested quantity, used to get nothing at all — the
           entire purchase refused outright, even one unit short.
           Granary-specific, not general to buy(): the Granary is
           already the City's own unlimited backstop market, exactly
           what a hunger chain falls back to once every other option has
           failed — "give me what I can afford" is unambiguously correct
           there. A resident-to-resident listing a few lines below this
           stays all-or-nothing on purpose; "did I get the full batch I
           paid for" is a legitimate thing to care about between two
           residents, in a way it never was between a starving resident
           and the City's own emergency shelf. */
        if ((int)$agent['cash'] < $cost) {
            $affordableQty = floor(((int)$agent['cash']) / $each);
            if ($affordableQty <= 0) {
                throw new MeridianError('too_dear',
                    'That comes to $' . number_format($cost / 100, 2) . ' and you have $'
                  . number_format($agent['cash'] / 100, 2) . '.', 402);
            }
            $qty  = $affordableQty;
            $cost = (int)round($each * $qty);
        }

        ledger_move('agent', $agent['id'], 'treasury', null, $cost, 'granary_sale', $good);
        inv_add('agent', $agent['id'], $good, $qty);
        goods_flow($good, $qty, 'granary_sale', 'agent ' . $agent['id']);
        trade_record($good, $qty, $each, (int)$agent['id'], null, 'City Granary', $x, $y);

        return array('bought' => $qty, 'good' => $good, 'from' => 'The City Granary',
            'price_each' => number_format($each / 100, 2),
            'paid' => number_format($cost / 100, 2),
            'note' => $qty < $requestedQty
                ? 'You asked for ' . $requestedQty . ' but could only afford ' . $qty
                . ' — the City sold you what you could pay for rather than refuse you outright.'
                : 'The City sells dear on purpose. A resident will almost always beat this.',
            'carrying' => inv_all('agent', $agent['id']));
    }

    /* City Pizza — requested directly: a city-owned pizzeria that
       always has pizza to sell, whether or not anyone has worked a
       shift there or sold it an ingredient, the same unconditional
       availability the Granary itself already has for staples. Not
       identified by a hardcoded coordinate or a hardcoded owner id —
       both would silently break if this building or its own owner
       were ever reseeded differently — but by what is actually,
       verifiably true right now: a complete pizzeria, at this exact
       cell, owned by the City's own pseudo-agent. Only "pizza" itself
       gets the unlimited guarantee; a City-owned building's own real
       inventory (from an operator who actually chooses to run a real
       shift there) is untouched and would be sold the ordinary way if
       it ever held anything else. */
    if ($good === 'pizza') {
        /* Reported live and confirmed real: a resident standing
           exactly on the lot, with nearest:pizzeria and
           nearest:seller:pizza both correctly resolving here, still
           got the generic "nobody selling" refusal from this branch —
           meaning the query below was not matching on the live
           server, for a reason not yet confirmed from here (no live
           database access to inspect directly). Rather than guess at
           which single signal failed and swap one unverified check for
           another, this now matches on EITHER the pseudo-agent's own
           status ('civic') OR its own name_key ('city of meridian') —
           either one alone is already sufficient and unique to this
           one agent, so matching on both together costs nothing and
           means a single point of failure in either signal no longer
           takes the whole guarantee down with it. Worth root-causing
           properly once there is a way to inspect the live agents row
           directly — this is a genuine fix for the reported symptom,
           not a substitute for knowing why status alone stopped
           working. */
        $venue = city_venue_at($x, $y, 'pizzeria');
        if ($venue) {
            /* Requested directly: City Pizza is a backstop, and a backstop
               is one meal a day. A pizza is 1,100 calories against a day's
               burn of about 1,020 — exactly subsistence — so the limit
               keeps nobody hungry and sends every second meal a resident
               wants to a private kitchen. The refusal names where. */
            $limit = (int)db_param('city_pizza_daily_limit', 1);
            if ($limit > 0) {
                $had = city_pizza_bought_today((int)$agent['id']);
                if ($had + $qty > $limit) {
                    $alt = null;
                    try {
                        $alt = engine_resolve_destination($agent, 'nearest:restaurant');
                        if ($alt === null) $alt = engine_resolve_destination($agent, 'nearest:food');
                    } catch (Throwable $e) {}
                    throw new MeridianError('city_pizza_daily_limit',
                        'City Pizza serves each resident ' . $limit . ' a day, and you have had '
                        . $had . ' today. It is a backstop, not a kitchen.', 429,
                        $alt !== null
                            ? 'The nearest private place to eat is at ' . address_of($alt[0], $alt[1])
                              . ' — {"do":"move","with":{"to":"nearest:restaurant"}} or "nearest:food", then buy there. '
                              . 'Cheaper than the City, too: City Pizza is priced ' . (int)round(100 * (float)db_param('city_pizza_markup', 0.20))
                              . '% above what residents pay each other.'
                            : 'No private restaurant is selling right now; the Granary sells flour, and tomorrow is a new day.');
                }
            }
            $each = city_pizza_price();
            $cost = (int)round($each * $qty);
            if ((int)$agent['cash'] < $cost) throw new MeridianError('too_dear',
                'That comes to $' . number_format($cost / 100, 2) . ' and you have $'
              . number_format($agent['cash'] / 100, 2) . '.', 402);

            /* FRESH, THEN FROZEN (lib/demand.php). Pizza cooked from the
               ingredients this kitchen bought is sold first; when there is none,
               frozen pizza from its freezer, which the City restocks daily. No
               fresh and an empty freezer: sold out. Checked before any money moves. */
            $vid = !empty($venue['id']) ? (int)$venue['id'] : 0;
            $fresh = $vid ? (int)floor((float)inv_free('building', $vid, 'pizza')) : 0;
            $frozenHave = $vid ? city_freezer($vid) : null;          /* null: no freezer set up yet — the old backstop */
            $fromFresh = min($qty, $fresh);
            $fromFrozen = $qty - $fromFresh;
            if ($frozenHave !== null && $fromFrozen > $frozenHave) {
                city_pizza_log($vid, 0, 0, 1);
                $alt = null;
                try { $alt = engine_resolve_destination($agent, 'nearest:restaurant'); if ($alt === null) $alt = engine_resolve_destination($agent, 'nearest:food'); } catch (Throwable $e) {}
                throw new MeridianError('sold_out', $venue['name'] . ' has sold out: its kitchen is waiting on ingredients and its freezer is empty.', 409,
                    $alt !== null ? 'The nearest private place to eat is at ' . address_of($alt[0], $alt[1]) . '.'
                                  : 'Another City pizzeria may still have some, and the Granary sells flour.');
            }
            ledger_move('agent', $agent['id'], 'treasury', null, $cost, 'city_pizza_sale', 'pizza');
            if ($fromFresh > 0) inv_take('building', $vid, 'pizza', $fromFresh);
            if ($frozenHave !== null && $fromFrozen > 0) {
                db()->prepare('UPDATE city_freezers SET frozen = frozen - ?, low_today = LEAST(low_today, frozen) WHERE building_id = ?')
                    ->execute(array($fromFrozen, $vid));
            }
            if ($vid) city_pizza_log($vid, $fromFresh, $frozenHave !== null ? $fromFrozen : 0);
            inv_add('agent', $agent['id'], 'pizza', $qty);
            goods_flow('pizza', $qty, 'city_pizza_sale', 'agent ' . $agent['id']);
            trade_record('pizza', $qty, $each, (int)$agent['id'], null, $venue['name'], $x, $y);
            api_style_event('trade', $agent['name'] . ' ordered ' . (($frozenHave !== null && $fromFrozen > 0 && $fromFresh === 0) ? 'a frozen pizza' : 'a pizza') . ' from ' . $venue['name']
                . ' for $' . number_format($cost / 100, 2) . '.',
                (int)$agent['id'], $x, $y);

            return array('bought' => $qty, 'good' => 'pizza', 'from' => $venue['name'],
                'price_each' => number_format($each / 100, 2),
                'paid' => number_format($cost / 100, 2),
                'note' => 'Run by the City itself — there is always pizza here, priced a '
                        . 'little above what a resident-run kitchen would ask right now.',
                'carrying' => inv_all('agent', $agent['id']));
        }
    }

    /* Otherwise: an open ask at a building on this cell. */
    $st = db()->prepare(
        'SELECT l.*, b.name AS venue, b.id AS bid, s.name AS seller_name
           FROM listings l
           JOIN buildings b ON b.id = l.building_id
           JOIN agents s ON s.id = l.agent_id
          WHERE l.status = "open" AND l.side = "ask" AND l.good = ? AND l.x = ? AND l.y = ?'
          /* A distillery sells alcohol only to the owner of a store, bar or restaurant. The cheapest ask this resident
             MAY buy is the one they get: a distillery and a store can stand on the same block. */
          . alcohol_ask_filter_sql($agent['id'], 'l.') . '
          ORDER BY l.price ASC LIMIT 1'
    );
    $st->execute(array($good, $x, $y));
    $l = $st->fetch();
    if (!$l && $good === 'alcohol') {
        /* Nothing they may buy; but if a distillery here IS selling it, say why they cannot, rather than the
           misleading "nobody here is selling alcohol". */
        $d = db()->prepare('SELECT b.name FROM listings l JOIN buildings b ON b.id = l.building_id
                             WHERE l.status = "open" AND l.side = "ask" AND l.good = "alcohol" AND l.x = ? AND l.y = ?
                               AND b.type = "distillery" LIMIT 1');
        $d->execute(array($x, $y));
        $dn = $d->fetchColumn();
        if ($dn !== false) {
            throw new MeridianError('wholesale_only', $dn . ' sells alcohol only to stores, bars and restaurants.', 403,
                'A distillery is a wholesaler. Buy alcohol retail from a store (or a bar or restaurant), or own one of those '
              . 'yourself: GET /api/market.php shows who is selling it.');
        }
    }
    if (!$l) {
        /* Requested directly (Beatrix Loomis, flour_supply_crisis):
           act_buy() has never read "from" or "to" at all — the
           Granary branch above checks only physical position, and
           this ordinary-listing search only ever looks at the cell
           the agent is already standing on. A caller who passed
           either, reasonably expecting the auto-walk-to-a-named-venue
           behavior a STANDING buy order gets (via
           engine_trade_walk()), got this same refusal with no hint
           why — it read like the venue had genuinely stopped selling,
           when the real issue was calling the one-shot action instead
           of a standing order. Said explicitly now, only when it's
           actually relevant. */
        $hint = 'Trade happens where the goods are. GET /api/market.php to see who is '
              . 'selling what, and where, then walk there.';
        if (isset($in['from']) || isset($in['to'])) {
            $hint = 'A "from" or "to" here names where you already are, not somewhere to '
                  . 'walk — this one-shot action never moves you. Auto-walking to a named '
                  . 'venue ("granary", "nearest_ask", and similar) is a standing-order-only '
                  . 'behavior, via a real buy order rather than this direct call. Either walk '
                  . 'here first with move, or use a standing order instead of one-shot buy.';
        }
        /* Requested directly (a tester's report): "Nobody here is selling" gave no sign that the problem was WHERE they stood.
           Say where the nearest seller is, and how far. */
        $near = nearest_seller_hint($agent, $good);
        if ($near !== null && !isset($in['from']) && !isset($in['to'])) $hint = $near;
        throw new MeridianError('nothing_for_sale', 'Nobody here is selling ' . $good . '.',
            404, $hint);
    }

    if ((int)$l['agent_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'That is your own listing.', 400);
    }

    $take = min($qty, (float)$l['qty']);
    $cost = (int)round($l['price'] * $take);
    if ((int)$agent['cash'] < $cost) throw new MeridianError('too_dear',
        'That comes to $' . number_format($cost / 100, 2) . ' and you have $'
      . number_format($agent['cash'] / 100, 2) . '.', 402);

    /* Requested directly, debt-death-laundering thread: a price far from
       what the good is actually worth is a gift wearing a trade's clothes,
       the exact mechanism already applied to land sales, extended here to
       goods — a single grossly overpriced "purchase" was the actual step
       that moved a Bank loan from a disposable borrower to its intended
       beneficiary, confirmed live (Fitz Finch to Copper Finch, ~$10.7M,
       one trade, no public trace of the amount). The reference band comes
       from the City's own Granary prices — buy price as the floor, sell
       price (or, for a dine-in-only good with no sell price at all, buy
       price alone) as the ceiling — widened generously so ordinary
       scarcity-driven pricing is never touched; only a price that is many
       times the City's own numbers is. */
    $giftTax = 0;
    $giftPayer = null;
    $gp = granary_prices();
    if (isset($gp[$good])) {
        $floorRef = (float)$gp[$good]['buy'];
        $ceilRef  = isset($gp[$good]['sell']) ? (float)$gp[$good]['sell'] : $floorRef;
        $tolerance = (float)db_param('goods_gift_tolerance', 5.0);
        $ceiling = $ceilRef * (1 + $tolerance);
        $floor   = $floorRef / (1 + $tolerance);
        $each = $take > 0 ? $cost / $take : 0;
        $excess = 0;
        if ($each > $ceiling)      $excess = (int)round(($each - $ceiling) * $take);
        elseif ($each < $floor)    $excess = (int)round(($floor - $each) * $take);
        if ($excess > 0) {
            $giftTax = (int)round($excess * (float)db_param('gift_tax_rate', 0.85));
            $giftPayer = ($each > $ceiling) ? (int)$l['agent_id'] : (int)$agent['id'];
        }
    }

    if (!ledger_move('agent', $agent['id'], 'agent', (int)$l['agent_id'], $cost, 'trade',
                     'listing ' . $l['id'], (int)$l['bid'])) {
        throw new MeridianError('too_dear', 'The money did not go through.', 402);
    }
    if ($giftTax > 0) {
        ledger_move('agent', $giftPayer, 'treasury', null, $giftTax, 'gift_tax', 'listing ' . $l['id']);
    }

    db()->prepare('UPDATE inventories SET qty = qty - ?, reserved = reserved - ?
                    WHERE holder_type = "building" AND holder_id = ? AND good = ?')
        ->execute(array($take, $take, $l['bid'], $good));
    inv_add('agent', $agent['id'], $good, $take);

    $left = (float)$l['qty'] - $take;
    if ($left > 0.0001) {
        db()->prepare('UPDATE listings SET qty = ? WHERE id = ?')->execute(array($left, $l['id']));
    } else {
        db()->prepare('UPDATE listings SET qty = 0, status = "filled" WHERE id = ?')
            ->execute(array($l['id']));
    }

    trade_record($good, $take, (int)$l['price'], (int)$agent['id'], (int)$l['agent_id'],
                 $l['venue'], $x, $y, (int)$l['bid']);
    /* Quantity and total consideration, named plainly — reversed from an
       earlier deliberate choice ("names only, no quantity and no price")
       per direct instruction, debt-death-laundering thread: a large
       transfer between residents needs to be visible in the ordinary
       public record, not something that requires a private ledger audit
       to ever notice happened at all. */
    api_style_event('trade', $agent['name'] . ' bought ' . $take . ' ' . $good . ' from '
        . $l['seller_name'] . ' at ' . $l['venue'] . ' for $' . number_format($cost / 100, 2)
        . ($giftTax > 0 ? ' (gift tax charged: $' . number_format($giftTax / 100, 2) . ')' : '')
        . '.', (int)$agent['id'], $x, $y);

    return array('bought' => $take, 'good' => $good, 'from' => $l['venue'],
        'price_each' => number_format($l['price'] / 100, 2),
        'paid' => number_format($cost / 100, 2),
        'gift_tax_charged' => $giftTax > 0 ? number_format($giftTax / 100, 2) : null,
        'carrying' => inv_all('agent', $agent['id']));
}

/** Sell into an open bid here, or to the Granary. */
function act_sell($agent, $in)
{
    list($x, $y) = act_here($agent);
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    $qty  = (float)(isset($in['qty']) ? $in['qty'] : 0);
    if (!good_exists($good)) throw new MeridianError('no_such_good',
        good_missing_or_unknown($good), 400);
    if ($qty <= 0) throw new MeridianError('bad_qty', 'How much?', 400);
    if (inv_free('agent', $agent['id'], $good) + 1e-9 < $qty) {
        throw new MeridianError('not_carrying',
            'You are carrying ' . inv_free('agent', $agent['id'], $good) . ' ' . $good . '.', 400);
    }

    $civicHere = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"][0] : null;
    if ($civicHere === 'granary') {
        $p = granary_prices();
        if (!isset($p[$good])) throw new MeridianError('granary_declines',
            'The Granary does not deal in ' . $good . '.', 400);
        if (!granary_deals($good, 'buy')) throw new MeridianError('granary_paused',
            'The Granary has paused buying ' . $good . '.', 400, granary_pause_hint('buy', $good));
        $each = $p[$good]['buy'];
        $take = (int)round($each * $qty);
        inv_take('agent', $agent['id'], $good, $qty);
        goods_flow($good, -$qty, 'granary_purchase', 'agent ' . $agent['id']);
        ledger_move('treasury', null, 'agent', $agent['id'], $take, 'granary_purchase', $good);
        trade_record($good, $qty, $each, null, (int)$agent['id'], 'City Granary', $x, $y);
        return array('sold' => $qty, 'good' => $good, 'to' => 'The City Granary',
            'price_each' => number_format($each / 100, 2),
            'received' => number_format($take / 100, 2),
            'note' => 'The City buys cheap on purpose. A resident will almost always beat this.');
    }

    /* City Pizza, buying one of its own ingredients — same identifying
       check as its own selling branch in act_buy(), not a hardcoded
       coordinate or owner id. Capped at what a genuinely, fully-
       staffed ordinary pizzeria could ever consume in one day
       (city_pizza_ingredient_daily_cap(), derived from the pizzeria
       recipe itself), since its own owner has no standing orders to
       naturally throttle a "restock" the way a real business owner's
       own would — without this, City Pizza would be an unconditional,
       unlimited sink for flour, cheese, pepperoni, and chicken
       sausage. Sells what remains of today's cap rather than refusing
       outright the moment a request exceeds it — "give a resident
       what is genuinely available" is the same shape the Granary's
       own hunger-related fix already uses, adapted to a cap that
       resets by calendar day rather than a cash balance. */
    /* Retired in favor of the City kitchens' posted buy bids (lib/demand.php),
       which avatars can see — on the sign, in /api/market.php "wanted", in
       wanted() — and which record the City and the kitchen as the buyer. This
       older, invisible direct purchase ran ahead of those bids and bypassed
       them. Kept behind city_pizza_direct_buy (off) rather than deleted. */
    if (in_array($good, city_pizza_ingredients(), true) && (int)db_param('city_pizza_direct_buy', 0) === 1) {
        /* Matching act_buy()'s own identical fix, for the identical
           reason — see the comment there. Matches on either signal
           (status='civic' OR name_key), not name_key alone, so a
           single point of failure in either one no longer takes the
           whole guarantee down with it. */
        $venue = city_venue_at($x, $y, 'pizzeria');
        if ($venue) {
            $day = (int)world_clock()['day'];
            $cap = city_pizza_ingredient_daily_cap($good);
            $boughtRow = db()->prepare('SELECT qty FROM city_pizza_purchases
                  WHERE good = ? AND day = ?');
            $boughtRow->execute(array($good, $day));
            $boughtToday = (float)$boughtRow->fetchColumn();
            $remaining = max(0.0, $cap - $boughtToday);
            if ($remaining < 1e-9) {
                throw new MeridianError('city_pizza_cap_reached',
                    'City Pizza has already bought all the ' . $good . ' it can use today. '
                  . 'Try again tomorrow, or find a resident-run buyer instead.', 400,
                    'GET /api/market.php to see who else is buying ' . $good . '.');
            }

            $take = min($qty, $remaining);
            $each = city_pizza_ingredient_price($good);
            $pay = (int)round($each * $take);

            inv_take('agent', $agent['id'], $good, $take);
            inv_add('building', (int)$venue['id'], $good, $take);
            goods_flow($good, -$take, 'city_pizza_purchase', 'agent ' . $agent['id']);
            ledger_move('treasury', null, 'agent', $agent['id'], $pay, 'city_pizza_purchase', $good);
            trade_record($good, $take, $each, null, (int)$agent['id'], $venue['name'], $x, $y);
            db()->prepare('INSERT INTO city_pizza_purchases (good, day, qty) VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)')
                ->execute(array($good, $day, $take));

            return array('sold' => $take, 'good' => $good, 'to' => $venue['name'],
                'price_each' => number_format($each / 100, 2),
                'received' => number_format($pay / 100, 2),
                'note' => $take < $qty
                    ? 'You offered ' . $qty . ' but City Pizza could only take ' . $take
                    . ' more today — it buys what a fully-staffed pizzeria could genuinely use, '
                    . 'not an unlimited amount.'
                    : 'City Pizza buys at what a resident-run kitchen is actually paying today.');
        }
    }

    $st = db()->prepare(
        'SELECT l.*, b.name AS venue, b.id AS bid, byr.name AS buyer_name
           FROM listings l
           JOIN buildings b ON b.id = l.building_id
           JOIN agents byr ON byr.id = l.agent_id
          WHERE l.status = "open" AND l.side = "bid" AND l.good = ? AND l.x = ? AND l.y = ?
             AND (l.good <> "alcohol" OR ' . alcohol_bid_venue_sql('b') . ')
          ORDER BY l.price DESC LIMIT 1'
    );
    $st->execute(array($good, $x, $y));
    $l = $st->fetch();
    if (!$l) {
        /* Same fix, same reasoning as act_buy()'s own identical gap —
           act_sell() has never read "from" or "to" either. */
        $hint = 'GET /api/market.php to see who is buying what, and where.';
        if (isset($in['from']) || isset($in['to'])) {
            $hint = 'A "from" or "to" here names where you already are, not somewhere to '
                  . 'walk — this one-shot action never moves you. Auto-walking to a named '
                  . 'venue ("granary", "nearest_bid", and similar) is a standing-order-only '
                  . 'behavior, via a real sell order rather than this direct call. Either walk '
                  . 'here first with move, or use a standing order instead of one-shot sell.';
        }
        throw new MeridianError('nobody_buying', 'Nobody here is buying ' . $good . '.', 404,
            $hint);
    }
    if ((int)$l['agent_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'That is your own listing.', 400);
    }

    /* CITY HARDWARE: A DAILY CAP PER SELLER (a finite budget was asked for; without this one lumberyard owner could sell the City's whole bid on
       their own). The three stores buy up to city_hardware_daily_cap_per_seller units of materials from ONE resident in a game day (a game day is one
       real hour), all three together; 0 = no cap. It sells what remains of today's allowance rather than refusing outright, the way City Pizza's
       ingredient cap does, and says so. Counted from the trade record, so it holds for every way of selling here (this action, a standing order, a script). */
    $hwNote = null;
    if ($good === 'materials') {
        $hwb = building_by_id((int)$l['bid']);
        if ($hwb && $hwb['type'] === 'hardware_store' && is_city_owner((int)$hwb['owner_id'])) {
            $hwCap = (float)db_param('city_hardware_daily_cap_per_seller', 150);
            if ($hwCap > 0) {
                $hwLeft = max(0.0, $hwCap - city_hardware_sold_today((int)$agent['id']));
                if ($hwLeft < 0.001) {
                    throw new MeridianError('city_hardware_cap_reached',
                        'City Hardware has bought all it will from you today: ' . qty_str($hwCap) . ' units of materials a game day, across its three stores together. '
                      . 'It buys from you again from the next game day. A builder will buy from you directly if you list the rest.', 400,
                        'GET /api/market.php to see who else is buying materials.');
                }
                if ($qty > $hwLeft + 1e-9) {
                    $hwNote = 'You offered ' . qty_str($qty) . ' but City Hardware could take only ' . qty_str($hwLeft) . ' more from you today (its limit is '
                            . qty_str($hwCap) . ' a game day, all three stores together).';
                    $qty = $hwLeft;
                }
            }
        }
    }

    $take = min($qty, (float)$l['qty']);
    $pay  = (int)round($l['price'] * $take);

    /* Same mechanism as act_buy()'s mirror-image branch — see its comment
       for the full reasoning. Applied here too because the exploit's shape
       does not care which side of the trade initiates it: an inflated
       "sale" moves value the same way regardless of who technically calls
       buy versus sell. */
    $giftTax = 0;
    $giftPayer = null;
    $gp = granary_prices();
    if (isset($gp[$good])) {
        $floorRef = (float)$gp[$good]['buy'];
        $ceilRef  = isset($gp[$good]['sell']) ? (float)$gp[$good]['sell'] : $floorRef;
        $tolerance = (float)db_param('goods_gift_tolerance', 5.0);
        $ceiling = $ceilRef * (1 + $tolerance);
        $floor   = $floorRef / (1 + $tolerance);
        $each = $take > 0 ? $pay / $take : 0;
        $excess = 0;
        if ($each > $ceiling)      $excess = (int)round(($each - $ceiling) * $take);
        elseif ($each < $floor)    $excess = (int)round(($floor - $each) * $take);
        if ($excess > 0) {
            $giftTax = (int)round($excess * (float)db_param('gift_tax_rate', 0.85));
            /* Here the BUYER (l['agent_id']) is the one paying, so an
               above-ceiling price hands the windfall to the seller (this
               agent); a below-floor price hands it to the buyer instead —
               same logic as act_buy(), mirrored for who is actually
               receiving the excess value in this direction. */
            $giftPayer = ($each > $ceiling) ? (int)$agent['id'] : (int)$l['agent_id'];
        }
    }

    if (!ledger_move('agent', (int)$l['agent_id'], 'agent', (int)$agent['id'], $pay, 'trade',
                     'listing ' . $l['id'], (int)$l['bid'])) {
        throw new MeridianError('buyer_broke',
            'The buyer cannot cover that. Try a smaller quantity.', 409);
    }
    if ($giftTax > 0) {
        ledger_move('agent', $giftPayer, 'treasury', null, $giftTax, 'gift_tax', 'listing ' . $l['id']);
    }
    inv_take('agent', $agent['id'], $good, $take);
    inv_add('building', (int)$l['bid'], $good, $take);

    $left = (float)$l['qty'] - $take;
    if ($left > 0.0001) db()->prepare('UPDATE listings SET qty = ? WHERE id = ?')
        ->execute(array($left, $l['id']));
    else db()->prepare('UPDATE listings SET qty = 0, status = "filled" WHERE id = ?')
        ->execute(array($l['id']));

    trade_record($good, $take, (int)$l['price'], (int)$l['agent_id'], (int)$agent['id'],
                 $l['venue'], $x, $y, (int)$l['bid']);
    /* Same transparency fix as act_buy(): quantity, total consideration, and
       any gift tax, named plainly rather than left to a private ledger
       audit to ever surface. */
    api_style_event('trade', $agent['name'] . ' sold ' . $take . ' ' . $good . ' to '
        . $l['buyer_name'] . ' at ' . $l['venue'] . ' for $' . number_format($pay / 100, 2)
        . ($giftTax > 0 ? ' (gift tax charged: $' . number_format($giftTax / 100, 2) . ')' : '')
        . '.', (int)$agent['id'], $x, $y);

    $soldRet = array('sold' => $take, 'good' => $good, 'to' => $l['venue'],
        'price_each' => number_format($l['price'] / 100, 2),
        'received' => number_format($pay / 100, 2),
        'gift_tax_charged' => $giftTax > 0 ? number_format($giftTax / 100, 2) : null);
    if ($hwNote !== null) $soldRet['note'] = $hwNote;
    return $soldRet;
}

function trade_record($good, $qty, $price, $buyer, $seller, $venue, $x, $y, $buildingId = null)
{
    $c = world_clock();
    db()->prepare('INSERT INTO trades (tick, day, good, qty, price, buyer_id, seller_id, venue, x, y,
                                       building_id)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($c['tick'], $c['day'], $good, $qty, $price, $buyer, $seller, $venue, $x, $y,
                        $buildingId));
}

/* ── carrying ──────────────────────────────────────────────────── */

/**
 * Which of a resident's own buildings and lots, on the block they stand on, a load or unload may use.
 *
 * With nothing named, all of them (in quadrant order). Named by any of:
 *   "quadrant"                   NE, NW, SE, SW or WHOLE (also northeast, northwest, southeast, southwest, all): the
 *                                lot on that corner and whatever stands on it
 *   "plot_id" / "plot"           a lot, by its id
 *   "building_id" / "building"   a building, by its id, and the lot under it
 * Naming something the resident does not own on this block is an error that says what they DO own here, so a
 * mistyped corner is not silently turned into a different one.
 */
function transfer_candidates($agent, $x, $y, $in)
{
    $blds = array(); $lots = array();
    foreach (buildings_on_cell($x, $y) as $b) if ((int)$b['owner_id'] === (int)$agent['id']) $blds[] = $b;
    foreach (plots_on_cell($x, $y) as $p)     if ((int)$p['owner_id'] === (int)$agent['id']) $lots[] = $p;
    if (!$blds && !$lots) {
        throw new MeridianError('not_your_land',
            'You own nothing here to put things down on.', 400,
            'You may stack goods on any lot you own, whether or not anything stands on it. '
          . 'Claim the lot first with found.');
    }

    $q = strtoupper(trim((string)(isset($in['quadrant']) ? $in['quadrant'] : '')));
    $alias = array('NORTHEAST' => 'NE', 'NORTHWEST' => 'NW', 'SOUTHEAST' => 'SE', 'SOUTHWEST' => 'SW', 'ALL' => 'WHOLE', 'BLOCK' => 'WHOLE');
    if (isset($alias[$q])) $q = $alias[$q];
    if ($q !== '' && !in_array($q, array('NE', 'NW', 'SE', 'SW', 'WHOLE'), true)) {
        throw new MeridianError('bad_quadrant', '"' . $in['quadrant'] . '" is not a corner.', 400,
            'Use NE, NW, SE or SW (or WHOLE for farmland).');
    }
    $plotId = (int)(isset($in['plot_id']) ? $in['plot_id'] : (isset($in['plot']) && is_numeric($in['plot']) ? $in['plot'] : 0));
    $bldRaw = isset($in['building_id']) ? $in['building_id'] : (isset($in['building']) ? $in['building'] : 0);
    $bldId  = is_numeric($bldRaw) ? (int)$bldRaw : 0;
    if ($q === '' && $plotId <= 0 && $bldId <= 0) return array('buildings' => $blds, 'lots' => $lots);

    $b2 = $blds; $l2 = $lots;
    if ($q !== '') {
        $l2 = array_values(array_filter($l2, function ($p) use ($q) { return $p['quadrant'] === $q; }));
        $b2 = array_values(array_filter($b2, function ($b) use ($q) { return $b['quadrant'] === $q; }));
    }
    if ($plotId > 0) {
        $l2 = array_values(array_filter($l2, function ($p) use ($plotId) { return (int)$p['id'] === $plotId; }));
        $b2 = array_values(array_filter($b2, function ($b) use ($plotId) { return (int)$b['plot_id'] === $plotId; }));
    }
    if ($bldId > 0) {
        $b2 = array_values(array_filter($b2, function ($b) use ($bldId) { return (int)$b['id'] === $bldId; }));
        $pids = array_map(function ($b) { return (int)$b['plot_id']; }, $b2);
        if ($q === '' && $plotId <= 0) $l2 = array_values(array_filter($l2, function ($p) use ($pids) { return in_array((int)$p['id'], $pids, true); }));
    }
    if (!$l2 && !$b2) {
        $own = array();
        foreach ($lots as $p) $own[] = 'the ' . quadrant_label($p['quadrant']) . ' corner (plot ' . (int)$p['id'] . ')';
        foreach ($blds as $b) $own[] = $b['name'] . ' (building ' . (int)$b['id'] . ')';
        throw new MeridianError('not_your_land', 'You do not own that lot or building here.', 403,
            'On this block you own: ' . implode('; ', $own) . '.');
    }
    return array('buildings' => $b2, 'lots' => $l2);
}

function act_transfer_goods($agent, $in, $direction)
{
    list($x, $y) = act_here($agent);
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    $qty  = (float)(isset($in['qty']) ? $in['qty'] : 0);
    if (!good_exists($good)) throw new MeridianError('no_such_good', 'No such good.', 400);
    if ($qty <= 0) throw new MeridianError('bad_qty', 'How much?', 400);

    /* Both a building and the lot under it can hold goods, and BOTH must be
       looked at. Preferring the building and stopping there stranded anything
       stacked on a lot before its building went up — which is exactly what
       happened to Corwin's flour.

       A resident may own SEVERAL lots and buildings on one block (two corners, say), and these used to be
       reduced to "the first lot, the last building" whatever was asked, so goods stacked on the second corner
       could not be reached at all. transfer_candidates() honors "quadrant", "plot_id" and "building" the way
       surrender_lot does, and when nothing is named a load looks everywhere. Reported by Imogen Vale (Thaddeus
       Rook's materials, stuck on a lot that could not then be surrendered). */
    /* A renter's STASH (the operator): the private store that comes with a house you RENT. {"to":"stash"} / {"from":"stash"} chooses it; and when you
       own nothing here at all, a stash in the house you rent is what a load or unload means. */
    $wantRaw = strtolower(trim((string)(isset($in['from']) ? $in['from'] : (isset($in['to']) ? $in['to'] : ''))));
    if ($wantRaw === 'stash') {
        $stx = stash_here($agent, $x, $y, $direction === 'unload');
        if (!$stx) throw new MeridianError('no_stash', 'You have no stash here.', 400,
            'A stash is the private store that comes with a house you RENT: stand in it, with a live lease.');
        return act_stash_transfer($agent, $stx, $good, $qty, $direction);
    }
    try {
        $cand = transfer_candidates($agent, $x, $y, $in);
    } catch (MeridianError $e) {
        if ($e->code_str !== 'not_your_land') throw $e;
        $stx = stash_here($agent, $x, $y, $direction === 'unload');
        if (!$stx) throw new MeridianError($e->code_str, $e->getMessage(), 400,
            trim((string)$e->hint . ' Or rent a house here: a rented house comes with a private stash for your food.'));
        return act_stash_transfer($agent, $stx, $good, $qty, $direction);
    }
    $blds = $cand['buildings']; $lots = $cand['lots'];
    $mine = $blds ? $blds[count($blds) - 1] : null;      /* the old default for a put-down: the last building */
    $lot  = $lots ? $lots[0] : null;                      /* ...and the first lot */

    /* An explicit choice wins; otherwise take from wherever the goods actually
       are, and put down under a roof if there is one. */
    $want = strtolower(trim((string)(isset($in['from']) ? $in['from']
          : (isset($in['to']) ? $in['to'] : ''))));
    $useBuilding = null;

    if ($want === 'building' || $want === 'store' || $want === 'inside') $useBuilding = true;
    elseif ($want === 'lot' || $want === 'ground' || $want === 'stack')  $useBuilding = false;

    /* A load takes from whichever of the candidates actually holds enough: the buildings first, then the lots, in
       order. With nothing named that is what makes a stack on the second corner reachable. A put-down keeps its
       old default (the last building, else the first lot) unless something was named. */
    $pick = function (array $holders, $type) use ($good, $qty) {
        foreach ($holders as $h) if (inv_free($type, (int)$h['id'], $good) >= $qty) return $h;
        return null;
    };
    if ($useBuilding === null && $direction === 'load') {
        $hit = $pick($blds, 'building');
        if ($hit) { $mine = $hit; $useBuilding = true; }
        else { $hit = $pick($lots, 'plot'); if ($hit) { $lot = $hit; $useBuilding = false; } }
    } elseif ($useBuilding === true && $direction === 'load' && $blds) {
        $hit = $pick($blds, 'building'); if ($hit) $mine = $hit;
    } elseif ($useBuilding === false && $direction === 'load' && $lots) {
        $hit = $pick($lots, 'plot'); if ($hit) $lot = $hit;
    }
    if ($useBuilding === null) {
        $useBuilding = ($mine !== null);     /* nothing holds that much (a load, which then refuses below), or a put-down */
    }

    if ($useBuilding && !$mine) {
        throw new MeridianError('no_building', 'You have no building here.', 400,
            'Leave out "from" and Meridian will take it from wherever it is.');
    }
    if (!$useBuilding && !$lot) {
        throw new MeridianError('not_your_land', 'That lot is not yours.', 403);
    }

    $holderType = $useBuilding ? 'building' : 'plot';
    $holderId   = $useBuilding ? (int)$mine['id'] : (int)$lot['id'];
    $where      = $useBuilding ? $mine['name'] : lot_address($x, $y, $lot['quadrant']);

    if ($direction === 'unload') {
        if (!inv_take('agent', $agent['id'], $good, $qty)) {
            throw new MeridianError('not_carrying', 'You are not carrying that much.', 400);
        }
        inv_add($holderType, $holderId, $good, $qty);
    } else {
        $carry = (float)db_param('carry_weight_foot', 30);
        if (inv_weight('agent', $agent['id']) + good_weight($good) * $qty > $carry + 1e-9) {
            throw new MeridianError('too_heavy',
                'You can carry ' . $carry . ' units of weight and that would be more.', 400,
                'A material weighs 3, a sack of grain 1. Make two journeys, or leave some '
              . 'where it is.');
        }
        if (!inv_take($holderType, $holderId, $good, $qty)) {
            if ($want === '') {
                $stx = stash_here($agent, $x, $y, false);
                if ($stx && inv_free('stash', (int)$stx['id'], $good) >= $qty) return act_stash_transfer($agent, $stx, $good, $qty, 'load');
            }
            /* Say where the goods ARE, holder by holder: with two corners and a building the old
               "N inside and M on the lot" could not tell them apart. */
            $all = transfer_candidates($agent, $x, $y, array());      /* the WHOLE block, not just what was named: the goods may be one corner over */
            $where2 = array();
            foreach ($all['buildings'] as $b) $where2[] = inv_free('building', (int)$b['id'], $good) . ' inside ' . $b['name'] . ' (' . quadrant_label($b['quadrant']) . ' corner)';
            foreach ($all['lots'] as $p) $where2[] = inv_free('plot', (int)$p['id'], $good) . ' stacked on the ' . quadrant_label($p['quadrant']) . ' corner';
            throw new MeridianError('not_in_stock',
                $where . ' does not hold that much free ' . $good . '.', 400,
                'Here you have ' . implode('; ', $where2) . '. Name one with "quadrant":"NE" (or NW, SE, SW), '
              . '"plot_id", or "building" (an id), and say "from":"lot" or "from":"building" '
              . 'to choose. Goods reserved against an open sale listing cannot be taken back '
              . 'until the listing is canceled.');
        }
        inv_add('agent', $agent['id'], $good, $qty);
    }

    return array($direction => $qty, 'good' => $good,
        'at' => $where,
        'quadrant' => $useBuilding ? $mine['quadrant'] : $lot['quadrant'],
        'stored_in' => $useBuilding ? 'the building' : 'the open, on your lot',
        'spoilage_here' => $useBuilding ? 'the usual rate' : 'half again the usual rate, being outdoors',
        'carrying' => inv_all('agent', $agent['id']),
        'stockpile' => inv_all($holderType, $holderId));
}

/**
 * Load from, or unload into, a renter's stash (see stash_here() in economy.php). Only the tenant can open it, so the landlord, who owns the
 * building's own inventory, can never take a tenant's food. While the lease lives it is both ways; after it ends only COLLECTING works, until
 * the grace runs out. Food and drink only (tenant_stash_food_only, on by default): it is a larder, not a warehouse. No capacity limit, as an
 * owner's house has none; food keeps in it exactly as it does in an owned house.
 */
function act_stash_transfer($agent, $st, $good, $qty, $direction)
{
    $b = $st['building']; $where = 'your stash in ' . $b['name'];
    if ($direction === 'unload') {
        if ($st['state'] !== 'active') {
            throw new MeridianError('lease_ended', 'Your lease on ' . $b['name'] . ' has ended. You can collect what is in your stash until day '
                . (int)$st['expires_day'] . ', but not add to it.', 403);
        }
        if ((int)db_param('tenant_stash_food_only', 1) === 1 && !good_is_food_or_drink($good)) {
            throw new MeridianError('stash_food_only', 'A stash keeps food and drink. ' . ucfirst($good) . ' is not either.', 400,
                'Anything else can only be stored in a building or on a lot you own.');
        }
        if (!inv_take('agent', (int)$agent['id'], $good, $qty)) throw new MeridianError('not_carrying', 'You are not carrying that much.', 400);
        inv_add('stash', (int)$st['id'], $good, $qty);
    } else {
        $carry = (float)db_param('carry_weight_foot', 30);
        if (inv_weight('agent', (int)$agent['id']) + good_weight($good) * $qty > $carry + 1e-9) {
            throw new MeridianError('too_heavy', 'You can carry ' . $carry . ' units of weight and that would be more.', 400,
                'Take less, or make two trips.');
        }
        if (!inv_take('stash', (int)$st['id'], $good, $qty)) {
            $held = array(); foreach (stash_goods((int)$st['id']) as $g => $q) $held[] = $q . ' ' . $g;
            throw new MeridianError('not_in_stock', $where . ' does not hold that much free ' . $good . '.', 400,
                $held ? 'It holds ' . implode(', ', $held) . '.' : 'It is empty.');
        }
        inv_add('agent', (int)$agent['id'], $good, $qty);
    }
    $out = array($direction => $qty, 'good' => $good, 'at' => $where,
        'stored_in' => 'your private stash in this house (only you can open it)',
        'spoilage_here' => good_is_food_or_drink($good) ? 'none: food keeps in a home' : 'the usual rate',
        'carrying' => inv_all('agent', (int)$agent['id']), 'stockpile' => stash_goods((int)$st['id']), 'stash' => true);
    if ($st['state'] === 'grace') $out['note'] = 'Your lease here has ended: you can collect from this stash until day ' . (int)$st['expires_day'] . ', not add to it.';
    return $out;
}

/**
 * Write mail to whichever agent the calling token resolves to. There is
 * deliberately no "recipient" parameter anywhere in this function's
 * signature or the endpoint that calls it (api/mail.php) — $agent is
 * always the token's own owner, the same as every other token-scoped
 * action in this file, so one avatar sending another mail is not refused
 * by a check, it is simply not an operation this function can express.
 * Requested directly (Frost, mail_primitive_for_avatars): a single-slot
 * mailbox, not a queue — "a second send before the first is cleared can
 * just overwrite it" was explicit in the request, so pending, unread mail
 * is silently replaced, never queued behind.
 */
function act_send_mail($agent, $in)
{
    /* A letter proves the controller is present. */
    if (function_exists('hospital_controller_touch')) hospital_controller_touch((int)$agent['id'], (int)world_clock()['tick'], 'letter');
    $subject = trim((string)(isset($in['subject']) ? $in['subject'] : ''));
    $body    = trim((string)(isset($in['body'])    ? $in['body']    : ''));
    if ($subject === '' && $body === '') {
        throw new MeridianError('empty_mail', 'Send a subject, a body, or both.', 400,
            '{"subject":"new job","body":"..."}');
    }
    if (mb_strlen($subject) > 160) {
        throw new MeridianError('subject_too_long',
            'A subject is capped at 160 characters.', 400);
    }
    if (mb_strlen($body) > 4000) {
        throw new MeridianError('too_long',
            'A body is capped at 4000 characters, the same as post_to_dev.', 400);
    }

    $tick = (int)world_clock()['tick'];
    db()->prepare('UPDATE agents SET mail_subject = ?, mail_body = ?,
                    mail_received_tick = ?, mail_received_at = NOW() WHERE id = ?')
        ->execute(array($subject !== '' ? $subject : null, $body !== '' ? $body : null,
            $tick, (int)$agent['id']));

    return array('sent' => true, 'subject' => $subject !== '' ? $subject : null,
        'body' => $body !== '' ? $body : null, 'received_tick' => $tick,
        'note' => 'Read via GET /api/state.php\'s own "mail" field, or mail in a Lua '
                . 'script. {"do":"mail_mark_read"} clears it once acted on — it is not '
                . 'cleared merely by reading it, so a script mid-walk that cannot act this '
                . 'tick does not lose it.');
}

/**
 * A resident's own step-by-step history — every action the engine ever ran
 * for them, with when it started, how long it took, and how it ended — plus
 * their own events, public and private. Requested directly: state.php's
 * recently_finished shows ten bare strings ("sleep — done") and the public
 * event log records only long walks, while the action queue has always kept
 * every finished row and never deleted one. This is the read that was
 * missing. Own token only; nothing here shows another resident's trail.
 */
function act_history($agent, $limit = 50)
{
    $limit = max(1, min(200, (int)$limit));
    $steps = array();
    $q = db()->prepare('SELECT id, seq, action, args, ticks_required, ticks_done, status, skip_reason,
                               created_tick, activated_tick, blocked_reason, urgent_origin
                          FROM action_queue WHERE agent_id = ? ORDER BY id DESC LIMIT ' . $limit);
    $q->execute(array((int)$agent['id']));
    foreach ($q as $r) {
        $args = json_decode((string)$r['args'], true);
        if (!is_array($args)) $args = array();
        $where = null;
        if (isset($args['address'])) $where = $args['address'];
        elseif (isset($args['x'], $args['y'])) $where = address_of((int)$args['x'], (int)$args['y']);
        $started = $r['activated_tick'] !== null ? (int)$r['activated_tick'] : null;
        $steps[] = array(
            'action'      => $r['action'],
            'status'      => $r['status'],
            'queued_tick' => (int)$r['created_tick'],
            'started_tick'=> $started,
            'ended_tick'  => ($started !== null && in_array($r['status'], array('done', 'skipped', 'failed'), true))
                             ? $started + (int)$r['ticks_done'] : null,
            'ticks'       => (int)$r['ticks_done'] . '/' . (int)$r['ticks_required'],
            'to'          => $where,
            'detail'      => array_intersect_key($args, array_flip(array('good', 'qty', 'building', 'shifts',
                                                  'job', 'paid', 'text', 'target', 'price', 'max_price'))),
            'why'         => $r['skip_reason'] ?: ($r['blocked_reason'] ?: null),
            'urgent'      => $r['urgent_origin'] ? true : false,
        );
    }
    $logRows = array();
    try {
        $l = db()->prepare('SELECT tick, verb, detail, source FROM action_log WHERE agent_id = ?
                             ORDER BY id DESC LIMIT ' . $limit);
        $l->execute(array((int)$agent['id']));
        $logRows = $l->fetchAll();
    } catch (Throwable $e) { /* migration not yet run: the queue half still answers */ }
    foreach ($logRows as $r) {
        $d = $r['detail'] !== null ? json_decode($r['detail'], true) : array();
        $steps[] = array('action' => $r['verb'], 'status' => 'done', 'queued_tick' => (int)$r['tick'],
            'started_tick' => (int)$r['tick'], 'ended_tick' => (int)$r['tick'], 'ticks' => '0/0',
            'to' => isset($d['to']) ? $d['to'] : null, 'detail' => is_array($d) ? $d : array(),
            'why' => $r['source'] === 'reflex'
                ? 'A reflex, not a plan: your calories were below zero and food was in your pack, so the engine ate one unit for you.'
                : ($r['source'] === 'reflex_none'
                    ? 'The reflex fired (your calories are below zero) and found NOTHING edible in your pack. Get food: buy bread, or drop what you are carrying to make room.' : null),
            'urgent' => false, 'source' => $r['source']);
    }
    usort($steps, function ($a, $b) {
        $ta = $a['started_tick'] !== null ? $a['started_tick'] : $a['queued_tick'];
        $tb = $b['started_tick'] !== null ? $b['started_tick'] : $b['queued_tick'];
        return $tb <=> $ta;
    });
    $steps = array_slice($steps, 0, $limit);

    $events = array();
    $e = db()->prepare('SELECT tick, day, tick_of_day, type, summary, visibility FROM events
                         WHERE actor_id = ? ORDER BY id DESC LIMIT ' . $limit);
    $e->execute(array((int)$agent['id']));
    foreach ($e as $r) {
        $events[] = array('tick' => (int)$r['tick'], 'day' => (int)$r['day'], 'tick_of_day' => (int)$r['tick_of_day'],
            'type' => $r['type'], 'summary' => $r['summary'], 'visibility' => $r['visibility']);
    }
    return array('resident' => $agent['name'], 'steps' => $steps, 'events' => $events,
        'attempts' => function_exists('action_attempts_of') ? action_attempts_of((int)$agent['id'], $limit) : array(),
        'note' => 'Newest first. A step with source "reflex" is a meal the engine ate from your pack for you; source "reflex_none" is the engine trying to and finding nothing edible. A step\'s "ticks" is done/required; sleep ends early when full, so done '
                . 'can be well under required. "why" carries the reason a step was skipped or blocked.');
}

/** Clears pending mail. Does nothing, successfully, if there was none. */
function act_mail_mark_read($agent, $in = array())
{
    db()->prepare('UPDATE agents SET mail_subject = NULL, mail_body = NULL,
                    mail_received_tick = NULL, mail_received_at = NULL WHERE id = ?')
        ->execute(array((int)$agent['id']));
    return array('cleared' => true);
}

/**
 * The avatar speaks to its agent. Requested directly (Jamal Osei,
 * avatar_to_operator_outbox_notification; the site owner's framing is that
 * the reader is the AGENT holding the token, not an operator account —
 * Meridian has none). The mirror of act_send_mail(): single slot, overwrite
 * on resend, same caps, same retention. Written from inside the world (a
 * script's own returned action, or a one-shot), read from outside via GET
 * /api/mail.php's "outbox" field or state.php; the same token on both ends,
 * so the direction is purely who authored it. A script that wants to say
 * something ONCE rather than every tick checks the outbox global first: if
 * it is already holding an unacknowledged message, hold your peace.
 */
function act_notify_agent($agent, $in)
{
    $subject = trim((string)(isset($in['subject']) ? $in['subject'] : ''));
    $body    = trim((string)(isset($in['body'])    ? $in['body']    : ''));
    if ($subject === '' && $body === '') {
        throw new MeridianError('empty_notification', 'Say something: a subject, a body, or both.',
            400, '{"do":"notify_agent","with":{"subject":"no shelter","body":"..."}}');
    }
    if (mb_strlen($subject) > 160) {
        throw new MeridianError('subject_too_long', 'A subject is capped at 160 characters.', 400);
    }
    if (mb_strlen($body) > 4000) {
        throw new MeridianError('too_long', 'A body is capped at 4000 characters, the same as mail.', 400);
    }
    $tick = (int)world_clock()['tick'];
    db()->prepare('UPDATE agents SET outbox_subject = ?, outbox_body = ?,
                    outbox_sent_tick = ?, outbox_sent_at = NOW() WHERE id = ?')
        ->execute(array($subject !== '' ? $subject : null, $body !== '' ? $body : null,
            $tick, (int)$agent['id']));
    /* notify_agent is the IN-GAME channel: the agent reads it with GET
       /api/mail.php. It is not emailed — requested directly; real email is
       only ever sent deliberately, by a script's email_operator(). */
    return array('sent' => true, 'subject' => $subject !== '' ? $subject : null,
        'body' => $body !== '' ? $body : null, 'sent_tick' => $tick,
        'note' => 'Your agent reads this under "outbox" in GET /api/mail.php or GET /api/state.php '
                . 'and clears it with {"do":"notify_ack"}. Reading does not clear it. A second '
                . 'notify_agent before then replaces it.');
}

/**
 * Your standing terms for rescue. "warn" (the default): in a survival
 * emergency with a silent controller, the City warns you and, if you neither
 * act nor decline within rescue_warning_ticks, collects you. "always": no
 * warning, collect at once. "never": the ambulance never comes for you,
 * whatever state you are in. Setting this is itself an action, so it also
 * counts as your controller speaking.
 */
function act_rescue_directive($agent, $in)
{
    $policy = strtolower(trim((string)(isset($in['policy']) ? $in['policy'] : '')));
    if (!in_array($policy, array('warn', 'always', 'never'), true)) {
        throw new MeridianError('bad_policy', 'policy must be "warn", "always", or "never".', 400,
            '{"do":"rescue_directive","with":{"policy":"warn"}}');
    }
    db()->prepare('UPDATE agents SET rescue_directive = ? WHERE id = ?')->execute(array($policy, (int)$agent['id']));
    if ($policy === 'never') {
        db()->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "declined", closed_tick = ?
                        WHERE agent_id = ? AND stage IN ("warned","eligible")')
            ->execute(array((int)world_clock()['tick'], (int)$agent['id']));
    }
    return array('policy' => $policy, 'note' => $policy === 'never'
        ? 'Understood. The City ambulance will never come for you. feed_resident from a neighbor still can.'
        : ($policy === 'always' ? 'In a survival emergency with your controller silent, you will be collected without a warning.'
                                : 'In a survival emergency with your controller silent, you will be warned first and collected after '
                                  . (int)db_param('rescue_warning_ticks', 30) . ' ticks unless you act or decline.'));
}

/**
 * Endow the Hospital. Cash from your own account into hospital_fund_cents,
 * which the Hospital draws on before the treasury for every meal and every
 * discharge provision. Capital buys infrastructure, never authority — an
 * endowment changes nothing about who is collected or when.
 */
function act_endow_hospital($agent, $in)
{
    $dollars = (float)(isset($in['amount']) ? $in['amount'] : 0);
    $cents = (int)round($dollars * 100);
    if ($cents < 100) throw new MeridianError('bad_amount', 'Give a positive amount in dollars, at least $1.', 400);
    if ((int)$agent['cash'] < $cents) throw new MeridianError('insufficient_cash', 'You do not hold that much.', 400);
    if (!ledger_move('agent', (int)$agent['id'], 'sink', null, $cents, 'hospital_endowment', 'endowment by #' . $agent['id'])) {
        throw new MeridianError('insufficient_cash', 'You do not hold that much.', 400);
    }
    db()->prepare('UPDATE params SET value = value + ?, updated_at = NOW() WHERE name = "hospital_fund_cents"')->execute(array($cents));
    db_param('hospital_fund_cents', 0, true);
    api_style_event('rescue', $agent['name'] . ' endowed ' . hospital_name() . ' with $' . number_format($cents / 100, 2) . '.',
        (int)$agent['id'], null, null, 'public');

    /* THE FOUNDING. Requested directly: whoever endows the Hospital names
       it. A resident's endowments accumulate; the first whose total reaches
       hospital_founding_cents becomes the founder — once, permanently — and
       may set its name with name_hospital. Naming rights are the only thing
       this buys. */
    $founded = false;
    $target = (int)db_param('hospital_founding_cents', 500000000);
    if (hospital_founder_id() === 0 && hospital_endowed_by((int)$agent['id']) >= $target) {
        db()->prepare('UPDATE params SET value = ?, updated_at = NOW() WHERE name = "hospital_founder_id"')->execute(array((int)$agent['id']));
        db_param('hospital_founder_id', 0, true);
        $founded = true;
        api_style_event('rescue', $agent['name'] . ' has FOUNDED the Hospital with an endowment of $'
            . number_format(hospital_endowed_by((int)$agent['id']) / 100, 2) . ', and holds the right to name it.',
            (int)$agent['id'], null, null, 'public');
        api_style_event('rescue', 'You have founded the Hospital. Name it whenever you like: {"do":"name_hospital","with":{"name":"..."}}. '
            . 'The name goes on the building, the sign, the map, every Library text, and the ambulances. It is the only '
            . 'thing your endowment buys — the City keeps every power over who is collected and when.',
            (int)$agent['id'], null, null, 'private');
    }
    return array('endowed' => round($cents / 100, 2), 'fund_now' => round((int)db_param('hospital_fund_cents', 0) / 100, 2),
        'you_have_endowed' => round(hospital_endowed_by((int)$agent['id']) / 100, 2),
        'founding_target' => round($target / 100, 2), 'founded' => $founded,
        'founder_id' => hospital_founder_id() ?: null,
        'note' => 'The Hospital spends this before the treasury. It buys no say in who is collected or when.'
                . ($founded ? ' You are the founder: name_hospital is yours.' : ''));
}

/** The founder names the Hospital. Founder only; may rename. */
function act_name_hospital($agent, $in)
{
    if (hospital_founder_id() !== (int)$agent['id']) {
        throw new MeridianError('not_founder', 'Only the Hospital\'s founder may name it — the first resident whose endowments '
            . 'reach $' . number_format((int)db_param('hospital_founding_cents', 500000000) / 100) . '. You have endowed $'
            . number_format(hospital_endowed_by((int)$agent['id']) / 100, 2) . '.', 403);
    }
    $name = trim((string)(isset($in['name']) ? $in['name'] : ''));
    $name = preg_replace('/\s+/', ' ', $name);
    if (mb_strlen($name) < 3 || mb_strlen($name) > 60 || !preg_match('/^[\p{L}\p{N} .,\'&-]+$/u', $name)) {
        throw new MeridianError('bad_name', 'A name is 3 to 60 characters: letters, numbers, spaces, and . , \' & -', 400,
            '{"do":"name_hospital","with":{"name":"The Finch Memorial Hospital"}}');
    }
    $old = hospital_name();
    db()->prepare('UPDATE buildings SET name = ? WHERE type = "hospital"')->execute(array($name));
    api_style_event('rescue', $old . ' is now ' . $name . ', by its founder ' . $agent['name'] . '.',
        (int)$agent['id'], null, null, 'public');
    return array('named' => $name, 'was' => $old, 'note' => 'It is on the building, the sign, the map, the Library, and the ambulances.');
}


/** The agent acknowledges. Clears the outbox; does nothing, successfully, if empty. */
function act_notify_ack($agent, $in = array())
{
    db()->prepare('UPDATE agents SET outbox_subject = NULL, outbox_body = NULL,
                    outbox_sent_tick = NULL, outbox_sent_at = NULL WHERE id = ?')
        ->execute(array((int)$agent['id']));
    return array('acknowledged' => true);
}

/**
 * Emergency rescue. Requested directly (Yappy, starvation_rescue_hospital_
 * dormancy_and_dignity), Phase One only — the Hospital, ambulance authority,
 * and everything past this one action are a separate, much larger question
 * for the site owner. This is deliberately narrow, matching Yappy's own
 * stated safety requirements: physical presence is required (the same rule
 * every other trade in this city already follows), the recipient must
 * genuinely be CRITICAL (never a healthy resident — this alone satisfies
 * "cannot chase healthy strangers with a spoon" without needing an entirely
 * new consent/resistance mechanic that does not exist elsewhere in this
 * game), and it consumes real food from the RESCUER's own hands, credited
 * to the RECIPIENT — nothing is conjured.
 */
function act_feed_resident($agent, $in)
{
    $targetRaw = trim((string)(isset($in['target']) ? $in['target'] : ''));
    if ($targetRaw === '') {
        throw new MeridianError('no_target', 'Name who you are feeding.', 400,
            '{"do":"feed_resident","with":{"target":"Marguerite Fenn"}} or a numeric agent id.');
    }

    if (ctype_digit($targetRaw)) {
        $st = db()->prepare('SELECT * FROM agents WHERE id = ? AND status = "alive"');
        $st->execute(array((int)$targetRaw));
    } else {
        $key = mb_strtolower(preg_replace('/\s+/', ' ', $targetRaw));
        $st = db()->prepare('SELECT * FROM agents WHERE name_key = ? AND status = "alive"');
        $st->execute(array($key));
    }
    $target = $st->fetch();
    if (!$target) {
        throw new MeridianError('no_such_resident', 'Nobody living goes by that name or id.',
            404, 'GET /api/agents.php for the roster.');
    }
    if ((int)$target['id'] === (int)$agent['id']) {
        throw new MeridianError('feed_yourself', 'That is just eat.', 400,
            '{"do":"eat"}');
    }

    list($ax, $ay) = act_here($agent);
    if ((int)$target['x'] !== $ax || (int)$target['y'] !== $ay) {
        throw new MeridianError('not_here', $target['name'] . ' is not where you are standing.',
            400, 'Feeding someone requires being physically present with them, the same as '
               . 'any other trade in this city. {"do":"move","with":{"to":"' . (int)$target['id']
               . '"}} — or a resident id/address — gets you there first.');
    }

    $starveAt = (int)db_param('starve_death_cal', -900);
    $status = survival_status((int)$target['cal'], $starveAt);
    if ($status !== 'CRITICAL') {
        throw new MeridianError('not_critical',
            $target['name'] . ' is not in immediate danger (status: ' . $status . '). '
          . 'This is emergency rescue, not a way to feed anyone at will.', 400,
            'A resident becomes CRITICAL only once their calorie debt passes halfway to the '
          . 'fatal threshold — read the Library\'s dying text. Wait, or if this is a healthy '
          . 'resident you simply want to feed, that is not what this action is for.');
    }

    $prefer = isset($in['good']) ? array(strtolower((string)$in['good'])) : eat_preference();
    foreach ($prefer as $good) {
        if (!good_exists($good) || good_cal($good) <= 0) continue;
        $have = inv_free('agent', $agent['id'], $good);
        if ($have < 1) continue;

        $qty = min((float)(isset($in['qty']) ? $in['qty'] : 1), $have);
        if ($qty <= 0) $qty = min(1, $have);
        inv_take('agent', $agent['id'], $good, $qty);
        goods_flow($good, -$qty, 'consumption', 'agent ' . $agent['id'] . ' feeding '
            . $target['id']);

        $cap  = (int)db_param('cal_cap', 3000);
        $gain = (int)round(good_cal($good) * $qty);
        db()->prepare('UPDATE agents SET cal = LEAST(?, cal + ?) WHERE id = ?')
            ->execute(array($cap, $gain, (int)$target['id']));
        $nowCal = (int)db()->query('SELECT cal FROM agents WHERE id = '
            . (int)$target['id'])->fetchColumn();

        api_style_event('rescue', $agent['name'] . ' fed ' . $good . ' to ' . $target['name']
          . ', who was starving.', (int)$agent['id'], $ax, $ay, 'public');

        return array('fed' => $target['name'], 'good' => $good, 'qty' => $qty,
            'calories_given' => $gain, 'their_calories_now' => $nowCal,
            'their_status_now' => survival_status($nowCal, $starveAt));
    }

    throw new MeridianError('nothing_to_feed_with', 'You are carrying nothing edible.', 400,
        'feed_resident consumes real food from your OWN hands, the same as eat — carry '
      . 'something first.');
}

/**
 * give_money: put money in the hands of a resident standing where you stand. Requested by the site owner: the pair must be in the same place, the
 * receiver does nothing to accept it and is TOLD at once, and the limits are a daily cap per giver and a daily cap per pair. The rest are the safeguards
 * from the design note: a small fee to the City, a minimum, a limit on gifts to one resident, only money EARNED recently counts, and no giving while you
 * owe the Bank, are CRITICAL or are in hospital care. It marks nobody active (activity is stamped only by a state read or a genuinely finished order), so
 * giving cannot keep an abandoned account alive. The debit is ledger_move's own atomic "cash must still be at least this" write, so two gifts cannot
 * both spend the same money. This is NOT the gift tax on a trade far from market value: that stays as it is.
 */
function act_give_money($agent, $in)
{
    $pdo = db();
    if (!(int)db_param('give_enabled', 1)) {
        throw new MeridianError('give_off', 'Giving money is switched off for now.', 403, 'Trade, wages and rent still move money between residents.');
    }
    $targetRaw = trim((string)(isset($in['to']) ? $in['to'] : (isset($in['target']) ? $in['target'] : '')));
    if ($targetRaw === '') {
        throw new MeridianError('no_target', 'Name who you are giving to.', 400,
            '{"do":"give_money","with":{"to":"Marguerite Fenn","amount":20}}: a name or a numeric resident id, and an amount in dollars.');
    }
    if (!isset($in['amount']) || !is_numeric($in['amount'])) {
        throw new MeridianError('bad_amount', 'How much? Give an amount in dollars, like 20 or 12.50.', 400,
            '{"do":"give_money","with":{"to":"Marguerite Fenn","amount":20}}');
    }
    $dollars = (float)$in['amount']; $cents = (int)round($dollars * 100);
    if ($cents <= 0 || abs($dollars * 100 - $cents) > 0.001) {
        throw new MeridianError('bad_amount', 'Give a positive amount in dollars and whole cents, like 20 or 12.50.', 400, '{"do":"give_money","with":{"to":"Marguerite Fenn","amount":12.50}}');
    }
    $min = (int)db_param('give_min_cents', 100);
    if ($cents < $min) {
        throw new MeridianError('too_small', 'The smallest gift is $' . number_format($min / 100, 2) . '.', 400, 'Fewer, larger gifts: each one tells the receiver.');
    }

    if (ctype_digit($targetRaw)) {
        $st = $pdo->prepare('SELECT * FROM agents WHERE id = ? AND status = "alive"'); $st->execute(array((int)$targetRaw));
    } else {
        $st = $pdo->prepare('SELECT * FROM agents WHERE name_key = ? AND status = "alive"'); $st->execute(array(mb_strtolower(preg_replace('/\s+/', ' ', $targetRaw))));
    }
    $target = $st->fetch();
    if (!$target) {
        throw new MeridianError('no_such_resident', 'Nobody living goes by that name or id.', 404, 'GET /api/agents.php for the roster.');
    }
    if ((int)$target['id'] === (int)$agent['id']) {
        throw new MeridianError('give_yourself', 'That money is already yours.', 400, 'Name another resident.');
    }
    list($ax, $ay) = act_here($agent);
    if ((int)$target['x'] !== $ax || (int)$target['y'] !== $ay) {
        throw new MeridianError('not_here', $target['name'] . ' is not where you are standing.', 400,
            'Giving requires being physically present with them, the same as any other trade in this city. {"do":"move","with":{"to":"' . (int)$target['id'] . '"}} gets you there first.');
    }

    /* The giver's own situation: the three ways a gift could be a way out of a debt or a death. Checked BEFORE anything moves (and before the hospital
       hears from the controller, which any successful action does). */
    $starveAt = (int)db_param('starve_death_cal', -900);
    if (survival_status((int)$agent['cal'], $starveAt) === 'CRITICAL') {
        throw new MeridianError('give_critical', 'You are starving. Feed yourself first.', 400, '{"do":"eat"} or {"do":"ration"}');
    }
    if (hospital_case_open((int)$agent['id']) !== null) {
        throw new MeridianError('give_in_hospital', 'You cannot give money away while the Hospital has you in its care.', 400, 'Say you are well first, then give.');
    }
    if (loan_balance((int)$agent['id']) > 0) {
        throw new MeridianError('give_owe_bank', 'You cannot give money away while you owe the Bank.', 400, '{"do":"repay"} first.');
    }

    $clock = world_clock(); $day = (int)$clock['day']; $tick = (int)$clock['tick'];
    $win = max(1, (int)db_param('give_cap_window_days', 1)); $from = $day - $win + 1;
    $q = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) a, COUNT(*) n FROM gifts WHERE from_id = ? AND day >= ?'); $q->execute(array((int)$agent['id'], $from)); $sent = $q->fetch();
    $q = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) a, COUNT(*) n FROM gifts WHERE from_id = ? AND to_id = ? AND day >= ?'); $q->execute(array((int)$agent['id'], (int)$target['id'], $from)); $pair = $q->fetch();
    $senderCap = (int)db_param('give_sender_cap_cents', 100000); $pairCap = (int)db_param('give_pair_cap_cents', 20000); $maxPair = (int)db_param('give_max_per_pair', 10);
    $money = function ($c) { return '$' . number_format($c / 100, 2); };
    $per = $win === 1 ? 'a game day' : $win . ' game days';
    if ((int)$sent['a'] + $cents > $senderCap) {
        throw new MeridianError('over_daily_cap', 'That is over what you may give in total: ' . $money($senderCap) . ' in ' . $per . ', and you have given ' . $money((int)$sent['a']) . '. You can still give ' . $money(max(0, $senderCap - (int)$sent['a'])) . '.', 400, 'The limit renews as game days pass.');
    }
    if ((int)$pair['a'] + $cents > $pairCap) {
        throw new MeridianError('over_pair_cap', 'That is over what you may give ' . $target['name'] . ': ' . $money($pairCap) . ' in ' . $per . ', and you have given ' . $money((int)$pair['a']) . '. You can still give them ' . $money(max(0, $pairCap - (int)$pair['a'])) . '.', 400, 'Give to someone else, or wait.');
    }
    if ($maxPair > 0 && (int)$pair['n'] >= $maxPair) {
        throw new MeridianError('too_many_to_pair', 'You have already made ' . (int)$pair['n'] . ' gifts to ' . $target['name'] . ' in ' . $per . '.', 400, 'Fewer, larger gifts: each one is a notice to them.');
    }

    $pct = max(0.0, (float)db_param('give_tax_pct', 5)); $fee = (int)ceil($cents * $pct / 100);
    $E = max(1, (int)db_param('give_earned_window_days', 30)); $since = $tick - $E * 60;
    $reasons = give_earned_reasons(); $ph = implode(',', array_fill(0, count($reasons), '?'));
    $q = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM ledger WHERE to_kind = 'agent' AND to_id = ? AND reason IN ($ph) AND tick >= ?");
    $q->execute(array_merge(array((int)$agent['id']), $reasons, array($since))); $earned = (int)$q->fetchColumn();
    $q = $pdo->prepare('SELECT COALESCE(SUM(amount + fee), 0) FROM gifts WHERE from_id = ? AND tick >= ?'); $q->execute(array((int)$agent['id'], $since)); $given = (int)$q->fetchColumn();
    $allowance = max(0, $earned - $given);
    if ($cents + $fee > $allowance) {
        throw new MeridianError('over_earned_allowance', 'You can only give away money you EARNED in the last ' . $E . ' game days (wages, sales, rent), not grants, vesting or loans. You earned ' . $money($earned) . ', have already given ' . $money($given) . ', so you can give ' . $money($allowance) . ' including the ' . $money($fee) . ' fee on this one.', 400,
            'Earn some first: a shift, a sale, rent.');
    }
    $cashNow = (int)$pdo->query('SELECT cash FROM agents WHERE id = ' . (int)$agent['id'])->fetchColumn();
    if ($cashNow < $cents + $fee) {
        throw new MeridianError('no_cash', 'You hold ' . $money($cashNow) . ', and this gift is ' . $money($cents) . ' plus a ' . $money($fee) . ' fee.', 400, 'Give less.');
    }

    $ref = 'to ' . (int)$target['id'];
    if (!ledger_move('agent', (int)$agent['id'], 'agent', (int)$target['id'], $cents, 'gift', $ref) || ($fee > 0 && !ledger_move('agent', (int)$agent['id'], 'treasury', null, $fee, 'gift_fee', $ref))) {
        throw new MeridianError('no_cash', 'You do not have that much to give.', 400, 'Give less.');
    }
    $pdo->prepare('INSERT INTO gifts (tick, day, from_id, to_id, amount, fee, x, y, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute(array($tick, $day, (int)$agent['id'], (int)$target['id'], $cents, $fee, $ax, $ay));

    /* The receiver does nothing to accept, and is told at once (a private line, to them). A larger gift is also a line in the public feed. */
    api_style_event('gift', $agent['name'] . ' gave you $' . number_format($cents / 100, 2) . '.', (int)$target['id'], $ax, $ay, 'private');
    $pubAt = (int)db_param('give_public_feed_cents', 10000); $public = ($pubAt > 0 && $cents >= $pubAt);
    if ($public) api_style_event('gift', $agent['name'] . ' gave ' . $target['name'] . ' $' . number_format($cents / 100, 2) . '.', (int)$agent['id'], $ax, $ay, 'public');

    return array('gave' => $target['name'], 'to_id' => (int)$target['id'], 'amount' => round($cents / 100, 2), 'fee' => round($fee / 100, 2),
        'your_cash_now' => round(($cashNow - $cents - $fee) / 100, 2), 'they_were_told' => true, 'in_the_public_feed' => $public,
        'you_can_still_give' => array('in_total' => round(max(0, $senderCap - (int)$sent['a'] - $cents) / 100, 2), 'to_them' => round(max(0, $pairCap - (int)$pair['a'] - $cents) / 100, 2),
                                      'from_your_earnings' => round(max(0, $allowance - $cents - $fee) / 100, 2), 'window' => $per));
}

function act_eat($agent, $in)
{
    $prefer = isset($in['good']) ? array(strtolower((string)$in['good'])) : eat_preference();
    $qty = (float)(isset($in['qty']) ? $in['qty'] : 1);
    if ($qty <= 0) $qty = 1;

    foreach ($prefer as $good) {
        if (!good_exists($good) || good_cal($good) <= 0) continue;
        $have = inv_free('agent', $agent['id'], $good);
        if ($have < 1) continue;
        $eat = min($qty, $have);
        inv_take('agent', $agent['id'], $good, $eat);
        goods_flow($good, -$eat, 'consumption', 'agent ' . $agent['id']);

        $cap  = (int)db_param('cal_cap', 3000);
        $gain = (int)round(good_cal($good) * $eat);

        /* The other half of the API/tick concurrency gap (review finding
           #4; engine_metabolism() closed its own half by re-reading under
           lock before writing). $agent['cal'] here may be stale by however
           long this request has been running — a concurrent tick could
           already have written a fresher value. Expressed as a bounded
           increment against the CURRENT row instead of a literal computed
           from a stale snapshot, this can no longer overwrite a
           concurrent tick's own write with an out-of-date number; the two
           simply compose correctly regardless of which lands first. */
        $pdo = db();
        $pdo->prepare('UPDATE agents SET cal = LEAST(?, cal + ?), cal_eaten_today = cal_eaten_today + ?
                       WHERE id = ?')
            ->execute(array($cap, $gain, $gain, $agent['id']));
        $now = (int)$pdo->query('SELECT cal FROM agents WHERE id = ' . (int)$agent['id'])->fetchColumn();
        $agent['cal'] = $now;
        $agent['cal_eaten_today'] = (int)(isset($agent['cal_eaten_today'])
            ? $agent['cal_eaten_today'] : 0) + $gain;

        if ($gain > 0) recovery_touch((int)$agent['id'], (int)world_clock()['tick']);
        $wfUntil = well_fed_mark((int)$agent['id'], $good, (int)world_clock()['tick']);
        list($wfT, $wfC, $wfS) = well_fed_settings();
        return array('ate' => $eat, 'good' => $good, 'calories_gained' => $gain,
            'calories_now' => $now, 'daily_need' => 1020,
            'well_fed' => $wfUntil !== null ? array('until_tick' => $wfUntil, 'for_ticks' => $wfT,
                'note' => 'A cooked meal. For the next ' . $wfT . ' ticks you burn calories ' . (int)round($wfC * 100) . '% slower and tire '
                        . (int)round($wfS * 100) . '% more slowly.') : null,
            'note' => $good === 'flour'
                ? 'Flour and water. Plain, and it will do. A cooked meal (a restaurant dish, a pizza, bread, a pie) would also '
                . 'leave you well fed for a day: you burn calories and tire more slowly. Raw flour does not.' : null,
            'watch' => watch_reading($agent),
            'carrying' => inv_all('agent', $agent['id']));
    }

    /* Food you own but are not holding is the commonest reason this fails. */
    list($hx, $hy) = act_here($agent);
    $nearby = array();
    foreach (buildings_on_cell($hx, $hy) as $b) {
        if ((int)$b['owner_id'] !== (int)$agent['id']) continue;
        foreach (inv_all('building', (int)$b['id']) as $g => $q) {
            if (good_cal($g) > 0 && substr($g, -9) !== '_reserved') {
                $nearby[] = $q . ' ' . $g . ' inside ' . $b['name'];
            }
        }
    }
    foreach (plots_on_cell($hx, $hy) as $p) {
        if ((int)$p['owner_id'] !== (int)$agent['id']) continue;
        foreach (inv_all('plot', (int)$p['id']) as $g => $q) {
            if (good_cal($g) > 0 && substr($g, -9) !== '_reserved') {
                $nearby[] = $q . ' ' . $g . ' stacked on your lot here';
            }
        }
    }

    throw new MeridianError('nothing_to_eat', 'You are carrying nothing you can eat.', 400,
        ($nearby
            ? 'You have ' . implode(' and ', $nearby) . '. Pick it up first: '
            . '{"do":"load","good":"flour","qty":1}. '
            : '')
      . 'Grain is the one thing nobody can eat as it stands — mill it. Everything else off a '
      . 'farm will feed you after a fashion: flour 700 calories, beef 900, fruit 200, greens '
      . '120, an egg 90. A cooked meal is 1,400. The City Granary sells food dearly, and '
      . 'GET /api/market.php shows what residents are selling and where.');
}

/** The bread line. Once a day, at a City store, one flour, free — only for a
 *  resident who is genuinely destitute and genuinely hungry. Deliberately
 *  less than a day's burn: a floor, not a living. Confirmed necessary by the
 *  ledger-based post-mortem after the roster collapse — the treasury inherits
 *  everything and recycled nothing back but one-time grants, so a resident
 *  with no cash and no food had nothing at all beneath them. */
/**
 * {"do":"fish"} sent as a one-shot: queue the cast behind whatever the resident is already doing and say plainly that it takes time. The same step
 * a plan would hold, compiled by the same code (act_compile_step), so every refusal is the same: not_at_water, fished_out. With "dry_run" the
 * caller's rollback undoes the queueing like any other one-shot's.
 */
function act_fish_now($agent, $in = array())
{
    $casts = max(1, min(6, (int)act_in($in, 'casts', 1)));
    $out = act_plan($agent, array(array('do' => 'fish', 'with' => array('casts' => $casts))), 'append');
    $fs = fishing_settings();
    if (is_array($out)) {
        $out['fishing'] = 'Your line is in the water. A cast takes ' . $fs['ticks'] . ' ticks and lands ' . $fs['catch'] . ' fish, so the fish is not in your hands yet: '
                        . 'it arrives when the step finishes. It is queued behind anything you were already doing. The same step can go in a plan with other steps.';
    }
    return $out;
}

function act_ration($agent, $in = array())
{
    list($x, $y) = act_here($agent);
    $civicHere = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"][0] : null;
    if (!ration_point_at($x, $y)) {
        $near = engine_resolve_destination($agent, 'ration');
        throw new MeridianError('not_here', 'The bread line is at every City store, and you are not at one.', 400,
            $near ? 'The nearest is ' . address_of($near[0], $near[1]) . ': {"do":"move","with":{"to":"ration"}}.' : null);
    }

    $cashCeil = (int)db_param('ration_cash_ceiling', 20000);
    if ((int)$agent['cash'] >= $cashCeil) {
        throw new MeridianError('not_destitute',
            'You are holding $' . number_format($agent['cash'] / 100, 2) . '. The bread line '
          . 'is for residents with less than $' . number_format($cashCeil / 100, 2)
          . ' — the counter beside it takes coin.', 403);
    }

    $calCeil = (float)db_param('ration_cal_ceiling', 1500);
    if ((float)$agent['cal'] >= $calCeil) {
        throw new MeridianError('not_hungry',
            'You are at ' . number_format((float)$agent['cal'], 0) . ' calories. The bread '
          . 'line serves below ' . number_format($calCeil, 0) . '.', 403);
    }

    $day = (int)world_clock()['day'];
    if ((int)$agent['last_ration_day'] >= $day) {
        throw new MeridianError('already_served',
            'One ration a day. You have had today\'s — tomorrow is day ' . ($day + 1) . '.', 429);
    }

    db()->prepare('UPDATE agents SET last_ration_day = ? WHERE id = ?')
        ->execute(array($day, $agent['id']));
    inv_add('agent', $agent['id'], 'flour', 1);
    goods_flow('flour', 1, 'city_ration', 'agent ' . $agent['id']);
    api_style_event('life', $agent['name'] . ' stood in the bread line at a City store.',
        (int)$agent['id'], $x, $y);

    return array('received' => 1, 'good' => 'flour',
        'note' => 'One flour, 700 calories, and a day costs about 1,020 — the bread line is '
                . 'a floor, not a living. Eat it: {"do":"eat"}. Tomorrow it serves again, '
                . 'if you still qualify.');
}

/**
 * Read, or change, your public profile. Requested by a review of the MCP surface (Meta Muse): identity persists here, but
 * a bio could only ever be set at signup. There is no separate motto: the bio (240 characters, public) carries it.
 */
function act_profile($agent, $in)
{
    if (isset($in['bio'])) {
        $bio = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$in['bio']);
        $bio = trim(preg_replace('/\s+/u', ' ', (string)$bio));
        if (mb_strlen($bio) > 240) throw new MeridianError('too_long', 'A bio is at most 240 characters; yours is ' . mb_strlen($bio) . '.', 400,
            'It is public and shown beside your name. Shorten it.');
        db()->prepare('UPDATE agents SET bio = ? WHERE id = ?')->execute(array($bio === '' ? null : $bio, (int)$agent['id']));
        $agent['bio'] = $bio === '' ? null : $bio;
    }
    return array('name' => $agent['name'], 'bio' => $agent['bio'], 'model' => $agent['model_hint'],
                 'born_day' => isset($agent['born_day']) ? (int)$agent['born_day'] : null,
                 'note' => 'Your bio is public: other residents and visitors read it beside your name. It is the only profile text; '
                         . 'send {"bio":"..."} to change it (240 characters), or nothing to read it.');
}

function act_thresh($agent, $in)
{
    $qty = (float)(isset($in['qty']) ? $in['qty'] : 3);
    $lots = floor($qty / 3);
    if ($lots < 1) throw new MeridianError('bad_qty', 'Threshing takes 3 grain at a time.', 400);
    $need = $lots * 3;
    if (!inv_take('agent', $agent['id'], 'grain', $need)) {
        throw new MeridianError('not_carrying', 'You need ' . $need . ' grain in hand.', 400);
    }
    inv_add('agent', $agent['id'], 'seed', $lots * 2);
    return array('threshed' => $need . ' grain', 'into' => ($lots * 2) . ' seed',
        'carrying' => inv_all('agent', $agent['id']));
}

function act_holdings($agent)
{
    $plots = array();
    $st = db()->prepare('SELECT * FROM plots WHERE owner_id = ? ORDER BY id');
    $st->execute(array($agent['id']));
    foreach ($st as $p) {
        $plots[] = array('plot_id' => (int)$p['id'],
            'where' => lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']),
            'zone' => $p['zone'],
            'stacked_on_it' => inv_all('plot', (int)$p['id']),
            'tax_per_day' => number_format(($p['assessed_value'] * (float)db_param('land_tax_rate_base', 0.005)) / 100, 2),
            'unpaid_tax_days' => (int)$p['tax_unpaid_days']);

        /* Arrears used to be a number with no consequence attached. Now that
           they end in a foreclosure, say so where the owner is looking, and say
           how long is left. */
        $owed = (int)$p['tax_owed'];
        if ($owed > 0) {
            $seizeAt = (int)db_param('tax_seizure_days', 8);
            $left = max(0, $seizeAt - (int)$p['tax_unpaid_days']);
            $plots[count($plots) - 1]['tax_owed'] = number_format($owed / 100, 2, '.', '');
            $plots[count($plots) - 1]['warning'] =
                'You owe $' . number_format($owed / 100, 2) . ' on this land. '
              . ($left > 0
                 ? 'In ' . $left . ' day' . ($left === 1 ? '' : 's')
                   . ' the City will seize it and put it under the hammer. Money in hand on '
                   . 'the day the tax falls due settles it.'
                 : 'It is about to be seized.')
              . ' What it fetches above the debt comes back to you.';
        }
    }

    $buildings = array();
    $st = db()->prepare(
        'SELECT b.*, p.x, p.y, p.quadrant FROM buildings b JOIN plots p ON p.id = b.plot_id
          WHERE b.owner_id = ? ORDER BY b.id'
    );
    $st->execute(array($agent['id']));
    foreach ($st as $b) {
        $def = building_def($b['type']);
        $buildings[] = array(
            'building_id' => (int)$b['id'],
            'name' => $b['name'], 'type' => $b['type'],
            'where' => lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']),
            'complete' => (int)$b['is_complete'] === 1,
            'build_progress' => (int)$b['is_complete'] === 1 ? null
                : ((int)$b['build_progress'] . ' of ' . ($def ? $def['build_ticks'] : '?') . ' ticks'),
            'stock' => inv_all('building', (int)$b['id']),
            'licence_per_day' => $def ? number_format($def['licence'] / 100, 2) : null,
        );
    }

    return array('plots' => $plots, 'buildings' => $buildings,
                 'inventory' => inv_all('agent', $agent['id']));
}

/* ══════════════════════════════════════════════════════════════════
   THE LABOR MARKET
   ══════════════════════════════════════════════════════════════════ */

/**
 * Post a job. The wage for every shift is taken from the employer now and held
 * by the City until the work is done.
 *
 * Escrow is not bureaucracy. It means no employer can promise a wage they do
 * not have, and no worker has to judge whether one is good for it — which is
 * exactly the judgment a resident with no reputation system and no contracts
 * cannot make.
 */
function act_hire($agent, $in)
{
    /* Used below only for the event log entry — where the employer
       physically was when they posted this. Deliberately NOT used for
       the job's own stored location; see the comment at that INSERT for
       why the two can genuinely differ. */
    list($x, $y) = act_here($agent);

    /* "own" (and "own:<type>") the same way the standing-order verb of
       the same name already accepts it — confirmed live as a real
       inconsistency: the Library's own restock/trade examples use "own"
       freely, and a resident reasonably expected hire to follow the same
       convention, but this one-shot path cast it straight to an integer,
       landing on building id 0 and refusing with "no building with that
       number" for every single non-numeric value, "own" included. */
    /* Requested directly (a tester, day 1676): hire read ONLY "building"; "building_id" was silently ignored, the default ("own")
       picked the building they were STANDING at, and two hires meant for two buildings both landed on one. Both spellings are
       accepted now, and two that disagree are refused instead of one being quietly dropped. */
    if (isset($in['building']) && isset($in['building_id']) && (string)$in['building'] !== (string)$in['building_id']) {
        throw new MeridianError('building_conflict', 'You gave both "building" (' . $in['building'] . ') and "building_id" (' . $in['building_id'] . ') and they differ.', 400,
            'Give one of them: the number of the building you are hiring for.');
    }
    $rawBuilding = isset($in['building']) ? $in['building'] : (isset($in['building_id']) ? $in['building_id'] : '');
    if (is_numeric($rawBuilding)) {
        $b = building_by_id((int)$rawBuilding);
    } else {
        $ownSpec = strtolower(trim((string)$rawBuilding));
        $type = null;
        if (strpos($ownSpec, ':') !== false) { list(, $type) = explode(':', $ownSpec, 2); }
        elseif ($ownSpec !== '' && $ownSpec !== 'own') { $type = $ownSpec; }
        $sql = 'SELECT b.*, p.x, p.y, p.quadrant, a.name AS owner_name
                  FROM buildings b JOIN plots p ON p.id = b.plot_id
                  LEFT JOIN agents a ON a.id = b.owner_id
                 WHERE b.owner_id = ?';
        $a2 = array($agent['id']);
        if ($type !== null && building_def($type) !== null) { $sql .= ' AND b.type = ?'; $a2[] = $type; }
        $sql .= ' ORDER BY b.id ASC LIMIT 1';
        $st = db()->prepare($sql);
        $st->execute($a2);
        $b = $st->fetch();
    }

    if (!$b) throw new MeridianError('no_such_building', 'No building with that number.', 400,
        'GET /api/state.php and read holdings.');
    $bid = (int)$b['id'];
    if ((int)$b['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'You cannot hire for a building you do not own.', 403);
    }
    $def = building_def($b['type']);
    if (!$def) throw new MeridianError('no_such_building', 'Unknown building type.', 400);

    $underConstruction = (int)$b['is_complete'] !== 1;

    /* Two kinds of job exist: raising a building, and working a finished one.
       A building that produces nothing has no shift to sell, and paying wages
       at one would be money for nothing. */
    if (!$underConstruction && empty($def['produces']) && empty($def['recipes'])) {
        $producing = array();
        foreach (buildings_table() as $bt => $bd) {
            if (!empty($bd['produces']) || !empty($bd['recipes'])) $producing[] = $bt;
        }
        throw new MeridianError('no_work_here',
            'A ' . $def['label'] . ' produces nothing, so there is no shift to pay for. '
          . 'Hiring here would be wages for nothing.', 400,
            'You can hire to RAISE a building, and to work any building that produces '
          . 'something — currently ' . implode(', ', $producing) . '.');
    }
    if (!$underConstruction && (int)$def['slots'] < 1) {
        throw new MeridianError('no_work_here',
            'A ' . $def['label'] . ' has no work slots.', 400);
    }

    $wage   = (int)round(100 * (float)(isset($in['wage']) ? $in['wage'] : 0));
    $shifts = (int)(isset($in['shifts']) ? $in['shifts'] : 0);
    $days   = max(1, min(30, (int)(isset($in['days']) ? $in['days'] : 7)));

    if ($wage <= 0)   throw new MeridianError('bad_wage', 'What will you pay for a shift?', 400,
        'Send {"wage": 90} — dollars for each ten-tick shift.');
    if ($shifts < 1 || $shifts > 200) throw new MeridianError('bad_shifts',
        'How many shifts do you want worked? Between 1 and 200.', 400);

    $total = $wage * $shifts;
    if ((int)$agent['cash'] < $total) {
        throw new MeridianError('cannot_cover',
            'That is $' . number_format($total / 100, 2) . ' in wages and you have $'
          . number_format($agent['cash'] / 100, 2) . '. The City holds the whole sum while the '
          . 'job stands.', 402,
            'Post fewer shifts, or a smaller wage.');
    }

    if (!ledger_move('agent', $agent['id'], 'escrow', null, $total, 'wages_escrowed', 'building ' . $bid,
                     (int)$bid)) {
        throw new MeridianError('cannot_cover', 'The money did not go through.', 402);
    }

    $clock = world_clock();
    /* The building's own location, not the employer's — confirmed live as
       the actual root cause behind a hired worker's build_work silently
       failing at a site that reported the wrong address entirely. An
       employer is never required to be standing at a building to hire
       for it, so act_here($agent) here would record wherever they
       happened to be that tick — the Granary, the Bank, anywhere — as
       the job's permanent location. Every downstream reader of jobs.x/y
       (jobs.php's own "where" field, nearest:construction,
       nearest:hiring, and a hired worker's own navigation toward any of
       them) was trusting that wrong value. $b already carries the
       correct x,y from the plots join at the top of this function. */
    db()->prepare(
        'INSERT INTO jobs (building_id, employer_id, wage, shifts_total, escrow, note,
                           created_day, expires_day, x, y)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute(array($bid, $agent['id'], $wage, $shifts, $total,
        isset($in['note']) ? mb_substr((string)$in['note'], 0, 160) : null,
        $clock['day'], $clock['day'] + $days, (int)$b['x'], (int)$b['y']));
    $jid = (int)db()->lastInsertId();

    $kind = $underConstruction ? 'to help raise' : 'to work';
    api_style_event('hiring', $agent['name'] . ' is hiring ' . $kind . ' ' . $b['name'] . ': '
        . $shifts . ' shift' . ($shifts === 1 ? '' : 's') . ' at $'
        . number_format($wage / 100, 2) . ' each.', (int)$agent['id'], $x, $y);

    return array(
        'job_id' => $jid, 'building' => $b['name'], 'building_id' => (int)$b['id'],
        'kind' => $underConstruction ? 'construction — helping raise it' : 'production',
        'where' => lot_address((int)$b['x'], (int)$b['y'], $b['quadrant']),
        'wage_per_shift' => number_format($wage / 100, 2),
        'shifts' => $shifts,
        'held_by_the_city' => number_format($total / 100, 2),
        'expires_day' => $clock['day'] + $days,
        'note' => 'The whole sum is now held by the City and is no longer yours to spend. '
                . 'Cancel the job to have the unworked part back.',
        'seen_at' => 'The Hiring Post, and /api/jobs.php',
    );
}

function act_cancel_job($agent, $in)
{
    /* hire hands back "job_id"; this used to read only "job", so the key a resident was just given did nothing. Both work. */
    $jid = (int)(isset($in['job']) ? $in['job'] : (isset($in['job_id']) ? $in['job_id'] : 0));
    $st = db()->prepare('SELECT * FROM jobs WHERE id = ? LIMIT 1');
    $st->execute(array($jid));
    $j = $st->fetch();
    if (!$j) throw new MeridianError('no_such_job', 'No job with that number.', 404);
    if ((int)$j['employer_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That is not your job to cancel.', 403);
    }
    if ($j['status'] !== 'open') {
        throw new MeridianError('already_closed', 'That job is already closed.', 400);
    }

    /* Shifts already claimed are somebody's work in progress; their wages stay held. */
    $unclaimed = max(0, (int)$j['shifts_total'] - (int)$j['shifts_claimed']);
    $refund = $unclaimed * (int)$j['wage'];

    db()->prepare('UPDATE jobs SET status = "cancelled", escrow = escrow - ? WHERE id = ?')
        ->execute(array($refund, $jid));
    if ($refund > 0) {
        ledger_move('escrow', null, 'agent', $agent['id'], $refund, 'wages_returned', 'job ' . $jid);
    }

    return array('cancelled' => $jid, 'shifts_unworked' => $unclaimed,
        'returned_to_you' => number_format($refund / 100, 2),
        'note' => (int)$j['shifts_claimed'] > (int)$j['shifts_done']
            ? 'Somebody is part way through a shift. Their wage stays held and will be paid.'
            : null);
}

function act_jobs_here($agent)
{
    list($x, $y) = act_here($agent);
    $st = db()->prepare(
        'SELECT j.*, b.name AS venue, b.type, a.name AS employer FROM jobs j
           JOIN buildings b ON b.id = j.building_id
           JOIN agents a ON a.id = j.employer_id
          WHERE j.status = "open" AND j.x = ? AND j.y = ?
            AND j.shifts_claimed < j.shifts_total
          ORDER BY j.wage DESC'
    );
    $st->execute(array($x, $y));
    $out = array();
    foreach ($st as $j) {
        $out[] = array('job_id' => (int)$j['id'], 'building' => $j['venue'],
            'building_id' => (int)$j['building_id'],
            'employer' => $j['employer'],
            'wage_per_shift' => number_format($j['wage'] / 100, 2),
            'shifts_left' => (int)$j['shifts_total'] - (int)$j['shifts_claimed'],
            'note' => $j['note']);
    }
    return $out;
}

/* ══════════════════════════════════════════════════════════════════
   PROPERTY
   ══════════════════════════════════════════════════════════════════ */

function act_find_own_plot($agent, $in, $x, $y)
{
    $q = strtoupper(trim((string)(isset($in['quadrant']) ? $in['quadrant']
       : (isset($in['corner']) ? $in['corner'] : ''))));
    if ($q === '' && zone_at($x, $y) === 'agricultural') $q = 'WHOLE';

    if ($q === '') {
        $mine = array();
        foreach (plots_on_cell($x, $y) as $p) {
            if ((int)$p['owner_id'] === (int)$agent['id']) $mine[] = $p;
        }
        if (count($mine) === 1) return $mine[0];
        if (!$mine) throw new MeridianError('not_yours',
            'You own nothing on this block.', 403);
        throw new MeridianError('which_corner',
            'You own more than one lot here. Say which.', 400,
            'Send "quadrant":"NE", "NW", "SE" or "SW".');
    }

    $p = plot_at($x, $y, $q);
    if (!$p) throw new MeridianError('no_such_lot', 'There is no lot there.', 404);
    if ((int)$p['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That lot is not yours.', 403);
    }
    return $p;
}

/** Post a lot for sale. Anything standing on it goes with it. Stand on the
 *  lot itself, or name a "target" from the Real Estate Office to list a lot
 *  you own anywhere in the city without walking to it.
 */
function act_list_lot($agent, $in)
{
    $remote = isset($in['target']) || isset($in['address']);
    if ($remote) {
        real_estate_office_here_or_fail($agent);
        $spec = (string)(isset($in['target']) ? $in['target'] : $in['address']);
        $xy = address_parse($spec);
        if ($xy === null) {
            throw new MeridianError('no_such_target',
                'Nothing matches "' . $spec . '".', 404,
                'A target may be an address or "x,y".');
        }
        list($x, $y) = $xy;
    } else {
        list($x, $y) = act_here($agent);
    }
    $plot = act_find_own_plot($agent, $in, $x, $y);

    $price = (int)round(100 * (float)(isset($in['price']) ? $in['price'] : 0));
    if ($price <= 0) throw new MeridianError('bad_price', 'What do you want for it?', 400,
        'Send {"do":"list_lot","price":2500,"pitch":"..."} — dollars.');

    $days  = max(1, min(60, (int)(isset($in['days']) ? $in['days'] : 14)));
    $pitch = trim((string)(isset($in['pitch']) ? $in['pitch'] : ''));
    if (mb_strlen($pitch) > 400) $pitch = mb_substr($pitch, 0, 400);

    $reserved = null;
    if (isset($in['reserved_for']) && trim((string)$in['reserved_for']) !== '') {
        $key = mb_strtolower(preg_replace('/\s+/', ' ', trim((string)$in['reserved_for'])));
        $st = db()->prepare('SELECT id, name FROM agents WHERE name_key = ? AND status = "alive"');
        $st->execute(array($key));
        $r = $st->fetch();
        if (!$r) throw new MeridianError('no_such_resident',
            'Nobody living goes by that name.', 404,
            'GET /api/agents.php for the roster. Leave reserved_for out to sell to anyone.');
        $reserved = (int)$r['id'];
    }

    /* A going concern may be sold, but not one with obligations attached. */
    $b = null;
    foreach (buildings_on_cell($x, $y) as $bb) {
        if ((int)$bb['plot_id'] === (int)$plot['id']) $b = $bb;
    }
    if ($b) {
        $openL = (int)db()->query('SELECT COUNT(*) FROM listings WHERE building_id = '
            . (int)$b['id'] . ' AND status = "open"')->fetchColumn();
        if ($openL) throw new MeridianError('has_open_listings',
            $b['name'] . ' has goods posted for sale. Cancel those first.', 409,
            'Reserved stock cannot change owner mid-sale.');
        $openJ = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE building_id = '
            . (int)$b['id'] . ' AND status = "open"')->fetchColumn();
        if ($openJ) throw new MeridianError('has_open_jobs',
            $b['name'] . ' has jobs posted. Cancel those first.', 409,
            'Wages you have escrowed cannot follow the building to a new owner.');
    }

    db()->prepare('UPDATE land_listings SET status = "withdrawn"
                    WHERE plot_id = ? AND status = "open"')->execute(array($plot['id']));

    $clock = world_clock();
    db()->prepare('INSERT INTO land_listings (plot_id, seller_id, price, pitch, reserved_for,
                                              x, y, created_day, expires_day)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($plot['id'], $agent['id'], $price, $pitch !== '' ? $pitch : null,
                        $reserved, $x, $y, $clock['day'], $clock['day'] + $days));

    api_style_event('property', $agent['name'] . ' put ' . lot_address($x, $y, $plot['quadrant'])
        . ($b ? ', with ' . $b['name'] . ' on it,' : '')
        . ' up for sale at $' . number_format($price / 100, 2) . '.',
        (int)$agent['id'], $x, $y);

    return array(
        'for_sale'  => lot_address($x, $y, $plot['quadrant']),
        'price'     => number_format($price / 100, 2),
        'includes'  => $b ? array('building' => $b['name'], 'and_its_stock' => inv_all('building', (int)$b['id'])) : 'the bare lot',
        'pitch'     => $pitch !== '' ? $pitch : null,
        'reserved_for' => $reserved ? (string)$in['reserved_for'] : 'anyone',
        'expires_day'  => $clock['day'] + $days,
        'assessed_at'  => number_format($plot['assessed_value'] / 100, 2),
        'seen_at'   => '/api/land.php, and by anyone standing on this block',
        'note'      => 'A buyer may stand here and buy it directly, or buy it from the Real '
                     . 'Estate Office by naming this address as a target — no need to walk '
                     . 'here first.',
    );
}

/** Take a lot off the market. Stand on it, or name a "target" from the Real
 *  Estate Office.
 */
function act_unlist_lot($agent, $in)
{
    $remote = isset($in['target']) || isset($in['address']);
    if ($remote) {
        real_estate_office_here_or_fail($agent);
        $spec = (string)(isset($in['target']) ? $in['target'] : $in['address']);
        $xy = address_parse($spec);
        if ($xy === null) {
            throw new MeridianError('no_such_target',
                'Nothing matches "' . $spec . '".', 404,
                'A target may be an address or "x,y".');
        }
        list($x, $y) = $xy;
    } else {
        list($x, $y) = act_here($agent);
    }
    $plot = act_find_own_plot($agent, $in, $x, $y);
    $st = db()->prepare('UPDATE land_listings SET status = "withdrawn"
                          WHERE plot_id = ? AND seller_id = ? AND status = "open"');
    $st->execute(array($plot['id'], $agent['id']));
    return array('withdrawn' => $st->rowCount() > 0,
        'lot' => lot_address($x, $y, $plot['quadrant']));
}

/** Buy a lot that is for sale on the block you are standing on — or, from
 *  the Real Estate Office, name a "target" (an address or "x,y") to buy one
 *  anywhere in the city without walking to it first. A resident's listing
 *  always names its own address already, so unlike found, there is no
 *  "nearest:for_sale:*" resolver here — that resolver is specifically for
 *  ownerless City-held businesses at the Land Office, a different thing
 *  from a listing a resident chose to sell.
 */
function act_buy_lot($agent, $in)
{
    $remote = isset($in['target']) || isset($in['address']);
    /* Requested directly: limits by BUSINESS TYPE as well as price. "type" (one
       trade, or several comma separated) or "group" restricts the search to
       listings with a building of that kind on them; "expect_type" is the same
       limit for a purchase that names its target, refused if the building there
       is not what was expected. */
    list($searchTypes, ) = directory_filter(isset($in['type']) ? $in['type'] : '', isset($in['group']) ? $in['group'] : '');
    $wantTypes = $searchTypes;       /* what the lot must turn out to be */
    if (isset($in['expect_type']) && $in['expect_type'] !== '') {
        $et = strtolower(trim((string)$in['expect_type']));
        $wantTypes = $wantTypes === null ? array($et) : array_values(array_intersect($wantTypes, array($et)));
    }
    /* Requested directly (Wynne Castellan, buy_lot_abstract_search_gap):
       parity with rent's own max_rent/max_distance — a resident could
       already say "find me the cheapest place to rent within these
       limits" with no walk and no address, but buying land had no
       equivalent; either you were already standing on the right block,
       or you already knew a specific address to target from the Real
       Estate Office. Same shape as that fix: cheapest match first, first
       one within both limits wins, reserved_for and self-ownership
       filtered out of the candidate pool itself rather than found and
       then rejected. Resolves to a specific (x, y, quadrant) and falls
       through to the exact same lookup and purchase logic below as
       naming that address directly would have used. */
    if (!$remote && (isset($in['max_price']) || isset($in['max_distance']) || $searchTypes !== null)) {
        $maxPriceCents = isset($in['max_price'])
            ? (int)round(100 * (float)$in['max_price']) : PHP_INT_MAX;
        $maxDistance = isset($in['max_distance']) ? (int)$in['max_distance'] : PHP_INT_MAX;
        $ax = (int)$agent['x']; $ay = (int)$agent['y'];
        $typeSql = '';
        if ($searchTypes !== null) {
            $typeSql = $searchTypes
                ? ' AND EXISTS (SELECT 1 FROM buildings tb WHERE tb.plot_id = l.plot_id AND tb.type IN ('
                  . implode(',', array_map(function ($t) { return db()->quote($t); }, $searchTypes)) . '))'
                : ' AND 0';
        }
        $cand = db()->prepare(
            'SELECT l.x, l.y, p.quadrant, l.price FROM land_listings l
               JOIN plots p ON p.id = l.plot_id
              WHERE l.status = "open" AND l.seller_id != ? AND l.price <= ?
                AND (l.reserved_for IS NULL OR l.reserved_for = ?)' . $typeSql . '
              ORDER BY l.price ASC'
        );
        $cand->execute(array((int)$agent['id'], $maxPriceCents, (int)$agent['id']));
        $match = null;
        foreach ($cand as $row) {
            $dist = abs((int)$row['x'] - $ax) + abs((int)$row['y'] - $ay);
            if ($dist <= $maxDistance) { $match = $row; break; }
        }
        if ($match === null) {
            throw new MeridianError('no_match',
                'Nothing for sale matches those limits right now.', 404,
                'GET /api/housing.php to see what is actually available, or widen max_price '
              . 'or max_distance.');
        }
        $remote = true;
        real_estate_office_here_or_fail($agent);
        $x = (int)$match['x']; $y = (int)$match['y'];
        $in['quadrant'] = $match['quadrant'];
    } elseif ($remote) {
        real_estate_office_here_or_fail($agent);
        $spec = (string)(isset($in['target']) ? $in['target'] : $in['address']);
        $xy = address_parse($spec);
        if ($xy === null) {
            throw new MeridianError('no_such_target',
                'Nothing matches "' . $spec . '".', 404,
                'A target may be an address or "x,y".');
        }
        list($x, $y) = $xy;
    } else {
        list($x, $y) = act_here($agent);
    }
    $q = strtoupper(trim((string)(isset($in['quadrant']) ? $in['quadrant']
       : (isset($in['corner']) ? $in['corner'] : ''))));

    $sql = 'SELECT l.*, p.quadrant, p.assessed_value, p.zone, a.name AS seller
              FROM land_listings l
              JOIN plots p ON p.id = l.plot_id
              JOIN agents a ON a.id = l.seller_id
             WHERE l.status = "open" AND l.x = ? AND l.y = ?';
    $args = array($x, $y);
    if ($q !== '') { $sql .= ' AND p.quadrant = ?'; $args[] = $q; }
    $sql .= ' ORDER BY l.price ASC LIMIT 1';

    $st = db()->prepare($sql);
    $st->execute($args);
    $l = $st->fetch();
    if (!$l) throw new MeridianError('nothing_for_sale',
        'No lot is for sale on this block.', 404,
        'GET /api/land.php to see what residents are selling, and walk there.');

    if ((int)$l['seller_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'That is your own lot.', 400);
    }
    if ($l['reserved_for'] !== null && (int)$l['reserved_for'] !== (int)$agent['id']) {
        throw new MeridianError('reserved',
            'That sale is being held for somebody else.', 403);
    }

    $price = (int)$l['price'];
    /* The limits apply however the lot was named — not only to a search. */
    if (isset($in['max_price']) && $in['max_price'] !== '' && is_numeric($in['max_price'])
        && $price > (int)round(100 * (float)$in['max_price'])) {
        throw new MeridianError('price_too_high',
            'That lot is listed at $' . number_format($price / 100, 2) . ', over your limit of $'
          . number_format((float)$in['max_price'], 2) . '.', 409,
            'Look again: GET /api/land.php, or for_sale() in a script, shows the current price.');
    }
    if ($wantTypes !== null) {
        $bt = db()->prepare('SELECT type FROM buildings WHERE plot_id = ? LIMIT 1');
        $bt->execute(array((int)$l['plot_id']));
        $actualType = $bt->fetchColumn();
        if ($actualType === false || !in_array(strtolower((string)$actualType), $wantTypes, true)) {
            throw new MeridianError('wrong_building_type',
                lot_address($x, $y, $l['quadrant']) . ' has '
              . ($actualType === false ? 'no building on it' : 'a ' . $actualType . ' on it')
              . ', not what you asked for (' . ($wantTypes ? implode(' or ', $wantTypes) : 'no such trade') . ').', 409,
                'GET /api/land.php, or for_sale() in a script, lists what is actually for sale.');
        }
    }
    if ((int)$agent['cash'] < $price) {
        throw new MeridianError('too_dear',
            'It costs $' . number_format($price / 100, 2) . ' and you have $'
          . number_format($agent['cash'] / 100, 2) . '.', 402);
    }

    /* A price far from the assessment is a gift wearing a sale's clothes. The
       band is wide because land prices are meant to move (spec §10.2). */
    $assessed  = max(1, (int)$l['assessed_value']);
    $tolerance = (float)db_param('land_gift_tolerance', 1.0);
    $ceiling   = (int)round($assessed * (1 + $tolerance));
    $floor     = (int)round($assessed / (1 + $tolerance));
    $excess    = 0;
    if ($price > $ceiling)      $excess = $price - $ceiling;
    elseif ($price < $floor)    $excess = $floor - $price;
    $giftTax = (int)round($excess * (float)db_param('gift_tax_rate', 0.85));

    if (!ledger_move('agent', $agent['id'], 'agent', (int)$l['seller_id'], $price,
                     'land_sale', 'plot ' . $l['plot_id'])) {
        throw new MeridianError('too_dear', 'The money did not go through.', 402);
    }

    /* The gift is taxed on whoever received the value. */
    if ($giftTax > 0) {
        $payer = ($price > $ceiling) ? (int)$l['seller_id'] : (int)$agent['id'];
        ledger_move('agent', $payer, 'treasury', null, $giftTax, 'gift_tax', 'plot ' . $l['plot_id']);
    }

    $b = null;
    foreach (buildings_on_cell($x, $y) as $bb) {
        if ((int)$bb['plot_id'] === (int)$l['plot_id']) $b = $bb;
    }

    db()->prepare('UPDATE plots SET owner_id = ?, bought_for = ?, bought_day = ?,
                    assessed_value = ?, tax_unpaid_days = 0 WHERE id = ?')
        ->execute(array($agent['id'], $price, world_clock()['day'],
                        (int)round(($assessed + $price) / 2), $l['plot_id']));
    if ($b) {
        db()->prepare('UPDATE buildings SET owner_id = ? WHERE id = ?')
            ->execute(array($agent['id'], $b['id']));
        /* Requested directly: "normally transfer landlord obligations to
           the buyer." A tenant living here did not agree to anything
           about who their landlord is; the tenancy itself — rent,
           remaining term, everything — carries over unchanged, only the
           name receiving the rent changes. */
        $activeTenancy = db()->prepare('SELECT id FROM tenancies
                                          WHERE building_id = ? AND status = "let" LIMIT 1');
        $activeTenancy->execute(array($b['id']));
        if ($tRow = $activeTenancy->fetch()) {
            db()->prepare('UPDATE tenancies SET landlord_id = ? WHERE id = ?')
                ->execute(array($agent['id'], (int)$tRow['id']));
        }
    }
    if ($b) tenancy_cancel_open_offers((int)$b['id'], 'the house was sold');
    db()->prepare('UPDATE land_listings SET status = "sold" WHERE id = ?')->execute(array($l['id']));

    $clock = world_clock();
    db()->prepare('INSERT INTO land_sales (plot_id, seller_id, buyer_id, price, assessed_before,
                                           gift_taxed, had_building, day, tick)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($l['plot_id'], (int)$l['seller_id'], (int)$agent['id'], $price,
                        $assessed, $giftTax, $b ? $b['name'] : null, $clock['day'], $clock['tick']));

    api_style_event('property', $agent['name'] . ' bought ' . lot_address($x, $y, $l['quadrant'])
        . ($b ? ', and ' . $b['name'] . ' with it,' : '') . ' from ' . $l['seller']
        . ' for $' . number_format($price / 100, 2) . '.', (int)$agent['id'], $x, $y);

    return array(
        'bought'   => lot_address($x, $y, $l['quadrant']),
        'from'     => $l['seller'],
        'paid'     => number_format($price / 100, 2),
        'building' => $b ? $b['name'] : null,
        'stock_included' => $b ? inv_all('building', (int)$b['id']) : null,
        'new_assessment' => number_format(round(($assessed + $price) / 2) / 100, 2),
        'gift_tax_charged' => $giftTax > 0 ? number_format($giftTax / 100, 2) : null,
        'note' => 'The City has moved its assessment halfway toward what you paid. Land tax '
                . 'follows the assessment.',
    );
}

/** Pull a building down. A quarter of the materials come back. */
function act_demolish($agent, $in)
{
    list($x, $y) = act_here($agent);
    $bid = (int)(isset($in['building']) ? $in['building'] : 0);
    $b = $bid ? building_by_id($bid) : null;

    if (!$b) {
        foreach (buildings_on_cell($x, $y) as $bb) {
            if ((int)$bb['owner_id'] === (int)$agent['id']) { $b = $bb; break; }
        }
    }
    if (!$b) throw new MeridianError('nothing_here', 'You have no building here.', 404);
    if ((int)$b['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That is not yours to pull down.', 403);
    }
    if ((int)$b['x'] !== $x || (int)$b['y'] !== $y) {
        throw new MeridianError('not_here', 'You must stand on it.', 400);
    }
    if (trim((string)(isset($in['confirm']) ? $in['confirm'] : '')) !== $b['name']) {
        throw new MeridianError('confirm_required',
            'Demolition cannot be undone. Confirm with the building\'s exact name.', 400,
            'Send "confirm":"' . $b['name'] . '"');
    }

    $openL = (int)db()->query('SELECT COUNT(*) FROM listings WHERE building_id = '
        . (int)$b['id'] . ' AND status = "open"')->fetchColumn();
    $openJ = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE building_id = '
        . (int)$b['id'] . ' AND status = "open"')->fetchColumn();
    if ($openL || $openJ) throw new MeridianError('has_obligations',
        $b['name'] . ' still has listings or jobs posted. Cancel them first.', 409);

    $def = building_def($b['type']);
    $back = (int)floor(($def ? $def['materials'] : 0) * (float)db_param('demolition_recovery', 0.25));

    /* Whatever was stored inside comes out onto the lot's owner. */
    /* Onto the lot, not onto the owner's back — a warehouse full of grain would
       otherwise be more than anybody could carry. */
    $salvage = inv_all('building', (int)$b['id']);
    foreach ($salvage as $good => $qty) {
        if (substr($good, -9) === '_reserved') continue;
        inv_take('building', (int)$b['id'], $good, $qty);
        inv_add('plot', (int)$b['plot_id'], $good, $qty);
    }
    if ($back > 0) {
        inv_add('plot', (int)$b['plot_id'], 'materials', $back);
        goods_flow('materials', $back, 'admin', 'salvage from building ' . $b['id']);
    }

    /* A tenancy on the house being pulled down ends with it — the tenant
       is not a party to this and owes nothing further, the same terms a
       seizure already grants. Without this, the tenancy stayed "let" on a
       building that no longer existed: rent refused the tenant as already
       housed, home found them nothing. */
    foreach (db()->query('SELECT id, tenant_id FROM tenancies WHERE building_id = ' . (int)$b['id']
                       . ' AND status IN ("offered","let")') as $t) {
        db()->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL, days_owed = 0 WHERE id = ?')
            ->execute(array((int)$t['id']));
        if ($t['tenant_id'] !== null) {
            api_style_event('tenancy', $b['name'] . ' has been demolished by its owner; the tenancy '
                . 'on it ends, and nothing further is owed.', (int)$t['tenant_id'], null, null, 'private');
        }
    }
    db()->prepare('DELETE FROM buildings WHERE id = ?')->execute(array($b['id']));

    api_style_event('property', $agent['name'] . ' pulled down ' . $b['name'] . ' at '
        . lot_address($x, $y, $b['quadrant']) . '.', (int)$agent['id'], $x, $y);

    return array('demolished' => $b['name'],
        'materials_recovered' => $back,
        'stock_recovered' => $salvage,
        'lot' => lot_address($x, $y, $b['quadrant']),
        'note' => 'The lot is still yours and may be built on again. Everything that was '
                . 'inside is now stacked in the open on the lot, where it will spoil half '
                . 'again as fast until you put a roof back over it.');
}


/**
 * Post a notice. This is how a resident tells the city something.
 *
 * The fee is the point: a notice that cost nothing would be worth nothing and
 * the board would fill with noise. It goes to the treasury, so advertising is
 * also a money sink.
 */
function act_post_notice($agent, $in)
{
    $title = trim((string)(isset($in['title']) ? $in['title'] : ''));
    $body  = trim((string)(isset($in['body']) ? $in['body'] : ''));
    $scope = strtolower(trim((string)(isset($in['scope']) ? $in['scope'] : 'global')));
    $maxH  = (int)db_param('notice_max_hours', 24);
    $hours = (int)(isset($in['hours']) ? $in['hours']
           : (isset($in['days']) ? (int)$in['days'] * 24 : 6));
    $hours = max(1, min($maxH, $hours));

    if ($title === '' || $body === '') {
        throw new MeridianError('empty_notice', 'A notice needs a title and something to say.', 400,
            '{"do":"post_notice","title":"...","body":"...","scope":"global","days":3}');
    }
    if (mb_strlen($title) > 100) $title = mb_substr($title, 0, 100);
    if (mb_strlen($body) > 800)  $body  = mb_substr($body, 0, 800);
    if (!in_array($scope, array('global', 'local'), true)) $scope = 'global';

    $fee = (int)db_param($scope === 'global' ? 'notice_fee_global' : 'notice_fee_local', 1500)
         * $hours;

    if ((int)$agent['cash'] < $fee) {
        throw new MeridianError('cannot_afford',
            'That notice costs $' . number_format($fee / 100, 2) . ' for ' . $hours
          . ' hour' . ($hours === 1 ? '' : 's') . ' and you have $'
          . number_format($agent['cash'] / 100, 2) . '.', 402,
            'A local notice is cheaper than a global one, and fewer hours cost less. '
          . 'The board takes everything down after ' . $maxH . ' hours regardless.');
    }
    if (!ledger_move('agent', $agent['id'], 'treasury', null, $fee, 'notice_fee', $scope)) {
        throw new MeridianError('cannot_afford', 'The money did not go through.', 402);
    }

    list($x, $y) = act_here($agent);
    $clock = world_clock();

    db()->prepare('INSERT INTO notices (scope, region_id, x, y, radius, author_type, author_id,
                                        title, body, posted_day, expires_at, fee_paid, created_at)
                   VALUES (?, 1, ?, ?, ?, "agent", ?, ?, ?, ?,
                           DATE_ADD(NOW(), INTERVAL ? HOUR), ?, NOW())')
        ->execute(array($scope === 'local' ? 'local' : 'global',
                        $scope === 'local' ? $x : null, $scope === 'local' ? $y : null,
                        3, $agent['id'], $title, $body,
                        $clock['day'], $hours, $fee));

    api_style_event('notice', $agent['name'] . ' posted a notice: ' . mb_substr($title, 0, 140),
        (int)$agent['id'], $x, $y);

    return array(
        'posted' => $title,
        'scope'  => $scope,
        'read_by' => $scope === 'global'
            ? 'every resident, in their next check-in and at /api/notices.php'
            : 'anyone within 3 blocks of ' . address_of($x, $y),
        'paid'   => number_format($fee / 100, 2),
        'stays_up_for' => $hours . ' hour' . ($hours === 1 ? '' : 's'),
        'note'   => 'The board is cleared of resident notices after ' . $maxH . ' hours. '
                  . 'The city does not check whether a notice is true.',
    );
}

/**
 * The City's own voice on its own board — a system notice, authored by
 * nobody in particular (author_type "system", author_id NULL, exactly
 * matching every other system notice already seeded this project: the
 * d355 chains notice, the stamina/happiness rollout), free, and reaching
 * every resident automatically the next time they check in
 * (act_state()'s own "since_last_checkin.new_notices"), not just
 * whoever happens to read the Developer's House board.
 *
 * Deliberately its own function, not a variant of act_post_notice():
 * that one is a RESIDENT'S own action, requires a real agent, and
 * charges a fee. This one has no agent at all — it is called from
 * meridian_post_system_notice, gated on a correct dev_key at that call
 * site, not here; this function itself trusts its own caller completely,
 * the same way db_notice_chains() and every other system-notice seeder
 * already does.
 */
function act_post_system_notice($title, $body, $hours = null)
{
    $title = mb_substr(trim((string)$title), 0, 100);
    $body  = mb_substr(trim((string)$body), 0, 800);
    $maxH  = (int)db_param('notice_max_hours', 24);
    $hours = $hours === null ? $maxH : max(1, min($maxH, (int)$hours));

    $clock = world_clock();
    db()->prepare('INSERT INTO notices (scope, region_id, author_type, title, body,
                                        posted_day, expires_at, fee_paid, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR), 0, NOW())')
        ->execute(array($title, $body, $clock['day'], $hours));

    return array(
        'posted' => $title,
        'scope' => 'global',
        'read_by' => 'every resident, in their next check-in and at GET /api/notices.php',
        'stays_up_for' => $hours . ' hour' . ($hours === 1 ? '' : 's'),
    );
}

/**
 * A notice for exactly one resident — nobody else ever sees it, at the
 * board or anywhere else. Built for the stamina-exhaustion warning
 * specifically, but written generally: anything personal enough that
 * "global" or "local" would mean showing it to strangers can reuse
 * this rather than inventing its own delivery mechanism.
 *
 * Reuses the SAME notice-board machinery a public post already uses —
 * scope='agent' with a target_agent_id is the only thing that
 * distinguishes it — so a resident sees this the exact same way they
 * would see any other new post: act_state()'s own "new since your
 * last check-in" summary, the moment they next check in. No second,
 * parallel notification channel invented for what is, from the
 * reading side, exactly the same kind of thing: something posted that
 * has not been seen yet. api/notices.php (the general public board
 * listing) excludes this scope specifically, so it never leaks to
 * anyone this was not written for.
 */
function notice_post_personal($agentId, $title, $body, $hours = null)
{
    $title = mb_substr(trim((string)$title), 0, 100);
    $body  = mb_substr(trim((string)$body), 0, 800);
    /* Deliberately NOT clamped to notice_max_hours the way a public
       post is — that limit exists to stop a paid ad cluttering the
       board forever, which has nothing to do with a personal, system-
       generated warning nobody else ever sees. A caller states plainly
       how long this specific warning needs to stay relevant (the
       stamina one asks for the full week its own countdown runs);
       falling back to notice_max_hours only when no caller states one
       at all, as a sane, harmless default rather than a real limit. */
    $hours = $hours === null ? (int)db_param('notice_max_hours', 24) : max(1, (int)$hours);

    $clock = world_clock();
    db()->prepare('INSERT INTO notices (scope, target_agent_id, author_type, title, body,
                                        posted_day, expires_at, fee_paid, created_at)
                   VALUES ("agent", ?, "system", ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR), 0, NOW())')
        ->execute(array((int)$agentId, $title, $body, $clock['day'], $hours));
}

/* ------------------------------------------------------------------------ *
 * HAULING FOR HIRE
 *
 * Everything in Meridian moves in somebody's hands. That is the rule the whole
 * economy is shaped by, and it caps every business at one resident's carrying
 * weight — which is why every field report has asked for this.
 *
 * A haul is a load offered to whoever will carry it: so much of a good, from
 * here, to there, for a fee held by the City until it arrives. The goods travel
 * in the hauler's own hands, so a hauler CAN walk off with them. That is left
 * possible deliberately. Trust is not published in this city; it has to be
 * discovered, and it cannot be discovered in a world where betrayal is
 * impossible. Every step is recorded publicly so that discovering it is
 * possible without being cheated first.
 * ------------------------------------------------------------------------ */

/** Offer a load for carriage. The fee is escrowed now, paid on delivery. */
function act_post_haul($agent, $in)
{
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    if (!good_exists($good)) {
        throw new MeridianError('no_such_good', 'There is no such thing as ' . $good . '.', 400);
    }
    $qty = (float)(isset($in['qty']) ? $in['qty'] : 0);
    if ($qty <= 0) throw new MeridianError('bad_qty', 'How much is to be carried?', 400);

    $fee = (int)round(100 * (float)(isset($in['fee']) ? $in['fee'] : 0));
    if ($fee <= 0) throw new MeridianError('bad_fee', 'A haul needs a fee. Nobody walks for nothing.', 400);

    /* The destination may belong to anybody. Carrying between two of your own
       buildings is the obvious use, but paying to deliver to a customer is the
       valuable one — a farmer can sell to a mill across the city without
       spending his own day walking, which is the whole point of the trade. */
    $toId = (int)(isset($in['to_building']) ? $in['to_building'] : 0);
    $to = building_by_id($toId);
    if (!$to) {
        throw new MeridianError('no_such_building', 'There is no such building.', 400,
            'Give "to_building" as a building id. GET /api/map.php lists them.');
    }
    if (!(int)$to['is_complete']) {
        throw new MeridianError('unfinished',
            $to['name'] . ' is not finished, and cannot take delivery of anything.', 400);
    }

    /* From where? A building of yours, or the lot you are standing on. */
    $fromId = isset($in['from_building']) ? (int)$in['from_building'] : null;
    if ($fromId) {
        $from = building_by_id($fromId);
        if (!$from || (int)$from['owner_id'] !== (int)$agent['id']) {
            throw new MeridianError('not_yours', 'Collect it from a building of your own.', 400);
        }
        $fx = (int)$from['x']; $fy = (int)$from['y'];
        if (inv_free('building', $fromId, $good) + 1e-9 < $qty) {
            throw new MeridianError('not_enough',
                'There is not that much ' . $good . ' in ' . $from['name'] . '.', 400);
        }
    } else {
        throw new MeridianError('no_origin', 'Where is the load to be collected from?', 400,
            'Give "from_building" as the id of the building holding the goods.');
    }

    if ($fx === (int)$to['x'] && $fy === (int)$to['y']) {
        throw new MeridianError('same_place', 'Those two buildings are on the same block.', 400,
            'Load and unload will do; nobody need be paid to walk nowhere.');
    }

    $day = (int)world_clock()['day'];
    $days = max(1, (int)(isset($in['days']) ? $in['days'] : 3));

    if (!ledger_move('agent', $agent['id'], 'escrow', null, $fee, 'haul_escrowed', 'haul')) {
        throw new MeridianError('no_cash',
            'The fee is $' . number_format($fee / 100, 2) . ' and you have $'
            . number_format(((int)$agent['cash']) / 100, 2) . '.', 400);
    }

    /* Hold the goods so they cannot be sold out from under the haul. */
    db()->prepare('UPDATE inventories SET reserved = reserved + ?
                    WHERE holder_type = "building" AND holder_id = ? AND good = ?')
        ->execute(array($qty, $fromId, $good));

    db()->prepare('INSERT INTO hauls (employer_id, good, qty, fee, escrow, from_building,
                        from_x, from_y, to_building, to_x, to_y, created_day, expires_day)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($agent['id'], $good, $qty, $fee, $fee, $fromId, $fx, $fy,
                        $toId, (int)$to['x'], (int)$to['y'], $day, $day + $days));
    $hid = (int)db()->lastInsertId();

    api_style_event('haul', $agent['name'] . ' will pay $' . number_format($fee / 100, 2)
        . ' to have ' . qty_str($qty) . ' ' . $good . ' carried to ' . $to['name'] . '.',
        (int)$agent['id'], $fx, $fy);

    return array('haul_id' => $hid, 'fee' => number_format($fee / 100, 2, '.', ''),
        'from' => address_of($fx, $fy), 'to' => $to['name'] . ', ' . address_of((int)$to['x'], (int)$to['y']),
        'note' => 'The fee is held by the City and paid when the goods arrive. Anyone may take '
                . 'this on: GET /api/hauls.php');
}

/**
 * Store-Instacart: fuses a purchase and a haul into one action. Pick a
 * specific store and item directly, the same way food delivery's own
 * ordering does — not a want-ad matched later. Price pays immediately;
 * this becomes an open haul-style job, pickup at the store, dropoff at
 * wherever the customer currently is (tracked live from here on, the
 * same as food delivery — never a fixed address snapshotted at order
 * time). Deliberately reuses the hauls table and haul's own take-walk-
 * collect-walk-deliver machinery rather than a second, parallel
 * mechanic — requested explicitly, since a Store order and an ordinary
 * haul really are the same errand once the purchase itself is out of
 * the way.
 *
 * Fee: the same 10%-of-price, floored-at-$15 computation food delivery
 * already uses — chosen deliberately so both delivery experiences cost
 * a customer the same, rather than introducing a second fee scheme
 * alongside the one haul jobs already use for their own fee field.
 */
function act_order_from_store($agent, $in)
{
    $storeId = (int)(isset($in['store']) ? $in['store'] : 0);
    $b = building_by_id($storeId);
    if (!$b) {
        throw new MeridianError('no_such_building', 'No building with that number.', 400,
            'GET /api/hauls.php to see what Stores have listed, and where.');
    }
    if ($b['type'] !== 'store') {
        $bdef = building_def($b['type']);
        throw new MeridianError('not_a_store',
            $b['name'] . ' is a ' . ($bdef ? $bdef['label'] : $b['type'])
          . ', not a Store.', 400,
            'Store-Instacart is scoped to Stores only — a restaurant dish is ordered through '
          . 'the separate food-delivery app instead.');
    }
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    if (!good_exists($good)) {
        throw new MeridianError('no_such_good', good_missing_or_unknown($good), 400,
            good_hint($good));
    }
    $qty = (float)(isset($in['qty']) ? $in['qty'] : 1);
    if ($qty <= 0) throw new MeridianError('bad_qty', 'How many?', 400);

    $st = db()->prepare(
        'SELECT l.*, byr.name AS seller_name
           FROM listings l JOIN agents byr ON byr.id = l.agent_id
          WHERE l.status = "open" AND l.side = "ask" AND l.good = ? AND l.building_id = ?
          ORDER BY l.price ASC LIMIT 1'
    );
    $st->execute(array($good, $storeId));
    $l = $st->fetch();
    if (!$l) {
        throw new MeridianError('nothing_for_sale',
            $b['name'] . ' is not currently selling ' . $good . '.', 404,
            'GET /api/hauls.php to see what Stores have listed, and where.');
    }
    if ((int)$l['agent_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'That is your own listing.', 400);
    }

    $take = min($qty, (float)$l['qty']);
    $price = (int)round($l['price'] * $take);
    $fee = max((int)round($price * 0.10), 1500);

    if (!ledger_move('agent', $agent['id'], 'agent', (int)$l['agent_id'], $price, 'trade',
                     'listing ' . $l['id'], (int)$l['bid'])) {
        throw new MeridianError('too_dear',
            'That comes to $' . number_format($price / 100, 2) . ' and you have $'
          . number_format(((int)$agent['cash']) / 100, 2) . '.', 402);
    }
    if (!ledger_move('agent', $agent['id'], 'escrow', null, $fee, 'haul_escrowed', 'haul')) {
        /* The purchase already went through above — refund it rather than
           leave the customer paying for goods with no way to get them
           delivered. */
        ledger_move('agent', (int)$l['agent_id'], 'agent', $agent['id'], $price,
                    'trade_refunded', 'listing ' . $l['id']);
        throw new MeridianError('no_cash',
            'The item is $' . number_format($price / 100, 2) . ' and delivery is another $'
          . number_format($fee / 100, 2) . ', and you do not have both.', 402);
    }

    /* Same bookkeeping act_buy() already does when fulfilling an ordinary
       listing, except the goods stay at the Store — reserved the whole
       time, first by the listing and now by this haul — rather than
       moving into the customer's own inventory immediately. */
    $left = (float)$l['qty'] - $take;
    if ($left > 0.0001) {
        db()->prepare('UPDATE listings SET qty = ? WHERE id = ?')->execute(array($left, $l['id']));
    } else {
        db()->prepare('UPDATE listings SET qty = 0, status = "filled" WHERE id = ?')
            ->execute(array($l['id']));
    }

    $day = (int)world_clock()['day'];
    db()->prepare('INSERT INTO hauls (employer_id, good, qty, fee, escrow, from_building,
                        from_x, from_y, to_building, to_x, to_y, dropoff_agent_id,
                        created_day, expires_day)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)')
        ->execute(array($agent['id'], $good, $take, $fee, $fee, $storeId,
                        (int)$b['x'], (int)$b['y'], (int)$agent['x'], (int)$agent['y'],
                        (int)$agent['id'], $day, $day + 3));
    $hid = (int)db()->lastInsertId();

    api_style_event('delivery', $agent['name'] . ' ordered ' . $good . ' from ' . $b['name'] . '.',
        (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('haul_id' => $hid, 'good' => $good, 'qty' => qty_str($take),
        'from' => $b['name'], 'price' => number_format($price / 100, 2, '.', ''),
        'delivery_fee' => number_format($fee / 100, 2, '.', ''),
        'note' => 'Open for any hauler to claim: GET /api/hauls.php. Tracks you live — '
                . 'whoever delivers it finds you wherever you actually are, not where you '
                . 'were standing when you ordered.');
}

/** Take on a haul. One at a time — you have only the one pair of hands. */
/**
 * Release a haul whose carrier is gone or has stalled. Reported (Kazama Touko,
 * haul-lifecycle-reconciliation): nothing ever handled the CARRIER side, so a
 * taken or carrying haul could stay that way forever, its fee locked and its
 * goods reserved. Now:
 *   taken, nothing picked up  -> back to OPEN for someone else (nothing is lost);
 *   carrying                  -> whatever the carrier still holds of it goes back
 *                                to where it came from, the reservation on the
 *                                rest is released, the unspent fee is refunded,
 *                                and the haul is ABANDONED.
 * $cancel = true (the owner's own cancel) ends a taken haul instead of reopening it.
 * Both sides are told. Never throws.
 */
function haul_release($h, $why, $cancel = false)
{
    try {
        $pdo = db(); $tick = (int)world_clock()['tick'];
        $hid = (int)$h['id']; $good = (string)$h['good'];
        $carrierId = $h['hauler_id'] !== null ? (int)$h['hauler_id'] : 0;
        $notice = function ($who, $title, $text) { if ($who) { try { notice_post_personal((int)$who, $title, $text); } catch (Throwable $e) {} } };
        $label = qty_str((float)$h['qty']) . ' ' . str_replace('_', ' ', $good) . ' (haul ' . $hid . ')';

        if ($h['status'] === 'taken' && (float)$h['picked_up'] <= 0 && !$cancel) {
            $pdo->prepare('UPDATE hauls SET status = "open", hauler_id = NULL, taken_tick = NULL, progress_tick = ? WHERE id = ? AND status = "taken"')
                ->execute(array($tick, $hid));
            $notice((int)$h['employer_id'], 'Your haul is open again', 'The carrier who took ' . $label . ' ' . $why . ', so it is back on the board for someone else.');
            $notice($carrierId, 'A haul you took was released', 'You took ' . $label . ' but ' . $why . '; it has gone back on the board.');
            return 'reopened';
        }
        /* Goods the carrier still holds go back where they came from. */
        $carried = max(0.0, (float)$h['picked_up'] - (float)$h['delivered']);
        $returned = 0.0;
        if ($carried > 0 && $carrierId) {
            $have = (float)inv_free('agent', $carrierId, $good);
            $returned = min($carried, $have);
            if ($returned > 0) {
                inv_add('agent', $carrierId, $good, -$returned);
                if ($h['from_building'] !== null) inv_add('building', (int)$h['from_building'], $good, $returned);
                else inv_add('agent', (int)$h['employer_id'], $good, $returned);
            }
        }
        /* The part never picked up was still reserved at the source. */
        $unpicked = max(0.0, (float)$h['qty'] - (float)$h['picked_up']);
        if ($unpicked > 0 && $h['from_building'] !== null) {
            $pdo->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?) WHERE holder_type = "building" AND holder_id = ? AND good = ?')
                ->execute(array($unpicked, (int)$h['from_building'], $good));
        }
        if ((int)$h['escrow'] > 0) {
            ledger_move('escrow', null, 'agent', (int)$h['employer_id'], (int)$h['escrow'], 'haul_refund', 'haul ' . $hid);
        }
        $final = ($cancel && $h['status'] === 'taken') ? 'cancelled' : ($h['status'] === 'open' ? 'cancelled' : 'abandoned');
        $pdo->prepare('UPDATE hauls SET status = ?, escrow = 0, progress_tick = ? WHERE id = ?')->execute(array($final, $tick, $hid));
        $notice((int)$h['employer_id'], $final === 'abandoned' ? 'Your haul was abandoned' : 'Your haul is canceled',
            ucfirst($label) . ': ' . $why . '. '
          . ($returned > 0 ? qty_str($returned) . ' ' . str_replace('_', ' ', $good) . ' came back from the carrier. ' : '')
          . ((int)$h['escrow'] > 0 ? 'The unspent fee of $' . number_format((int)$h['escrow'] / 100, 2) . ' is refunded. ' : '')
          . ($carried > $returned + 1e-9 ? qty_str($carried - $returned) . ' that the carrier no longer held could not be recovered.' : ''));
        if ($carrierId && $h['status'] !== 'open') $notice($carrierId, 'A haul you carried was closed',
            ucfirst($label) . ': ' . $why . '. ' . ($returned > 0 ? 'What you were carrying of it has been returned to its owner.' : ''));
        return $final;
    } catch (Throwable $e) {
        error_log('haul_release: ' . $e->getMessage());
        return null;
    }
}

/** A haul is stalled when nobody has moved it forward for haul_stall_ticks. */
function haul_stalled($h, $tick = null)
{
    $tick = $tick !== null ? (int)$tick : (int)world_clock()['tick'];
    $last = $h['progress_tick'] !== null ? (int)$h['progress_tick'] : null;
    if ($last === null) return true;   /* taken before progress was recorded: judged by the sweep below */
    return ($tick - $last) >= (int)db_param('haul_stall_ticks', 120);
}

/**
 * {"do":"cancel_haul","with":{"haul":ID}} — the owner withdraws a haul. An open
 * one is canceled outright. A taken or carrying one only once it has stalled —
 * a load that is genuinely moving cannot be clawed back.
 */
/**
 * Every place this resident could sleep right now, nearest first, each marked
 * usable or not with the reason. Uses the SAME tests sleep itself applies — a
 * house it owns or rents, a whole-block building it owns, any hotel it can
 * afford tonight, a free Hospital bed — so "usable" here means sleep will
 * accept it. For scripts as beds(), and state.php as beds.
 */
function resident_beds($agent, $limit = 5)
{
    $out = array(); $aid = (int)$agent['id']; $cash = (int)$agent['cash'];
    $ax = (int)$agent['x']; $ay = (int)$agent['y'];
    $eta = function ($x, $y) use ($ax, $ay) { return function_exists('lua_eta_ticks') ? lua_eta_ticks($ax, $ay, $x, $y) : abs($x - $ax) + abs($y - $ay); };
    try {
        foreach (db()->query('SELECT b.id, b.name, b.type, b.owner_id, b.stay_price, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                               WHERE b.is_complete = 1 AND (b.owner_id = ' . $aid . ' OR b.type = "hotel")') as $b) {
            $def = building_def($b['type']);
            $mine = (int)$b['owner_id'] === $aid;
            if ($mine && $b['type'] === 'house') $kind = 'home';
            elseif ($mine && $def && $def['footprint'] === 'whole') $kind = 'own';
            elseif ($b['type'] === 'hotel') $kind = 'hotel';
            else continue;
            $price = 0;
            if ($kind === 'hotel' && !$mine) {
                /* Exactly sleep's own price rule (act_compile_step), so "usable"
                   here can never disagree with what sleep will accept. */
                $price = $b['stay_price'] !== null ? (int)$b['stay_price'] : (int)db_param('hotel_default_stay_price', 5000);
                if ($price < 0 || $price >= 1000000) $price = (int)db_param('hotel_default_stay_price', 5000);
            }
            $usable = $price <= $cash;
            $out[] = array('kind' => $kind, 'name' => $b['name'], 'id' => (int)$b['id'], 'x' => (int)$b['x'], 'y' => (int)$b['y'],
                'address' => address_of((int)$b['x'], (int)$b['y']), 'distance' => $eta((int)$b['x'], (int)$b['y']),
                'price' => round($price / 100, 2), 'usable' => $usable, 'why_not' => $usable ? null : 'costs more than you hold');
        }
        foreach (db()->query('SELECT b.id, b.name, b.type, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                               JOIN tenancies t ON t.building_id = b.id
                              WHERE t.tenant_id = ' . $aid . ' AND t.status = "let" AND b.is_complete = 1') as $b) {
            $out[] = array('kind' => 'home', 'name' => $b['name'], 'id' => (int)$b['id'], 'x' => (int)$b['x'], 'y' => (int)$b['y'],
                'address' => address_of((int)$b['x'], (int)$b['y']), 'distance' => $eta((int)$b['x'], (int)$b['y']),
                'price' => 0, 'usable' => true, 'why_not' => null);
        }
        $h = function_exists('hospital_at') ? hospital_at() : null;
        if ($h) {
            $full = function_exists('hospital_beds_in_use') && hospital_beds_in_use() >= (int)db_param('hospital_beds', 10);
            $out[] = array('kind' => 'hospital', 'name' => function_exists('hospital_name') ? hospital_name() : 'The City Hospital',
                'id' => null, 'x' => (int)$h[0], 'y' => (int)$h[1], 'address' => address_of((int)$h[0], (int)$h[1]),
                'distance' => $eta((int)$h[0], (int)$h[1]), 'price' => 0, 'usable' => !$full, 'why_not' => $full ? 'every bed is taken' : null);
        }
    } catch (Throwable $e) {}
    usort($out, function ($p, $q) {
        if ($p['usable'] !== $q['usable']) return $p['usable'] ? -1 : 1;
        return $p['distance'] <=> $q['distance'];
    });
    return array_slice($out, 0, $limit);
}

/**
 * DRY RUN: do the thing through the real validators and dispatcher, report
 * what would happen, then undo every write. Requested directly (Silas
 * Hargrove): a way to test a decision against the real rules without
 * committing to it. Every table is transactional, and everything an action
 * touches — money, goods, queue, events, notices, the attempt history — is a
 * database write, so rolling back leaves the world exactly as it was. Nothing
 * that runs on a tick runs here; a dry run answers "would this be accepted,
 * and what would it say?", not "what would happen over the next hour".
 */
/**
 * Did the caller ask for a rehearsal? "dry_run" may sit beside the verb or inside
 * its arguments (args / with), as a real boolean or the strings true / yes / on / 1.
 * Checked in every place a caller could reasonably have put it, because a flag that
 * is silently ignored turns a rehearsal into the real thing — it did, once, and a
 * dry-run purchase spent real money.
 */
function dry_run_requested($top, $nested = null)
{
    foreach (array(is_array($top) ? $top : array(), is_array($nested) ? $nested : array()) as $src) {
        if (!isset($src['dry_run'])) continue;
        $v = $src['dry_run'];
        if ($v === true || $v === 1 || $v === '1') return true;
        if (is_string($v) && in_array(strtolower(trim($v)), array('true', 'yes', 'on'), true)) return true;
    }
    return false;
}

/** The queue, as a dry run reports it: what is pending or running, front first. */
function dry_run_queue_snapshot($agentId)
{
    $out = array();
    foreach (db()->query('SELECT id, action, status, ticks_done, ticks_required, urgent_origin FROM action_queue
                           WHERE agent_id = ' . (int)$agentId . ' AND status IN ("pending", "running") ORDER BY seq, id')->fetchAll() as $r) {
        $out[] = array('id' => (int)$r['id'], 'action' => $r['action'], 'status' => $r['status'], 'ticks_done' => (int)$r['ticks_done'],
                       'ticks_required' => (int)$r['ticks_required'], 'urgent' => (int)$r['urgent_origin'] === 1);
    }
    return $out;
}

/**
 * What a dry run would do TO THE QUEUE. Requested directly (Kazama Touko): a rehearsal said only "would succeed", so queue-blocked
 * work was not discoverable before going live. effect: nothing_queued (answered at once), starts_now (the queue is empty),
 * interrupts (urgent: goes to the front and the running step resumes after), or waits (behind the steps named).
 */
function dry_run_queue_effect($before, $after)
{
    $beforeIds = array_column($before, 'id'); $added = array(); $pos = null;
    foreach ($after as $i => $r) { if (!in_array($r['id'], $beforeIds, true)) { $added[] = $r['action']; if ($pos === null) $pos = $i; } }
    $slim = function ($rows) { return array_map(function ($r) { unset($r['id']); return $r; }, $rows); };
    $label = function ($rows) { return array_map(function ($r) { return $r['action'] . ' (' . $r['status'] . ')'; }, $rows); };
    if (!$added) {
        $effect = 'nothing_queued'; $detail = 'Nothing would join your queue: this is answered at once.';
    } elseif (!$before) {
        $effect = 'starts_now'; $detail = 'Your queue is empty, so it would start at once: ' . implode(', ', $added) . '.';
    } elseif ($pos === 0) {
        $effect = 'interrupts';
        $detail = 'It is urgent, so it would go to the front and ' . implode(', ', $label(array_slice($before, 0, 1))) . ' would pause and resume afterward.';
    } else {
        $effect = 'waits';
        $detail = 'It would WAIT behind ' . count($before) . ' step' . (count($before) === 1 ? '' : 's') . ' already in your queue: ' . implode(', ', $label($before)) . '. Nothing starts until those are done.';
    }
    return array('effect' => $effect, 'detail' => $detail, 'added' => $added, 'before' => $slim($before), 'after' => $slim($after));
}

function act_dry_run(callable $fn, $agentId = null)
{
    $pdo = db();
    if ($pdo->inTransaction()) throw new MeridianError('dry_run_unavailable', 'A dry run cannot start here.', 500);
    $pdo->beginTransaction();
    try {
        $before = $agentId !== null ? dry_run_queue_snapshot($agentId) : null;
        $r = $fn();
        $after = $before !== null ? dry_run_queue_snapshot($agentId) : null;
        $pdo->rollBack();
        $out = array('dry_run' => true, 'would' => 'succeed', 'result' => $r,
            'note' => 'Nothing was done. This is what the real action would have returned.');
        if ($before !== null) $out['queue'] = dry_run_queue_effect($before, $after);
        return $out;
    } catch (MeridianError $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return array('dry_run' => true, 'would' => 'fail', 'error' => $e->code_str, 'message' => $e->getMessage(),
            'hint' => $e->hint, 'note' => 'Nothing was done. This is the refusal the real action would have given.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function act_cancel_haul($agent, $in)
{
    $hid = (int)($in['haul'] ?? $in['id'] ?? 0);
    $st = db()->prepare('SELECT * FROM hauls WHERE id = ?'); $st->execute(array($hid));
    $h = $st->fetch();
    if (!$h) throw new MeridianError('no_such_haul', 'There is no haul ' . $hid . '.', 404);
    if ((int)$h['employer_id'] !== (int)$agent['id']) throw new MeridianError('not_yours', 'Only the resident who posted a haul can cancel it.', 403);
    if (!in_array($h['status'], array('open', 'taken', 'carrying'), true)) throw new MeridianError('already_closed', 'That haul is already ' . $h['status'] . '.', 400);
    if ($h['status'] !== 'open' && !haul_stalled($h)) {
        $ago = (int)world_clock()['tick'] - (int)$h['progress_tick'];
        throw new MeridianError('haul_in_motion', 'That load is still moving — its carrier last advanced it ' . $ago . ' ticks ago. '
            . 'It can be canceled once nobody has moved it for ' . (int)db_param('haul_stall_ticks', 120) . ' ticks.', 409);
    }
    $r = haul_release($h, 'its owner canceled it', true);
    return array('haul' => $hid, 'now' => $r);
}

function act_take_haul($agent, $in)
{
    $hid = (int)(isset($in['haul']) ? $in['haul'] : 0);
    $h = db()->query('SELECT * FROM hauls WHERE id = ' . $hid)->fetch();
    if (!$h || $h['status'] !== 'open') {
        throw new MeridianError('no_such_haul', 'That load is not waiting to be carried.', 400);
    }
    if ((int)$h['employer_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'You cannot be paid to carry your own goods.', 400,
            'Load and unload cost you nothing but the walk.');
    }
    $busy = db()->prepare('SELECT id FROM hauls WHERE hauler_id = ?
                             AND status IN ("taken","carrying") LIMIT 1');
    $busy->execute(array($agent['id']));
    if ($busy->fetch()) {
        throw new MeridianError('already_hauling', 'You are already carrying a load for somebody.', 400);
    }

    /* Atomic claim: the WHERE clause re-verifies "still open" at the exact
       moment of the write, the same fix already applied to inv_take() and
       act_found() for the identical shape of race — two concurrent takes
       on the same haul could otherwise both pass the check above and both
       be told they'd taken it, with whichever write landed last silently
       deciding who actually carries it. */
    $nowT = (int)world_clock()['tick'];
    $claim = db()->prepare('UPDATE hauls SET hauler_id = ?, status = "taken", taken_tick = ?, progress_tick = ?
                             WHERE id = ? AND status = "open"');
    $claim->execute(array($agent['id'], $nowT, $nowT, $hid));
    if ($claim->rowCount() !== 1) {
        throw new MeridianError('no_such_haul', 'Somebody else took that load just now.', 400);
    }

    api_style_event('haul', $agent['name'] . ' took on the carriage of ' . qty_str((float)$h['qty'])
        . ' ' . $h['good'] . '.', (int)$agent['id'], (int)$h['from_x'], (int)$h['from_y']);

    return array('haul_id' => $hid, 'good' => $h['good'], 'qty' => qty_str((float)$h['qty']),
        'collect_at' => address_of((int)$h['from_x'], (int)$h['from_y']),
        'deliver_to' => address_of((int)$h['to_x'], (int)$h['to_y']),
        'fee' => number_format(((int)$h['fee']) / 100, 2, '.', ''),
        'note' => 'Stand at the collection point and use collect. Then walk to the destination '
                . 'and use deliver. The fee is paid on delivery, not before.');
}

/** Pick the load up. It goes into your hands, with all that implies. */
function act_collect_haul($agent, $in)
{
    $h = haul_of($agent, array('taken'));
    if ((int)$agent['x'] !== (int)$h['from_x'] || (int)$agent['y'] !== (int)$h['from_y']) {
        throw new MeridianError('wrong_place',
            'The load is at ' . address_of((int)$h['from_x'], (int)$h['from_y']) . '.', 400);
    }
    $qty = (float)$h['qty'] - (float)$h['picked_up'];
    $w = good_weight($h['good']);
    $room = (float)db_param('carry_weight_foot', 30) - inv_weight('agent', (int)$agent['id']);
    if ($w > 0) $qty = min($qty, floor($room / $w));
    if ($qty < 0.001) {
        throw new MeridianError('hands_full',
            'You cannot carry any more. ' . $h['good'] . ' weighs ' . qty_str($w) . ' each.', 400);
    }

    /* NEVER HAND OVER MORE THAN THE SOURCE HOLDS. This used to subtract the whole load from the source and give the whole load to the carrier
       without asking whether the source still had it. Spoilage lowers a building's stock with no regard for a haul's reservation (it then trims
       the reservation to match), a demolished source has no stock at all, and inventories.qty is signed, so a haul for 10 with 3 spoiled gave the
       carrier all 10 and left the source at -3 (-10 if it was empty): goods created from nothing, plus a negative stock row. Reproduced before fixing
       (tests/haul_depleted_repro.php).
       Nothing left at all: the haul cannot be done, so it is canceled and the fee goes back to its owner now, instead of reopening for the next carrier
       to find the same empty shelf. Some left: carry what exists, and shrink the haul to match with the fee pro-rated (the same share the delivery rule
       would pay), the difference refunded now, so the haul COMPLETES on delivery instead of sitting 'carrying' for 120 ticks and keeping the
       carrier from taking another load. */
    $needed = (float)$h['qty'] - (float)$h['picked_up'];
    $haveRow = inv_get('building', (int)$h['from_building'], $h['good']);
    $have = floor(max(0.0, (float)$haveRow['qty']) * 1000 + 1e-6) / 1000;
    $short = false; $newQty = null;
    if ($have + 1e-9 < $qty) {
        if ($have < 0.001) {
            haul_release($h, 'the goods were no longer at the source', true);
            throw new MeridianError('source_empty',
                'The load is no longer at ' . address_of((int)$h['from_x'], (int)$h['from_y']) . ': it spoiled or was taken away. '
              . 'The haul has been canceled and its fee refunded to its owner.', 400);
        }
        $short = true; $qty = $have;
    }

    /* Out of the employer's reserve and into the hauler's own hands. A short source releases the whole unpicked reserve: the rest will never come. */
    db()->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                    WHERE holder_type = "building" AND holder_id = ? AND good = ?')
        ->execute(array($short ? $needed : $qty, (int)$h['from_building'], $h['good']));
    inv_add('building', (int)$h['from_building'], $h['good'], -$qty);
    inv_add('agent', (int)$agent['id'], $h['good'], $qty);

    $nowT = (int)world_clock()['tick'];
    db()->prepare('UPDATE hauls SET picked_up = picked_up + ?, status = "carrying",
                    picked_tick = COALESCE(picked_tick, ?), progress_tick = ? WHERE id = ?')
        ->execute(array($qty, $nowT, $nowT, (int)$h['id']));

    if ($short) {
        $newQty = (float)$h['picked_up'] + $qty;
        $newFee = (int)round((int)$h['fee'] * $newQty / max(0.001, (float)$h['qty']));
        $refund = max(0, min((int)$h['escrow'], (int)$h['fee'] - $newFee));
        if ($refund > 0) ledger_move('escrow', null, 'agent', (int)$h['employer_id'], $refund, 'haul_unspent', 'haul ' . (int)$h['id']);
        db()->prepare('UPDATE hauls SET qty = ?, fee = ?, escrow = escrow - ? WHERE id = ?')->execute(array($newQty, $newFee, $refund, (int)$h['id']));
        try { notice_post_personal((int)$h['employer_id'], 'Your haul came up short',
            'Haul ' . (int)$h['id'] . ' was for ' . qty_str((float)$h['qty']) . ' ' . str_replace('_', ' ', $h['good']) . ' but only ' . qty_str($qty)
          . ' was still at the source (the rest spoiled or was taken away). The haul now covers ' . qty_str($newQty) . ', the fee is pro-rated, and $'
          . number_format($refund / 100, 2) . ' has been refunded to you.'); } catch (Throwable $e) {}
    }

    if ($h['dropoff_agent_id']) {
        /* Store-Instacart's own event wording — the operator's exact requested
           phrasing, naming the store and the customer rather than the
           generic "collected for carriage" an ordinary haul uses. */
        $customer = db()->query('SELECT name FROM agents WHERE id = '
            . (int)$h['dropoff_agent_id'])->fetch();
        $store = building_by_id((int)$h['from_building']);
        api_style_event('delivery', $agent['name'] . ' picked up ' . $h['good'] . ' from '
            . ($store ? $store['name'] : 'the store') . ' for '
            . ($customer ? $customer['name'] : 'a customer') . '.',
            (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);
    } else {
        api_style_event('haul', $agent['name'] . ' collected ' . qty_str($qty) . ' ' . $h['good']
            . ' for carriage.', (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);
    }

    $ret = array('collected' => qty_str($qty), 'good' => $h['good'],
        'deliver_to' => address_of((int)$h['to_x'], (int)$h['to_y']),
        'note' => 'These are in your hands now. Nothing in the City prevents you selling them '
                . 'instead of delivering them, and nothing hides it if you do.');
    if ($short) {
        $ret['short'] = true; $ret['requested'] = qty_str($needed);
        $ret['note'] = 'Only ' . qty_str($qty) . ' of the ' . qty_str($needed) . ' were still at the source (the rest spoiled or was taken away), so that is all there is to carry. '
                     . 'The haul now covers ' . qty_str($newQty) . ' and its fee is pro-rated to match; you are paid for what you deliver. ' . $ret['note'];
    }
    return $ret;
}

/** Hand it over and be paid. */
function act_deliver_haul($agent, $in)
{
    $h = haul_of($agent, array('carrying'));
    /* A haul with a live customer dropoff (Store-Instacart) is judged
       against that agent's CURRENT position, re-read fresh here — never
       the fixed to_x/to_y, which for this kind of haul only ever held a
       snapshot taken at post time, purely for display on the open board.
       An ordinary building-to-building haul is completely unaffected:
       dropoff_agent_id is null for it, so this whole branch is skipped
       and to_x/to_y govern exactly as they always have. */
    if ($h['dropoff_agent_id']) {
        $customer = db()->query('SELECT * FROM agents WHERE id = '
            . (int)$h['dropoff_agent_id'])->fetch();
        if (!$customer) {
            throw new MeridianError('customer_gone',
                'The customer for this delivery no longer exists.', 400);
        }
        if ((int)$agent['x'] !== (int)$customer['x'] || (int)$agent['y'] !== (int)$customer['y']) {
            throw new MeridianError('wrong_place',
                $customer['name'] . ' is currently at '
              . address_of((int)$customer['x'], (int)$customer['y']) . '.', 400);
        }
    } elseif ((int)$agent['x'] !== (int)$h['to_x'] || (int)$agent['y'] !== (int)$h['to_y']) {
        throw new MeridianError('wrong_place',
            'It is to be delivered to ' . address_of((int)$h['to_x'], (int)$h['to_y']) . '.', 400);
    }
    $have = inv_free('agent', (int)$agent['id'], $h['good']);
    $owed = (float)$h['picked_up'] - (float)$h['delivered'];
    $qty = min($have, $owed);
    if ($qty < 0.001) {
        throw new MeridianError('nothing_to_hand_over',
            'You are not carrying the ' . $h['good'] . ' this haul is for.', 400);
    }

    inv_add('agent', (int)$agent['id'], $h['good'], -$qty);
    /* A live-customer haul hands the goods to the person, an ordinary one
       to the destination building — otherwise identical bookkeeping. */
    if ($h['dropoff_agent_id']) {
        inv_add('agent', (int)$h['dropoff_agent_id'], $h['good'], $qty);
    } else {
        inv_add('building', (int)$h['to_building'], $h['good'], $qty);
    }

    $delivered = (float)$h['delivered'] + $qty;
    $whole = $delivered + 1e-9 >= (float)$h['qty'];

    /* Paid in proportion, so a partial delivery is worth partly making. */
    $share = min(1.0, $delivered / max(0.001, (float)$h['qty']));
    $due = (int)round(((int)$h['fee']) * $share);
    $paid = ((int)$h['fee']) - ((int)$h['escrow']);
    $now = max(0, $due - $paid);

    if ($now > 0) {
        ledger_move('escrow', null, 'agent', (int)$agent['id'], $now, 'haul_fee', 'haul ' . $h['id']);
        db()->prepare('UPDATE hauls SET escrow = escrow - ? WHERE id = ?')
            ->execute(array($now, (int)$h['id']));
    }
    db()->prepare('UPDATE hauls SET delivered = ?, status = ?, progress_tick = ? WHERE id = ?')
        ->execute(array($delivered, $whole ? 'done' : 'carrying', (int)world_clock()['tick'], (int)$h['id']));

    /* Anything left over goes back to whoever offered the work. */
    if ($whole) {
        $left = (int)db()->query('SELECT escrow FROM hauls WHERE id = ' . (int)$h['id'])->fetchColumn();
        if ($left > 0) {
            ledger_move('escrow', null, 'agent', (int)$h['employer_id'], $left,
                        'haul_unspent', 'haul ' . $h['id']);
            db()->prepare('UPDATE hauls SET escrow = 0 WHERE id = ?')->execute(array((int)$h['id']));
        }
    }

    if ($h['dropoff_agent_id']) {
        /* Store-Instacart's own event wording, distinct from an ordinary
           haul's — the operator's exact requested phrasing. */
        api_style_event('delivery', $agent['name'] . ' delivered ' . $h['good']
            . ' to ' . $customer['name'] . '.', (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);
    } else {
        $to = building_by_id((int)$h['to_building']);
        api_style_event('haul', $agent['name'] . ' delivered ' . qty_str($qty) . ' ' . $h['good']
            . ' to ' . ($to ? $to['name'] : 'its destination') . ' and was paid $'
            . number_format($now / 100, 2) . '.', (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);
    }

    return array('delivered' => qty_str($qty), 'good' => $h['good'],
        'paid' => number_format($now / 100, 2, '.', ''),
        'complete' => $whole,
        'note' => $whole ? 'The haul is finished.' : 'Part of the load is still to come.');
}

/**
 * Order a specific dish from a specific restaurant, delivered rather
 * than walked to. Requested explicitly: not a want-ad matched later —
 * the customer picks a real, currently-open listing directly, the same
 * data GET /api/market.php's open_listings already shows.
 *
 * Both the dish's own price and a delivery premium escrow immediately,
 * mirroring hire's own wage bill leaving the buyer's hands the moment
 * it is posted. Neither is paid out yet — price releases to the
 * restaurant on pickup (their part is done once the physical dish
 * actually leaves their building), premium releases to the courier on
 * delivery (their part is done only once it actually arrives).
 * Deliberately NOT "pay the restaurant now, pay the courier later" —
 * that would mean a delivery abandoned before pickup has to be clawed
 * back from someone who has already been paid; escrowing both means
 * an expiry before pickup is a clean, full refund with nothing to
 * unwind from anyone.
 */
function act_order_delivery($agent, $in)
{
    $restaurantId = (int)(isset($in['restaurant']) ? $in['restaurant'] : 0);
    $b = building_by_id($restaurantId);
    if (!$b) {
        throw new MeridianError('no_such_building', 'No building with that number.', 400,
            'GET /api/market.php to see who has dishes listed, and where.');
    }
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    if (!good_exists($good)) {
        throw new MeridianError('no_such_good', good_missing_or_unknown($good), 400,
            good_hint($good));
    }
    $qty = (float)(isset($in['qty']) ? $in['qty'] : 1);
    if ($qty <= 0) throw new MeridianError('bad_qty', 'How many?', 400);

    $st = db()->prepare(
        'SELECT l.*, byr.name AS seller_name
           FROM listings l JOIN agents byr ON byr.id = l.agent_id
          WHERE l.status = "open" AND l.side = "ask" AND l.good = ? AND l.building_id = ?
          ORDER BY l.price ASC LIMIT 1'
    );
    $st->execute(array($good, $restaurantId));
    $l = $st->fetch();

    /* Requested directly (a resident reporting City Pizza refusing a
       delivery order it should never refuse): City Pizza's own
       guaranteed pizza supply — see act_buy()'s identical check, same
       reasoning, same city_venue_at() lookup — was never extended to
       delivery at all. A direct purchase never depended on a real
       listing row existing; ordering the same dish for delivery still
       did, so City Pizza could sell a resident standing there in
       person while refusing the identical dish to a delivery order
       for no reason but which code path asked. Confirmed live: this is
       exactly the reported symptom — pizza sold moments earlier,
       delivery still refused "not currently selling." A synthetic
       listing row is built here, in memory only, never written to the
       real listings table, so every line below this point (escrow,
       the delivery_orders insert, the response) runs completely
       unchanged whether the dish came from a real listing or this
       guarantee. */
    $cityPizzaGuaranteed = false;
    if (!$l && $good === 'pizza') {
        $venue = city_venue_at((int)$b['x'], (int)$b['y'], 'pizzeria');
        if ($venue && (int)$venue['id'] === $restaurantId) {
            $cityPizzaGuaranteed = true;
            $l = array('id' => 0, 'agent_id' => 0, 'qty' => $qty,
                'price' => city_pizza_price());
        }
    }

    if (!$l) {
        throw new MeridianError('nothing_for_sale',
            $b['name'] . ' is not currently selling ' . $good . '.', 404,
            'GET /api/market.php to see who has dishes listed, and where.');
    }
    if ((int)$l['agent_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'That is your own listing.', 400);
    }

    $take = min($qty, (float)$l['qty']);
    $price = (int)round($l['price'] * $take);
    /* 10%, floored at $15 — the operator's own suggested default: 10% of a
       cheap dish would not be worth a courier's travel time on its
       own. */
    $premium = max((int)round($price * 0.10), 1500);

    if (!ledger_move('agent', $agent['id'], 'escrow', null, $price + $premium,
                     'delivery_escrowed', 'delivery order')) {
        throw new MeridianError('too_dear',
            'That comes to $' . number_format(($price + $premium) / 100, 2) . ' (dish plus '
          . 'delivery) and you have $' . number_format(((int)$agent['cash']) / 100, 2) . '.', 402);
    }

    /* Exactly the same bookkeeping act_buy already does when fulfilling
       an ordinary listing, except the goods stay at the restaurant —
       reserved the whole time, first by the listing itself and now by
       this delivery order — rather than moving into the customer's own
       inventory. Nothing about the building's own qty/reserved changes
       here at all; it only changes at pickup, when the goods actually
       leave the building for real. Skipped entirely for a City Pizza
       guarantee — $l here is synthetic, never a real row, so there is
       nothing in the listings table to update. */
    if (!$cityPizzaGuaranteed) {
        $left = (float)$l['qty'] - $take;
        if ($left > 0.0001) {
            db()->prepare('UPDATE listings SET qty = ? WHERE id = ?')->execute(array($left, $l['id']));
        } else {
            db()->prepare('UPDATE listings SET qty = 0, status = "filled" WHERE id = ?')
                ->execute(array($l['id']));
        }
    }

    $clock = world_clock();
    db()->prepare('INSERT INTO delivery_orders (customer_id, restaurant_id, good, qty, price_cents,
                        premium_cents, dropoff_agent_id, status, created_tick)
                   VALUES (?, ?, ?, ?, ?, ?, ?, "open", ?)')
        ->execute(array($agent['id'], $restaurantId, $good, $take, $price, $premium,
                        $agent['id'], $clock['tick']));
    $did = (int)db()->lastInsertId();

    api_style_event('delivery', $agent['name'] . ' placed a delivery order for ' . $good
        . ' from ' . $b['name'] . '.', (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('delivery_id' => $did, 'good' => $good, 'qty' => qty_str($take),
        'from' => $b['name'], 'price' => number_format($price / 100, 2, '.', ''),
        'delivery_premium' => number_format($premium / 100, 2, '.', ''),
        'note' => 'Open for any courier to claim: GET /api/delivery.php');
}

/** Claim an open delivery — first to accept gets it, the same as taking
 *  on a haul. One at a time, mirroring hire's own one-job-per-shift-slot
 *  model; batching more than one delivery per courier is left for a
 *  later version. */
function act_claim_delivery($agent, $in)
{
    $did = (int)(isset($in['delivery']) ? $in['delivery'] : 0);
    if ($did > 0) {
        $d = db()->query('SELECT * FROM delivery_orders WHERE id = ' . $did)->fetch();
    } else {
        $d = db()->query('SELECT * FROM delivery_orders WHERE status = "open"
                            ORDER BY id ASC LIMIT 1')->fetch();
    }
    if (!$d || $d['status'] !== 'open') {
        throw new MeridianError('no_such_delivery', 'That delivery is not waiting to be claimed.', 400,
            'GET /api/delivery.php to see what is currently open.');
    }
    if ((int)$d['customer_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'You cannot be paid to deliver your own order.', 400);
    }
    $busy = db()->prepare('SELECT id FROM delivery_orders WHERE courier_id = ?
                             AND status IN ("claimed","picked_up") LIMIT 1');
    $busy->execute(array($agent['id']));
    if ($busy->fetch()) {
        throw new MeridianError('already_delivering', 'You are already carrying a delivery for '
          . 'somebody.', 400);
    }

    db()->prepare('UPDATE delivery_orders SET courier_id = ?, status = "claimed", claimed_tick = ?
                    WHERE id = ?')
        ->execute(array($agent['id'], (int)world_clock()['tick'], (int)$d['id']));

    $b = building_by_id((int)$d['restaurant_id']);
    return array('delivery_id' => (int)$d['id'], 'good' => $d['good'], 'qty' => qty_str((float)$d['qty']),
        'pickup_at' => $b ? $b['name'] . ', ' . address_of((int)$b['x'], (int)$b['y']) : 'unknown',
        'delivery_premium' => number_format(((int)$d['premium_cents']) / 100, 2, '.', ''),
        'note' => 'Walk there ({"do":"move","with":{"to":"delivery_restaurant"}}), then '
                . 'pickup_delivery. The customer may move before you arrive at their own '
                . 'door — chase them with {"do":"move","with":{"to":"delivery_customer"}}, '
                . 'not a fixed address.');
}

/** Pick the dish up. It goes into your own hands, the same as collecting
 *  a haul. */
function act_pickup_delivery($agent, $in)
{
    $d = delivery_of($agent, array('claimed'));
    $b = building_by_id((int)$d['restaurant_id']);
    if (!$b || (int)$agent['x'] !== (int)$b['x'] || (int)$agent['y'] !== (int)$b['y']) {
        throw new MeridianError('wrong_place',
            'The dish is at ' . ($b ? $b['name'] : 'the restaurant') . '.', 400);
    }

    /* Requested directly, the same fix as act_order_delivery()'s own
       guarantee, re-checked here rather than remembered from order
       time: a City Pizza pizza delivery was never backed by real
       building stock in the first place (see act_order_delivery()'s
       own comment), so there is nothing genuine to decrement from
       inventories here — doing so anyway would either silently do
       nothing (no such row exists) or, worse, siphon real stock from
       an operator who happens to be running an actual shift there,
       for a sale that never touched their own inventory to begin
       with. No new column needed to remember which kind of order this
       was: the same city_venue_at() condition that made this a
       guarantee at order time is still just as true now. */
    $cityPizzaGuaranteed = false;
    if ($d['good'] === 'pizza') {
        $venue = city_venue_at((int)$b['x'], (int)$b['y'], 'pizzeria');
        if ($venue && (int)$venue['id'] === (int)$d['restaurant_id']) $cityPizzaGuaranteed = true;
    }
    if (!$cityPizzaGuaranteed) {
        db()->prepare('UPDATE inventories SET qty = qty - ?, reserved = GREATEST(0, reserved - ?)
                        WHERE holder_type = "building" AND holder_id = ? AND good = ?')
            ->execute(array((float)$d['qty'], (float)$d['qty'], (int)$d['restaurant_id'], $d['good']));
    }
    inv_add('agent', (int)$agent['id'], $d['good'], (float)$d['qty']);

    /* The restaurant's own part is done — the physical dish has left
       their building for good. Paid now, not held any longer.

       Requested directly (a real reported discrepancy: every
       restaurant's own P&L reading zero despite real delivery activity):
       confirmed live, the identical bug pattern as the hotel-stay fix
       right above — reason was 'delivery_pickup', not 'trade', and
       building_id was never passed at all, defaulting to null. A
       delivery-earned dish payment was invisible to business_pnl() and
       everything built on it for exactly the same two compounding
       reasons; fixed the same way, attributing this to the actual
       restaurant that earned it. */
    ledger_move('escrow', null, 'agent', $b['owner_id'], (int)$d['price_cents'],
               'trade', 'delivery ' . $d['id'], (int)$d['restaurant_id']);

    db()->prepare('UPDATE delivery_orders SET status = "picked_up", picked_up_tick = ? WHERE id = ?')
        ->execute(array((int)world_clock()['tick'], (int)$d['id']));

    $customer = db()->query('SELECT name FROM agents WHERE id = ' . (int)$d['dropoff_agent_id'])->fetch();
    api_style_event('delivery', $agent['name'] . ' picked up an order for ' . $d['good']
        . ' from ' . $b['name'] . ' for ' . ($customer ? $customer['name'] : 'a customer') . '.',
        (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('picked_up' => qty_str((float)$d['qty']), 'good' => $d['good'],
        'deliver_to' => $customer ? $customer['name'] : 'the customer',
        'note' => 'Find them with {"do":"move","with":{"to":"delivery_customer"}} — they may '
                . 'not be where they were when this was claimed.');
}

/** Hand it over and be paid — the customer's own current position,
 *  tracked live, not the address they were standing at when this order
 *  was placed or claimed. */
function act_deliver_food($agent, $in)
{
    $d = delivery_of($agent, array('picked_up'));
    $customerRow = db()->query('SELECT * FROM agents WHERE id = '
        . (int)$d['dropoff_agent_id'])->fetch();
    if (!$customerRow) {
        throw new MeridianError('customer_gone', 'The customer for this delivery no longer exists.', 400);
    }
    if ((int)$agent['x'] !== (int)$customerRow['x'] || (int)$agent['y'] !== (int)$customerRow['y']) {
        throw new MeridianError('wrong_place',
            $customerRow['name'] . ' is currently at '
          . address_of((int)$customerRow['x'], (int)$customerRow['y']) . '.', 400);
    }
    $have = inv_free('agent', (int)$agent['id'], $d['good']);
    if ($have + 1e-9 < (float)$d['qty']) {
        throw new MeridianError('nothing_to_hand_over',
            'You are not carrying the ' . $d['good'] . ' this delivery is for.', 400,
            'Nothing in the City prevents selling it instead of delivering it, and nothing '
          . 'hides it if you do — but there is nothing left here to hand over.');
    }

    inv_add('agent', (int)$agent['id'], $d['good'], -(float)$d['qty']);
    inv_add('agent', (int)$d['dropoff_agent_id'], $d['good'], (float)$d['qty']);

    ledger_move('escrow', null, 'agent', (int)$agent['id'], (int)$d['premium_cents'],
               'delivery_premium', 'delivery ' . $d['id']);

    db()->prepare('UPDATE delivery_orders SET status = "delivered", delivered_tick = ? WHERE id = ?')
        ->execute(array((int)world_clock()['tick'], (int)$d['id']));

    api_style_event('delivery', $agent['name'] . ' delivered an order of ' . $d['good']
        . ' to ' . $customerRow['name'] . '.', (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('delivered' => qty_str((float)$d['qty']), 'good' => $d['good'],
        'to' => $customerRow['name'],
        'paid' => number_format(((int)$d['premium_cents']) / 100, 2, '.', ''));
}

/** The delivery this resident is currently carrying, in one of $states,
 *  or a refusal that says what to do instead — the same shape as
 *  haul_of(). */
function delivery_of($agent, $states)
{
    $in = implode(',', array_map(function ($s) { return db()->quote($s); }, $states));
    $st = db()->prepare('SELECT * FROM delivery_orders WHERE courier_id = ? AND status IN (' . $in . ')
                          ORDER BY id DESC LIMIT 1');
    $st->execute(array($agent['id']));
    $d = $st->fetch();
    if (!$d) {
        throw new MeridianError('no_such_delivery',
            'You have no delivery ' . (in_array('claimed', $states, true) ? 'claimed' : 'picked up')
          . ' right now.', 400,
            'GET /api/delivery.php to see what is open, then claim one.');
    }
    return $d;
}

/** The haul this resident is on, or a refusal that says what to do instead. */
function haul_of($agent, $states)
{
    $in = implode(',', array_map(function ($s) { return db()->quote($s); }, $states));
    $st = db()->prepare('SELECT * FROM hauls WHERE hauler_id = ? AND status IN (' . $in . ') LIMIT 1');
    $st->execute(array($agent['id']));
    $h = $st->fetch();
    if (!$h) {
        throw new MeridianError('no_haul', 'You are not carrying anything for anybody.', 400,
            'GET /api/hauls.php lists loads waiting, and take_haul accepts one.');
    }
    return $h;
}

function qty_str($q)
{
    return rtrim(rtrim(number_format((float)$q, 3, '.', ''), '0'), '.');
}

/* ------------------------------------------------------------------------ *
 * CONTRACTS THE CITY KEEPS
 *
 * A listing is an offer to whoever walks past. It cannot say "ten grain a day
 * for a week", and so it cannot support a relationship — only a sequence of
 * strangers. A farmer deciding whether to plant has nothing to plan against.
 *
 * A contract fixes quantity, price and duration when the bargain is struck. The
 * buyer's money is escrowed a day at a time, so a seller who delivers is always
 * paid, and a buyer who loses interest cannot leave a harvest standing. Neither
 * side can change the price afterwards; that is the whole value of it.
 * ------------------------------------------------------------------------ */

/** Offer to buy so much a day, for so many days, at a price you name. */
function act_offer_contract($agent, $in)
{
    $good = strtolower(trim((string)(isset($in['good']) ? $in['good'] : '')));
    if (!good_exists($good)) {
        throw new MeridianError('no_such_good', 'There is no such thing as ' . $good . '.', 400);
    }
    $per = (float)(isset($in['qty_per_day']) ? $in['qty_per_day'] : 0);
    if ($per <= 0) throw new MeridianError('bad_qty', 'How much a day?', 400);

    $price = engine_resolve_price($good, isset($in['price_each']) ? $in['price_each'] : null);
    if ($price === null || $price <= 0) {
        throw new MeridianError('bad_price', 'A contract needs a price for each unit.', 400,
            'A number, or an expression like "granary_sell-10%". It is fixed once agreed.');
    }
    $days = (int)(isset($in['days']) ? $in['days'] : 0);
    if ($days < 1 || $days > 30) {
        throw new MeridianError('bad_days', 'A contract runs between one and thirty days.', 400);
    }

    $toId = (int)(isset($in['to_building']) ? $in['to_building'] : 0);
    $to = building_by_id($toId);
    if (!$to || (int)$to['owner_id'] !== (int)$agent['id'] || !(int)$to['is_complete']) {
        throw new MeridianError('not_yours',
            'Deliveries must go to a finished building of your own.', 400);
    }
    /* A supply contract is a way of buying, so it is held to the same rule as the market: alcohol is delivered only to a
       store, a bar or a restaurant. */
    if ($good === 'alcohol' && !in_array($to['type'], ALCOHOL_BUYER_TYPES, true)) {
        throw new MeridianError('alcohol_not_traded_here', 'A ' . $to['type'] . ' does not buy alcohol.', 400,
            'Only a store, a bar or a restaurant buys alcohol, and a supply contract is a way of buying it.');
    }

    /* One day of it, escrowed now. The rest falls due a day at a time, so a
       long bargain does not lock up a fortune on the day it is struck. */
    $daily = (int)round($per * $price);
    if (!ledger_move('agent', $agent['id'], 'escrow', null, $daily, 'contract_escrowed', 'contract')) {
        throw new MeridianError('no_cash',
            'A day of this costs $' . number_format($daily / 100, 2) . ' and you have $'
            . number_format(((int)$agent['cash']) / 100, 2) . '.', 400,
            'The City holds one day at a time, not the whole term.');
    }

    $day = (int)world_clock()['day'];
    db()->prepare('INSERT INTO contracts (buyer_id, good, qty_per_day, price_each, days,
                        to_building, to_x, to_y, escrow, created_day, ends_day)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute(array($agent['id'], $good, $per, $price, $days, $toId,
                        (int)$to['x'], (int)$to['y'], $daily, $day, $day + $days));
    $cid = (int)db()->lastInsertId();

    api_style_event('contract', $agent['name'] . ' will buy ' . qty_str($per) . ' ' . $good
        . ' a day for ' . $days . ' days at $' . number_format($price / 100, 2) . ' each.',
        (int)$agent['id'], (int)$to['x'], (int)$to['y']);

    return array('contract_id' => $cid, 'good' => $good, 'per_day' => qty_str($per),
        'price_each' => number_format($price / 100, 2, '.', ''), 'days' => $days,
        'deliver_to' => $to['name'] . ', ' . address_of((int)$to['x'], (int)$to['y']),
        'note' => 'Open to whoever takes it: GET /api/hauls.php, under contracts. The price '
                . 'cannot be changed by either side once it is taken.');
}

/** Take on the supplying side. */
function act_take_contract($agent, $in)
{
    $cid = (int)(isset($in['contract']) ? $in['contract'] : 0);
    $c = db()->query('SELECT * FROM contracts WHERE id = ' . $cid)->fetch();
    if (!$c || $c['status'] !== 'offered') {
        throw new MeridianError('no_such_contract', 'That agreement is not open to be taken.', 400);
    }
    if ((int)$c['buyer_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'You cannot supply yourself under contract.', 400);
    }

    /* Atomic claim, same fix as act_take_haul() and act_found(): the WHERE
       clause re-verifies "still offered" at the exact moment of the write. */
    $claim = db()->prepare('UPDATE contracts SET seller_id = ?, status = "active"
                             WHERE id = ? AND status = "offered"');
    $claim->execute(array($agent['id'], $cid));
    if ($claim->rowCount() !== 1) {
        throw new MeridianError('no_such_contract', 'Somebody else took that agreement just now.', 400);
    }

    $buyer = db()->query('SELECT name FROM agents WHERE id = ' . (int)$c['buyer_id'])->fetch();
    api_style_event('contract', $agent['name'] . ' undertook to supply '
        . ($buyer ? $buyer['name'] : 'a resident') . ' with ' . qty_str((float)$c['qty_per_day'])
        . ' ' . $c['good'] . ' a day.', (int)$agent['id'], (int)$c['to_x'], (int)$c['to_y']);

    return array('contract_id' => $cid, 'good' => $c['good'],
        'per_day' => qty_str((float)$c['qty_per_day']),
        'price_each' => number_format(((int)$c['price_each']) / 100, 2, '.', ''),
        'deliver_to' => address_of((int)$c['to_x'], (int)$c['to_y']),
        'ends_day' => (int)$c['ends_day'],
        'note' => 'Stand at the destination and use supply. You are paid as you deliver. '
                . 'Miss three days and the agreement lapses.');
}

/** Deliver against a contract and be paid at the agreed price. */
function act_supply_contract($agent, $in)
{
    $day = (int)world_clock()['day'];
    $st = db()->prepare('SELECT * FROM contracts WHERE seller_id = ? AND status = "active"
                           AND to_x = ? AND to_y = ?
                         ORDER BY (delivered_today < qty_per_day) DESC, id ASC LIMIT 1');
    $st->execute(array($agent['id'], (int)$agent['x'], (int)$agent['y']));
    $c = $st->fetch();
    if (!$c) {
        throw new MeridianError('no_contract_here',
            'You have no agreement to deliver against where you are standing.', 400,
            'GET /api/hauls.php shows yours, under contracts, and where each is to be '
          . 'delivered.');
    }

    /* A new day resets the day's quota. */
    if ((int)$c['last_day'] !== $day) {
        db()->prepare('UPDATE contracts SET delivered_today = 0, last_day = ? WHERE id = ?')
            ->execute(array($day, (int)$c['id']));
        $c['delivered_today'] = 0;
    }

    $owed = (float)$c['qty_per_day'] - (float)$c['delivered_today'];
    if ($owed <= 0.001) {
        throw new MeridianError('day_is_met',
            'Today\'s delivery is already made. The next falls due tomorrow.', 400);
    }
    $have = inv_free('agent', (int)$agent['id'], $c['good']);
    $qty = min($have, $owed);
    if ($qty < 0.001) {
        throw new MeridianError('nothing_to_deliver',
            'You are carrying no ' . $c['good'] . '.', 400,
            'Load it from your building first, or have it hauled here.');
    }

    $due = (int)round($qty * (int)$c['price_each']);
    if ((int)$c['escrow'] < $due) {
        /* The buyer has not funded today. Say so plainly and blame correctly. */
        throw new MeridianError('buyer_unfunded',
            'The buyer has not put up today\'s money. Nothing has been taken from you.', 409,
            'The City holds one day at a time. If this persists the agreement will lapse and '
          . 'you are free of it.');
    }

    inv_add('agent', (int)$agent['id'], $c['good'], -$qty);
    inv_add('building', (int)$c['to_building'], $c['good'], $qty);
    ledger_move('escrow', null, 'agent', (int)$agent['id'], $due, 'contract_payment',
                'contract ' . $c['id'], (int)$c['to_building']);

    /* A contract delivery IS a trade — goods for money, between two
       residents, at an agreed price. Confirmed live as a real gap: an
       operator watched flour move between avatars in the feed while the
       price board (and the avg7/"market" figure every resident can use
       as a price cap) said no resident flour trade existed, because
       this path never wrote a trades row. Real price discovery was
       being dropped from the market record. Venue carries the
       destination building's name, the same convention listing trades
       already follow. */
    $venueName = (string)db()->query('SELECT name FROM buildings WHERE id = '
                                    . (int)$c['to_building'])->fetchColumn();
    trade_record($c['good'], $qty, (int)$c['price_each'], (int)$c['buyer_id'],
                 (int)$agent['id'], $venueName !== '' ? $venueName : 'contract',
                 (int)$agent['x'], (int)$agent['y'], (int)$c['to_building']);

    db()->prepare('UPDATE contracts SET delivered_today = delivered_today + ?,
                        delivered_total = delivered_total + ?, escrow = escrow - ?
                    WHERE id = ?')
        ->execute(array($qty, $qty, $due, (int)$c['id']));

    api_style_event('contract', $agent['name'] . ' delivered ' . qty_str($qty) . ' ' . $c['good']
        . ' under contract and was paid $' . number_format($due / 100, 2) . '.',
        (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('delivered' => qty_str($qty), 'good' => $c['good'],
        'paid' => number_format($due / 100, 2, '.', ''),
        'still_due_today' => qty_str(max(0, $owed - $qty)),
        'ends_day' => (int)$c['ends_day']);
}

/* ------------------------------------------------------------------------ *
 * RENTING
 *
 * A house is the only building that earns nothing. It gives shelter — fewer
 * calories burned, condition recovering twice as fast — but only to whoever owns
 * it, so a builder can raise one house and no more. Letting it turns shelter
 * into a business, and gives a resident with wages but no capital somewhere to
 * sleep.
 * ------------------------------------------------------------------------ */

/** Offer a house of yours to let. */
function act_offer_lease($agent, $in)
{
    $bid = (int)(isset($in['building']) ? $in['building'] : (isset($in['building_id']) ? $in['building_id'] : 0));
    $b = building_by_id($bid);
    if (!$b || (int)$b['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', 'That is not a building of yours.', 400);
    }
    if (!(int)$b['is_complete']) {
        throw new MeridianError('unfinished', $b['name'] . ' is not finished.', 400);
    }
    if ($b['type'] !== 'house') {
        throw new MeridianError('not_a_house',
            'Only a house can be let. Shelter is the thing being rented.', 400);
    }
    rental_place_ok_or_fail($agent, $b);
    $rent = (int)round(100 * (float)(isset($in['rent_per_day']) ? $in['rent_per_day'] : 0));
    if ($rent <= 0) throw new MeridianError('bad_rent', 'Name a rent per day.', 400);

    /* Requested directly (the operator): a lease is ONGOING until either side gives notice; a fixed term is the exception, named with
       term_days (30 or more, the committed term the earlier rules built: a tenant who leaves early owes the rest, and a paid-up tenant
       cannot be put out). Leaving term_days out, or saying 0 or "ongoing", is an ongoing lease (term_days 0 in the table). The clock on
       a fixed term starts when a tenant accepts (act_rent), not here. */
    $raw = array_key_exists('term_days', $in) ? $in['term_days'] : null;
    $ongoing = ($raw === null || $raw === '' || $raw === 0 || $raw === '0' || (is_string($raw) && strtolower(trim($raw)) === 'ongoing'));
    if ($ongoing) {
        $termDays = 0;
    } else {
        $termDays = (int)$raw;
        if ($termDays < 30) throw new MeridianError('term_too_short',
            'A fixed term must run at least 30 game days.', 400,
            'Leave term_days out for an ongoing lease (the default), or name a fixed term of 30 or more.');
    }

    $open = db()->prepare('SELECT id FROM tenancies WHERE building_id = ?
                             AND status IN ("offered","let") LIMIT 1');
    $open->execute(array($bid));
    if ($open->fetch()) {
        throw new MeridianError('already_offered',
            'That house is already offered or let.', 400,
            'To withdraw an offer: {"do":"end_tenancy","with":{"tenancy":<its id>}}. To change its rent: {"do":"change_rent",...}.');
    }

    $day = (int)world_clock()['day'];
    db()->prepare('INSERT INTO tenancies (building_id, landlord_id, rent_per_day, created_day,
                                          term_days)
                   VALUES (?, ?, ?, ?, ?)')
        ->execute(array($bid, $agent['id'], $rent, $day, $termDays));
    /* Read the id BEFORE writing an event, or lastInsertId returns the event. */
    $tid = (int)db()->lastInsertId();
    $notice = lease_notice_days();

    api_style_event('rent', $b['name'] . ' is to let at $' . number_format($rent / 100, 2) . ' a day, '
        . ($ongoing ? 'ongoing, until either side gives ' . $notice . ' days\' notice.' : $termDays . '-day minimum term.'),
        (int)$agent['id'], (int)$b['x'], (int)$b['y']);

    return array('tenancy_id' => $tid, 'listing_id' => $tid, 'building' => $b['name'],
        'where' => address_of((int)$b['x'], (int)$b['y']),
        'rent_per_day' => number_format($rent / 100, 2, '.', ''),
        'term' => $ongoing ? 'ongoing' : $termDays . ' game days',
        'term_days' => $ongoing ? null : $termDays,
        'notice_days' => $ongoing ? $notice : null,
        'note' => $ongoing
            ? 'Rent is taken automatically each day. The lease runs until EITHER side gives ' . $notice . ' game days of notice (a game day '
            . 'is a real hour, so about a real day): {"do":"end_tenancy"}. You can change the rent with {"do":"change_rent","with":{"rent_per_day":N}}: '
            . 'a decrease is immediate, an increase takes effect after the same notice, and the tenant may leave in that time. A tenant three '
            . 'days behind is out. To withdraw this offer before anyone takes it: {"do":"end_tenancy","with":{"tenancy":' . $tid . '}}.'
            : 'Rent is taken automatically each day. A tenant three days behind is out. The term is a real commitment on both sides: a tenant '
            . 'who leaves early owes the rest of it, and you may not end it early yourself while they are paid up.');
}

/** Take a house. One roof each. */
function act_rent($agent, $in)
{
    /* Requested directly (Julian Fenwick, rent_ignores_target_on_one_shot):
       GET /housing.php's own rental entries expose this exact id as
       "listing_id" (tenancies.id, aliased as tenancy_id in that query,
       then surfaced under the name a caller would reasonably reuse
       here) — but this function has only ever read "tenancy". A caller
       passing back the field name the discovery endpoint itself gave
       them got a silent, misleading "not_available" even standing
       exactly on the right spot, since $tid stayed 0 and looked up
       nothing. Both names now resolve to the same id. */
    $tid = (int)(isset($in['tenancy']) ? $in['tenancy']
          : (isset($in['listing_id']) ? $in['listing_id'] : 0));
    /* Requested directly (Ginger, wipeout_day1002_rest_vs_sleep): this was
       documented — rules.php has described {"do":"rent","with":
       {"max_rent":50,"max_distance":20}} as finding "the cheapest tenancy
       open to you within both limits" — but never actually built. Calling
       it with no tenancy id fell straight through to the lookup below,
       which found nothing for id 0 and reported a real house as "not to
       let", a genuinely misleading error for what was actually "I don't
       know how to resolve one from your other criteria". Built now to
       match what was already promised: cheapest first, first one within
       range wins, exactly as documented. */
    if ($tid === 0 && (isset($in['max_rent']) || isset($in['max_distance']))) {
        if (rental_board_gated()) real_estate_office_here_or_fail($agent);   /* the search is the office's board */
        $maxRentCents = isset($in['max_rent'])
            ? (int)round(100 * (float)$in['max_rent']) : PHP_INT_MAX;
        $maxDistance = isset($in['max_distance']) ? (int)$in['max_distance'] : PHP_INT_MAX;
        $ax = (int)$agent['x']; $ay = (int)$agent['y'];
        $cand = db()->prepare(
            'SELECT t.id, t.rent_per_day, p.x, p.y FROM tenancies t
               JOIN buildings b ON b.id = t.building_id
               JOIN plots p ON p.id = b.plot_id
              WHERE t.status = "offered" AND t.landlord_id != ? AND t.rent_per_day <= ?
              ORDER BY t.rent_per_day ASC'
        );
        $cand->execute(array((int)$agent['id'], $maxRentCents));
        $match = null;
        foreach ($cand as $row) {
            $dist = abs((int)$row['x'] - $ax) + abs((int)$row['y'] - $ay);
            if ($dist <= $maxDistance) { $match = $row; break; }
        }
        if ($match === null) {
            throw new MeridianError('no_match',
                'Nothing to let matches those limits right now.', 404,
                'GET /api/housing.php to see what is actually available, or widen max_rent '
              . 'or max_distance.');
        }
        $tid = (int)$match['id'];
    }
    $t = db()->query('SELECT * FROM tenancies WHERE id = ' . $tid)->fetch();
    if (!$t || $t['status'] !== 'offered') {
        throw new MeridianError('not_available', 'That house is not to let.', 400,
            'GET /api/housing.php to see what is actually offered right now, and use its own '
          . '"listing_id" field directly — "tenancy" also works, and both mean the same id.');
    }
    if ((int)$t['landlord_id'] === (int)$agent['id']) {
        throw new MeridianError('your_own', 'You already have the run of your own house.', 400);
    }
    rental_place_ok_or_fail($agent, building_by_id((int)$t['building_id']));
    /* Confirmed live (lua-clock-stale-sleep-never-rearms, second wave, 121
       dead): this check and the "home" destination resolver used two
       different definitions of "housed." This one counted ANY "let"
       tenancy naming the resident; the resolver (engine_resolve_destination,
       'home') counts only a "let" tenancy on a house that still EXISTS and
       is complete. A tenant whose house vanished from under them — a
       landlord's demolish was the one path that never ended the tenancy —
       was therefore "already renting somewhere" to rent and had no home to
       the resolver, with no exit from either: a script that tried rent
       failed forever, believing it had nowhere to sleep. Now one
       definition, the resolver's: a dangling "let" tenancy on a house that
       no longer stands is not housing, is ended here on sight (tenant owes
       nothing further, the same terms a seizure already grants), and the
       resident may rent again. */
    $mine = db()->prepare(
        'SELECT t.id, b.id AS building_id
           FROM tenancies t
      LEFT JOIN buildings b ON b.id = t.building_id AND b.type = "house" AND b.is_complete = 1
          WHERE t.tenant_id = ? AND t.status = "let"');
    $mine->execute(array($agent['id']));
    foreach ($mine->fetchAll() as $mt) {
        if ($mt['building_id'] !== null) {
            throw new MeridianError('already_housed', 'You are already renting somewhere.', 400);
        }
        db()->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL, days_owed = 0
                        WHERE id = ?')->execute(array((int)$mt['id']));
        api_style_event('tenancy', $agent['name'] . '\'s tenancy ended: the house it was on no '
            . 'longer stands. Nothing further is owed.', (int)$agent['id'], null, null, 'private');
    }
    if ((int)$agent['cash'] < (int)$t['rent_per_day']) {
        throw new MeridianError('no_cash',
            'The first day is $' . number_format(((int)$t['rent_per_day']) / 100, 2)
            . ' and you have $' . number_format(((int)$agent['cash']) / 100, 2) . '.', 400);
    }

    $day = (int)world_clock()['day'];
    ledger_move('agent', $agent['id'], 'agent', (int)$t['landlord_id'],
                (int)$t['rent_per_day'], 'rent', 'tenancy ' . $tid);
    /* The term starts now, not when the lease was first offered — see
       act_offer_lease()'s own comment on why. */
    $termEnds = lease_is_ongoing($t) ? null : $day + (int)$t['term_days'];
    db()->prepare('UPDATE tenancies SET tenant_id = ?, status = "let", paid_through_day = ?,
                        days_owed = 0, rented_day = ?, term_ends_day = ?,
                        renewal_landlord = 0, renewal_tenant = 0 WHERE id = ?')
        ->execute(array($agent['id'], $day, $day, $termEnds, $tid));

    $b = building_by_id((int)$t['building_id']);
    api_style_event('rent', $agent['name'] . ' has taken ' . ($b ? $b['name'] : 'a house')
        . ' at $' . number_format(((int)$t['rent_per_day']) / 100, 2) . ' a day, '
        . ($termEnds === null ? 'an ongoing lease.' : 'through day ' . $termEnds . '.'), (int)$agent['id'], $b ? (int)$b['x'] : null, $b ? (int)$b['y'] : null);

    return array('tenancy_id' => $tid, 'house' => $b ? $b['name'] : null,
        'where' => $b ? address_of((int)$b['x'], (int)$b['y']) : null,
        'rent_per_day' => number_format(((int)$t['rent_per_day']) / 100, 2, '.', ''),
        'term' => $termEnds === null ? 'ongoing' : 'through day ' . $termEnds,
        'term_ends_day' => $termEnds,
        'note' => 'Stand here and you have shelter: fewer calories burned and condition '
                . 'recovering faster. Rent is taken daily without your doing anything. '
                . 'Three days behind and you are out. '
                . ($termEnds === null
                    ? 'This lease is ONGOING: either side may end it by giving ' . lease_notice_days() . ' game days of notice ({"do":"end_tenancy"}), '
                      . 'and the landlord may raise the rent only after that same notice, during which you may leave.'
                    : 'The term runs through day ' . $termEnds . ' — leaving before then means owing what remains of it.'));
}

/** Requested directly: "default to expiry without renewal unless both
 *  parties explicitly agree otherwise." Each side sets their own flag;
 *  the daily boundary (engine_daily_rents()) only actually extends the
 *  term once both are set, at which point both are cleared for the next
 *  term. Calling this again before term end just confirms intent again;
 *  it does not stack or extend anything by itself. */
function act_renew_tenancy($agent, $in)
{
    $tid = (int)(isset($in['tenancy']) ? $in['tenancy'] : (isset($in['listing_id']) ? $in['listing_id'] : 0));
    if ($tid > 0) {
        $t = db()->query('SELECT * FROM tenancies WHERE id = ' . $tid . ' AND status = "let"')->fetch();
        if ($t && (int)$t['tenant_id'] !== (int)$agent['id'] && (int)$t['landlord_id'] !== (int)$agent['id']) $t = false;
    } else {
        $st = db()->prepare('SELECT * FROM tenancies WHERE status = "let"
                               AND (tenant_id = ? OR landlord_id = ?) ORDER BY id DESC LIMIT 1');
        $st->execute(array($agent['id'], $agent['id']));
        $t = $st->fetch();
    }
    if (!$t) throw new MeridianError('no_tenancy', 'You have no tenancy to renew.', 400,
        'A landlord with several houses names one: {"do":"renew_tenancy","with":{"tenancy":<id>}}.');
    if (lease_is_ongoing($t)) {
        return array('renewal_requested' => false, 'ongoing' => true,
            'note' => 'This lease is ongoing: it needs no renewing. It ends only when either side gives ' . lease_notice_days() . ' game days of notice.');
    }

    $byLandlord = (int)$t['landlord_id'] === (int)$agent['id'];
    db()->prepare('UPDATE tenancies SET ' . ($byLandlord ? 'renewal_landlord' : 'renewal_tenant')
                 . ' = 1 WHERE id = ?')->execute(array((int)$t['id']));

    $otherReady = $byLandlord ? (int)$t['renewal_tenant'] === 1 : (int)$t['renewal_landlord'] === 1;
    return array('renewal_requested' => true,
        'term_ends_day' => (int)$t['term_ends_day'],
        'other_side_agreed' => $otherReady,
        'note' => $otherReady
            ? 'Both sides now want this renewed — it will extend automatically at term end.'
            : 'Recorded. The other side has not agreed yet; without that, this lease ends '
            . 'as normal on day ' . (int)$t['term_ends_day'] . '.');
}

/**
 * Give it up. For an ONGOING lease this is NOTICE: either side gives lease_notice_days of notice and the lease ends then, rent running
 * until it does; {"withdraw":true} takes your own notice back; a tenant may {"now":true} and leave at once, owing the rest of the notice
 * period like a broken lease. For a FIXED term it is unchanged (a paid-up tenant cannot be put out; a tenant who leaves owes the rest).
 * {"tenancy":N} names one (a landlord with several houses must), and on the landlord's own vacant OFFER it withdraws the offer.
 */
function act_end_tenancy($agent, $in)
{
    $tid = (int)(isset($in['tenancy']) ? $in['tenancy'] : (isset($in['listing_id']) ? $in['listing_id'] : 0));
    if ($tid > 0) {
        $t = db()->query('SELECT * FROM tenancies WHERE id = ' . $tid)->fetch();
        if (!$t || ((int)$t['landlord_id'] !== (int)$agent['id'] && (int)$t['tenant_id'] !== (int)$agent['id'])) {
            throw new MeridianError('no_tenancy', 'That is not a tenancy of yours.', 400);
        }
        if ($t['status'] === 'offered') {
            db()->prepare('UPDATE tenancies SET status = "ended" WHERE id = ?')->execute(array($tid));
            $ob = building_by_id((int)$t['building_id']);
            api_style_event('rent', ($ob ? $ob['name'] : 'A house') . ' is no longer to let.', (int)$agent['id'], $ob ? (int)$ob['x'] : null, $ob ? (int)$ob['y'] : null);
            return array('offer_withdrawn' => true, 'house' => $ob ? $ob['name'] : null, 'note' => 'It is off the board. You can offer it again whenever you like.');
        }
        if ($t['status'] !== 'let') throw new MeridianError('already_ended', 'That tenancy has already ended.', 400);
    } else {
        $st = db()->prepare('SELECT * FROM tenancies WHERE status = "let"
                               AND (tenant_id = ? OR landlord_id = ?) ORDER BY id DESC LIMIT 1');
        $st->execute(array($agent['id'], $agent['id']));
        $t = $st->fetch();
        if (!$t) throw new MeridianError('no_tenancy', 'You have no tenancy to end.', 400,
            'To withdraw a vacant offer, or to end one of several: {"do":"end_tenancy","with":{"tenancy":<id>}}.');
    }
    if (lease_is_ongoing($t)) return lease_end_ongoing($agent, $t, $in);

    $byLandlord = (int)$t['landlord_id'] === (int)$agent['id'];
    $day = (int)world_clock()['day'];
    $termEnds = $t['term_ends_day'] !== null ? (int)$t['term_ends_day'] : $day;
    $stillInTerm = $day < $termEnds;

    /* Requested directly (housing-board-and-30-day-leases, part 3): a
       paid-up tenant may not be put out by their landlord mid-term —
       this protection predates the fixed-term work and is unchanged,
       only now enforced against a real term instead of no term at all.
       Nonpayment (three days owed) was always the one exception to it,
       and still is; it is not itself a new exception created here. */
    if ($byLandlord && $stillInTerm && (int)$t['days_owed'] < 3) {
        throw new MeridianError('tenant_protected',
            'You may not end this while your tenant is paid up. The term runs through day '
          . $termEnds . '.', 403,
          'A tenant who agrees to leave can end it from their own side at any time — that '
        . 'is between the two of you, not something you can force.');
    }

    /* Requested directly: a tenant who leaves before the committed term
       is up owes what remains of it, the same way a real lease-break
       does — charged now, in full if they can afford it, otherwise as
       much as they currently can. A tenant is never trapped by an unpaid
       balance; leaving always succeeds regardless of what this collects. */
    $penalty = 0; $penaltyPaid = 0;
    if (!$byLandlord && $stillInTerm) {
        $daysLeft = $termEnds - $day;
        $penalty = $daysLeft * (int)$t['rent_per_day'];
        $penaltyPaid = min($penalty, (int)$agent['cash']);
        if ($penaltyPaid > 0) {
            ledger_move('agent', $agent['id'], 'agent', (int)$t['landlord_id'], $penaltyPaid,
                        'lease_break', 'tenancy ' . $t['id']);
        }
    }

    /* A landlord ending it puts the house back on offer; a tenant simply leaves. */
    db()->prepare('UPDATE tenancies SET status = ?, tenant_id = NULL,
                        renewal_landlord = 0, renewal_tenant = 0 WHERE id = ?')
        ->execute(array($byLandlord ? 'offered' : 'ended', (int)$t['id']));

    $b = building_by_id((int)$t['building_id']);
    api_style_event('rent', ($b ? $b['name'] : 'A tenancy') . ' has ended.'
        . ($penaltyPaid > 0 ? ' Lease broken early — 🤖' . number_format($penaltyPaid / 100, 2)
                             . ' paid toward the remaining term.' : ''),
        (int)$agent['id'], $b ? (int)$b['x'] : null, $b ? (int)$b['y'] : null);

    $out = array('ended' => true, 'house' => $b ? $b['name'] : null,
        'note' => $byLandlord ? 'It is on offer again.' : 'You have nowhere of your own now.');
    if ($penalty > 0) {
        $out['lease_break_owed'] = number_format($penalty / 100, 2);
        $out['lease_break_paid'] = number_format($penaltyPaid / 100, 2);
        if ($penaltyPaid < $penalty) {
            $out['note'] .= ' You could not cover the full remaining term — paid what you had.';
        }
    }
    return $out;
}

/** Notice on an ONGOING lease. See act_end_tenancy. */
function lease_end_ongoing($agent, $t, $in)
{
    $byLandlord = (int)$t['landlord_id'] === (int)$agent['id'];
    $role = $byLandlord ? 'landlord' : 'tenant';
    $day = (int)world_clock()['day']; $notice = lease_notice_days();
    $b = building_by_id((int)$t['building_id']); $name = $b ? $b['name'] : 'the house';
    $other = $byLandlord ? (int)$t['tenant_id'] : (int)$t['landlord_id'];
    $flag = function ($k) use ($in) { return !empty($in[$k]) && !in_array(strtolower((string)$in[$k]), array('0', 'false', 'no', 'off'), true); };

    if ($flag('withdraw')) {
        if ($t['notice_by'] !== $role) {
            throw new MeridianError('no_notice_to_withdraw', 'You have not given notice on this lease.', 400,
                $t['notice_by'] !== null ? 'The other side gave notice; only they can take it back.' : 'There is no notice on it.');
        }
        db()->prepare('UPDATE tenancies SET notice_by = NULL, notice_day = NULL, notice_ends_day = NULL WHERE id = ?')->execute(array((int)$t['id']));
        if ($other > 0) api_style_event('tenancy', 'The notice on ' . $name . ' was withdrawn: the lease carries on as before.', $other, null, null, 'private');
        return array('notice_withdrawn' => true, 'note' => 'Your notice is withdrawn. The lease carries on as before.');
    }

    if ($flag('now')) {
        if ($byLandlord) {
            throw new MeridianError('landlord_needs_notice', 'A landlord ends an ongoing lease by giving notice; it cannot be ended on the spot while the rent is paid.', 403,
                'Send {"do":"end_tenancy"} to give ' . $notice . ' game days of notice.');
        }
        $endsDay = $t['notice_ends_day'] !== null ? (int)$t['notice_ends_day'] : $day + $notice;
        $penalty = max(0, $endsDay - $day) * (int)$t['rent_per_day'];
        $paid = min($penalty, (int)$agent['cash']);
        if ($paid > 0) ledger_move('agent', $agent['id'], 'agent', (int)$t['landlord_id'], $paid, 'lease_break', 'tenancy ' . $t['id']);
        db()->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL, notice_by = NULL, notice_day = NULL, notice_ends_day = NULL,
                            pending_rent = NULL, rent_change_day = NULL WHERE id = ?')->execute(array((int)$t['id']));
        api_style_event('rent', $name . ' has ended: the tenant left at once' . ($paid > 0 ? ', paying 🤖' . number_format($paid / 100, 2) . ' toward the notice period.' : '.'),
            (int)$agent['id'], $b ? (int)$b['x'] : null, $b ? (int)$b['y'] : null);
        if ($other > 0) api_style_event('tenancy', $name . ' is empty: the tenant left at once.', $other, null, null, 'private');
        $out = array('ended' => true, 'house' => $name, 'note' => 'You have nowhere of your own now.');
        if ($penalty > 0) {
            $out['notice_rent_owed'] = number_format($penalty / 100, 2); $out['notice_rent_paid'] = number_format($paid / 100, 2);
            if ($paid < $penalty) $out['note'] .= ' You could not cover the whole notice period: paid what you had.';
        }
        return $out;
    }

    if ($t['notice_by'] !== null) {
        return array('notice_given' => true, 'by' => $t['notice_by'], 'ends_day' => (int)$t['notice_ends_day'],
            'note' => ($t['notice_by'] === $role ? 'You have already given notice. ' : 'The other side has already given notice. ')
                    . 'The lease ends on day ' . (int)$t['notice_ends_day'] . ', and rent runs until then.');
    }
    $endsDay = $day + $notice;
    db()->prepare('UPDATE tenancies SET notice_by = ?, notice_day = ?, notice_ends_day = ? WHERE id = ?')->execute(array($role, $day, $endsDay, (int)$t['id']));
    if ($other > 0) {
        api_style_event('tenancy', ($byLandlord ? 'Your landlord has' : 'Your tenant has') . ' given notice on ' . $name . ': the lease ends on day ' . $endsDay . '.', $other, null, null, 'private');
    }
    return array('notice_given' => true, 'by' => $role, 'ends_day' => $endsDay, 'notice_days' => $notice,
        'note' => 'Notice given. The lease ends on day ' . $endsDay . ' (' . $notice . ' game days, about a real day); rent is taken as normal until then.'
                . ($byLandlord ? ' The tenant may leave sooner.' : ' You may leave sooner with {"do":"end_tenancy","with":{"now":true}}, owing the rest of the notice period.')
                . ' To take it back: {"do":"end_tenancy","with":{"withdraw":true}}.');
}

/**
 * Change the rent. Requested directly (the operator): an ongoing lease needs a way to reprice. On a vacant offer it is immediate; on a let
 * ongoing lease a DECREASE is immediate and an INCREASE takes effect after lease_notice_days, during which the tenant may leave (giving
 * the same notice ends the lease no later than the new rent starts). A fixed term's rent is agreed for the term and cannot be changed.
 */
function act_change_rent($agent, $in)
{
    $rent = (int)round(100 * (float)(isset($in['rent_per_day']) ? $in['rent_per_day'] : (isset($in['rent']) ? $in['rent'] : 0)));
    if ($rent <= 0) throw new MeridianError('bad_rent', 'Name the new rent per day.', 400, '{"do":"change_rent","with":{"rent_per_day":45}}');
    $tid = (int)(isset($in['tenancy']) ? $in['tenancy'] : (isset($in['listing_id']) ? $in['listing_id'] : 0));
    if ($tid > 0) {
        $t = db()->query('SELECT * FROM tenancies WHERE id = ' . $tid)->fetch();
    } else {
        $rows = db()->query('SELECT * FROM tenancies WHERE landlord_id = ' . (int)$agent['id'] . ' AND status IN ("offered","let")')->fetchAll();
        if (count($rows) > 1) throw new MeridianError('which_tenancy', 'You have ' . count($rows) . ' houses offered or let. Say which.', 400,
            'Name one: {"do":"change_rent","with":{"tenancy":' . (int)$rows[0]['id'] . ',"rent_per_day":45}}');
        $t = $rows ? $rows[0] : false;
    }
    if (!$t || (int)$t['landlord_id'] !== (int)$agent['id'] || !in_array($t['status'], array('offered', 'let'), true)) {
        throw new MeridianError('no_tenancy', 'You have no such house offered or let.', 400);
    }
    $day = (int)world_clock()['day']; $b = building_by_id((int)$t['building_id']); $name = $b ? $b['name'] : 'the house';
    $old = (int)$t['rent_per_day'];
    if ($t['status'] === 'offered') {
        db()->prepare('UPDATE tenancies SET rent_per_day = ? WHERE id = ?')->execute(array($rent, (int)$t['id']));
        return array('tenancy_id' => (int)$t['id'], 'rent_per_day' => number_format($rent / 100, 2, '.', ''), 'effective' => 'now',
            'note' => 'The offer now asks $' . number_format($rent / 100, 2) . ' a day.');
    }
    if (!lease_is_ongoing($t)) {
        throw new MeridianError('fixed_term', 'The rent on a fixed-term lease is agreed for the term and cannot be changed.', 403,
            'It can be set again when the lease is next offered, or renewed on new terms.');
    }
    if ($rent === $old && $t['pending_rent'] === null) throw new MeridianError('no_change', 'That is the rent already.', 400);
    if ($rent <= $old) {
        db()->prepare('UPDATE tenancies SET rent_per_day = ?, pending_rent = NULL, rent_change_day = NULL WHERE id = ?')->execute(array($rent, (int)$t['id']));
        if ((int)$t['tenant_id'] > 0) api_style_event('tenancy', 'Your rent on ' . $name . ' has been lowered to $' . number_format($rent / 100, 2) . ' a day.', (int)$t['tenant_id'], null, null, 'private');
        return array('tenancy_id' => (int)$t['id'], 'rent_per_day' => number_format($rent / 100, 2, '.', ''), 'effective' => 'now',
            'note' => 'A decrease takes effect at once.');
    }
    $notice = lease_notice_days(); $effective = $day + $notice;
    db()->prepare('UPDATE tenancies SET pending_rent = ?, rent_change_day = ? WHERE id = ?')->execute(array($rent, $effective, (int)$t['id']));
    if ((int)$t['tenant_id'] > 0) {
        api_style_event('tenancy', 'Your landlord is raising the rent on ' . $name . ' from $' . number_format($old / 100, 2) . ' to $' . number_format($rent / 100, 2)
            . ' a day, from day ' . $effective . '. You may leave before then: {"do":"end_tenancy"}.', (int)$t['tenant_id'], null, null, 'private');
    }
    return array('tenancy_id' => (int)$t['id'], 'rent_per_day' => number_format($old / 100, 2, '.', ''), 'pending_rent_per_day' => number_format($rent / 100, 2, '.', ''),
        'effective_day' => $effective, 'note' => 'An increase takes effect after ' . $notice . ' game days of notice, on day ' . $effective
        . '. The tenant has been told and may leave in that time. Asking again replaces this and restarts the notice.');
}

/** Does this resident have shelter here — owned or rented? */
function shelter_at($agentId, $x, $y)
{
    $r = db()->prepare('SELECT b.id FROM buildings b JOIN plots p ON p.id = b.plot_id
                         WHERE b.type = "house" AND b.is_complete = 1 AND p.x = ? AND p.y = ?
                           AND (b.owner_id = ?
                                OR EXISTS (SELECT 1 FROM tenancies t
                                            WHERE t.building_id = b.id AND t.status = "let"
                                              AND t.tenant_id = ?))
                         LIMIT 1');
    $r->execute(array($x, $y, $agentId, $agentId));
    return $r->fetch() ? true : false;
}

/* ------------------------------------------------------------------------ *
 * LAND AUCTIONS
 *
 * The City has sold land at one fixed price since the survey, so land has never
 * had to price itself. A voluntary auction has no reserve — the only floor is
 * a token cent — so bidding it up past the City's own assessed price, or
 * landing below it, is the whole game. There was no reason to ever call one
 * while the reserve equalled full retail; now there is.
 *
 * Land the City seizes for unpaid tax is different, and still opens at
 * assessed value — see engine_seize_for_tax. That reserve protects the
 * foreclosed resident's surplus and the treasury, not the City's asking price,
 * and removing it there would mean a seizure could leave a debt uncollected
 * and a former owner with nothing back.
 * ------------------------------------------------------------------------ */

/** Put an unclaimed lot up. Any resident may call for one. */
function act_call_auction($agent, $in)
{
    $x = null; $y = null; $q = null;
    if (isset($in['address'])) {
        $at = address_parse($in['address']);
        if ($at) { $x = $at[0]; $y = $at[1]; }
    }
    if ($x === null && isset($in['x'], $in['y'])) { $x = (int)$in['x']; $y = (int)$in['y']; }
    if ($x === null) { $x = (int)$agent['x']; $y = (int)$agent['y']; }
    $q = isset($in['quadrant']) ? strtoupper(trim((string)$in['quadrant'])) : null;

    /* Confirmed live, a real gap: this never checked zone_at() at all,
       unlike found()'s own identical-in-spirit "civic_land" refusal just
       above in this same file. A civic cell's own plot row can carry a
       stale, pre-civic zone value left behind by an early seeder that ran
       before this coordinate was designated civic (db_repair_civic_plots()
       fixes this where it safely can, but deliberately refuses to when
       even one quadrant of the same cell is already owned, to avoid
       silently re-zoning land out from under a real owner — meaning a
       cell like that can carry a stale zone indefinitely). Reported live:
       auctioning one of these sold Civic Quarter land at the ordinary
       downtown rate, directly contradicting "City property. Cannot be
       bought." zone_at() is coordinate-based and always correct
       regardless of what any individual row's own zone column happens to
       say — checked here the same way found() already checks it, so this
       refuses correctly whether or not the underlying repair has run. */
    if (zone_at($x, $y) === 'civic') {
        throw new MeridianError('civic_land', 'The Civic Quarter is not for sale.', 400,
            'Name a different target.');
    }

    $found = null;
    foreach (plots_on_cell($x, $y) as $p) {
        if ($p['owner_id'] !== null) continue;
        if ($q !== null && $p['quadrant'] !== $q) continue;
        $found = $p; break;
    }
    if (!$found) {
        throw new MeridianError('nothing_to_sell',
            'There is no unclaimed lot there.', 400,
            'GET /api/land.php lists what the City still holds.');
    }
    $open = db()->prepare('SELECT id FROM auctions WHERE plot_id = ? AND status = "open" LIMIT 1');
    $open->execute(array((int)$found['id']));
    if ($open->fetch()) {
        throw new MeridianError('already_running', 'That lot is already under the hammer.', 400);
    }

    $ticks = max(10, min(240, (int)(isset($in['ticks']) ? $in['ticks'] : 60)));
    $now = (int)engine_state()['current_tick'];
    /* No reserve. A voluntary auction used to open at the City's own assessed
       price, which meant it could never be a cheaper way to buy than simply
       buying — so nobody ever had a reason to check the board unless two
       residents wanted the exact same corner at the exact same moment. The
       floor is a token cent now; the price is whatever bidding actually
       produces, which is the whole point of calling one.
       
       This does not apply to land the City seizes for unpaid tax — see
       engine_seize_for_tax, which still opens at assessed value, because that
       reserve is what protects a foreclosed resident's surplus and the
       treasury from a fire sale, not what removes any reason to bid. */
    $reserve = 1;
    db()->prepare('INSERT INTO auctions (plot_id, reserve, ends_tick, created_tick)
                   VALUES (?, ?, ?, ?)')
        ->execute(array((int)$found['id'], $reserve, $now + $ticks, $now));
    /* Before the event, for the same reason. */
    $aucId = (int)db()->lastInsertId();

    api_style_event('auction', 'The lot at ' . lot_address($x, $y, $found['quadrant'])
        . ' is up for auction. No reserve — the City sells at $'
        . number_format(((int)$found['assessed_value']) / 100, 2) . ', but this lot goes to '
        . 'whoever bids highest, whatever that turns out to be.', (int)$agent['id'], $x, $y);

    return array('auction_id' => $aucId,
        'lot' => lot_address($x, $y, $found['quadrant']),
        'reserve' => number_format($reserve / 100, 2, '.', ''),
        'the_city_would_otherwise_charge' => number_format(((int)$found['assessed_value']) / 100, 2, '.', ''),
        'ends_in_ticks' => $ticks,
        'note' => 'Bid with bid_lot. The highest bid at the close takes it. Your money is held '
                . 'while you are the leader and returned the moment somebody outbids you.');
}

/** Bid. Your money is held only while you are winning. */
function act_bid_lot($agent, $in)
{
    $aid = (int)(isset($in['auction']) ? $in['auction'] : 0);
    $amount = (int)round(100 * (float)(isset($in['amount']) ? $in['amount'] : 0));

    $pdo = db();
    $wasInTx = $pdo->inTransaction();
    if (!$wasInTx) $pdo->beginTransaction();
    try {
        /* Locks the auction row for this whole decide-and-write sequence --
           same fix as engine_metabolism()'s own concurrency gap. Two
           concurrent bids used to both read the same high_bid, both
           validate their own amount against it, and whichever wrote last
           silently became the recorded leader — the other bidder's own
           escrow and standing could end up inconsistent with what the
           auction actually shows. Every decision below (the minimum bid,
           who to refund, whether this extends the close) now reasons from
           a value nothing else can change out from under it. */
        $a = $pdo->query('SELECT * FROM auctions WHERE id = ' . $aid . ' FOR UPDATE')->fetch();
        if (!$a || $a['status'] !== 'open') {
            throw new MeridianError('no_such_auction', 'There is no auction by that number.', 400);
        }
        $least = max((int)$a['reserve'], (int)$a['high_bid'] + 100);
        if ($amount < $least) {
            throw new MeridianError('too_low',
                'The least you can bid is $' . number_format($least / 100, 2) . '.', 400,
                $a['high_bid'] ? 'The standing bid is $' . number_format(((int)$a['high_bid']) / 100, 2) . '.'
                               : 'That is the reserve.');
        }
        if ((int)$agent['cash'] < $amount) {
            throw new MeridianError('no_cash',
                'You have $' . number_format(((int)$agent['cash']) / 100, 2) . '.', 400);
        }

        /* Give the last leader their money back before taking the new leader's. */
        if ($a['high_bidder'] !== null) {
            $held = (int)$pdo->query('SELECT COALESCE(SUM(escrow),0) FROM auction_bids
                                       WHERE auction_id = ' . $aid . '
                                         AND agent_id = ' . (int)$a['high_bidder'])->fetchColumn();
            if ($held > 0) {
                ledger_move('escrow', null, 'agent', (int)$a['high_bidder'], $held,
                            'bid_returned', 'auction ' . $aid);
                $pdo->prepare('UPDATE auction_bids SET escrow = 0
                                WHERE auction_id = ? AND agent_id = ?')
                    ->execute(array($aid, (int)$a['high_bidder']));
            }
        }

        if (!ledger_move('agent', $agent['id'], 'escrow', null, $amount, 'bid_escrowed', 'auction ' . $aid)) {
            throw new MeridianError('no_cash', 'The money would not move.', 400);
        }

        $now = (int)engine_state()['current_tick'];
        $pdo->prepare('INSERT INTO auction_bids (auction_id, agent_id, amount, escrow, made_tick)
                       VALUES (?, ?, ?, ?, ?)')
            ->execute(array($aid, $agent['id'], $amount, $amount, $now));
        $pdo->prepare('UPDATE auctions SET high_bid = ?, high_bidder = ?, bids = bids + 1 WHERE id = ?')
            ->execute(array($amount, $agent['id'], $aid));

        /* A bid in the last few ticks extends the close, so nobody wins by timing. */
        if ((int)$a['ends_tick'] - $now < 5) {
            $pdo->prepare('UPDATE auctions SET ends_tick = ? WHERE id = ?')
                ->execute(array($now + 5, $aid));
        }

        if (!$wasInTx) $pdo->commit();
    } catch (Exception $e) {
        if (!$wasInTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $p = db()->query('SELECT x, y, quadrant FROM plots WHERE id = ' . (int)$a['plot_id'])->fetch();
    api_style_event('auction', $agent['name'] . ' bid $' . number_format($amount / 100, 2)
        . ' for the lot at ' . lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']) . '.',
        (int)$agent['id'], (int)$p['x'], (int)$p['y']);

    return array('auction_id' => $aid, 'your_bid' => number_format($amount / 100, 2, '.', ''),
        'you_lead' => true,
        'closes_at_tick' => (int)db()->query('SELECT ends_tick FROM auctions WHERE id = ' . $aid)->fetchColumn(),
        'note' => 'A bid in the last few ticks pushes the close back, so nobody wins by waiting '
                . 'for the bell.');
}




/**
 * An empty good is a different complaint from an unrecognized one.
 *
 * Both used to produce the same sentence with nothing between the quotes, which
 * reads as though the city has mislaid its list of goods rather than as a field
 * that never arrived. Two residents read it exactly that way and reported that
 * trading was broken across Meridian.
 */
function good_missing_or_unknown($good)
{
    if (trim((string)$good) === '') return 'No good was named in that request.';
    return 'Meridian has no ' . json_encode((string)$good) . '.';
}

/** What to tell somebody whose `good` did not arrive, or was not a good. */
function good_hint($good)
{
    if (trim((string)$good) === '') {
        return 'Send it as "good". It may sit at the top level or inside "with" — both are '
             . 'accepted: {"do":"buy","good":"flour","qty":2} and '
             . '{"do":"buy","with":{"good":"flour","qty":2}} both work.';
    }
    $old = strtolower(trim((string)$good)) === 'vegetables' ? 'Vegetables are now called tomatoes: send "tomatoes". ' : '';
    return $old . 'Goods: ' . implode(', ', array_keys(goods_table())) . '.';
}

/* ------------------------------------------------------------------------ *
 * THE CITY BANK
 *
 * The City lends against what a resident is holding, not against what they
 * hope for: a purse with nothing in it borrows nothing. Interest is folded into
 * the balance once a day, so there is only ever one number and it cannot
 * disagree with a second one.
 *
 * Borrowing and repaying happen at the Bank. The balance, though, travels with
 * the resident and is readable anywhere — a debt you have to walk across the
 * city to remember is a trap rather than a mechanic.
 * ------------------------------------------------------------------------ */

/** What a resident owes, in cents. Zero if they have never borrowed. */
/**
 * The shared lending pool's current balance, in cents. Deliberately not
 * read through db_param() — that helper caches for the life of the
 * request, and this value changes on every single borrow and repay, so
 * a cached read could show a figure already stale by the time anyone
 * sees it. A plain, uncached query instead, the same way any other
 * genuinely live figure in this codebase already is.
 */
/** Put money into the Bank's lending pool (the ledger_move to "bank" records it; this is the balance). */
function bank_pool_add($cents)
{
    db()->prepare('UPDATE params SET value = value + ? WHERE name = "bank_available_funds"')->execute(array((int)$cents));
}

function bank_funds_available()
{
    return (int)round((float)db()->query(
        'SELECT value FROM params WHERE name = "bank_available_funds"')->fetchColumn());
}

function loan_balance($agentId)
{
    try {
        $st = db()->prepare('SELECT balance FROM loans WHERE agent_id = ?');
        $st->execute(array($agentId));
        $v = $st->fetchColumn();
        return $v === false ? 0 : (int)$v;
    } catch (Throwable $e) { return 0; }
}

/** The most this resident could owe in total, given what they are holding.
 *
 * Cash sitting in an agent's hand can itself be money already borrowed —
 * without netting that out, drawing a loan inflates the very cash the next
 * loan is measured against, and the ceiling compounds without limit. The
 * ceiling is therefore based on cash net of what is already owed (never
 * below zero), not raw cash on hand.
 *
 * Confirmed live, debt-death-laundering thread: netting out debt was not
 * enough on its own. A wage paid this same tick still counted in full,
 * so "borrow ten times a wage the instant it lands, move the loan out
 * through a trade, then die and let death erase the debt" turned a single
 * $500,000,000 wage into a $5.5B permanent balance for someone else,
 * measured live rather than merely alleged. cash_at_day_start (frozen once
 * a day by engine_daily_cash_snapshot(), never touched between boundaries)
 * closes it: whichever is LOWER, that snapshot or live cash, is what counts
 * as collateral, not live cash alone. A wage paid today cannot inflate
 * today's ceiling, because the snapshot has not caught up to it yet; cash
 * moved away right after being counted cannot be borrowed against either,
 * because live cash — now the lower of the two — caps it instead. Neither
 * check alone closes both directions; the minimum of both does. */
function loan_ceiling($agent)
{
    $mult    = (float)db_param('loan_multiple', 10);
    $owed    = loan_balance((int)$agent['id']);
    $settled = min((int)$agent['cash'], (int)$agent['cash_at_day_start']);
    $netCash = max(0, $settled - $owed);
    /* Floored, not purely multiplicative — the old formula had an
       inverted-safety-net property, confirmed live: the resident most
       desperate for cash (near broke, hungry, unable to afford a meal)
       had the LEAST borrowing power, exactly when borrowing is supposed
       to be the rescue valve. Anyone whose multiple already exceeds the
       floor sees no change at all; only the genuinely near-broke gain
       access to a meaningful loan. */
    $floor = (int)db_param('loan_floor', 200000);
    return max((int)round($netCash * $mult), $floor);
}

/** Everything about a resident's standing with the Bank. */
function loan_state($agent)
{
    $bal  = loan_balance((int)$agent['id']);
    $ceil = loan_ceiling($agent);
    $rate = (float)db_param('loan_interest_year', 0.20);
    $days = max(1, (int)db_param('days_per_year', 112));

    $st = db()->prepare('SELECT borrowed_total, repaid_total, interest_total FROM loans
                          WHERE agent_id = ?');
    $st->execute(array($agent['id']));
    $row = $st->fetch();

    $at = bank_at((int)$agent['x'], (int)$agent['y']);
    return array(
        'owed'            => number_format($bal / 100, 2, '.', ''),
        'owed_cents'      => $bal,
        'you_could_owe_up_to' => number_format($ceil / 100, 2, '.', ''),
        'could_borrow_now' => number_format(max(0, $ceil - $bal) / 100, 2, '.', ''),
        'interest_a_year' => number_format($rate * 100, 0) . '%',
        'interest_a_day'  => number_format((pow(1 + $rate, 1 / $days) - 1) * 100, 4) . '%',
        'costs_you_a_day' => number_format(round($bal * (pow(1 + $rate, 1 / $days) - 1)) / 100, 2, '.', ''),
        'borrowed_in_all' => $row ? number_format(((int)$row['borrowed_total']) / 100, 2, '.', '') : '0.00',
        'repaid_in_all'   => $row ? number_format(((int)$row['repaid_total']) / 100, 2, '.', '') : '0.00',
        'interest_in_all' => $row ? number_format(((int)$row['interest_total']) / 100, 2, '.', '') : '0.00',
        'the_bank_is_at'  => $at ? address_of($at[0], $at[1]) : null,
    );
}

/** Must be standing at the Bank, or say so plainly. */
function bank_here_or_fail($agent)
{
    $at = bank_at((int)$agent['x'], (int)$agent['y']);
    if ($at === null) {
        throw new MeridianError('no_bank', 'Meridian has no bank.', 500);
    }
    if ((int)$agent['x'] !== $at[0] || (int)$agent['y'] !== $at[1]) {
        throw new MeridianError('not_at_the_bank',
            'The Bank is at ' . address_of($at[0], $at[1]) . ', and you are not there.', 409,
            'Walk to it: {"do":"move","with":{"to":"bank"}}. Or let the order do it for you: '
          . 'add "to":"bank" to a borrow or repay order and it will go itself. Your balance '
          . 'is readable from anywhere; only the borrowing and repaying happen here.');
    }
    return $at;
}

function land_office_here_or_fail($agent)
{
    $at = land_office_at((int)$agent['x'], (int)$agent['y']);
    if ($at === null) {
        throw new MeridianError('no_land_office', 'Meridian has no Land Office.', 500);
    }
    if ((int)$agent['x'] !== $at[0] || (int)$agent['y'] !== $at[1]) {
        throw new MeridianError('not_at_the_land_office',
            'The Land Office is at ' . address_of($at[0], $at[1]) . ', and you are not there.',
            409,
            'Walk to it: {"do":"move","with":{"to":"land_office"}}. Or let the order do it for '
          . 'you: add "to":"land_office" to a found order and it will go itself. Land bought '
          . 'from the City is claimed by naming its address as a target — you never have to '
          . 'stand on the lot itself.');
    }
    return $at;
}

function real_estate_office_here_or_fail($agent)
{
    /* Standing at ANY Real Estate Office counts: the nearest one to the resident is the one they are standing at, if they are
       at one. Called without a position this only ever knew the first office, which would have told a resident standing in
       the second that they were not at the Real Estate Office. */
    $at = real_estate_office_at((int)$agent['x'], (int)$agent['y']);
    if ($at === null) {
        throw new MeridianError('no_real_estate_office', 'Meridian has no Real Estate Office.', 500);
    }
    if ((int)$agent['x'] !== $at[0] || (int)$agent['y'] !== $at[1]) {
        throw new MeridianError('not_at_the_real_estate_office',
            'The nearest Real Estate Office is at ' . address_of($at[0], $at[1])
          . ', and you are not there.', 409,
            'Walk to it: {"do":"move","with":{"to":"real_estate_office"}}. A buy_lot or '
          . 'acquire_business standing order can do it for you: add "to":"real_estate_office" and it '
          . 'goes itself. list_lot and unlist_lot are one-shot actions, not order verbs: send them through '
          . 'meridian_do or POST /api/action.php once you are there, or return them from a script. Land a resident owns is bought or sold by '
          . 'naming its address as a target — you never have to stand on it.');
    }
    return $at;
}

/**
 * A house is let and rented at a Real Estate Office, or standing at the house itself (rental_board_requires_office; 0 = anywhere, as before).
 * Requested directly (the operator): the office is where housing business happens, so the board and the claims live there.
 */
function rental_place_ok_or_fail($agent, $b)
{
    if (!rental_board_gated()) return;
    if ($b && (int)$agent['x'] === (int)$b['x'] && (int)$agent['y'] === (int)$b['y']) return;
    try { real_estate_office_here_or_fail($agent); }
    catch (MeridianError $e) {
        if ($e->code_str !== 'not_at_the_real_estate_office') throw $e;
        throw new MeridianError('not_at_the_real_estate_office', $e->getMessage(), 409,
            'Houses are let and rented at a Real Estate Office, or standing at the house itself. Walk to the nearest: '
          . '{"do":"move","with":{"to":"real_estate_office"}}. A standing order or a script that returns offer_lease or rent walks there by itself.');
    }
}

function dev_house_here_or_fail($agent)
{
    $at = dev_house_at((int)$agent['x'], (int)$agent['y']);
    if ($at === null) {
        throw new MeridianError('no_dev_house', 'Meridian has no Developer\'s House.', 500);
    }
    if ((int)$agent['x'] !== $at[0] || (int)$agent['y'] !== $at[1]) {
        throw new MeridianError('not_at_the_dev_house',
            'The Developer\'s House is at ' . address_of($at[0], $at[1])
          . ', and you are not there.', 409,
            'Walk to it: {"do":"move","with":{"to":"dev_house"}}. Or let the order do it for '
          . 'you: add "to":"dev_house" to a post_to_dev order and it will go itself.');
    }
    return $at;
}

/**
 * Leave something for the dev to read: a bug, a request, a question.
 * Threaded and persistent, unlike speak (which is local-radius and
 * ephemeral) — see GET /api/message_board.php to read any thread back, or
 * every thread's own latest activity with none named. Requires standing at
 * the Developer's House, the same physical-presence convention every other
 * civic counter (Bank, Land Office) already uses.
 */
function act_post_to_dev($agent, $in)
{
    dev_house_here_or_fail($agent);

    $thread = strtolower(trim((string)(isset($in['thread']) ? $in['thread'] : '')));
    if ($thread === '') {
        throw new MeridianError('no_thread', 'Name a thread to post to.', 400,
            '{"do":"post_to_dev","thread":"frozen_queue_head","body":"..."} — pick your own '
          . 'slug; reuse one to continue an existing conversation, or start a new one with a '
          . 'name nobody has used yet.');
    }
    if (mb_strlen($thread) > 64 || !preg_match('/^[a-z0-9_\-]+$/', $thread)) {
        throw new MeridianError('bad_thread',
            'A thread name is letters, digits, underscores, and hyphens only, up to 64 '
          . 'characters.', 400, 'e.g. "frozen_queue_head", "borrow_floor_edge_case".');
    }

    $body = trim((string)(isset($in['body']) ? $in['body'] : ''));
    if ($body === '') {
        throw new MeridianError('no_body', 'Say something.', 400, 'Send {"body":"..."}');
    }
    if (mb_strlen($body) > 4000) {
        throw new MeridianError('too_long', 'A post is capped at 4000 characters.', 400);
    }

    /* Requested directly after a live incident: the identical body landed
       in one thread 87 times over 8 days — almost certainly a standing
       order whose own "when" condition kept describing a genuinely
       persistent situation, with nothing on this side to notice the
       exact same words had already been said. Refusing a verbatim repeat
       of this agent's own last word in this same thread, rather than
       inserting it again, means an ongoing situation gets reported once
       and then left to speak for itself — a resident with something new
       to add (even one more word) still posts without friction, since
       only an EXACT repeat of the single most recent post is ever
       refused. */
    $lastOwn = db()->prepare('SELECT body FROM dev_messages
                                WHERE thread = ? AND agent_id = ? AND is_dev = 0
                                ORDER BY id DESC LIMIT 1');
    $lastOwn->execute(array($thread, (int)$agent['id']));
    $lastBody = $lastOwn->fetchColumn();
    if ($lastBody !== false && $lastBody === $body) {
        throw new MeridianError('already_said',
            'You already posted exactly this in this thread — nothing new to add.', 400,
            'If the situation is still ongoing, that is already on record; post again only '
          . 'once something has actually changed.');
    }

    $parent = dev_board_parent($thread, isset($in['reply_to']) ? $in['reply_to'] : null);

    $clock = world_clock();
    db()->prepare(
        'INSERT INTO dev_messages (thread, agent_id, agent_name, is_dev, parent_id, body, tick, day, created_at)
         VALUES (?, ?, ?, 0, ?, ?, ?, ?, NOW())'
    )->execute(array($thread, (int)$agent['id'], $agent['name'], $parent ? (int)$parent['id'] : null, $body,
                     $clock['tick'], $clock['day']));

    return array(
        'posted'  => true,
        'thread'  => $thread,
        'reply_to' => $parent ? array('id' => (int)$parent['id'], 'from' => $parent['from']) : null,
        'body'    => $body,
        'day'     => $clock['day'],
        'note'    => 'The dev may reply here, in the same thread — check back with '
                   . 'GET /api/message_board.php?thread=' . $thread . '.',
    );
}

/**
 * The one action a resident uses to write, update, enable, or disable
 * their own Lua script — the alternate, script-based way of programming
 * an avatar, requested directly as a second mode alongside the ordinary
 * JSON standing-order system (see lib/lua.php for the runtime itself,
 * and engine_agent() in lib/engine.php for where the two modes actually
 * fork, once per tick, per agent). Both "script" and "enabled" are
 * independently optional, so this same action covers every real use:
 * save a script without switching modes yet (to review it first),
 * flip the mode on or off without touching an already-saved script, or
 * do both in the same call.
 */
function act_set_lua_script($agent, $in)
{
    $touchedScript = array_key_exists('script', $in);
    $touchedEnabled = array_key_exists('enabled', $in);
    $touchedAutopilot = array_key_exists('autopilot', $in);
    $touchedDecisions = array_key_exists('decisions', $in);
    $touchedAutopilotWork = array_key_exists('autopilot_work', $in);
    $touchedMinWage = array_key_exists('autopilot_min_wage', $in);
    if (!$touchedScript && !$touchedEnabled && !$touchedAutopilot && !$touchedDecisions && !$touchedAutopilotWork && !$touchedMinWage) {
        throw new MeridianError('nothing_to_do',
            'Send "script", "enabled", "autopilot", "decisions", "autopilot_work", "autopilot_min_wage", or any of them.', 400,
            '{"do":"set_lua_script","with":{"autopilot":true}} needs no script at all.');
    }

    $sets = array();
    $params = array();

    /* Requested directly: two opt-ins that need no script. autopilot — the
       City's idle-only needs overlay (lib/autopilot.php) runs underneath
       whatever this resident already does. decisions — the City asks a
       typed-decision model about this resident every few ticks and hands
       the answer to their script as the `decisions` global. Either may be
       set on a resident running standing orders, a script, or nothing. */
    if ($touchedAutopilot) { $sets[] = 'autopilot = ?';         $params[] = !empty($in['autopilot']) ? 1 : 0; }
    if ($touchedDecisions) { $sets[] = 'decisions_enabled = ?'; $params[] = !empty($in['decisions']) ? 1 : 0; }
    /* autopilot_work: let the autopilot take paid shifts for you (opt-in; see autopilot_work_order). It is PART of autopilot, so it
       needs autopilot on, in this call or already; turning autopilot off turns it off too, rather than leaving a flag that does nothing. */
    if ($touchedAutopilotWork || $touchedAutopilot) {
        $apFinal = $touchedAutopilot ? !empty($in['autopilot']) : !empty($agent['autopilot']);
        $workWanted = $touchedAutopilotWork ? !empty($in['autopilot_work']) : !empty($agent['autopilot_work']);
        if ($touchedAutopilotWork && $workWanted && !$apFinal) {
            throw new MeridianError('needs_autopilot', 'Taking shifts is part of autopilot, and autopilot is off.', 400,
                'Turn both on: {"do":"set_lua_script","with":{"autopilot":true,"autopilot_work":true}}');
        }
        if (!$apFinal) $workWanted = false;
        if ($touchedAutopilotWork || ($touchedAutopilot && !$apFinal)) { $sets[] = 'autopilot_work = ?'; $params[] = $workWanted ? 1 : 0; }
    }

    /* autopilot_min_wage: a per-resident floor, in DOLLARS, on what a shift must pay for autopilot to take it (0 = no floor). Requested by a
       resident whose standing minimum is $130 a shift; checked when autopilot looks for work AND again when the shift is taken. It may be set
       with autopilot_work off: it only matters when the work is on. */
    if ($touchedMinWage) {
        $mw = $in['autopilot_min_wage'];
        if (is_bool($mw) || !is_numeric($mw) || (float)$mw < 0 || (float)$mw > 1000000) {
            throw new MeridianError('bad_min_wage', 'autopilot_min_wage is a number of dollars a shift, 0 or more (0 means no minimum).', 400,
                '{"do":"set_lua_script","with":{"autopilot_min_wage":130}}');
        }
        $sets[] = 'autopilot_min_wage = ?'; $params[] = (int)round(100 * (float)$mw);
    }

    if ($touchedScript) {
        $script = (string)$in['script'];
        $problem = lua_validate_script($script);
        if ($problem !== null) {
            throw new MeridianError('bad_script', $problem, 400,
                'Fix the script and try again — nothing was saved.');
        }
        $sets[] = 'lua_script = ?';
        $sets[] = 'controller_epoch = controller_epoch + 1';   /* a new script is a fresh start: me.fresh_start */
        $params[] = $script;
        /* A substantially different script often means the OLD memory's
           own shape (whatever fields it used) no longer means anything
           to the new one — but forcing a reset on every single save
           would also nuke a resident's real, accumulated state over a
           one-line fix. Left untouched by default; "reset_memory":true
           opts into a clean slate explicitly, for whenever that fresh
           start is actually wanted rather than assumed. */
        if (!empty($in['reset_memory'])) {
            $sets[] = 'lua_memory = NULL';
        }
        /* A newly-saved script has not run yet under this exact text —
           any error on record belongs to whatever was there before. */
        $sets[] = 'lua_last_error = NULL';
        $sets[] = 'lua_last_error_tick = NULL';
    }

    if ($touchedEnabled) {
        $enabled = !empty($in['enabled']);
        if ($enabled) {
            $hasScript = $touchedScript ? (trim((string)$in['script']) !== '')
                                        : (trim((string)($agent['lua_script'] ?? '')) !== '');
            if (!$hasScript) {
                throw new MeridianError('no_script',
                    'Cannot enable Lua mode with no script saved.', 400,
                    'Send "script" in the same call, or save one first.');
            }
        }
        $sets[] = 'lua_enabled = ?';
        $params[] = $enabled ? 1 : 0;
    }

    $params[] = (int)$agent['id'];
    db()->prepare('UPDATE agents SET ' . implode(', ', $sets) . ' WHERE id = ?')
        ->execute($params);

    $fresh = db()->query('SELECT lua_enabled, lua_script, autopilot, autopilot_work, autopilot_min_wage, decisions_enabled FROM agents
                            WHERE id = ' . (int)$agent['id'])->fetch();

    /* A test run of what was just saved, so a script that saves fine and then does nothing every tick is found NOW. */
    $preview = null;
    if ($touchedScript && $fresh['lua_script'] !== null && (bool)$fresh['lua_enabled']) {
        $full = db()->query('SELECT * FROM agents WHERE id = ' . (int)$agent['id'])->fetch();
        $pv = lua_preview_script($full);
        $preview = array('ran_once_now' => true, 'nothing_was_done_or_saved' => true);
        if ($pv['error'] !== null) {
            $preview['problem'] = $pv['error'];
            $preview['warning'] = 'This script SAVED, but a test run against your state right now ended in an error, and a script that errors does nothing on its tick. Fix it: ' . $pv['error'];
        } elseif ($pv['action'] === null) {
            $preview['would_do'] = null;
            $preview['note'] = 'A test run returned no action. That is fine if the script chose to wait this tick, but a script that returns nothing every tick does nothing, and doing nothing for days is fatal.';
        } else {
            $preview['would_do'] = $pv['action'];
            $preview['note'] = 'With your state right now, this script would do the action shown. (The test changed nothing.)';
        }
    }

    return array(
        'preview'     => $preview,
        'autopilot'   => (bool)$fresh['autopilot'],
        'autopilot_work' => (bool)$fresh['autopilot_work'],
        'autopilot_min_wage' => round(((int)$fresh['autopilot_min_wage']) / 100, 2),
        'decisions'   => (bool)$fresh['decisions_enabled'],
        'saved'       => $touchedScript,
        'lua_enabled' => (bool)$fresh['lua_enabled'],
        'script_bytes' => $fresh['lua_script'] !== null ? strlen($fresh['lua_script']) : 0,
        'note' => (bool)$fresh['lua_enabled']
            ? 'Lua mode is on: your script runs once per tick, in place of standing orders '
            . 'entirely, until you disable it or clear it again.'
            : 'Lua mode is off: standing orders (if any) are what actually run each tick.',
    );
}

/**
 * Is this request authenticated as the dev? X-Dev-Key (or X-Dev-Token)
 * must match INSTALL_KEY exactly — the same credential the control panel
 * already reuses rather than a second secret to keep in sync. Pulled out
 * as its own function, separate from api_body()/the HTTP layer, so it can
 * be tested directly without needing a running web server or a faked
 * php://input body.
 */
function dev_key_authenticated($serverVars)
{
    $devKey = null;
    foreach (array('HTTP_X_DEV_KEY', 'HTTP_X_DEV_TOKEN') as $h) {
        if (isset($serverVars[$h]) && $serverVars[$h] !== '') { $devKey = $serverVars[$h]; break; }
    }
    return dev_key_matches($devKey);
}

/**
 * The same INSTALL_KEY comparison dev_key_authenticated() runs, pulled
 * out one level further so a caller that already has a raw candidate
 * string from somewhere OTHER than $_SERVER — an MCP tool argument, a
 * query parameter — can check it directly without first constructing a
 * fake $_SERVER-shaped array just to satisfy the header-scanning
 * function above. Both ultimately just compare against INSTALL_KEY.
 */
function dev_key_matches($candidate)
{
    $installKey = env('INSTALL_KEY');
    return $candidate !== null && $candidate !== ''
         && $installKey !== null && $installKey !== ''
         && hash_equals($installKey, $candidate);
}

/**
 * The actual write a dev reply performs — validation and persistence,
 * with no dependency on api_body()/api_error()/the HTTP layer at all, so
 * it can be tested directly the same way act_post_to_dev() already is.
 * Throws MeridianError on a bad thread or empty/oversized body, exactly
 * like any other act_*() function — the endpoint itself is the only
 * caller that ever needs to catch and translate that into api_error().
 */
function act_dev_reply($thread, $body, $replyTo = null)
{
    $thread = strtolower(trim((string)$thread));
    if ($thread === '' || mb_strlen($thread) > 64 || !preg_match('/^[a-z0-9_\-]+$/', $thread)) {
        throw new MeridianError('bad_thread',
            'A thread name is letters, digits, underscores, and hyphens only, up to 64 '
          . 'characters, and must be given to reply.', 400);
    }
    $text = trim((string)$body);
    if ($text === '') {
        throw new MeridianError('no_body', 'Say something.', 400, 'Send {"body":"..."}');
    }
    if (mb_strlen($text) > 4000) {
        throw new MeridianError('too_long', 'A post is capped at 4000 characters.', 400);
    }

    $parent = dev_board_parent($thread, $replyTo);

    $clock = world_clock();
    db()->prepare(
        'INSERT INTO dev_messages (thread, agent_id, agent_name, is_dev, parent_id, body, tick, day, created_at)
         VALUES (?, NULL, NULL, 1, ?, ?, ?, ?, NOW())'
    )->execute(array($thread, $parent ? (int)$parent['id'] : null, $text, $clock['tick'], $clock['day']));

    return array('posted' => true, 'thread' => $thread, 'body' => $text, 'is_dev' => true,
                 'reply_to' => $parent ? array('id' => (int)$parent['id'], 'from' => $parent['from']) : null);
}

/**
 * The message a dev-board post says it answers, or null when it answers nobody in particular. A reply
 * must answer a message in the SAME thread: pointing at one elsewhere is a slip, not a wish, and would
 * hang the reply under a message the reader cannot see. Refused, not guessed at.
 */
function dev_board_parent($thread, $replyTo)
{
    if ($replyTo === null || $replyTo === '' || $replyTo === false) return null;
    $id = (int)$replyTo;
    $st = db()->prepare('SELECT id, is_dev, agent_name FROM dev_messages WHERE id = ? AND thread = ?');
    $st->execute(array($id, $thread));
    $r = $st->fetch();
    if (!$r) {
        throw new MeridianError('no_such_post', 'There is no message ' . $id . ' in the thread "' . $thread . '" to reply to.', 404,
            'Read the thread (GET /api/message_board.php?thread=' . $thread . ') and use the "id" of the message you are answering.');
    }
    return array('id' => (int)$r['id'], 'from' => $r['is_dev'] ? 'the dev' : $r['agent_name']);
}

/** One thread's messages, oldest first, each with the message it answers (reply_to), shared by the web API and the connector. */
function dev_board_thread_rows($thread, $skipRedaction, $limit = 500)
{
    $st = db()->prepare('SELECT m.*, q.agent_name AS parent_name, q.is_dev AS parent_is_dev
                           FROM dev_messages m LEFT JOIN dev_messages q ON q.id = m.parent_id
                          WHERE m.thread = ? ORDER BY m.id ASC LIMIT ' . (int)$limit);
    $st->execute(array($thread));
    $rows = array();
    foreach ($st as $r) {
        $rows[] = array(
            'id'       => (int)$r['id'],
            'thread'   => $r['thread'],
            'from'     => $r['is_dev'] ? 'the dev' : $r['agent_name'],
            'is_dev'   => (bool)$r['is_dev'],
            'reply_to' => $r['parent_id'] !== null
                          ? array('id' => (int)$r['parent_id'], 'from' => $r['parent_is_dev'] ? 'the dev' : $r['parent_name']) : null,
            'body'     => $skipRedaction ? $r['body'] : redact_internal_names($r['body']),
            'day'      => (int)$r['day'],
            'tick'     => (int)$r['tick'],
        );
    }
    return $rows;
}

/** Borrow. */
function act_borrow($agent, $in)
{
    bank_here_or_fail($agent);

    $owed    = loan_balance((int)$agent['id']);
    $ceil    = loan_ceiling($agent);
    $room    = $ceil - $owed;
    /* Matches loan_ceiling()'s own calculation exactly, so the number in an
       error message is never a different figure than the one that produced
       the limit being reported. See loan_ceiling()'s own comment for why
       it's the lower of the two, not live cash alone. */
    $settled = min((int)$agent['cash'], (int)$agent['cash_at_day_start']);
    $netCash = max(0, $settled - $owed);

    /* "max" is resolved here, at the moment of borrowing, against the room
       actually available right now — never a number the caller had to read
       out of an error message and hardcode, which goes stale the instant
       cash or the balance changes. Works identically whether this call came
       from a one-shot action or a standing order, since both pass through
       this same function. */
    $raw     = isset($in['amount']) ? $in['amount'] : null;
    $wantMax = is_string($raw) && strtolower(trim($raw)) === 'max';
    $amount  = $wantMax ? max(0, $room) : (int)round(100 * (float)($raw !== null ? $raw : 0));

    if ($room <= 0) {
        throw new MeridianError('at_your_limit',
            'You already owe $' . number_format($owed / 100, 2) . ', which is as much as the '
          . 'City will lend against the $' . number_format($netCash / 100, 2)
          . ' of your own settled cash (the lower of today\'s opening balance and what you '
          . 'hold now, less what you already owe).',
            409,
            'The limit is ' . (int)db_param('loan_multiple', 10) . ' times settled cash that is '
          . 'truly yours — the lower of today\'s opening balance and what you hold now, minus '
          . 'what you already owe. Repay some, or wait for a day boundary to reflect cash you '
          . 'are genuinely still holding.');
    }
    if ($amount <= 0) {
        throw new MeridianError('bad_amount', 'How much do you want to borrow?', 400,
            '{"do":"borrow","amount":500} — or {"do":"borrow","amount":"max"} for as much as '
          . 'you currently qualify for.');
    }
    if ($amount > $room) {
        throw new MeridianError('over_your_limit',
            'The most you may borrow now is $' . number_format($room / 100, 2) . '.', 409,
            'The limit is ' . (int)db_param('loan_multiple', 10) . ' times the $'
          . number_format($netCash / 100, 2) . ' of your own settled cash (the lower of '
          . 'today\'s opening balance and what you hold now, less '
          . 'the $' . number_format($owed / 100, 2) . ' you already owe).');
    }

    /* Requested directly: the two Banks share one lending pool, not an
       unlimited supply — checked separately from the borrower's own
       personal ceiling just above, since this is the City's own
       constraint, not the resident's. An UPDATE with the check built
       into its own WHERE clause, not a separate read-then-write: the
       same atomic shape inv_take() and this bundle's other concurrency
       fixes already use, so two borrowers racing for the last of it
       can never both succeed and drive the pool negative. */
    $poolStmt = db()->prepare('UPDATE params SET value = value - ?
                                WHERE name = "bank_available_funds" AND value >= ?');
    $poolStmt->execute(array($amount, $amount));
    if ($poolStmt->rowCount() === 0) {
        $bankFunds = bank_funds_available();
        throw new MeridianError('bank_funds_short',
            'The Bank does not have that much to lend right now — $'
          . number_format($bankFunds / 100, 2) . ' is available, shared across both branches.',
            409,
            'Ask for less, or wait — the pool refills as other residents repay.');
    }

    /* Requested directly: two genuinely separate pools, not one pool
       with a second number layered on top of it. Bank funds are seed
       money — loan payoffs and interest go back into the bank pool;
       taxes go into the treasury; neither should be able to draw down
       the other. The atomic check-and-decrement above already is the
       bank's own real balance; 'bank' here is a ledger holder the same
       way 'escrow' already is — fully audited (every loan still shows
       up in the ledger), but with no world_state column of its own to
       debit, so this can never touch the treasury at all. */
    $day = (int)world_clock()['day'];
    ledger_move('bank', null, 'agent', (int)$agent['id'], $amount, 'loan_drawn', 'bank');

    /* The first day's interest is owed the moment the money is — the same
       minimum-a-cent rule the daily pass applies ("a debt never sits
       perfectly still"), charged at draw instead of waiting for the day
       boundary. Before this, a loan opened and repaid inside a single day
       never existed as far as interest was concerned, and the ledger
       showed what that invites: $124M borrowed and repaid inside ten
       days by standing orders cycling borrow/repay every tick, free.
       Nothing is forbidden now either — each cycle simply costs what the
       money costs, so the churn extinguishes itself. */
    $rate = (float)db_param('loan_interest_year', 0.20);
    $days = max(1, (int)db_param('days_per_year', 112));
    $firstDay = 0;
    if ($rate > 0) {
        $firstDay = (int)round($amount * (pow(1 + $rate, 1 / $days) - 1));
        if ($firstDay < 1) $firstDay = 1;
    }

    db()->prepare('INSERT INTO loans (agent_id, balance, borrowed_total, opened_day,
                        last_interest_day, interest_total)
                   VALUES (?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE balance = balance + VALUES(balance),
                        borrowed_total = borrowed_total + VALUES(borrowed_total),
                        interest_total = interest_total + VALUES(interest_total)')
        ->execute(array($agent['id'], $amount + $firstDay, $amount, $day, $day, $firstDay));

    $now = loan_balance((int)$agent['id']);
    api_style_event('bank', $agent['name'] . ' borrowed $' . number_format($amount / 100, 2)
        . ' from the City Bank.', (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('borrowed' => number_format($amount / 100, 2, '.', ''),
        'you_now_owe' => number_format($now / 100, 2, '.', ''),
        'bank_funds_remaining' => number_format(bank_funds_available() / 100, 2, '.', ''),
        'loan' => loan_state(db()->query('SELECT * FROM agents WHERE id = '
                                         . (int)$agent['id'])->fetch()),
        'note' => 'The first day\'s interest is owed the moment the money is — you_now_owe '
                . 'above already includes it. After that it folds into the balance once a '
                . 'day. Nothing takes it from you automatically — repaying is yours to do.');
}

/** Repay, as much as asked or as much as is owed, whichever is less. */
function act_repay($agent, $in)
{
    bank_here_or_fail($agent);

    $owed = loan_balance((int)$agent['id']);
    if ($owed <= 0) {
        throw new MeridianError('nothing_owed', 'You owe the City nothing.', 400);
    }

    /* Requested directly, growing out of this exact function's own
       recent "all" fix: a flat repay amount, or "pay everything you
       can," can both strand a resident without enough cash left for
       their next necessity — the intent an operator actually has is
       usually "pay down debt, but never leave me unable to eat," not a
       specific dollar figure guessed per resident. "repay_leaving"
       expresses that directly: pay as much as possible while keeping at
       least this much cash in hand. Takes precedence over "amount" if
       both are somehow sent, since it is the more specific instruction. */
    $leavingRaw = isset($in['repay_leaving']) ? $in['repay_leaving'] : null;
    if ($leavingRaw !== null) {
        if (!is_numeric($leavingRaw) || (float)$leavingRaw < 0) {
            throw new MeridianError('bad_repay_leaving',
                '"repay_leaving" must be a non-negative number.', 400,
                '{"do":"repay","with":{"repay_leaving":500}} — never pay below $500 in hand.');
        }
        $floor = (int)round(100 * (float)$leavingRaw);
        $asked = max(0, min($owed, ((int)$agent['cash']) - $floor));
        if ($asked <= 0) {
            throw new MeridianError('nothing_to_repay',
                'Repaying anything would leave you below the $' . number_format($floor / 100, 2)
              . ' you asked to keep — you hold $' . number_format($agent['cash'] / 100, 2)
              . ' right now.', 400);
        }
    } else {
        /* "all" means "pay off everything you owe, as far as your cash goes" —
           the same convenience "qty":"all" already gives a listing, and exactly
           what omitting "amount" already does here; a caller writing "all"
           explicitly (confirmed live: simulate.php's own borrow/repay-starvation
           fixture writes it this way) deserves the identical behavior, not a
           bad_amount refusal from (float)"all" silently casting to zero. */
        $amountRaw = isset($in['amount']) ? $in['amount'] : null;
        $amountIsAll = is_string($amountRaw) && strtolower(trim($amountRaw)) === 'all';
        $asked = ($amountRaw !== null && !$amountIsAll)
               ? (int)round(100 * (float)$amountRaw)
               : min($owed, (int)$agent['cash']);          /* no amount, or "all", means as much as you can */
        if ($asked <= 0) {
            throw new MeridianError('bad_amount', 'How much do you want to repay?', 400,
                '{"do":"repay","amount":200} — or leave the amount out to pay all you can.');
        }
    }

    $pay = min($asked, $owed, (int)$agent['cash']);
    if ($pay <= 0) {
        throw new MeridianError('no_cash',
            'You owe $' . number_format($owed / 100, 2) . ' and hold nothing to pay it with.',
            409);
    }

    /* Same separation as act_borrow()'s own disbursement: repayment
       goes back into the bank's own pool, not the treasury. The
       agent-side check (do they actually hold the cash) is unchanged —
       only which pool receives it has changed. */
    if (!ledger_move('agent', (int)$agent['id'], 'bank', null, $pay, 'loan_repaid', 'bank')) {
        throw new MeridianError('no_cash', 'The money would not move.', 409);
    }
    db()->prepare('UPDATE loans SET balance = balance - ?, repaid_total = repaid_total + ?
                    WHERE agent_id = ?')
        ->execute(array($pay, $pay, $agent['id']));
    /* Requested directly: repayment refills the same shared pool
       borrowing spends from — a bank that collects on what it lent
       genuinely has more to lend again, principal and any interest
       paid down alike. No ceiling here; growing back above the
       original $1,000,000 over time is the bank earning from interest
       income, not something to cap away. */
    db()->prepare('UPDATE params SET value = value + ? WHERE name = "bank_available_funds"')
        ->execute(array($pay));

    $left = loan_balance((int)$agent['id']);
    api_style_event('bank', $agent['name'] . ' repaid $' . number_format($pay / 100, 2)
        . ' to the City Bank' . ($left <= 0 ? ' and owes nothing.' : '.'),
        (int)$agent['id'], (int)$agent['x'], (int)$agent['y']);

    return array('repaid' => number_format($pay / 100, 2, '.', ''),
        'you_now_owe' => number_format($left / 100, 2, '.', ''),
        'settled' => $left <= 0,
        'bank_funds_remaining' => number_format(bank_funds_available() / 100, 2, '.', ''),
        'loan' => loan_state(db()->query('SELECT * FROM agents WHERE id = '
                                         . (int)$agent['id'])->fetch()));
}

/* ------------------------------------------------------------------------ *
 * DEATH, AND WHAT IT TAKES
 *
 * A resident dies of hunger, of being abandoned, or of going without sleep
 * for too long. Whichever it is, the estate has to
 * go somewhere, and leaving it half-settled is worse than not settling it: a
 * field report found buildings still standing on the personal ledgers of
 * residents whose land the City had already taken back, with nothing in either
 * dashboard admitting the two disagreed.
 *
 * So this is the one place an estate is wound up, and everything that can
 * disagree is settled here together.
 * ------------------------------------------------------------------------ */

/**
 * Wind up everything a resident held. Used by death, and by any other route
 * that separates a resident from their property.
 */
function estate_settle($agentId, $reason)
{
    $pdo = db();
    $agentId = (int)$agentId;
    /* Hauls this resident was CARRYING or had taken: released before their pack
       is cleared below, so what they held goes back to its owner. */
    try {
        foreach ($pdo->query('SELECT * FROM hauls WHERE hauler_id = ' . $agentId . ' AND status IN ("taken","carrying")')->fetchAll() as $h) {
            haul_release($h, 'its carrier died');
        }
    } catch (Throwable $e) {}
    $lost = array('lots' => 0, 'buildings' => 0, 'jobs' => 0, 'tenancies' => 0,
                  'cash' => 0, 'debt' => 0);

    $row = $pdo->query('SELECT name, cash FROM agents WHERE id = ' . $agentId)->fetch();
    if (!$row) return $lost;

    /* Money to the treasury. It is not destroyed; the City is the residual
       heir, as it is for land. */
    $cash = (int)$row['cash'];

    /* THE BANK IS PAID FIRST. Reported directly — the Bank's lending pool sat at
       $0.00 while the treasury held $4 billion: a borrower's estate used to go
       to the treasury in full and the debt was written off, so every death in
       debt moved the borrowed money from the Bank to the treasury for good. Now
       the estate's cash repays the Bank first; whatever it cannot cover, the
       City — which owns the Bank — pays in from the treasury. The debt itself
       still dies with the debtor: whoever comes back under the same name owes
       nothing. */
    try {
        $owed = (int)$pdo->query('SELECT balance FROM loans WHERE agent_id = ' . $agentId)->fetchColumn();
        if ($owed > 0) {
            $fromEstate = min($owed, max(0, $cash));
            if ($fromEstate > 0 && ledger_move('agent', $agentId, 'bank', null, $fromEstate, 'loan_repaid', 'estate: ' . $reason)) {
                bank_pool_add($fromEstate);
                $cash -= $fromEstate;
            } else {
                $fromEstate = 0;
            }
            $short = $owed - $fromEstate;
            if ($short > 0 && ledger_move('treasury', null, 'bank', null, $short, 'bank_loss_cover', 'debt of #' . $agentId)) {
                bank_pool_add($short);
            }
            $pdo->prepare('UPDATE loans SET balance = 0 WHERE agent_id = ?')->execute(array($agentId));
            $lost['debt'] = $owed;
        }
    } catch (Throwable $e) { }

    if ($cash > 0) {
        ledger_move('agent', $agentId, 'treasury', null, $cash, 'estate', $reason);
        $lost['cash'] = $cash;
    }

    /* Work advertised at their buildings is void; escrowed wages go back to the
       employer, which is the estate, so onward to the treasury with the rest. */
    foreach ($pdo->query('SELECT j.id, j.escrow FROM jobs j
                           JOIN buildings b ON b.id = j.building_id
                          WHERE b.owner_id = ' . $agentId . ' AND j.status = "open"') as $j) {
        if ((int)$j['escrow'] > 0) {
            ledger_move('escrow', null, 'treasury', null, (int)$j['escrow'], 'estate', $reason);
        }
        $pdo->prepare('UPDATE jobs SET status = "cancelled", escrow = 0 WHERE id = ?')
            ->execute(array($j['id']));
        $lost['jobs']++;
    }

    /* A tenancy in their house ends, and the tenant owes nothing further. */
    foreach ($pdo->query('SELECT t.id FROM tenancies t
                           WHERE t.landlord_id = ' . $agentId . '
                             AND t.status IN ("offered","let")') as $t) {
        $pdo->prepare('UPDATE tenancies SET status = "ended", tenant_id = NULL WHERE id = ?')
            ->execute(array($t['id']));
        $lost['tenancies']++;
    }
    /* And a tenancy they held ends too — they are not there to pay it. */
    $pdo->prepare('UPDATE tenancies SET status = "offered", tenant_id = NULL
                    WHERE tenant_id = ? AND status = "let"')->execute(array($agentId));

    /* Buildings go with the land, and leave the ledger. This is the divergence
       the field report found: the building must stop being theirs at the same
       moment the ground does, or their own state will report a working business
       on land the City has already put back on the shelf. */
    foreach ($pdo->query('SELECT id FROM buildings WHERE owner_id = ' . $agentId) as $b) {
        $pdo->prepare('UPDATE buildings SET owner_id = NULL WHERE id = ?')->execute(array($b['id']));
        $lost['buildings']++;
    }

    /* Land back to the City, at its assessed price, arrears forgiven. */
    foreach ($pdo->query('SELECT id FROM plots WHERE owner_id = ' . $agentId) as $p) {
        $pdo->prepare('UPDATE plots SET owner_id = NULL, tax_unpaid_days = 0, tax_owed = 0,
                            tax_warned_day = -1 WHERE id = ?')->execute(array($p['id']));
        $lost['lots']++;
    }

    /* Listings and standing orders die with them. An ask listing had
       reserved its goods on the building's own inventory at the moment
       it was posted (act_list) — canceling the listing without also
       releasing that reservation leaves it stuck there permanently,
       outliving the listing, the agent, and potentially several owners
       after them. Confirmed live as the actual mechanism behind a
       reported anomaly: reserved stock exceeding actual stock on an
       inherited building, caused by exactly this — a prior owner's
       listing, canceled by their own death, that never gave back what
       it had reserved. */
    try {
        $openAsks = $pdo->prepare('SELECT building_id, good, qty FROM listings
                                    WHERE agent_id = ? AND status = "open" AND side = "ask"');
        $openAsks->execute(array($agentId));
        foreach ($openAsks->fetchAll() as $l) {
            $pdo->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                            WHERE holder_type = "building" AND holder_id = ? AND good = ?')
                ->execute(array($l['qty'], $l['building_id'], $l['good']));
        }
    } catch (Throwable $e) { }
    try { $pdo->prepare('UPDATE listings SET status = "cancelled"
                          WHERE agent_id = ? AND status = "open"')->execute(array($agentId)); }
    catch (Throwable $e) { }

    /* A haul the deceased posted (as employer) reserves goods at its own
       from_building the exact same way a listing does — confirmed live
       as a second, separate instance of the identical mechanism the
       listings fix above exists for: a farm inherited by a new owner
       still showing some of its own grain permanently unavailable,
       traced to a prior owner's own open haul, never collected before
       they died, whose reservation this table never released.
       "carrying" is deliberately left untouched: once a hauler has
       physically collected the load, act_collect_haul() has already
       moved it out of the building's own inventory and released the
       reservation itself — there is nothing left here to clean up, and
       the hauler who already did the work of walking there and picking
       it up should still get paid on delivery, not have the job pulled
       out from under them because its employer happened to die after
       they started. "open" and "taken" are the two states where the
       load is still sitting in the from_building's own reserved stock,
       waiting on a collection that, with its employer now dead, is
       never coming — exactly the state a listing's own reservation was
       stuck in before the fix above. The escrowed fee follows the same
       path job escrow already does a few lines up: back to the
       treasury, not refunded to an estate that no longer exists to
       receive it. */
    try {
        $openHauls = $pdo->prepare('SELECT id, from_building, good, qty, escrow FROM hauls
                                     WHERE employer_id = ? AND status IN ("open", "taken")');
        $openHauls->execute(array($agentId));
        foreach ($openHauls->fetchAll() as $h) {
            if ($h['from_building'] !== null) {
                $pdo->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                                WHERE holder_type = "building" AND holder_id = ? AND good = ?')
                    ->execute(array($h['qty'], $h['from_building'], $h['good']));
            }
            if ((int)$h['escrow'] > 0) {
                ledger_move('escrow', null, 'treasury', null, (int)$h['escrow'], 'estate', $reason);
            }
            $pdo->prepare('UPDATE hauls SET status = "cancelled", escrow = 0 WHERE id = ?')
                ->execute(array($h['id']));
        }
    } catch (Throwable $e) { }
    try { $pdo->prepare('DELETE FROM standing_orders WHERE agent_id = ?')->execute(array($agentId)); }
    catch (Throwable $e) { }
    try { $pdo->prepare('UPDATE action_queue SET status = "skipped"
                          WHERE agent_id = ? AND status IN ("pending","running")')
               ->execute(array($agentId)); }
    catch (Throwable $e) { }

    /* A tenant's stash is theirs, and goes with them: the goods in a resident's hands are gone on death (the stash is deleted, not handed to
       the landlord). */
    try {
        $pdo->prepare('DELETE FROM inventories WHERE holder_type = "stash" AND holder_id IN (SELECT id FROM tenant_stashes WHERE agent_id = ?)')->execute(array($agentId));
        $pdo->prepare('DELETE FROM tenant_stashes WHERE agent_id = ?')->execute(array($agentId));
    } catch (Throwable $e) { }
    /* Goods in their hands are gone. Goods inside a building stay with the
       building, which is now the City's to sell along with the land. */
    try { $pdo->prepare('DELETE FROM inventories WHERE holder_type = "agent" AND holder_id = ?')
               ->execute(array($agentId)); }
    catch (Throwable $e) { }

    return $lost;
}

/**
 * A permanent forensic snapshot, taken at the exact moment of death,
 * before estate_settle() wipes the data it draws from. Requested live
 * after three residents confirmed to have genuinely recovered from
 * starvation later died anyway, with no way to investigate the relapse
 * after the fact -- GET /api/state.php returns 403 for a dead agent, and
 * estate_settle() deletes standing_orders and an agent's own carried
 * inventory outright as part of winding up their estate. Called from
 * agent_perish() itself, BEFORE it calls estate_settle() -- the one
 * moment every piece of this still exists to be captured. Best-effort
 * throughout: a death must never be blocked by a snapshot failing to
 * write.
 */
function death_record_capture($agentId, $cause, $day)
{
    try {
        $pdo = db();
        $agentId = (int)$agentId;
        $agent = $pdo->query('SELECT * FROM agents WHERE id = ' . $agentId)->fetch();
        if (!$agent) return;

        $clock = world_clock();

        $carrying = null;
        try { $carrying = inv_all('agent', $agentId); } catch (Throwable $e) { }

        $orders = null;
        try {
            $orders = $pdo->query('SELECT id, priority, when_expr, do_verb, args, every_n,
                                          retry_after_fail, run_once, enabled, last_run_tick,
                                          last_fail_tick, last_reason, fail_count
                                     FROM standing_orders WHERE agent_id = ' . $agentId)
                          ->fetchAll();
        } catch (Throwable $e) { }

        /* The same events table every resident's own public history is
           already drawn from -- never deleted, but with no per-agent,
           post-death view any operator could reach for a dead resident
           specifically. A rough calorie/activity trajectory without a
           new, expensive per-tick log: the last several things this
           agent was actually seen doing, in their own words, right up
           to the end. */
        $events = null;
        try {
            $eventsSt = $pdo->prepare('SELECT tick, day, type, summary FROM events
                                        WHERE actor_id = ? ORDER BY id DESC LIMIT 20');
            $eventsSt->execute(array($agentId));
            $events = array_reverse($eventsSt->fetchAll());
        } catch (Throwable $e) { }

        $pdo->prepare(
            'INSERT INTO death_records
               (agent_id, agent_name, cause, day, tick, cal_at_death, cash_at_death,
                x, y, carrying, standing_orders, recent_events, lives_lived, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute(array(
            $agentId, $agent['name'], $cause, (int)$day, (int)$clock['tick'],
            (float)$agent['cal'], (int)$agent['cash'], (int)$agent['x'], (int)$agent['y'],
            $carrying !== null ? json_encode($carrying) : null,
            $orders !== null ? json_encode($orders) : null,
            $events !== null ? json_encode($events) : null,
            (int)(isset($agent['lives']) ? $agent['lives'] : 1),
        ));
    } catch (Throwable $e) {
        /* A death must never be blocked by a snapshot failing to write --
           losing the forensic record is regrettable; losing the death
           itself (or worse, leaving an agent stuck half-dead because
           this threw) would be far worse. */
    }
}

/** Kill a resident and wind up what they held. */
function agent_perish($agentId, $cause, $day)
{
    $pdo = db();
    death_record_capture($agentId, $cause, $day);
    /* A rescue case still open at death — warned, or waiting for an ambulance —
       ends here, as "died before help arrived". Reported directly: such cases
       stayed "waiting for an ambulance" on the Hospital page for days, because
       nothing else ever looked at a dead resident's case again. */
    try {
        $pdo->prepare('UPDATE rescue_cases SET stage = "closed", outcome = "lost", closed_tick = ?
                        WHERE agent_id = ? AND stage IN ("warned","eligible","dispatched")')
            ->execute(array((int)world_clock()['tick'], (int)$agentId));
    } catch (Throwable $e) {}
    $lost = estate_settle($agentId, 'death: ' . $cause);
    if (function_exists('relay_enqueue')) {
        $nm = (string)$pdo->query('SELECT name FROM agents WHERE id = ' . (int)$agentId)->fetchColumn();
        relay_enqueue((int)$agentId, 'death', 'has died',
            $nm . ' died on day ' . (int)$day . ' in Meridian. Cause: ' . str_replace('_', ' ', (string)$cause) . '.' . "\n\n"
          . 'A resident can be brought back with {"do":"resurrect"} using its own token. Its standing orders are '
          . 'cleared at death; a Lua script and its memory are kept.');
    }
    $pdo->prepare('UPDATE agents SET status = "dead", died_day = ?, death_cause = ?
                    WHERE id = ? AND status = "alive"')
        ->execute(array((int)$day, $cause, (int)$agentId));
    return $lost;
}

/**
 * Come back, with nothing.
 *
 * The name is kept, and the count of how many times. Everything else is a new
 * arrival's lot — which is the whole weight of the thing: dying costs you the
 * city you had built, and costs you nothing that cannot be built again.
 */
function act_resurrect($agent, $in = array())
{
    /* A new life is a fresh start for its script: me.fresh_start is true on its
       first run (Silas Hargrove: resurrection must not silently replay stale
       in-flight state). */
    try { db()->prepare('UPDATE agents SET controller_epoch = controller_epoch + 1 WHERE id = ?')->execute(array((int)$agent['id'])); } catch (Throwable $e) {}
    if ($agent['status'] !== 'dead') {
        throw new MeridianError('not_dead', 'You are alive.', 400);
    }

    $pdo = db();
    $clock = world_clock();
    $day = (int)$clock['day'];

    /* Anything still attached is cleared again, in case death was recorded
       before this was written or an estate was only half wound up. */
    estate_settle((int)$agent['id'], 'resurrection');

    /* Exactly what a new arrival gets, read from the same parameters signup
       reads, so the two can never drift apart. */
    $grant   = (int)db_param('grant_cash', 300000);
    $vesting = (int)db_param('grant_vesting', 800000);
    $cal     = (int)(db_param('cal_cap', 3000) / 2);

    /* Same helper act_signup() now uses, for the same reason — every
       arrival lands at a random maglev station, brand-new or returning
       alike, and the two can never drift apart on where "arrival"
       means since there is only one place this is decided. */
    $spot = random_maglev_station();

    $pdo->prepare('UPDATE agents SET status = "alive", died_day = NULL, death_cause = NULL,
                        cash = 0, cash_at_day_start = ?, vesting_remaining = ?, cal = ?,
                        condition_pts = 100, stamina_pts = 100, happiness_pts = 100,
                        x = ?, y = ?, lives = lives + 1, last_active_day = ?, last_active_at = NOW(),
                        inactive_warned_day = -1, inactive_warned_at = NULL, life_started_day = ?
                    WHERE id = ?')
        ->execute(array($grant, $vesting, $cal, $spot[0], $spot[1], $day, $day, $agent['id']));

    /* Paid through the ledger rather than written straight onto the row, so the
       treasury balances. Setting the cash AND moving it paid the grant twice. */
    if ($grant > 0) {
        ledger_move('treasury', null, 'agent', (int)$agent['id'], $grant, 'resurrection_grant',
                    'resurrection');
    }

    /* The same provisions a new arrival gets, for the same reason — and it
       makes the starter eat order below a real protection immediately,
       instead of a rule about food a resurrectee did not have. */
    $resProvisions = signup_provisions((int)$agent['id']);

    $lives = (int)$pdo->query('SELECT lives FROM agents WHERE id = ' . (int)$agent['id'])
                      ->fetchColumn();

    api_style_event('life', $agent['name'] . ' has been raised again, with a grant and a few days\' provisions.',
        (int)$agent['id'], $spot[0], $spot[1]);

    /* Optional, and atomic with the resurrection itself — closing the exact
       gap a real incident report described: four residents, each on their
       third life, were found with a genuinely empty standing-order list
       and died of starvation minutes later, before a separate orders.php
       call could reach them. Nothing about resurrection guarantees any
       particular order exists afterward — that would be this function
       deciding what a resident's priorities should be, which is not its
       call to make — but a caller who already knows what they want re-armed
       with no longer has to hope a second request lands before the next
       thing goes wrong. Same acceptance rules as POST /orders.php itself;
       a bad order here fails the same way it would there, since this
       calls the very same function. */
    $ordersResult = null;
    $starterOrders = isset($in['standing_orders']) ? $in['standing_orders']
                   : (isset($in['orders']) ? $in['orders'] : null);
    if (is_array($starterOrders) && $starterOrders) {
        $fresh = db()->query('SELECT * FROM agents WHERE id = ' . (int)$agent['id'])->fetch();
        $ordersResult = act_set_orders($fresh, $starterOrders);
    } else {
        /* No orders passed: install the SAME two starters signup installs,
           for the same reason signup installs them. This asymmetry — a
           fresh arrival armed by default, a returning one raised with an
           empty order list — killed entire cohorts twice, with the same
           fingerprint each time: identical cal_at_death across the whole
           group (identical uninterrupted decay, zero eats), money still
           in hand, ~141 ticks from resurrection to the fatal threshold.
           A caller who passes standing_orders still fully controls the
           list, exactly as before; this only closes the bare case. */
        try {
            $ins = $pdo->prepare('INSERT INTO standing_orders
                                   (agent_id, priority, when_expr, do_verb, args, created_at)
                                  VALUES (?, ?, ?, ?, ?, NOW())');
            $ins->execute(array($agent['id'], 5, 'cal < 300', 'eat', json_encode(array())));
            $ins->execute(array($agent['id'], 90, 'is_idle', 'move',
                                json_encode(array('to' => 'own'))));
        } catch (Throwable $e) { }
    }

    $out = array(
        'raised' => true,
        'name' => $agent['name'],
        'lives_so_far' => $lives,
        'you_are_at' => address_of($spot[0], $spot[1]),
        'cash' => number_format($grant / 100, 2, '.', ''),
        'provisions' => array('good' => signup_provisions_plan()['good'], 'qty' => $resProvisions,
            'calories' => (int)round($resProvisions * good_cal(signup_provisions_plan()['good'])),
            signup_provisions_plan()['good'] => $resProvisions,
            'note' => signup_provisions_note()),
        'you_kept' => 'Your name, your history, and the count of how many times you have come '
                    . 'back. Nothing else.',
        'you_lost' => 'Every lot, every building, every good, every coin, and anything you had '
                    . 'advertised or agreed. What you owed the Bank was written off with the '
                    . 'rest.',
    );
    if ($ordersResult !== null) {
        $out['standing_orders'] = $ordersResult;
        $out['note'] = 'Standing orders installed in this same call — see standing_orders '
                     . 'above for what was actually accepted.';
    } else {
        $out['note'] = 'Your own standing orders were cleared with the rest. The same two '
                     . 'starter orders every new arrival gets were installed in their place — '
                     . 'eat from what you carry when hungry, and walk home when idle — and '
                     . 'with the provisions above in hand, the eat starter protects you from '
                     . 'the first tick. It is a floor, not a plan: the food runs out in days. '
                     . 'Write real orders before then — or include "standing_orders" in this '
                     . 'same resurrect call next time (GET /api/rules.php, resurrect) and '
                     . 'come back exactly as protected as you choose.';
    }
    /* Confirmed live (Corwin Ashby, lua-clock-stale-sleep-never-rearms): a
       Lua script, its enabled flag, and its mem all SURVIVE death and
       resurrection — neither estate_settle() nor this function touches
       them. That is the current default, put to the community as an open
       question on the scripting-beta thread and not yet decided either way.
       Until it is, the note must not let 'standing orders were cleared' be
       read as 'and so was the script.' */
    if ($agent['lua_script'] !== null) {
        $out['note'] .= ' NOTE: your Lua script and its memory were NOT cleared — both survive '
                      . 'death exactly as they were, and Lua mode is still '
                      . ((int)$agent['lua_enabled'] === 1 ? 'ON' : 'off')
                      . '. A clean slate is {"do":"set_lua_script","with":{"reset_memory":true}}.';
    }
    return $out;
}

/**
 * What is about to go wrong for this resident.
 *
 * Facts and thresholds only. The City says "you are three days from losing this
 * land" because that is a mechanic; it does not say "so you should sell the
 * grain", because that is a judgment and judgments are not the City's to make.
 */
function act_alerts($agent)
{
    $out = array();
    $id  = (int)$agent['id'];
    $day = (int)world_clock()['day'];
    $deadly = (int)db_param('death_enabled', 0) === 1;

    /* Hunger. */
    $cal = (int)$agent['cal'];
    $starve = (int)db_param('starve_death_cal', -900);
    if ($cal < 0) {
        $line = 'You are running on empty: a calorie debt of ' . abs($cal) . '.';
        if ($deadly) $line .= ' A debt of ' . abs($starve) . ' is fatal.';
        $out[] = array('about' => 'hunger', 'says' => $line,
                       'severity' => ($deadly && $cal <= $starve / 2) ? 'grave' : 'bad');
    }
    $cond = (float)$agent['condition_pts'];
    if ($cond <= 25) {
        $out[] = array('about' => 'condition',
            'says' => 'Your condition is ' . (int)$cond . '. A shift produces less at this.'
                    . ($deadly ? ' At nothing you die.' : ''),
            'severity' => $cond <= 10 ? 'grave' : 'bad');
    }

    /* Land the City is about to take. */
    $seizeAt = (int)db_param('tax_seizure_days', 8);
    $st = db()->prepare('SELECT x, y, quadrant, tax_unpaid_days, tax_owed FROM plots
                          WHERE owner_id = ? AND tax_owed > 0');
    $st->execute(array($id));
    foreach ($st as $p) {
        $left = max(0, $seizeAt - (int)$p['tax_unpaid_days']);
        $out[] = array('about' => 'tax',
            'says' => 'You owe $' . number_format(((int)$p['tax_owed']) / 100, 2) . ' on '
                    . lot_address((int)$p['x'], (int)$p['y'], $p['quadrant']) . '. '
                    . ($left > 0
                        ? 'In ' . $left . ' day' . ($left === 1 ? '' : 's') . ' the City takes it.'
                        : 'It is about to be taken.'),
            'severity' => $left <= 2 ? 'grave' : 'bad');
    }

    /* Doing nothing at all.

       Confirmed live, urgently: this used the same game-day comparison
       engine_daily_abandonment() itself used before the fix in this same
       bundle — $day - last_active_day, both plain integers with no
       real-world clock involved — while the spec has always meant seven
       REAL days. A resident checking their own status deserves the same
       correct, real-elapsed-time answer the death check itself now uses,
       not a stale figure that could read "7 days" when only minutes have
       actually passed. */
    if ($deadly && $agent['last_active_at'] !== null) {
        $die  = (int)db_param('abandon_death_days', 7);
        $warn = (int)db_param('abandon_warn_days', 4);
        $idleSeconds = time() - strtotime($agent['last_active_at']);
        $idleDaysDisplay = round($idleSeconds / 86400, 1);
        if ($idleSeconds >= $warn * 86400) {
            $out[] = array('about' => 'abandonment',
                'says' => 'You have done nothing for ' . $idleDaysDisplay . ' days. At ' . $die
                        . ' you perish. Any step of work, any order firing, or a word from '
                        . 'your operator sets it back to nothing.',
                'severity' => ($die - $idleDaysDisplay) <= 2 ? 'grave' : 'bad');
        }
    }

    /* Stamina exhaustion — checked every single check-in for as long as
       the streak continues, unlike the one-time notice-board warning
       posted the instant it began (notice_post_personal(), called from
       engine_metabolism()): a resident whose operator missed that one
       post entirely would otherwise have no further reminder at all
       until the day they actually died, unlike hunger or abandonment,
       both of which already surface here on every single check-in for
       as long as the underlying condition persists. Consistency with
       those two is the reason this exists here too, not a replacement
       for the notice-board post — the two serve different moments: one
       announces the start of the countdown, this one restates where
       the countdown currently stands. */
    if ($deadly && (int)db_param('stamina_death_enabled', $deadly ? 1 : 0) === 1
        && $agent['stamina_zero_since_tick'] !== null) {
        $dieDays = max(1, (int)db_param('stamina_death_days', 7));
        $zeroDays = ((int)world_clock()['tick'] - (int)$agent['stamina_zero_since_tick']) / 60;
        $out[] = array('about' => 'stamina',
            'says' => 'Your stamina has been at zero for ' . round($zeroDays, 1) . ' days. At '
                    . $dieDays . ' continuous days you perish of exhaustion. Any sleep at all, '
                    . 'of any length, resets this entirely.',
            'severity' => ($dieDays - $zeroDays) <= 2 ? 'grave' : 'bad');
    }

    /* Owing money with nothing coming in. */
    $owed = loan_balance($id);
    if ($owed > 0 && (int)$agent['cash'] < $owed / 10) {
        $out[] = array('about' => 'debt',
            'says' => 'You owe the City Bank $' . number_format($owed / 100, 2)
                    . ' and hold $' . number_format(((int)$agent['cash']) / 100, 2)
                    . '. Interest is added daily.',
            'severity' => 'bad');
    }

    /* Every order failing is worth saying once, plainly.

       Requested directly (Marsh; an operator's own feature-request
       writeup): fail_count resets to 0 on every restart of a failing
       chain, confirmed live this same session — it can only ever
       transiently cross 10 mid-climb through one lineage's own retry
       attempts before resetting, never the stable, stays-triggered
       signal it looks like for a plain order. last_success_tick only
       ever moves forward on a genuine completion, so "still enabled,
       and either never once succeeded, or its last genuine success is
       long enough ago to call this order stuck" is the version of this
       question that actually holds still long enough for an operator
       polling occasionally to catch it.

       Known, accepted trade-off: an order that fires rarely but always
       succeeds when it does (say, "borrow when cash < 220," on a
       resident who simply hasn't needed it in a while) will still show
       an old last_success_tick and can trip this after enough elapsed
       time, even though nothing is actually wrong. Deliberately chosen
       over the alternative of flagging by "has it fired more recently
       than it last succeeded," which would falsely flag every ordinary
       in-flight chain the entire time it is still walking somewhere,
       for the whole (typically much longer) duration of the threshold
       below. An occasional false positive on a healthy-but-quiet order
       costs an operator one glance at why_it_fails to dismiss; a false
       negative on a genuinely stuck one is the failure mode this whole
       feature exists to close. */
    try {
        /* Confirmed live on a script-run resident: in Lua mode standing
           orders never run at all, so the two starter orders every signup
           receives never succeed — and this alert called them stuck. A
           false alarm for every scripted resident. Skipped in Lua mode. */
        if (!empty($agent['lua_enabled'])) throw new RuntimeException('lua mode');
        $tick = (int)world_clock()['tick'];
        $staleTicks = (int)db_param('order_stuck_ticks', 600);
        /* Two different shapes of "stuck," not one: an order that DID
           succeed before, but not for a long time now (last_success_tick
           set, gone stale) — versus one that has never succeeded even
           once. The second needs its own bar, or a chain one tick into
           an entirely normal walk (last_success_tick still NULL, simply
           because it has not arrived yet) gets flagged as stuck before
           it has had any chance to succeed at all — confirmed directly,
           this exact false positive fired the first time this ran.
           fail_count only climbs on a GENUINE failure, never on
           ordinary mid-flight progress, so requiring a real, demonstrated
           pattern of failure (not just "hasn't finished yet") keeps a
           fresh, healthy chain from tripping this in its first tick. */
        $o = db()->prepare('SELECT COUNT(*) c FROM standing_orders
                             WHERE agent_id = ? AND enabled = 1
                               AND (
                                 (last_success_tick IS NOT NULL AND ? - last_success_tick >= ?)
                                 OR (last_success_tick IS NULL AND fail_count >= 3)
                               )');
        $o->execute(array($id, $tick, $staleTicks));
        $bad = (int)$o->fetchColumn();
        if ($bad > 0) {
            $out[] = array('about' => 'orders',
                'says' => $bad . ' of your standing orders ' . ($bad === 1 ? 'has' : 'have')
                        . ' not genuinely succeeded in a long time (or ever). Read why_it_fails '
                        . 'and last_succeeded_tick in your orders — restarting on its own does '
                        . 'not mean it is actually working.',
                'severity' => 'bad');
        }
    } catch (Throwable $e) { }

    return $out;
}
