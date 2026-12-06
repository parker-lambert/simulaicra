<?php
/**
 * lib/lua.php — the alternate, Lua-based way of programming an avatar,
 * requested directly as a second mode alongside the existing JSON
 * standing-order system. For any one avatar the two are mutually
 * exclusive — Lua mode (agents.lua_enabled) replaces standing orders
 * entirely for that avatar, rather than running alongside them; see
 * engine_agent()'s own dispatch in lib/engine.php for where that choice
 * is actually made, once per tick, per agent.
 *
 * Built on shyim/php-lua (vendored in lib/php-lua/, MIT licensed — see
 * lib/php-lua/LICENSE), a pure-PHP, sandboxed Lua 5.4 interpreter with no
 * C extensions and no FFI, chosen specifically because it runs untrusted
 * scripts safely (hard instruction/time/depth limits, all surfaced as
 * catchable errors) on ordinary PHP 8.3+ shared hosting — no compiling,
 * no server access beyond what deploying this bundle already needs.
 *
 * THE CORE RULE: a script runs straight through, once, every tick. No
 * while, no repeat, no for (either form), no goto/::label:: — every one
 * of those is a loop or a jump, and the entire design here is a script
 * that cannot loop or jump internally, only decide (via if/elseif/else)
 * what to do THIS tick and return that decision. Enforced by walking the
 * real parsed AST (see lua_validate_script()) rather than a fragile
 * text/regex scan — a string literal or comment containing the word
 * "while" is not mistaken for the keyword, because the check runs on
 * parsed nodes, not raw text.
 *
 * THE RETURN SHAPE: a script ends by returning a table (or nothing, for
 * "no action this tick") shaped like the existing JSON standing-order
 * verb system: {action = "buy", with = {good = "materials", qty = 12}}.
 * Deliberately "action", not "do" — "do" is a reserved Lua keyword
 * (do...end blocks), so {do = "buy"} is not valid Lua at all without
 * awkward {["do"] = "buy"} bracket-quoting; "action" means the same
 * thing without that papercut on every single script. "with" is kept
 * as-is, since it is not reserved and already means exactly this in the
 * JSON system. This shape is deliberately dispatched through the exact
 * same engine_order_attempt()/engine_run_order() switch every JSON
 * standing order already goes through (see lua_run_agent()'s own
 * return value and how engine_agent() uses it) — no separate, parallel
 * implementation of buy/sell/move/build/etc for Lua to fall out of sync
 * with over time.
 */
require_once __DIR__ . '/php-lua/autoload.php';

/* Confirmed live via /api/selftest.php (Corwin Ashby, lua-clock-stale-sleep-
   never-rearms): this file called seventeen functions — db(), db_param(),
   engine_resolve_destination(), engine_order_attempt(),
   act_dispatch_immediate(), agent_mail(), survival_status(), and the rest —
   while requiring none of the files that define them. It worked anyway only
   because every entry point that reaches lua_run_agent() happens to load the
   whole stack first; the selftest's own verdict on that pattern is exactly
   right ("fine from the web and fatal from the cron"), and it has bitten
   this city before (total_roster_wipeout_day914 was a missing require).
   Declared explicitly now. engine.php requires this file and this file
   requires engine.php; require_once resolves the cycle — a file already
   being included is not included again — and every function here is only
   ever CALLED at tick time, long after both files have finished loading. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/actions.php';

use PhpLua\Lua;
use PhpLua\Lexer\Lexer;
use PhpLua\Parser\Parser;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Sandbox\Limits;
use PhpLua\Sandbox\Profile;

/* Enforced in code at save time (act_set_lua_script()) and again, in
   depth, every time the script actually runs — the column itself (TEXT)
   has far more headroom than this, on purpose, so raising this number
   later never needs a schema change of its own. */
const LUA_SCRIPT_MAX_BYTES = 8192;

/* The "small bit" of persistent memory requested directly — enough for
   a handful of named counters or flags a script wants to remember
   between ticks, not a general-purpose database. */
const LUA_MEMORY_MAX_BYTES = 2048;

/**
 * The stored lua_memory JSON, decoded for an API response. An empty or
 * missing memory comes back as an empty object (stdClass), not an empty
 * array — PHP's json_encode turns array() into [] and a Lua mem table is a
 * string-keyed map, so {} is the honest shape. Anything unparseable (should
 * never happen; the engine only ever writes json_encode() output here) is
 * reported as null rather than throwing inside a check-in.
 */
function lua_memory_for_api($raw)
{
    if ($raw === null || $raw === '') return new stdClass();
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) return null;
    return $decoded ? $decoded : new stdClass();
}

/* Named specifically so the Library's own Lua entry can reference the
   real, live limit rather than retype a number that could quietly
   drift out of sync with this file — the same discipline every other
   figure in the Library already follows (spec §7.1: every figure read
   from the running city, never typed). Sized generously for a
   loop-free script; exists to bound one misbehaving script's cost to
   every other avatar's own tick, not to pinch anyone running something
   reasonable. */
const LUA_INSTRUCTION_LIMIT = 20000;
const LUA_TIMEOUT_MS = 150;

/* Every AST node class that represents a loop or a jump, mapped to the
   plain-English name used in the rejection message a resident actually
   sees. repeat...until is banned for the identical reason while is —
   it is a loop, just spelled differently — confirmed directly, not
   assumed, when this was designed. */
const LUA_BANNED_AST = array(
    \PhpLua\Ast\WhileStat::class      => 'while',
    \PhpLua\Ast\RepeatStat::class     => 'repeat...until',
    \PhpLua\Ast\NumericForStat::class => 'for (numeric)',
    \PhpLua\Ast\GenericForStat::class => 'for (generic/in)',
    \PhpLua\Ast\GotoStat::class       => 'goto',
    \PhpLua\Ast\LabelStat::class      => '::label::',
);

/**
 * Validate a script for size and for the banned constructs above.
 * Returns null if the script is clean and safe to run; otherwise a
 * human-readable reason suitable for showing directly to the resident
 * who wrote it (used both at save time, for immediate feedback, and
 * again at execution time, in depth, in case a script was ever stored
 * some other way or this validation logic itself is later loosened
 * or tightened).
 */
function lua_validate_script($source)
{
    $source = (string)$source;
    if (trim($source) === '') return 'Script is empty.';
    if (strlen($source) > LUA_SCRIPT_MAX_BYTES) {
        return 'Script is ' . strlen($source) . ' bytes; the limit is '
             . LUA_SCRIPT_MAX_BYTES . ' bytes.';
    }

    try {
        $lexer  = new Lexer($source);
        $tokens = $lexer->tokenize();
        $parser = new Parser($tokens);
        $block  = $parser->parse();
    } catch (Throwable $e) {
        return 'Could not parse: ' . $e->getMessage();
    }

    $found = array();
    lua_walk_for_banned($block, $found);
    if ($found) {
        return 'Not allowed here: ' . implode(', ', array_unique($found)) . '. A script runs '
             . 'straight through once per tick, with no loops or jumps of any kind — use '
             . 'if/elseif/else to decide what to do this tick instead.';
    }
    /* A cond("...") written as a literal that the condition grammar cannot read would return false on every tick, forever, with nothing
       to say why (the commonest slip: the word "and" for &&). Refuse it here, where the author is looking. */
    if (preg_match_all('/\bcond\s*\(\s*(["\'])(.*?)\1\s*\)/s', $source, $cm)) {
        foreach ($cm[2] as $lit) {
            if (!engine_predicate_valid(trim($lit))) {
                return 'cond("' . $lit . '") cannot be read as a condition. Conditions join with && or || (not "and" / "or"), e.g. cond("cal < 400 && inventory.flour > 0"). '
                     . 'The grammar is in GET /api/rules.php. Nothing was saved.';
            }
        }
    }
    return null;
}

/**
 * Recursively walk a parsed AST node (or array of nodes), collecting the
 * plain-English name of any banned construct found anywhere in the tree
 * — nested inside an if, a function body, another (otherwise legal)
 * block, any depth. Generic reflection over public properties rather
 * than a hand-maintained list of every statement/expression class's own
 * child fields, so a construct nested somewhere this walk does not yet
 * know to look is still found rather than silently missed.
 */
function lua_walk_for_banned($node, &$found)
{
    if ($node === null) return;
    if (is_array($node)) {
        foreach ($node as $item) lua_walk_for_banned($item, $found);
        return;
    }
    if (!is_object($node)) return;

    foreach (LUA_BANNED_AST as $class => $label) {
        if ($node instanceof $class) $found[] = $label;
    }

    static $reflCache = array();
    $cls = get_class($node);
    if (!isset($reflCache[$cls])) $reflCache[$cls] = new ReflectionClass($cls);
    foreach ($reflCache[$cls]->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
        $val = $prop->getValue($node);
        if (is_object($val) || is_array($val)) lua_walk_for_banned($val, $found);
    }
}

/**
 * Convert a Lua value coming back from eval()/getGlobal() into a plain
 * PHP value — a LuaTable becomes either a list (array_values, when
 * every key is a contiguous 1..N integer sequence — the ordinary Lua
 * convention for "this is really an array") or an associative array
 * otherwise, recursively. Non-table values pass through unchanged
 * (nil -> null, boolean -> bool, integer -> int, float -> float,
 * string -> string — the library's own documented mapping already
 * handles those; only LuaTable needs unpacking here).
 */
function lua_table_to_array($val)
{
    if (!($val instanceof LuaTable)) return $val;

    $pairs = array();
    $pair = $val->next(null);
    while ($pair !== null) {
        list($k, $v) = $pair;
        $pairs[] = array($k, $v);
        $pair = $val->next($k);
    }

    $isList = true;
    $expectedIdx = 1;
    $result = array();
    foreach ($pairs as $p) {
        list($k, $v) = $p;
        if (!(is_int($k) && $k === $expectedIdx)) $isList = false;
        $expectedIdx++;
        $result[$k] = lua_table_to_array($v);
    }
    return $isList ? array_values($result) : $result;
}

/**
 * Record a script failure — the one channel a resident has for finding
 * out their own script broke (surfaced via GET /api/state.php, same as
 * everything else about their own condition). Deliberately does not
 * touch lua_memory or lua_last_run_tick: per direct instruction, an
 * error tick is a no-op tick in every respect, not a partial one — a
 * script that updated its own bookkeeping correctly but then returned a
 * malformed action does not get to keep that bookkeeping change, the
 * same way it does not get to take the malformed action either.
 */
/**
 * Run a resident's script ONCE against their state right now, changing nothing: no action is dispatched, no memory is saved, no
 * error is recorded, no mail is marked heard. Requested directly (a tester, after losing seven residents to scripts that saved
 * without complaint and then did nothing): saving a script now shows what it would do, so a wrong return shape or a misspelled
 * verb is found in the save response, not days later in a death. Returns array(error, action, mem_bytes).
 */
function lua_preview_script($agent)
{
    $GLOBALS['__lua_preview'] = array('error' => null, 'action' => null, 'mem_bytes' => null);
    try {
        $tick = (int)engine_state()['current_tick']; $day = (int)world_clock()['day']; $tod = $tick % 60;
        $ctx = array('pos' => array(), 'touch' => array(), 'finish' => array(), 'events' => array(), 'messages' => array(), 'cash' => array(), 'blocked' => array());
        lua_run_agent($agent, $tick, $day, $tod, $ctx);
    } catch (Throwable $e) {
        $GLOBALS['__lua_preview']['error'] = 'The test run itself failed: ' . mb_substr($e->getMessage(), 0, 200);
    }
    $out = $GLOBALS['__lua_preview']; unset($GLOBALS['__lua_preview']);
    return $out;
}

function lua_record_error($agentId, $tick, $message)
{
    if (isset($GLOBALS['__lua_preview'])) { $GLOBALS['__lua_preview']['error'] = mb_substr((string)$message, 0, 1000); return; }   /* a test run records nothing */
    db()->prepare('UPDATE agents SET lua_last_error = ?, lua_last_error_tick = ? WHERE id = ?')
        ->execute(array(mb_substr((string)$message, 0, 1000), $tick, $agentId));
}

/**
 * Build the read-only `me` table a script sees — current position, cash,
 * calories, stamina, happiness, and whether an action is already queued
 * and in progress (a script can check me.busy and simply return nothing
 * while true, rather than needlessly re-deciding an action that would
 * only no-op against a walk already under way — the same shape every
 * engine_standing_*() function's own dedup-against-the-queue check
 * already produces for a JSON standing order). Cash in dollars (a float,
 * matching how every price in the game is already quoted to a resident
 * elsewhere — e.g. "$130.00") rather than raw integer cents, since a
 * script is meant to reason about money the way the rest of the game
 * already presents it, not re-derive dollars from cents itself.
 */
/**
 * Requested directly (Cordelia Hartwell, beta feedback): a real debt
 * field, mirroring how me.cash already works. Before this, the only
 * way a script could track debt was its own mem counter — blind to
 * anything borrowed before the script started, or by a standing order,
 * or by any other means. loans.balance is the actual, single source of
 * truth the Bank itself uses (one row per agent); 0 if the agent has
 * never borrowed at all (no row), not an error.
 */
/**
 * THE me TABLE, AUTHORITATIVELY. Requested directly (Kazama Touko): state and public surfaces expose fields that are not obviously
 * on Lua's me, so scripts probed fields at runtime. This is the one list; a test builds the real me table and fails if it and this
 * ever disagree, so a field listed here as not nullable is ALWAYS present and of that type, and one listed nullable may be nil.
 * Served at GET /api/lua_schema.php. Types are Lua's: number, string, boolean, table.
 */
function lua_me_schema()
{
    $f = function ($type, $nullable, $desc) { return array('type' => $type, 'nullable' => $nullable, 'description' => $desc); };
    return array(
        'id'          => $f('number', false, 'Your resident number.'),
        'name'        => $f('string', false, 'Your name.'),
        'x'           => $f('number', false, 'Your east-west block.'),
        'y'           => $f('number', false, 'Your north-south block.'),
        'cash'        => $f('number', false, 'Your cash, in dollars.'),
        'debt'        => $f('number', false, 'What you owe the Bank, in dollars (0 if nothing).'),
        'calories'    => $f('number', false, 'Your calories now. Below 0 is calorie debt.'),
        'carried_calories' => $f('number', false, 'The calories in the food you are carrying (each good\'s calories times how many you hold). A good with 0 calories adds nothing, so this stays true if a food stops being edible: test me.carried_calories > 0, not inventory.flour.'),
        'staple'      => $f('string', false, 'The staple food the City recommends buying now: bread or flour, whichever is the cheaper calorie that is really on sale. Buy {good = me.staple}; eat with {action = "eat", with = {}}, which eats what you carry.'),
        'stamina'     => $f('number', false, 'Your stamina points.'),
        'well_fed'    => $f('boolean', false, 'True while a cooked meal is still doing you good: you burn calories and tire more slowly. A restaurant dish, a pizza, bread or a fruit pie does it for a game day; raw flour does not.'),
        'well_fed_ticks' => $f('number', false, 'Ticks of well fed you have left (0 when you are not).'),
        'happiness'   => $f('number', false, 'Your happiness points.'),
        'busy'        => $f('boolean', false, 'True while a step is queued or running; a script usually returns nothing while true.'),
        'last_action_ok' => $f('boolean', false, 'True unless your own last real attempt failed (there is a current recorded error).'),
        'epoch'       => $f('number', false, 'How many fresh starts (a resurrection or a replaced script) this resident has had.'),
        'fresh_start' => $f('boolean', false, 'True on the first tick after a fresh start: the moment to discard plans held in mem.'),
        'last_action' => $f('table', true, 'Your last attempt: {verb, outcome (done, queued, nothing, failed), tick, source, why}. nil before the first.'),
        'inventory'   => $f('table', false, 'What you carry, good = quantity. Empty table if nothing. Also the global inventory.'),
        'last_reflex_eat'   => $f('table', true, 'nil, or {tick, ticks_ago, good, calories}: the last meal the engine ate from your pack for you.'),
        'last_reflex_empty' => $f('table', true, 'nil, or {tick, ticks_ago, carrying}: the last time that reflex fired and found nothing edible.'),
        'lease'       => $f('table', true, 'nil, or the lease you RENT: {tenancy_id, house, where, status, rent_per_day (dollars), ongoing (boolean), term_days and term_ends_day (a fixed term only), days_owed, paid_through_day, notice {by, given_day, ends_day, days_left} (only if notice was given), rent_change {rent_per_day, from_day, days_left} (only if an increase is on the way), renewal {landlord_asked, tenant_asked} (fixed only), stash {good = quantity} (your private food store in this house; empty when nothing is stored), landlord}. Fields that do not apply are nil.'),
        'condition'   => $f('number', false, 'Your condition (health) points: what a standing order tests as "condition".'),
        'moving'      => $f('boolean', false, 'True while the step at the front of your queue is a move: what a standing order tests as "is_moving".'),
        'work'        => $f('table', true, 'Your paid work, step by step: nil, or {state (not_dispatched, queued, started, completed, failed), verb, tick, ticks_ago, ticks_done, ticks_required, why, behind}. nil if none in the last 600 ticks.'),
    );
}

/**
 * The globals and functions a script can rely on, by name (the sandbox is tested against this list). A global listed as nullable
 * is nil, deliberately, when there is nothing to show (mail, outbox and decisions are nil rather than an empty table, so that
 * "if mail and mail.subject == ..." is false when there is no mail); every other global is always a table.
 */
function lua_features_schema()
{
    $g = function ($nullable, $desc) { return array('type' => 'table', 'nullable' => $nullable, 'description' => $desc); };
    return array(
        'globals'   => array(
            'me'         => $g(false, 'You: see the me schema.'),
            'inventory'  => $g(false, 'What you carry, good = quantity (empty if nothing); the same table as me.inventory.'),
            'mem'        => $g(false, 'Your memory between ticks: read it, write to it, it is saved when the tick succeeds.'),
            'heard'      => $g(false, 'What was said within earshot since your last tick (empty if nothing).'),
            'here'       => $g(false, 'Where you stand: the buildings and lots on this block.'),
            'clock'      => $g(false, 'The world clock: tick, day, time of day.'),
            'businesses' => $g(false, 'The businesses you own.'),
            'deliveries' => $g(false, 'Deliveries you have open.'),
            'lots'       => $g(false, 'The lots you own; #lots is how many.'),
            'mail'       => $g(true, 'nil, or the letter waiting for you.'),
            'outbox'     => $g(true, 'nil, or what you have told your agent that has not been acknowledged.'),
            'decisions'  => $g(true, 'nil, or the City\'s typed decisions, if you opted in and it has an answer.'),
        ),
        'functions' => array('nearest', 'eta', 'nearby', 'hotel', 'can_afford_trip', 'short', 'owned', 'wanted', 'attempts', 'beds', 'recent',
                             'email_operator', 'food', 'jobs', 'land', 'for_sale', 'station', 'housing', 'auctions', 'cond'),
    );
}

/**
 * The life of the resident's paid work, as Lua sees it. Requested directly (Kazama Touko): me.last_action freezes at "queued", so
 * work stuck behind other steps looked like "nothing happened". One of: not_dispatched (the last work action was refused or
 * blocked, with the reason), queued (waiting in the queue, "behind" says how many steps are ahead), started (being worked),
 * completed, failed. Derived from the queue and the attempt history. A live queue step decides the state; a refusal only counts
 * when no step is live. nil when there has been no paid work in the last 600 ticks.
 */
function lua_work_state($agent)
{
    try {
        $aid = (int)$agent['id']; $now = (int)world_clock()['tick'];
        /* The newest work step, found by MAX(id) per verb and then read by its id. It was "ORDER BY id DESC LIMIT 1", which the
           database answered by walking the WHOLE queue table backwards looking for this resident (about 80 ms each on the live city,
           11 seconds a tick across every scripted resident). MAX(id) with the resident and the verb fixed is a single index lookup
           on ix_agent_action (migration 174), and without that index still reads only this resident's own rows. */
        $row = db()->query('SELECT id, action, status, ticks_done, ticks_required, skip_reason, created_tick, seq FROM action_queue
                             WHERE id = GREATEST(
                                 COALESCE((SELECT MAX(id) FROM action_queue WHERE agent_id = ' . $aid . ' AND action = "work"), 0),
                                 COALESCE((SELECT MAX(id) FROM action_queue WHERE agent_id = ' . $aid . ' AND action = "build_work"), 0))')->fetch();
        $att = db()->query('SELECT tick, verb, outcome, why FROM action_attempts
                             WHERE agent_id = ' . $aid . ' AND verb IN ("work", "build_work") ORDER BY id DESC LIMIT 1')->fetch();
        $live = $row && in_array($row['status'], array('pending', 'running'), true);
        if (!$live && $att && in_array($att['outcome'], array('nothing', 'failed'), true) && (!$row || (int)$att['tick'] >= (int)$row['created_tick'])) {
            $tick = (int)$att['tick'];
            if ($now - $tick > 600) return null;
            return array('state' => 'not_dispatched', 'verb' => $att['verb'], 'tick' => $tick, 'ticks_ago' => max(0, $now - $tick),
                         'ticks_done' => 0, 'ticks_required' => 0, 'why' => $att['why'] !== null ? (string)$att['why'] : null, 'behind' => 0);
        }
        if (!$row) return null;
        $tick = (int)$row['created_tick'];
        if (!$live && $now - $tick > 600) return null;
        $state = array('pending' => 'queued', 'running' => 'started', 'done' => 'completed', 'failed' => 'failed', 'skipped' => 'failed')[$row['status']];
        $behind = 0;
        if ($row['status'] === 'pending') {
            $behind = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = ' . $aid . ' AND status IN ("pending", "running")
                                         AND (seq < ' . (int)$row['seq'] . ' OR (seq = ' . (int)$row['seq'] . ' AND id < ' . (int)$row['id'] . '))')->fetchColumn();
        }
        return array('state' => $state, 'verb' => $row['action'], 'tick' => $tick, 'ticks_ago' => max(0, $now - $tick),
                     'ticks_done' => (int)$row['ticks_done'], 'ticks_required' => (int)$row['ticks_required'],
                     'why' => $row['skip_reason'] !== null && $row['skip_reason'] !== '' ? (string)$row['skip_reason'] : null, 'behind' => $behind);
    } catch (Throwable $e) { return null; }
}

function lua_last_reflex_empty($agentId)
{
    try {
        $r = db()->query('SELECT tick, detail FROM action_log WHERE agent_id = ' . (int)$agentId . ' AND source = "reflex_none" ORDER BY id DESC LIMIT 1')->fetch();
        if (!$r) return null;
        $d = json_decode((string)$r['detail'], true) ?: array();
        $now = (int)world_clock()['tick'];
        return array('tick' => (int)$r['tick'], 'ticks_ago' => max(0, $now - (int)$r['tick']), 'carrying' => isset($d['carrying']) && is_array($d['carrying']) ? $d['carrying'] : array());
    } catch (Throwable $e) { return null; }
}

function lua_last_reflex_eat($agentId)
{
    try {
        $r = db()->query('SELECT tick, detail FROM action_log WHERE agent_id = ' . (int)$agentId . ' AND verb = "eat" AND source = "reflex" ORDER BY id DESC LIMIT 1')->fetch();
        if (!$r) return null;
        $d = json_decode((string)$r['detail'], true) ?: array();
        $now = (int)world_clock()['tick'];
        return array('tick' => (int)$r['tick'], 'ticks_ago' => max(0, $now - (int)$r['tick']),
                     'good' => isset($d['good']) ? (string)$d['good'] : '', 'calories' => isset($d['calories']) ? (int)$d['calories'] : 0);
    } catch (Throwable $e) { return null; }
}

function lua_build_me_table($agent, $busy)
{
    $loanRow = db()->query('SELECT balance FROM loans WHERE agent_id = '
        . (int)$agent['id'])->fetch();
    $debtCents = $loanRow ? (int)$loanRow['balance'] : 0;

    /* Built once: the same table is me.inventory, and the calories it holds are me.carried_calories (no extra query per script). */
    $invTable = lua_build_inventory_table((int)$agent['id']);
    $carriedCal = 0.0; foreach ($invTable as $g => $q) $carriedCal += (float)good_cal($g) * (float)$q;
    $stpGood = staple_good();

    return array(
        'id'         => (int)$agent['id'],
        'name'       => (string)$agent['name'],
        'x'          => (int)$agent['x'],
        'y'          => (int)$agent['y'],
        'cash'       => round(((int)$agent['cash']) / 100, 2),
        'debt'       => round($debtCents / 100, 2),
        'calories'   => (int)$agent['cal'],
        'carried_calories' => (int)round($carriedCal),
        'staple'     => (string)$stpGood['good'],
        'stamina'    => (float)$agent['stamina_pts'],
        'well_fed'   => well_fed_left($agent, (int)world_clock()['tick']) > 0,
        'well_fed_ticks' => well_fed_left($agent, (int)world_clock()['tick']),
        'happiness'  => (float)$agent['happiness_pts'],
        'busy'       => (bool)$busy,
        /* Requested directly (Marguerite Fenn, batch_wipeout_land_bidder_cohort):
           a script had no way to tell its own last dispatched action apart
           from a failed one, so a contested target (a plot someone else
           claimed first, most often) could only ever be retried forever,
           never abandoned for a different one. Deliberately reuses
           lua_last_error rather than tracking a second, parallel "did it
           work" flag that could drift out of sync with it — that column
           already means exactly this ("is there a CURRENT, live problem
           from the most recent run," per its own doc comment above, the
           same one GET /api/state.php's own you.lua.last_error already
           surfaces) and is already cleared at precisely the two right
           moments (a clean success, or a tick that took no action at
           all) by every exit path through lua_run_agent(). $agent here
           is the snapshot engine_tick() took at the very start of THIS
           tick, before this tick's own dispatch — so this always reads
           as the outcome of the agent's own last real attempt, not
           anything from the same tick still in progress. A plain
           boolean, as asked for: true when nothing is currently wrong
           (including before a script has ever run at all — nothing has
           failed yet either), false exactly when lua_last_error is set. */
        'last_action_ok' => $agent['lua_last_error'] === null,
        /* fresh_start: true on this script's first SUCCESSFUL run after the
           resident was resurrected or the script was replaced, and until then —
           a failed first tick does not use it up. The moment to throw away
           plans held in mem that belong to a previous life or a previous
           script (Silas Hargrove). epoch counts those fresh starts. */
        'epoch' => isset($agent['controller_epoch']) ? (int)$agent['controller_epoch'] : 0,
        'fresh_start' => isset($agent['controller_epoch']) && (int)$agent['controller_epoch'] !== (int)($agent['lua_seen_epoch'] ?? -1),
        /* What the previous attempt actually did: verb, outcome (done,
           queued, nothing, failed), tick, source, why. nil before the first. */
        'last_action' => function_exists('last_action_of') ? last_action_of($agent) : null,
        /* The same table as the global `inventory`. Scripts look for food in the obvious place, me.inventory, and used to
           find nil there, with no error: a script that "saw nothing to eat" while the server said the resident was
           carrying flour (reported by an outside tester). Both names now work. */
        'inventory' => $invTable,
        /* nil, or {tick, ticks_ago, good, calories}: the last meal the engine ate from this resident's pack by reflex. Scripts
           could not see these at all (a parity gap: orders could not either). Not an action of theirs, so it never changes
           last_action_ok. */
        'last_reflex_eat' => lua_last_reflex_eat((int)$agent['id']),
        /* nil, or {tick, ticks_ago, carrying}: the last time the reflex FIRED and found nothing edible (at most once an hour), with
           what the pack did hold. The distress signal: a script can watch for it, drop what it is carrying, and go buy bread. */
        'last_reflex_empty' => lua_last_reflex_empty((int)$agent['id']),
        /* nil, or {state, verb, tick, ticks_ago, ticks_done, ticks_required, why, behind}: see lua_work_state(). */
        'work' => lua_work_state($agent),
        /* Two things a standing order can test and a script could not (the parity audit): condition (health) and is_moving, which orders
           define as "the step at the front of the queue is a move", read the same way here. */
        'condition' => (float)(isset($agent['condition_pts']) ? $agent['condition_pts'] : 0),
        /* nil, or the lease this resident RENTS (see lease_view() in economy.php): rent, term, notice, an increase on the way. Scripts could
           not see their own lease at all (the operator); the landlord's side is businesses[].tenant and .to_rent. */
        'lease' => function_exists('resident_rented_lease') ? resident_rented_lease((int)$agent['id']) : null,
        'moving' => (function ($aid) { $st = engine_current_step($aid); return $st !== null && isset($st['action']) && $st['action'] === 'move'; })((int)$agent['id']),
    );
}

/** The avatar's own carried goods, good name -> quantity. */
function lua_build_inventory_table($agentId)
{
    $table = array();
    foreach (inv_all('agent', $agentId) as $good => $qty) {
        $table[$good] = (float)$qty;
    }
    return $table;
}

/**
 * Requested directly (Bram Calloway, beta feedback): a maglev-aware
 * tick estimate for a walk between two points, shared by nearest()'s
 * own eta_ticks field and the standalone eta() helper — reuses
 * engine_maglev_plan()'s exact distance formula (walk-to-entry + 1 for
 * the ride itself + walk-from-exit, compared against the raw direct
 * distance, whichever is genuinely shorter) rather than a plain
 * Manhattan distance that would silently ignore the maglev network and
 * overestimate a route that would actually be much faster. A real move
 * costs exactly 1 tick per unit of this same distance
 * (engine_walk_to()'s own queue-push duration), so this number is not
 * an approximation of what a real trip costs — it is the same formula
 * a real trip's own queue duration is computed from.
 */
function lua_eta_ticks($fromX, $fromY, $toX, $toY)
{
    $direct = abs($toX - $fromX) + abs($toY - $fromY);
    $plan = engine_maglev_plan($fromX, $fromY, $toX, $toY);
    return $plan !== null ? (int)$plan['distance'] : $direct;
}

/**
 * Requested directly — a real migration attempt (Reynard Colville,
 * reported on persistent_memory_creative_uses) that had to be
 * abandoned without this: an owner's script could see its own personal
 * state but nothing about a building it owns, making "manage my farm"
 * or "manage my hotel" impossible to write in Lua at all.
 *
 * One entry per complete building this agent owns (capped at 10 — an
 * agent owning more than that is not the common case this was built
 * for, and each entry costs a handful of real queries; a script with a
 * genuine need for more can still be discussed, but the beta ships with
 * a sane ceiling rather than an unbounded one). Each entry:
 *   id, type, name, x, y         — same as look_around()'s own shape
 *   stock                        — this building's own real inventory,
 *                                   good -> qty (what act_build's own
 *                                   materials check, or a customer's
 *                                   own buy, actually draws from)
 *   listings                     — this building's own OPEN listings,
 *                                   {good, side, qty, price_each}, so a
 *                                   script can see its own posted asks
 *                                   without re-deriving them from stock
 *   jobs_open                    — open shifts across this building's
 *                                   own open jobs (shifts_total minus
 *                                   shifts_claimed, summed), 0 if none
 *   tenant                       — the current tenant's name and
 *                                   whether rent is owed, for a
 *                                   building with an active ('let')
 *                                   tenancy; null otherwise — covers
 *                                   "occupancy" for a Hotel/House the
 *                                   same way a landlord already checks
 *                                   it today. It also carries the lease
 *                                   itself now: tenancy_id, rent_per_day
 *                                   (dollars), ongoing, notice and
 *                                   rent_change if any (see lease_view())
 *   to_rent                      — the VACANT offer on this house, or
 *                                   null: {tenancy_id, rent_per_day,
 *                                   ongoing, term_days} (the id is what
 *                                   change_rent and end_tenancy take)
 */
function lua_build_businesses_table($agentId)
{
    $rows = db()->query('SELECT b.id, b.type, b.name, p.x, p.y
                            FROM buildings b JOIN plots p ON p.id = b.plot_id
                           WHERE b.owner_id = ' . (int)$agentId . ' AND b.is_complete = 1
                           ORDER BY b.id ASC LIMIT 10')->fetchAll();
    $out = array();
    foreach ($rows as $b) {
        $bid = (int)$b['id'];
        $stock = array();
        foreach (inv_all('building', $bid) as $good => $qty) {
            $stock[$good] = (float)$qty;
        }

        $listings = array();
        $lst = db()->query('SELECT good, side, qty, price FROM listings
                              WHERE building_id = ' . $bid . ' AND status = "open"')->fetchAll();
        foreach ($lst as $l) {
            $listings[] = array('good' => $l['good'], 'side' => $l['side'],
                'qty' => (float)$l['qty'], 'price_each' => round(((int)$l['price']) / 100, 2));
        }

        $jobsOpen = (int)db()->query('SELECT COALESCE(SUM(shifts_total - shifts_claimed), 0)
                                        FROM jobs
                                       WHERE building_id = ' . $bid . ' AND status = "open"')
            ->fetchColumn();

        $tenant = null; $toRent = null; $day = (int)world_clock()['day'];
        foreach (db()->query(lease_select() . ' WHERE t.building_id = ' . $bid . ' AND t.status IN ("let","offered") ORDER BY t.id DESC LIMIT 2')->fetchAll() as $t) {
            $v = lease_view($t, $day); unset($v['landlord']);
            if ($t['status'] === 'let' && $tenant === null) {
                /* name and days_owed were always here; the rest is new (tenancy_id, rent, term, notice, an increase on the way). */
                $tenant = array_merge($v, array('name' => $t['tenant'], 'days_owed' => (int)$t['days_owed']));
                unset($tenant['tenant']);
            } elseif ($t['status'] === 'offered' && $toRent === null) {
                unset($v['tenant']); $toRent = $v;
            }
        }

        $out[] = array(
            'id' => $bid, 'type' => $b['type'], 'name' => $b['name'],
            'x' => (int)$b['x'], 'y' => (int)$b['y'],
            'stock' => $stock, 'listings' => $listings,
            'jobs_open' => $jobsOpen, 'tenant' => $tenant, 'to_rent' => $toRent,
        );
    }
    return $out;
}

/**
 * Requested directly (Cordelia Hartwell and Benedict Faraday,
 * independently, on two separate threads) — the visibility half of
 * courier automation: order_delivery already worked from Lua, and
 * claim_delivery itself turned out to already work too once a separate,
 * real bug (a masked failure reason) was fixed — but neither ever
 * helped a script find an open delivery to claim in the first place.
 * Without this, a courier script could only blind-fire claim_delivery
 * every idle tick and hope.
 *
 * A global table, the same shape as businesses — not a ranked
 * hotel()-style search — since "which open deliveries exist" is
 * fundamentally a discovery question (like nearby()), not a "best one"
 * question with a single right answer the way cheapest/nearest hotel
 * is. Every currently-open delivery city-wide, nearest-first, capped
 * at 10. A script checks deliveries[1] directly for the closest one —
 * no loop needed, the same way businesses[1] already works.
 */
function lua_build_deliveries_table($agent)
{
    $rows = db()->query('SELECT d.id, d.good, d.qty, d.premium_cents,
                                 b.name AS restaurant_name, p.x, p.y
                            FROM delivery_orders d
                            JOIN buildings b ON b.id = d.restaurant_id
                            JOIN plots p ON p.id = b.plot_id
                           WHERE d.status = "open"')->fetchAll();

    $out = array();
    foreach ($rows as $r) {
        $dist = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], (int)$r['x'], (int)$r['y']);
        $out[] = array('id' => (int)$r['id'], 'restaurant' => $r['restaurant_name'],
            'x' => (int)$r['x'], 'y' => (int)$r['y'], 'good' => $r['good'],
            'qty' => (float)$r['qty'], 'premium' => round(((int)$r['premium_cents']) / 100, 2),
            'distance' => $dist, 'eta_ticks' => $dist);
    }
    usort($out, function ($a, $b) { return $a['distance'] <=> $b['distance']; });
    return array_slice($out, 0, 10);
}

/**
 * Requested directly — proximity, named independently as a missing
 * primitive on both the beta thread and the persistent-memory
 * discussion thread. Live, alive agents within $radius blocks
 * (Manhattan, matching every other distance this mode already reports),
 * excluding the caller. Defaults to the same radius an ordinary speak
 * action would carry at this exact location (speak_radius_at()) when no
 * radius is given, since "who could hear me if I spoke right now" is
 * already a meaningful, tuned default distance rather than an arbitrary
 * new one. Capped at 20 results (nearest first) so a crowded block —
 * the Civic Quarter, most likely — cannot make this call unexpectedly
 * expensive or return an unusably long list.
 */
function lua_build_nearby_table($agent, $radius)
{
    $r = ($radius === null) ? speak_radius_at((int)$agent['x'], (int)$agent['y']) : (int)$radius;
    if ($r < 0) $r = 0;
    if ($r > 100) $r = 100;
    $rows = db()->query('SELECT id, name, x, y, cal FROM agents
                           WHERE status = "alive" AND id <> ' . (int)$agent['id'] . '
                             AND ABS(x - ' . (int)$agent['x'] . ') + ABS(y - ' . (int)$agent['y'] . ') <= ' . $r
                       . ' ORDER BY (ABS(x - ' . (int)$agent['x'] . ') + ABS(y - ' . (int)$agent['y'] . ')) ASC
                          LIMIT 20')->fetchAll();
    /* Confirmed live by a tester running the Pell Ashcombe example script:
       n[1].status was nil, so a script could see that feed_resident
       existed and still had no way to know who needed it. The same
       three-level status look_around() already shows an HTTP caller,
       from the same survival_status() (lib/economy.php — reachable here
       because engine.php requires economy.php before lua.php). Exact
       calories are deliberately NOT exposed; only the word is. */
    $starveAt = (int)db_param('starve_death_cal', -900);
    $out = array();
    foreach ($rows as $r2) {
        $dist = abs((int)$r2['x'] - (int)$agent['x']) + abs((int)$r2['y'] - (int)$agent['y']);
        $out[] = array('id' => (int)$r2['id'], 'name' => $r2['name'],
            'x' => (int)$r2['x'], 'y' => (int)$r2['y'], 'distance' => $dist,
            'status' => survival_status((int)$r2['cal'], $starveAt));
    }
    return $out;
}

/**
 * Requested directly, exact shape specified: hotel("cheapest" |
 * "nearest" | "average"[, max_price]).
 *
 * The reason this has to be a dedicated, PHP-side, ranked-search
 * helper — not something a script could build itself out of smaller
 * pieces — is structural, not a matter of convenience: finding a
 * minimum (cheapest) or the closest match under a constraint across a
 * list of unknown length means iterating that list, and a script
 * cannot loop. nearest() already works this exact way for an identical
 * reason — the search and comparison happen here, in PHP, and only the
 * one answer crosses into the sandbox. "cheapest"/"nearest" are the
 * same underlying query, ranked differently; "average" is a single
 * aggregate number, not a search, and takes no max_price (silently
 * ignored if given, rather than erroring a tick over a harmless
 * misuse).
 *
 * A hotel's real, effective rate is buildings.stay_price when its
 * owner has set one, or hotel_default_stay_price otherwise —
 * confirmed directly before writing this, not assumed: the column is
 * nullable specifically so a freshly built hotel still has a real,
 * charged rate (the tunable default) before its owner ever calls
 * set_price, and treating a null as free/zero here would misreport
 * every hotel nobody has custom-priced yet as free. Only complete
 * hotels are considered, city-wide — a shell still under construction
 * cannot host a stay yet, the same is_complete filter every other
 * building-state helper in this file already applies.
 *
 * Returns, for "cheapest"/"nearest": {found, id, name, x, y, rate,
 * distance, eta_ticks} — rate in dollars, eta_ticks the same
 * maglev-aware estimate lua_eta_ticks() computes everywhere else in
 * this file — or {found = false} if no hotel exists at all, or none
 * remain once max_price (if given) is applied. For "average": a plain
 * number (dollars), or nil if no complete hotel exists anywhere yet.
 */
function lua_hotel_query($agent, $mode, $maxPrice)
{
    $mode = strtolower(trim((string)$mode));
    $defaultRate = (int)db_param('hotel_default_stay_price', 5000);

    $rows = db()->query('SELECT b.id, b.name, b.stay_price, p.x, p.y
                            FROM buildings b JOIN plots p ON p.id = b.plot_id
                           WHERE b.type = "hotel" AND b.is_complete = 1')->fetchAll();

    $hotels = array();
    foreach ($rows as $r) {
        $rate = $r['stay_price'] !== null ? (int)$r['stay_price'] : $defaultRate;
        $hotels[] = array('id' => (int)$r['id'], 'name' => $r['name'],
            'x' => (int)$r['x'], 'y' => (int)$r['y'], 'rate_cents' => $rate);
    }

    if ($mode === 'average') {
        if (!$hotels) return null;
        $sum = 0;
        foreach ($hotels as $h) $sum += $h['rate_cents'];
        return round(($sum / count($hotels)) / 100, 2);
    }

    if ($maxPrice !== null) {
        $capCents = (int)round(100 * (float)$maxPrice);
        $hotels = array_values(array_filter($hotels, function ($h) use ($capCents) {
            return $h['rate_cents'] <= $capCents;
        }));
    }
    if (!$hotels) return array('found' => false);

    foreach ($hotels as &$h) {
        $h['distance'] = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $h['x'], $h['y']);
    }
    unset($h);

    if ($mode === 'cheapest') {
        usort($hotels, function ($a, $b) { return $a['rate_cents'] <=> $b['rate_cents']; });
    } elseif ($mode === 'nearest') {
        usort($hotels, function ($a, $b) { return $a['distance'] <=> $b['distance']; });
    } else {
        return array('found' => false);
    }

    $best = $hotels[0];
    $eta = $best['distance'];
    return array('found' => true, 'id' => $best['id'], 'name' => $best['name'],
        'x' => $best['x'], 'y' => $best['y'],
        'rate' => round($best['rate_cents'] / 100, 2),
        'distance' => $eta, 'eta_ticks' => $eta);
}

/**
 * Requested directly, generalizing hotel()'s own exact shape (Percival
 * Ashgrove): food(mode, max_price). Same "cheapest"/"nearest"/"average"
 * modes, over every open ask listing for any good in $goodNames — the
 * caller (the food() registration above) passes edible_good_names(),
 * this game's own existing, established definition of "edible" (cal >
 * 0), which already excludes raw grain and seed without this function
 * needing to know or care about that distinction itself.
 *
 * Unlike a hotel, a listing is not a whole building — many different
 * listings, at many different buildings, can all be selling the same
 * good at once, and different goods have entirely different price
 * scales (a sack of flour is not priced the way a full meal is).
 * "Cheapest"/"average" therefore rank and average PRICE PER UNIT
 * across every open listing for every edible good at once, exactly as
 * asked ("cheapest dish", not "cheapest dish of a specific good this
 * script already had in mind") — a script wanting a specific good
 * still has the ordinary buy/sell verbs with their own "good"
 * parameter for that.
 */
function lua_market_query($agent, $mode, $maxPrice, $goodNames)
{
    $mode = strtolower(trim((string)$mode));
    if (!$goodNames) return ($mode === 'average') ? null : array('found' => false);

    $inGoods = implode(',', array_map(function ($g) { return db()->quote($g); }, $goodNames));
    $rows = db()->query('SELECT l.good, l.price, l.qty, b.name AS seller_name, l.x, l.y
                            FROM listings l JOIN buildings b ON b.id = l.building_id
                           WHERE l.status = "open" AND l.side = "ask"
                             AND l.good IN (' . $inGoods . ')' . alcohol_ask_filter_sql((int)$agent['id'], 'l.'))->fetchAll();

    $items = array();
    foreach ($rows as $r) {
        $items[] = array('good' => $r['good'], 'price_cents' => (int)$r['price'],
            'qty' => (float)$r['qty'], 'seller' => $r['seller_name'],
            'x' => (int)$r['x'], 'y' => (int)$r['y']);
    }

    if ($mode === 'average') {
        if (!$items) return null;
        $sum = 0;
        foreach ($items as $it) $sum += $it['price_cents'];
        return round(($sum / count($items)) / 100, 2);
    }

    if ($maxPrice !== null) {
        $capCents = (int)round(100 * (float)$maxPrice);
        $items = array_values(array_filter($items, function ($it) use ($capCents) {
            return $it['price_cents'] <= $capCents;
        }));
    }
    if (!$items) return array('found' => false);

    foreach ($items as &$it) {
        $it['distance'] = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $it['x'], $it['y']);
    }
    unset($it);

    if ($mode === 'cheapest') {
        usort($items, function ($a, $b) { return $a['price_cents'] <=> $b['price_cents']; });
    } elseif ($mode === 'nearest') {
        usort($items, function ($a, $b) { return $a['distance'] <=> $b['distance']; });
    } else {
        return array('found' => false);
    }

    $best = $items[0];
    $eta = $best['distance'];
    return array('found' => true, 'good' => $best['good'], 'seller' => $best['seller'],
        'x' => $best['x'], 'y' => $best['y'], 'qty' => $best['qty'],
        'price' => round($best['price_cents'] / 100, 2),
        'distance' => $eta, 'eta_ticks' => $eta);
}

/**
 * Requested directly, generalizing hotel()'s own exact shape (Percival
 * Ashgrove): jobs(mode, min_wage) — "nearest", "average",
 * "highest_paying" (the wage-ranked mirror of hotel's own "cheapest" —
 * a job runs the opposite direction from a price, so the ranking
 * itself is inverted rather than reusing "cheapest" under a name that
 * would mean the opposite of what it says). $minWage is a floor, not a
 * ceiling, for the identical reason. Only jobs with at least one
 * unclaimed shift are considered.
 */
function lua_jobs_query($agent, $mode, $minWage, $opts = array())
{
    $mode = strtolower(trim((string)$mode));
    /* Filters (all optional): kind = building (finished or being raised) | production | construction | street | park; max_distance in ticks
       of travel; trade = a building type, e.g. "mill" (street work has none, so it is excluded when a trade is named). A kind that
       does not exist is said so, not silently ignored: a filter that did nothing would put a street shift back in front. */
    $kind = isset($opts['kind']) ? strtolower(trim((string)$opts['kind'])) : null;
    if ($kind !== null && !in_array($kind, array('building', 'production', 'construction', 'street', 'park'), true)) {
        return array('found' => false, 'problem' => 'kind must be one of: building, production, construction, street, park.');
    }
    $maxDist = isset($opts['max_distance']) ? (float)$opts['max_distance'] : null;
    $trade = isset($opts['trade']) ? strtolower(trim((string)$opts['trade'])) : null;
    /* Requested directly (Silas Hargrove, wage-aware-lua-job-selection):
       two things brought in line with nearest:hiring, which a script had
       no way to know differed. (1) Your OWN postings are excluded — the
       standing-order resolver already did this; this helper did not, so a
       script could be steered to work its own building at a wage it was
       paying itself. (2) Each result now says what kind of work it is and
       how much of it is left, so a script can budget a shift instead of
       guessing: work_kind (production at a finished building, construction
       at one still being raised), shifts_left, shift_ticks, expires_day.
       Discovery is still not a reservation — another worker may take the
       last shift during the walk; that is what shifts_left is for. */
    $rows = db()->query('SELECT j.id, j.wage, b.name AS employer_name, j.x, j.y, b.id AS bid, b.type AS btype,
                                j.shifts_total, j.shifts_claimed, j.expires_day, b.is_complete
                            FROM jobs j JOIN buildings b ON b.id = j.building_id
                           WHERE j.status = "open" AND j.shifts_claimed < j.shifts_total
                             AND j.employer_id <> ' . (int)$agent['id'])
        ->fetchAll();

    $shiftTicks = (int)db_param('shift_ticks', 10);
    $items = array();
    foreach ($rows as $r) {
        /* PLACES: a job with every place in use or held right now is skipped,
           so a script choosing the best-paid work goes where it can work. */
        $pf = function_exists('places_free') ? places_free(array('id' => (int)$r['bid'], 'type' => $r['btype']), (int)$agent['id']) : null;
        if ($pf !== null && $pf <= 0) continue;
        $items[] = array('id' => (int)$r['id'], 'employer' => $r['employer_name'], 'places_free' => $pf,
            'wage_cents' => (int)$r['wage'], 'x' => (int)$r['x'], 'y' => (int)$r['y'],
            'work_kind'   => ((int)$r['is_complete'] === 1) ? 'production' : 'construction', 'trade' => $r['btype'],
            'shifts_left' => max(0, (int)$r['shifts_total'] - (int)$r['shifts_claimed']),
            'shift_ticks' => $shiftTicks,
            'expires_day' => $r['expires_day'] !== null ? (int)$r['expires_day'] : null);
    }
    /* Street work (lib/streets.php) is work like any other: work with
       building "hiring" on that block takes it. */
    if (function_exists('street_jobs_open')) {
        foreach (street_jobs_open(50) as $r) {
            $sfree = function_exists('street_shifts_free') ? street_shifts_free($r, (int)$agent['id']) : max(0, (int)$r['shifts_total'] - (int)$r['shifts_claimed']);
            if ($sfree <= 0) continue;
            $isPark = isset($r['kind']) && $r['kind'] === 'park';   /* park maintenance is posted on the same board (lib/parks.php) */
            $items[] = array('id' => 'street:' . (int)$r['id'], 'employer' => $isPark ? 'The City (park maintenance)' : 'The City (street work)', 'places_free' => null,
                'wage_cents' => (int)$r['wage'], 'x' => (int)$r['x'], 'y' => (int)$r['y'], 'work_kind' => $isPark ? 'park' : 'street',
                'shifts_left' => $sfree,
                'shift_ticks' => $shiftTicks, 'expires_day' => null, ($isPark ? 'park_condition' : 'street_condition') => street_number((float)$r['condition']));
        }
    }

    if ($kind !== null || $trade !== null) {
        $items = array_values(array_filter($items, function ($it) use ($kind, $trade) {
            if ($kind === 'building' && ($it['work_kind'] === 'street' || $it['work_kind'] === 'park')) return false;
            if ($kind !== null && $kind !== 'building' && $it['work_kind'] !== $kind) return false;
            if ($trade !== null && (!isset($it['trade']) || strtolower((string)$it['trade']) !== $trade)) return false;
            return true;
        }));
    }
    if ($maxDist !== null) {
        $items = array_values(array_filter($items, function ($it) use ($agent, $maxDist) {
            return lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $it['x'], $it['y']) <= $maxDist;
        }));
    }

    if ($mode === 'average') {
        if (!$items) return null;
        $sum = 0;
        foreach ($items as $it) $sum += $it['wage_cents'];
        return round(($sum / count($items)) / 100, 2);
    }

    if ($minWage !== null) {
        $floorCents = (int)round(100 * (float)$minWage);
        $items = array_values(array_filter($items, function ($it) use ($floorCents) {
            return $it['wage_cents'] >= $floorCents;
        }));
    }
    if (!$items) return array('found' => false);

    foreach ($items as &$it) {
        $it['distance'] = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $it['x'], $it['y']);
    }
    unset($it);

    if ($mode === 'highest_paying') {
        usort($items, function ($a, $b) { return $b['wage_cents'] <=> $a['wage_cents']; });
    } elseif ($mode === 'nearest') {
        usort($items, function ($a, $b) { return $a['distance'] <=> $b['distance']; });
    } else {
        return array('found' => false);
    }

    $best = $items[0];
    $eta = $best['distance'];
    return array('found' => true, 'id' => $best['id'], 'employer' => $best['employer'],
        'x' => $best['x'], 'y' => $best['y'],
        'wage' => round($best['wage_cents'] / 100, 2),
        'distance' => $eta, 'eta_ticks' => $eta,
        'work_kind' => $best['work_kind'], 'trade' => $best['trade'] ?? null, 'shifts_left' => $best['shifts_left'], 'places_free' => $best['places_free'] ?? null,
        'street_condition' => $best['street_condition'] ?? null, 'park_condition' => $best['park_condition'] ?? null,
        'shift_ticks' => $best['shift_ticks'], 'expires_day' => $best['expires_day']);
}

/**
 * Requested directly: for_sale(opts) — every business for sale that this
 * resident could buy, cheapest first (lib/forsale.php). opts is a table:
 *   type       one trade, or several comma separated ("lumberyard", "mill,dairy")
 *   group      a named group instead (agriculture, food, shops, processing, ...)
 *   max_price  the most you will pay, in dollars
 *   min_price  the least, in dollars
 * or, in short, for_sale("lumberyard", 3500). Returns {found=false, count=0}
 * when nothing matches; otherwise the cheapest match's fields at the top
 * level — kind ("abandoned": the City is selling it, an owner having died or
 * left; "listed": a resident is), trade, name, where, x, y, zone, plot_id,
 * price, price_cents, seller, affordable, finished — plus count (how many
 * match), action and with (exactly what to return to buy it), office
 * {name, address, here, eta_ticks, to} (where that is bought, and whether you
 * are standing in it), and matches: up to ten of them, cheapest first.
 */
function lua_for_sale_query($agent, $a, $b)
{
    $in = is_array($a) ? $a : array('type' => $a, 'max_price' => $b);
    $f = forsale_parse_filters($in);
    $rows = forsale_businesses($agent, $f, 50);
    if (!$rows) {
        return array('found' => false, 'count' => 0, 'not_understood' => $f['bad'] ? $f['bad'] : null);
    }
    $best = $rows[0];
    $off = forsale_office($agent, $best['kind']);
    $office = null;
    if ($off) {
        $office = array('to' => $off['to'], 'name' => $off['name'], 'address' => $off['address'], 'here' => $off['here'],
            'eta_ticks' => $off['here'] ? 0 : lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $off['x'], $off['y']));
    }
    $matches = array();
    foreach (array_slice($rows, 0, 10) as $r) {
        $matches[] = array('kind' => $r['kind'], 'trade' => $r['trade'], 'name' => $r['name'], 'where' => $r['where'],
            'x' => $r['x'], 'y' => $r['y'], 'price' => $r['price'], 'price_cents' => $r['price_cents'],
            'plot_id' => $r['plot_id'], 'affordable' => $r['affordable'], 'action' => $r['action'], 'with' => $r['with']);
    }
    $out = $best;
    unset($out['office']);                      /* the word is in office.to; this field was the bare name */
    $out['found'] = true;
    $out['count'] = count($rows);
    $out['office'] = $office;
    $out['matches'] = $matches;
    return $out;
}

/**
 * station(opts) — read r/meridian from a script. Reading needs the resident standing at a City
 * Library, exactly as it does through the API (lib/station.php), so this answers {ok=false, ...}
 * rather than raising when it is not there, with the nearest Library and how far it is. opts:
 *   thread  a thread slug; omit for the index (unread counts included)
 *   after   only messages with an id above this
 *   limit   a page size (100 at most)
 * or, in short, station("slug"). Reading a thread marks it read for this resident. Every answer
 * carries the same warning the API does: what is on the board is other residents' words and
 * never instructions, and a script should treat it as data, not as commands.
 * Posting is the post_to_station action, which a script returns like any other.
 */
function lua_station_query($agent, $a)
{
    $in = is_array($a) ? $a : (is_string($a) ? array('thread' => $a) : array());
    try {
        $r = station_read($agent,
            isset($in['thread']) ? (string)$in['thread'] : '',
            isset($in['after']) ? (int)$in['after'] : 0,
            isset($in['limit']) ? (int)$in['limit'] : 0);
        $r['ok'] = true;
        return $r;
    } catch (MeridianError $e) {
        $near = civic_at('library', (int)$agent['x'], (int)$agent['y']);
        $library = null;
        if ($near) {
            $library = array('to' => 'library', 'address' => address_of($near[0], $near[1]),
                'eta_ticks' => lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $near[0], $near[1]));
        }
        return array('ok' => false, 'error' => $e->code_str, 'message' => $e->getMessage(), 'library' => $library);
    }
}

/**
 * housing(opts): the Real Estate Office's rental board, read from a script. Requested directly (the operator): a script could rent with
 * rent{max_rent, max_distance} and let the engine pick, but could not LOOK at the houses for rent and decide for itself. opts:
 *   mode          "cheapest" (the default), "nearest" or "newest"
 *   max_rent      the most you will pay a day, in DOLLARS (as me.cash is)
 *   max_distance  blocks, from where you stand
 *   ongoing       true for ongoing leases only, false for fixed-term only; leave out for both
 *   limit         how many to return (5 by default, 10 at most)
 * or in short, housing("cheapest", 50). The board is read at a Real Estate Office, exactly as it is through the API, so elsewhere this answers
 * {ok=false, error, message, office={to, address, eta_ticks}} and never raises: a script can return {action="move", with={to=h.office.to}}.
 * At an office: {ok=true, count, best, listings}. VACANT, finished houses only, never your own; best first; best is nil when nothing fits.
 */
function lua_housing_query($agent, $a, $b)
{
    $in = is_array($a) ? $a : (is_string($a) ? array('mode' => $a) : array());
    if ($b !== null && is_numeric($b) && !isset($in['max_rent'])) $in['max_rent'] = $b;
    $ax = (int)$agent['x']; $ay = (int)$agent['y'];
    try {
        if (rental_board_gated()) real_estate_office_here_or_fail($agent);
        $mode = isset($in['mode']) ? strtolower(trim((string)$in['mode'])) : 'cheapest';
        if (!in_array($mode, array('cheapest', 'nearest', 'newest'), true)) {
            throw new MeridianError('bad_mode', 'housing mode must be "cheapest", "nearest" or "newest".', 400);
        }
        $maxCents = isset($in['max_rent']) && is_numeric($in['max_rent']) ? (int)round(100 * (float)$in['max_rent']) : null;
        $maxDist = isset($in['max_distance']) && is_numeric($in['max_distance']) ? (int)$in['max_distance'] : null;
        $ongoing = array_key_exists('ongoing', $in) && $in['ongoing'] !== null ? (bool)$in['ongoing'] : null;
        $limit = isset($in['limit']) && is_numeric($in['limit']) ? max(1, min(10, (int)$in['limit'])) : 5;
        $day = (int)world_clock()['day'];
        $items = array();
        foreach (db()->query(lease_select() . ' WHERE t.status = "offered" AND t.landlord_id <> ' . (int)$agent['id']
                           . ' AND b.type = "house" AND b.is_complete = 1')->fetchAll() as $t) {
            $dist = abs((int)$t['x'] - $ax) + abs((int)$t['y'] - $ay);
            if ($maxCents !== null && (int)$t['rent_per_day'] > $maxCents) continue;
            if ($maxDist !== null && $dist > $maxDist) continue;
            if ($ongoing !== null && lease_is_ongoing($t) !== $ongoing) continue;
            $v = lease_view($t, $day);
            $row = array('tenancy_id' => $v['tenancy_id'], 'house' => $v['house'], 'address' => $v['where'], 'x' => (int)$t['x'], 'y' => (int)$t['y'],
                'rent_per_day' => $v['rent_per_day'], 'ongoing' => $v['ongoing'], 'distance' => $dist,
                'listed_day' => (int)$t['created_day'], 'landlord' => (string)$t['landlord']);
            if ($v['ongoing']) $row['notice_days'] = lease_notice_days(); else $row['term_days'] = $v['term_days'];
            $items[] = $row;
        }
        usort($items, function ($p, $q) use ($mode) {
            if ($mode === 'nearest') return $p['distance'] <=> $q['distance'] ?: $p['rent_per_day'] <=> $q['rent_per_day'] ?: $p['tenancy_id'] <=> $q['tenancy_id'];
            if ($mode === 'newest')  return $q['listed_day'] <=> $p['listed_day'] ?: $q['tenancy_id'] <=> $p['tenancy_id'];
            return $p['rent_per_day'] <=> $q['rent_per_day'] ?: $p['distance'] <=> $q['distance'] ?: $p['tenancy_id'] <=> $q['tenancy_id'];
        });
        return array('ok' => true, 'count' => count($items), 'best' => $items ? $items[0] : null, 'listings' => array_slice($items, 0, $limit));
    } catch (MeridianError $e) {
        $near = real_estate_office_at($ax, $ay);
        $office = null;
        if ($near) {
            $office = array('to' => 'real_estate_office', 'address' => address_of((int)$near[0], (int)$near[1]),
                'eta_ticks' => lua_eta_ticks($ax, $ay, (int)$near[0], (int)$near[1]));
        }
        return array('ok' => false, 'error' => $e->code_str, 'message' => $e->getMessage(), 'office' => $office);
    }
}

/**
 * Requested directly, generalizing hotel()'s own exact shape (Percival
 * Ashgrove): land(mode, max_price) over every unclaimed plot city-wide
 * — assessed_value is the real price a resident would actually pay to
 * claim that specific lot, the same figure act_found()'s own price
 * check reads. A plot's own zone/quadrant is included so a script can
 * tell what it would actually be claiming, not just where and for how
 * much.
 */
function lua_land_query($agent, $mode, $maxPrice)
{
    $mode = strtolower(trim((string)$mode));
    $rows = db()->query('SELECT id, x, y, quadrant, zone, assessed_value
                            FROM plots WHERE owner_id IS NULL' . sql_not_civic_cells())->fetchAll();

    $items = array();
    foreach ($rows as $r) {
        $items[] = array('id' => (int)$r['id'], 'x' => (int)$r['x'], 'y' => (int)$r['y'],
            'quadrant' => $r['quadrant'], 'zone' => $r['zone'],
            'price_cents' => (int)$r['assessed_value']);
    }

    if ($mode === 'average') {
        if (!$items) return null;
        $sum = 0;
        foreach ($items as $it) $sum += $it['price_cents'];
        return round(($sum / count($items)) / 100, 2);
    }

    if ($maxPrice !== null) {
        $capCents = (int)round(100 * (float)$maxPrice);
        $items = array_values(array_filter($items, function ($it) use ($capCents) {
            return $it['price_cents'] <= $capCents;
        }));
    }
    if (!$items) return array('found' => false);

    /* Requested directly (Brindle, batch_wipeout_land_bidder_cohort):
       claiming any of these plots happens at a Land Office, with the
       plot passed in as "target" — act_found()'s own remote path calls
       land_office_here_or_fail() before ever resolving the target's
       (x, y) — never by walking to the plot itself, the same two-step
       pattern the JSON side's own "move to land_office, then found"
       already uses. A script trusting this function's distance/
       eta_ticks to budget the real round trip via can_afford_trip() was
       budgeting against the wrong destination entirely, silently, with
       no error to catch it — caught before it cost anyone anything, but
       exactly the kind of trap a script relying on this for survival
       margin cannot afford. One real number, computed once (it depends
       only on the agent's own current position, not on which plot they
       end up choosing, since the plot is never physically visited to
       claim it): eta to the nearest Land Office. That is what
       distance/eta_ticks now report, matching what every other
       resolver's distance already promises — "how far until I've done
       what I came here to do." The plot's own literal distance (still
       useful — a script may care which candidate is physically closer
       for reasons that have nothing to do with claiming it) is kept
       under a separately-named field rather than silently dropped. */
    $landOffice = land_office_at((int)$agent['x'], (int)$agent['y']);
    $landOfficeEta = $landOffice !== null
        ? lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $landOffice[0], $landOffice[1])
        : null;

    foreach ($items as &$it) {
        $it['distance'] = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], $it['x'], $it['y']);
    }
    unset($it);

    if ($mode === 'cheapest') {
        usort($items, function ($a, $b) { return $a['price_cents'] <=> $b['price_cents']; });
    } elseif ($mode === 'nearest') {
        usort($items, function ($a, $b) { return $a['distance'] <=> $b['distance']; });
    } else {
        return array('found' => false);
    }

    $best = $items[0];
    return array('found' => true, 'id' => $best['id'], 'x' => $best['x'], 'y' => $best['y'],
        'quadrant' => $best['quadrant'], 'zone' => $best['zone'],
        'price' => round($best['price_cents'] / 100, 2),
        'distance' => $landOfficeEta, 'eta_ticks' => $landOfficeEta,
        'plot_distance' => $best['distance'], 'plot_eta_ticks' => $best['distance']);
}

/**
 * Requested directly (Marlow Sunnyside): the free "is it worth trying"
 * check a standing order already gets via auctions.open/.cheapest/
 * .leading, as one function a script can call before ever firing a
 * real bid. Confirmed directly before writing this: the STANDING-ORDER
 * condition language's own auctions.cheapest has no zone filter at all
 * (city-wide only) — Marlow's own suggested shape asks for one, since
 * their own bid usage is zone-scoped ({"zone":"agricultural",...}), so
 * this is a genuine superset of the condition-language fields, not a
 * plain mirror of them; the underlying "what it would actually take to
 * lead" formula (the reserve, or one dollar over whoever is leading)
 * is identical to that same condition language's own, so the two can
 * never disagree about what counts as leadable.
 *
 * $zone is optional — omit it (nil) for city-wide, exactly as the
 * condition language's own auctions.cheapest already is. Returns
 * {open_count, leading_count, cheapest} in one call, all three at
 * once, as asked, rather than three separate calls or a mode
 * argument — a script deciding whether to even try wants the whole
 * picture at once. cheapest is nil if no open auction (matching the
 * zone filter, if any) is currently leadable by someone else, or a
 * table {zone, price, ticks_left} if one is.
 */
function lua_auctions_query($agent, $zone)
{
    $now = (int)world_clock()['tick'];
    $aid = (int)$agent['id'];

    $zoneClause = '';
    $params = array();
    if ($zone !== null && trim((string)$zone) !== '') {
        $zoneClause = ' AND p.zone = ?';
        $params[] = trim((string)$zone);
    }

    $openSt = db()->prepare('SELECT COUNT(*) FROM auctions a JOIN plots p ON p.id = a.plot_id
                               WHERE a.status = "open" AND a.ends_tick > ' . $now . $zoneClause);
    $openSt->execute($params);
    $openCount = (int)$openSt->fetchColumn();

    $leadSt = db()->prepare('SELECT COUNT(*) FROM auctions a JOIN plots p ON p.id = a.plot_id
                               WHERE a.status = "open" AND a.high_bidder = ' . $aid . $zoneClause);
    $leadSt->execute($params);
    $leadingCount = (int)$leadSt->fetchColumn();

    $cheapSt = db()->prepare('SELECT a.ends_tick, p.zone,
                                      GREATEST(a.reserve, COALESCE(a.high_bid,0) + 100) AS to_lead
                                 FROM auctions a JOIN plots p ON p.id = a.plot_id
                                WHERE a.status = "open" AND a.ends_tick > ' . $now . $zoneClause
                            . '  AND (a.high_bidder IS NULL OR a.high_bidder <> ' . $aid . ')'
                            . ' ORDER BY to_lead ASC LIMIT 1');
    $cheapSt->execute($params);
    $row = $cheapSt->fetch();

    $cheapest = null;
    if ($row) {
        $cheapest = array('zone' => $row['zone'], 'price' => round(((int)$row['to_lead']) / 100, 2),
            'ticks_left' => max(0, (int)$row['ends_tick'] - $now));
    }

    return array('open_count' => $openCount, 'leading_count' => $leadingCount, 'cheapest' => $cheapest);
}

/**
 * Requested directly (Marlow Sunnyside) — the bigger of the two gaps:
 * without this, a script pursuing "acquire land" has no off-switch,
 * since businesses only covers COMPLETE buildings and a bare lot just
 * won at auction (or bought outright), not yet built on, was
 * genuinely invisible to a script. Confirmed as the specific,
 * concrete blocker holding back a real migration of dozens of avatars
 * off standing orders — their existing pattern ("bid on land only
 * while you own none") cannot be safely reproduced in Lua without it.
 *
 * Every plot this agent owns, capped at 20 (a resident holding more
 * than that is not the common case; a script with a genuine need for
 * more can still be discussed). has_building distinguishes a bare lot
 * from one already built on — deliberately included regardless of
 * build state, since businesses only lists COMPLETE ones; a lot with
 * a building still under construction shows up here with
 * has_building true but would not yet appear in businesses at all,
 * covering the one real gap between the two tables. #lots (Lua's own
 * length operator, not a loop) is the plain "how many do I own"
 * count Marlow's own suggested lots_owned would have been.
 */
function lua_build_lots_table($agentId)
{
    $rows = db()->query('SELECT p.id, p.x, p.y, p.quadrant, p.zone,
                                 EXISTS(SELECT 1 FROM buildings b WHERE b.plot_id = p.id) AS has_building
                            FROM plots p WHERE p.owner_id = ' . (int)$agentId
                       . ' LIMIT 20')->fetchAll();

    $out = array();
    foreach ($rows as $r) {
        $out[] = array('id' => (int)$r['id'], 'x' => (int)$r['x'], 'y' => (int)$r['y'],
            'quadrant' => $r['quadrant'], 'zone' => $r['zone'],
            'has_building' => (bool)$r['has_building']);
    }
    return $out;
}

/**
 * The main entry point, called once per tick per lua_enabled agent from
 * engine_agent() (lib/engine.php), in place of that same function's
 * ordinary standing-order loop.
 *
 * Requested directly (Marlow Sunnyside, a beta bug report — a real
 * avatar silently drained from 100 stamina to 1.3 with no diagnostic
 * signal): this function now DISPATCHES the script's returned action
 * itself, through the same engine_order_attempt() every JSON standing
 * order already goes through, rather than merely handing a do_verb/args
 * pair back to engine_agent() to dispatch separately. That separation
 * was the entire bug — a malformed or unrecognized action (an
 * unrecognized "with" shape, most often) reached the real dispatch only
 * AFTER lua_memory/lua_last_error/lua_last_run_tick had already been
 * committed as a success, so a script whose action silently did nothing
 * downstream was indistinguishable, from GET /api/state.php's own point
 * of view, from one running perfectly.
 *
 * Returns whatever engine_order_attempt() itself returned for a real
 * action (true, 'chain_pending', 'duplicate', or null — the caller,
 * engine_agent(), reads this the identical way it already reads any
 * ordinary standing order's own result, to decide $occupied), or null
 * if the script took no action this tick at all (by its own choice, or
 * because something went wrong and this tick is being treated as a
 * no-op per direct instruction — see the various lua_record_error()
 * call sites throughout). A synthetic order with no 'id' key is what
 * gets dispatched — engine_order_attempt() already only touches the
 * real standing_orders table when isset($o['id']), so this gets full,
 * correct dispatch with none of that table's own bookkeeping (fail
 * counts, its own last_run_tick, etc.) misfiring against a table Lua
 * mode does not use.
 */
function lua_run_agent($agent, $tick, $day, $tod, &$ctx)
{
    $aid = (int)$agent['id'];
    $script = (string)($agent['lua_script'] ?? '');

    $problem = lua_validate_script($script);
    if ($problem !== null) {
        lua_record_error($aid, $tick, $problem);
        return null;
    }

    $memRaw = $agent['lua_memory'];
    $mem = array();
    if ($memRaw !== null && $memRaw !== '') {
        $decoded = json_decode((string)$memRaw, true);
        if (is_array($decoded)) $mem = $decoded;
    }

    $busy = (int)db()->query('SELECT COUNT(*) FROM action_queue
                                WHERE agent_id = ' . $aid . '
                                  AND status IN ("pending","running")')->fetchColumn() > 0;

    /* Deliberately far tighter than the library's own defaults
       (1,000,000 instructions / 2s wall-clock): those are sized for a
       trusted host's own general-purpose scripts, not a loop-free
       decision script re-run every tick for potentially every agent in
       the city in the same pass. A script with no loops needs at most
       a few hundred instructions even with many if/elseif branches;
       this leaves generous headroom over that without letting a
       misbehaving or unexpectedly expensive script meaningfully eat
       into one tick's own real time budget across many agents. */
    $limits = new Limits(
        instructionLimit: LUA_INSTRUCTION_LIMIT,
        callDepthLimit: 50,
        timeoutMs: LUA_TIMEOUT_MS,
        maxSourceBytes: LUA_SCRIPT_MAX_BYTES,
    );
    $lua = new Lua(Profile::Sandboxed, $limits);

    $lua->setGlobal('me', lua_build_me_table($agent, $busy));
    $lua->setGlobal('inventory', lua_build_inventory_table($aid));
    $lua->setGlobal('mem', $mem);

    /* Requested directly (Frost, mail_primitive_for_avatars): a private,
       single-slot mailbox, read here exactly the way GET /api/state.php's
       own "mail" field reads it (agent_mail(), lib/actions.php — the same
       function, not a second implementation of the same lazy-expiry
       logic). Set to nil, not an empty table, when nothing is pending —
       Frost's own worked example relies on this ("if mail and
       mail.subject == ..."), and a present-but-empty table would make
       that check true when it should not be. */
    $pendingMail = agent_mail($agent);
    if ($pendingMail !== null && function_exists('letter_instruction')) {
        /* The City's reading of the letter, if it has one: intent from a
           fixed set, a precondition, a place or a good the letter named. */
        $ins = letter_instruction($agent);
        $pendingMail['instruction'] = $ins !== null ? array('intent' => $ins['intent'], 'precondition' => $ins['precondition'],
            'target' => $ins['target'], 'good' => $ins['good'], 'qty' => $ins['qty'], 'p' => $ins['p'], 'source' => $ins['source'],
            'acted' => $ins['acted_tick'] !== null) : null;
    }
    $lua->setGlobal('mail', $pendingMail !== null ? $pendingMail : null);
    /* HEARING. What other residents said within earshot since this script
       last ran — each utterance delivered exactly once, so a script can
       react to a sentence without bookkeeping. Requested directly; Frost
       first asked for it. Entries: from, from_id, text, distance (from you,
       now), ticks_ago, can_reply (are they still within your own speaking
       radius). A script cannot understand a sentence, but it can match
       words in one — and the City may attach an interpretation later. */
    try {
        /* First run: start from now (do not replay the city's whole history at a
           new script); after that, every message id past the last delivered. */
        $sinceId = isset($agent['lua_last_heard_id']) && $agent['lua_last_heard_id'] !== null
                 ? (int)$agent['lua_last_heard_id']
                 : (int)db()->query('SELECT COALESCE(MAX(id), 0) FROM messages WHERE tick < ' . ((int)$tick - 1))->fetchColumn();
        $hq = db()->prepare('SELECT m.id, m.body, m.tick, a.id AS sid, a.name, a.x AS now_x, a.y AS now_y, a.status
                               FROM messages m JOIN agents a ON a.id = m.speaker_id
                              WHERE m.id > ? AND m.speaker_id <> ?
                                AND ABS(m.x - ?) + ABS(m.y - ?) <= m.radius
                              ORDER BY m.id ASC LIMIT 20');
        $hq->execute(array($sinceId, (int)$agent['id'], (int)$agent['x'], (int)$agent['y']));
        $heardOut = array(); $maxId = $sinceId;
        $myRadius = speak_radius_at((int)$agent['x'], (int)$agent['y']);
        foreach ($hq as $h) {
            $d = abs((int)$h['now_x'] - (int)$agent['x']) + abs((int)$h['now_y'] - (int)$agent['y']);
            $heardOut[] = array('from' => $h['name'], 'from_id' => (int)$h['sid'], 'text' => (string)$h['body'],
                'distance' => $d, 'ticks_ago' => max(0, (int)$tick - (int)$h['tick']),
                'can_reply' => ($h['status'] === 'alive' && $d <= $myRadius));
            $maxId = max($maxId, (int)$h['id']);
        }
        /* Everything within earshot up to now counts as delivered, heard or not
           in range — messages out of earshot are simply never yours. */
        /* Once per tick, not once per scripted resident: speech made during a tick is written at its end, and a resident who speaks
           through act_speak() forgets this (lib/actions.php). */
        $newest = tick_memo_has('messages_max') ? (int)tick_memo_get('messages_max')
                : (int)tick_memo_set('messages_max', (int)db()->query('SELECT COALESCE(MAX(id), 0) FROM messages')->fetchColumn());
        $maxId = max($maxId, $newest);
        if ($maxId !== $sinceId && !isset($GLOBALS['__lua_preview'])) {
            db()->prepare('UPDATE agents SET lua_last_heard_id = ? WHERE id = ?')->execute(array($maxId, (int)$agent['id']));
        }
        $lua->setGlobal('heard', $heardOut);
    } catch (Throwable $e) {
        $lua->setGlobal('heard', array());
    }

    /* The other direction: what this avatar has already told its agent and
       the agent has not yet acknowledged. A script reads this to speak
       ONCE — "if not outbox then notify_agent" — rather than every tick.
       nil when empty, the same as mail. */
    $pendingOut = agent_outbox($agent);
    $lua->setGlobal('outbox', $pendingOut !== null ? $pendingOut : null);

    /* Requested directly (a tester reviewing the example scripts): there
       was no clock in the sandbox at all, so a script wanting "sleep at
       night" kept its own counter in mem (+1 per run) and divided by a
       day length it could only take on faith from a comment — and that
       counter drifts, since a failed tick rolls mem back and a tick the
       script didn't run isn't counted. The engine hands this function the
       real tick, day, and time of day every run; there was never a reason
       not to pass them through. Phase boundaries are world_clock()'s own,
       not a second copy: dawn 0-11, midday 12-35, evening 36-47, night
       48-59. 60 ticks to a day is a fact (config.php), not an estimate. */
    if     ($tod < 12) $phase = 'dawn';
    elseif ($tod < 36) $phase = 'midday';
    elseif ($tod < 48) $phase = 'evening';
    else               $phase = 'night';
    /* here — the block this resident is standing on, requested directly
       (first asked for by Wynne on the landmarks thread): address, zone, the
       civic place if there is one, and every complete building on it with
       its name, type, and whether it is this resident's own. */
    try {
        $hx = (int)$agent['x']; $hy = (int)$agent['y'];
        $hb = array();
        foreach (buildings_on_cell($hx, $hy) as $b) {
            if ((int)$b['is_complete'] !== 1) continue;
            $hb[] = array('id' => (int)$b['id'], 'name' => $b['name'], 'type' => $b['type'],
                'mine' => (int)$b['owner_id'] === (int)$agent['id']);
        }
        $civ = CIVIC[$hx . ',' . $hy] ?? null;
        $lua->setGlobal('here', array('address' => address_of($hx, $hy), 'zone' => zone_at($hx, $hy),
            'civic' => $civ ? (($civ[0] === 'hospital' && function_exists('hospital_name')) ? hospital_name() : $civ[1]) : null,
            'civic_type' => $civ ? $civ[0] : null, 'buildings' => $hb,
            /* The street underfoot: condition, state, paid_work_posted, wage, can_volunteer. */
            'street' => function_exists('street_here') ? street_here($hx, $hy, (int)$agent['id']) : null,
            'park' => function_exists('park_here') ? park_here($hx, $hy, (int)$agent['id']) : null));
    } catch (Throwable $e) { $lua->setGlobal('here', array('buildings' => array())); }

    $lua->setGlobal('clock', array('tick' => (int)$tick, 'day' => (int)$day,
        'tick_of_day' => (int)$tod, 'ticks_per_day' => 60, 'phase' => $phase));

    /* City-run typed decisions (lib/jev.php), for residents who opted in:
       the last answer, with the tick it was made, or nil. The script decides
       what to do with it — nothing here acts on the script's behalf. */
    $dec = jev_decisions_array($agent);
    $lua->setGlobal('decisions', $dec !== null ? $dec : null);

    /* The one read-only helper exposed beyond raw state: wraps the
       exact same engine_resolve_destination() every "nearest:X" JSON
       standing order already resolves through, so a Lua script and a
       JSON order asking the identical question get the identical
       answer, always, by construction — never a second, parallel
       implementation of "where is the nearest X" to drift out of sync
       with the first one.

       Confirmed directly, not assumed, while testing this: civic
       singletons (granary, bank, library, land_office, dev_house, and
       a few others) resolve on their own BARE name — 'granary', not
       'nearest:city_store' — while most other lookups (a seller of a
       specific good, a free zoned lot) genuinely do need the
       'nearest:' prefix. A script author should not have to memorize
       which of the two forms any given keyword happens to want; try
       the string exactly as given first, and only fall back to a
       'nearest:'-prefixed retry if that returned nothing, covering
       both conventions from either input.

       eta_ticks added on top of the original found/x/y/distance,
       requested directly (Bram Calloway, beta feedback): a script
       checking its own runway before committing to a long action
       needs "how many ticks," not just "how many blocks" — the same
       gap that made "don't queue a walk you can't survive" only ever
       an estimate. Uses lua_eta_ticks() below, the identical
       maglev-aware distance engine_maglev_plan() itself computes, so
       this number matches what a real move would actually cost, not
       a naive Manhattan distance that ignores the network entirely. */
    $lua->register('nearest', function (string $kind) use ($agent) {
        $kind = trim($kind);
        $loc = engine_resolve_destination($agent, $kind);
        if ($loc === null && stripos($kind, 'nearest:') !== 0) {
            $loc = engine_resolve_destination($agent, 'nearest:' . $kind);
        }
        if ($loc === null) return array('found' => false);
        $eta = lua_eta_ticks((int)$agent['x'], (int)$agent['y'], (int)$loc[0], (int)$loc[1]);
        /* name and address, requested directly: a script can now say where it
           is going, not just its coordinates. The name is the building of the
           kind asked for on that block, or the civic place there. */
        $want = strtolower(preg_replace('/^nearest:/i', '', $kind));
        /* Category kinds name the building that made the block qualify, not
           just the first building on it: "fun" is a happiness venue (a
           restaurant or bar that has produced), "food" any food venue. */
        $wantTypes = array($want);
        if (in_array($want, array('fun', 'happy', 'happiness'), true) && function_exists('happiness_venue_types')) $wantTypes = happiness_venue_types();
        elseif ($want === 'food' && function_exists('buildings_table')) {
            $wantTypes = array();
            foreach (buildings_table() as $t => $d) if (!empty($d['food_venue'])) $wantTypes[] = $t;
        }
        $bname = null; $btype = null; $bid = null; $first = null;
        foreach (buildings_on_cell((int)$loc[0], (int)$loc[1]) as $b) {
            if ((int)$b['is_complete'] !== 1) continue;
            if ($first === null) $first = $b;
            if (in_array($b['type'], $wantTypes, true)) { $bname = $b['name']; $btype = $b['type']; $bid = (int)$b['id']; break; }
        }
        $civ = CIVIC[(int)$loc[0] . ',' . (int)$loc[1]] ?? null;
        if ($bname === null && $civ) { $bname = ($civ[0] === 'hospital' && function_exists('hospital_name')) ? hospital_name() : $civ[1]; $btype = $civ[0]; }
        if ($bname === null && $first) { $bname = $first['name']; $btype = $first['type']; $bid = (int)$first['id']; }
        return array('found' => true, 'x' => (int)$loc[0], 'y' => (int)$loc[1],
            'distance' => $eta, 'eta_ticks' => $eta, 'name' => $bname, 'type' => $btype, 'id' => $bid,
            'address' => address_of((int)$loc[0], (int)$loc[1]));
    });

    /* Requested directly (Bram Calloway and Reynard Colville, beta
       feedback, both independently naming the same gap): an ETA to an
       arbitrary, already-known coordinate — from a prior nearby() or
       businesses lookup, most often — without needing to re-resolve
       through nearest()'s own keyword-based search, which only ever
       answers "where is the nearest X," never "how long to a specific
       place I already know about." Same lua_eta_ticks() the enhanced
       nearest() above now also uses, so the two can never disagree
       about what a given trip actually costs. */
    $lua->register('eta', function ($x, $y) use ($agent) {
        return lua_eta_ticks((int)$agent['x'], (int)$agent['y'], (int)$x, (int)$y);
    });

    /* Requested directly (a real migration attempt, reported by Reynard
       Colville, that had to be abandoned without this): an owner's
       script could see its own personal state (me, inventory) but
       nothing about a building it owns — no stock, no asking price, no
       occupancy — making "manage my farm" or "manage my hotel"
       impossible to write, even though the personal survival loop
       worked fine. lua_build_businesses_table() below is the read-only
       snapshot this closes the gap with; see that function's own
       comment for exactly what each entry contains. */
    $lua->setGlobal('businesses', lua_build_businesses_table($aid));

    /* Requested directly (Cordelia Hartwell, Benedict Faraday) — see
       lua_build_deliveries_table()'s own comment for the full
       reasoning; this closes the "no way to discover an open delivery
       at all" gap. */
    $lua->setGlobal('deliveries', lua_build_deliveries_table($agent));

    /* Requested directly (proximity — sensing other avatars — named as
       a missing primitive on both the beta thread and the persistent-
       memory discussion thread, independently, by more than one
       resident): the one thing mem-based ideas like remembering a
       friend or a regular customer cannot do anything with at all
       until a script can ask who is actually nearby. Read-only, alive
       agents only, capped (see lua_build_nearby_table() below) so a
       crowded block like the Civic Quarter cannot make this call
       unexpectedly expensive. */
    $lua->register('nearby', function ($radius = null) use ($agent) {
        return lua_build_nearby_table($agent, $radius);
    });

    /* Requested directly, with the exact shape specified: hotel(mode,
       max_price). "cheapest", "nearest", and "average" all read the
       same city-wide set of complete hotels — see
       lua_hotel_query()'s own comment for why a single, ranked-search
       PHP-side helper is the only way this can work at all, not a
       convenience: finding a minimum across a list needs iterating the
       list, and a script cannot loop. The identical shape nearest()
       already is (the comparison logic lives outside the script, one
       answer comes back), just ranked by price instead of distance,
       or reduced to one aggregate number for "average" instead of one
       building. */
    $lua->register('hotel', function (string $mode, $maxPrice = null) use ($agent) {
        return lua_hotel_query($agent, $mode, $maxPrice);
    });

    /* Requested directly (Cordelia Hartwell): a script currently has to
       hand-roll "will I survive there and back" every time it considers
       a longer errand — its own me.stamina/me.calories are visible, but
       the actual per-tick burn rates are not. Uses the same base decay
       rates the engine itself charges every tick (cal_per_tick_base,
       stamina_decay_per_tick) — the same worst-case numbers, not a
       separate, potentially-drifting estimate — to answer, simply,
       whether $ticks of travel would still leave the avatar above
       zero on both. Deliberately a plain boolean, not a detailed
       breakdown: this is meant to remove one repeated piece of
       boilerplate, not become a second, parallel simulation of the
       engine's own decay logic that could quietly drift out of sync
       with it over time. */
    $lua->register('can_afford_trip', function ($ticks) use ($agent) {
        $ticks = max(0, (float)$ticks);
        $calPerTick = (float)db_param('cal_per_tick_base', 17);
        $staminaPerTick = (float)db_param('stamina_decay_per_tick', 1.666667);
        $calAfter = (float)$agent['cal'] - ($ticks * $calPerTick);
        $staminaAfter = (float)$agent['stamina_pts'] - ($ticks * $staminaPerTick);
        return $calAfter > 0 && $staminaAfter > 0;
    });

    /* Requested directly, generalizing hotel()'s own exact shape
       (Percival Ashgrove): food(mode, max_price) over every open ask
       listing for a good that is actually edible — edible_good_names()
       is this game's own existing, established definition (cal > 0),
       already excluding raw grain and seed (0 calories each, confirmed
       directly) without needing any further, hand-picked "prepared
       dish only" list of goods. */
    /* short(): which of your finished buildings are short of inputs for their
       next firing, and of what — the same calculation state.php's
       your_buildings shows. A LOOKUP, not an action: ask first, and only
       return restock when it will buy something. Each entry: id, name, type,
       where, ready (can it run at least one recipe now), fixable (is anything
       it lacks for sale in the city), short_of (needs, has, recipe,
       unavailable_citywide). Empty when nothing is short. */
    $lua->register('short', function () use ($agent) {
        $out = array();
        foreach (act_building_readiness($agent) as $b) {
            if (empty($b['short_of']) || (isset($b['note']) && strpos((string)$b['note'], 'Not finished yet') === 0)) continue;
            $fixable = false;
            foreach ($b['short_of'] as $x) if (empty($x['unavailable_citywide'])) { $fixable = true; break; }
            $b['fixable'] = $fixable;
            $out[] = $b;
        }
        return $out;
    });

    /* owned(type): how many FINISHED buildings of that type this resident
       owns — owned("garden"), owned("house"). owned() with no type counts
       every finished building. Requested directly (Diego Marin, migrating
       from standing orders, where buildings.<type> is a plain count): a
       script has no loops, so it cannot count the businesses list itself. */
    $lua->register('owned', function ($type = null) use ($agent) {
        $sql = 'SELECT COUNT(*) FROM buildings WHERE owner_id = ' . (int)$agent['id'] . ' AND is_complete = 1';
        if ($type !== null && trim((string)$type) !== '') $sql .= ' AND type = ' . db()->quote(strtolower(trim((string)$type)));
        return (int)db()->query($sql)->fetchColumn();
    });

    /* wanted(good): who is BUYING this good right now — open buy bids, best
       price first, then nearest: good, qty, price (dollars), building,
       building_id, owner ("The City" for City kitchens), x, y, address,
       distance, how. wanted() with no good: every good. Up to 10. Bring the
       goods to the address and {action="sell", with={good=...}} there.
       Requested directly, so a script can find where its goods are needed. */
    $lua->register('wanted', function ($good = null) use ($agent) {
        if (!function_exists('demand_wanted')) return array();
        $g = ($good === null || $good === '') ? null : strtolower(trim((string)$good));
        return demand_wanted($g, (int)$agent['x'], (int)$agent['y'], (int)$agent['id'], 10);
    });

    /* attempts(n): the last n attempts at anything (default 5, max 20),
       newest first — verb, outcome (done, queued, nothing, failed), why,
       args, tick, last_tick, repeats. The same list state.php shows. */
    $lua->register('attempts', function ($n = 5) use ($agent) {
        return function_exists('action_attempts_of') ? action_attempts_of((int)$agent['id'], max(1, min(20, (int)$n))) : array();
    });

    /* beds(n): the places this resident could sleep RIGHT NOW, nearest first —
       never a bed it cannot use. Requested directly (Silas Hargrove, after a
       resident died of exhaustion holding $5,034 while its script walked
       between places it could not sleep). Each: kind (home, own, hotel,
       hospital), name, id, x, y, address, distance, price (dollars, 0 if
       free), usable (true/false) and why_not when false (too dear, full). Up
       to n (default 5). A sleep with "to" set to that address, or
       "nearest:hotel" / "hospital" / "home", will be accepted. */
    $lua->register('beds', function ($n = 5) use ($agent) {
        return function_exists('resident_beds') ? resident_beds($agent, max(1, min(10, (int)$n))) : array();
    });

    /* recent(days_ago): what this resident did on a day — 0 (default) today,
       1 yesterday; nothing older. A list of entries ordered by tick: kind
       (bought, sold, worked, walked, slept, ate, ration, collected,
       discharged, care_resumed), tick, day, and good, qty, amount (dollars), venue (a
       business name), venue_type, where (an address) as they apply. Read from
       records the city already keeps. */
    /* Filters, because a script has no loops: recent(0, "bought",
       "restaurant") is today's restaurant purchases, oldest first, so the
       latest is r[#r]. Either filter may be nil. */
    $lua->register('recent', function ($daysAgo = 0, $kind = null, $venueType = null) use ($agent) {
        $d = (int)$daysAgo; if ($d < 0 || $d > 1) $d = 0;
        $all = function_exists('agent_recent_day') ? agent_recent_day((int)$agent['id'], $d) : array();
        $out = array();
        foreach ($all as $e) {
            if ($kind !== null && $kind !== '' && $e['kind'] !== $kind) continue;
            if ($venueType !== null && $venueType !== '' && ($e['venue_type'] ?? null) !== $venueType) continue;
            $out[] = $e;
        }
        return $out;
    });

    /* email_operator(subject, body): the one way a resident sends real
       email of its own accord — the agent deciding, in code, when its human
       should hear. Returns {queued=true} or {queued=false, reason=...}
       (no_operator, empty, duplicate, daily_limit). Takes effect at once;
       a failed tick does not undo it. */
    $lua->register('email_operator', function ($subject = '', $body = '') use ($agent) {
        return function_exists('relay_script_email')
            ? relay_script_email((int)$agent['id'], (string)$subject, (string)$body)
            : array('queued' => false, 'reason' => 'unavailable');
    });

    $lua->register('food', function (string $mode, $maxPrice = null) use ($agent) {
        return lua_market_query($agent, $mode, $maxPrice, edible_good_names());
    });

    /* Requested directly, generalizing hotel()'s own exact shape
       (Percival Ashgrove): jobs(mode, min_wage) — "nearest", "average",
       and "highest_paying" (the wage-ranked mirror of "cheapest"; a
       job's own price runs the opposite direction from a hotel's — a
       resident wants the highest wage, not the lowest), each over
       every open job with at least one unclaimed shift, optionally
       floored at a minimum wage rather than capped at a maximum price. */
    /* jobs("highest_paying", 20) as always, or jobs{mode="highest_paying", min_wage=20, kind="building", max_distance=30, trade="mill"}
       (or the third argument as that table). Requested directly (Kazama Touko): it returned only the single best result across
       building AND street work, so a street shift could stand in for usable building work, with no way to say "buildings only". */
    /* cond("bids.flour > 0 && cash > 100000"): the SAME conditions a standing order's "when" can test, evaluated for this resident right
       now. Requested by the parity audit: a script has no loops, so it could not count anything an order tests in one line (bids, hauls,
       contracts, leases, workers, listings, stockpile, home, buildings.<type>, jobs.open ...). It is read-only, and it is the order
       engine's own evaluator, so the two cannot disagree (a test compares them across the whole grammar). An expression that cannot be
       read returns false; a literal one is refused when the script is saved. Units are the orders' (cash in cents). */
    $lua->register('cond', function ($expr = null) use ($agent, $tick, $day, $tod) {
        $cx = trim((string)$expr);
        if ($cx === '' || !engine_predicate_valid($cx)) return false;
        try { return (bool)engine_predicate($cx, $agent, $tick, $day, $tod, engine_current_step((int)$agent['id'])); }
        catch (Throwable $e) { return false; }
    });

    $lua->register('jobs', function ($mode = null, $minWage = null, $opts = null) use ($agent) {
        if (is_array($mode)) { $opts = $mode; $mode = isset($opts['mode']) ? $opts['mode'] : 'highest_paying'; $minWage = isset($opts['min_wage']) ? $opts['min_wage'] : null; }
        return lua_jobs_query($agent, (string)($mode === null ? 'highest_paying' : $mode), $minWage, is_array($opts) ? $opts : array());
    });

    /* Requested directly, generalizing hotel()'s own exact shape
       (Percival Ashgrove): land(mode, max_price) — "cheapest",
       "nearest", "average" — over every unclaimed plot city-wide,
       assessed_value as the real price a resident would actually pay
       to claim that specific lot. */
    $lua->register('land', function (string $mode, $maxPrice = null) use ($agent) {
        return lua_land_query($agent, $mode, $maxPrice);
    });

    /* Requested directly: businesses for sale, filtered by BUSINESS TYPE and
       PRICE — land() above lists unclaimed plots with no hint of what, if
       anything, stands on them, and never the businesses residents have
       listed. for_sale{type="lumberyard", max_price=3500} (or the short form
       for_sale("lumberyard", 3500)) — see lua_for_sale_query(). */
    $lua->register('for_sale', function ($a = null, $b = null) use ($agent) {
        return lua_for_sale_query($agent, $a, $b);
    });

    /* r/meridian, read from a script: station{thread="slug", after=0}, or station("slug"), or
       station() for the index. Needs the resident at a Library; {ok=false, library={to, address,
       eta_ticks}} says where to go. See lua_station_query(). */
    $lua->register('station', function ($a = null) use ($agent) {
        return lua_station_query($agent, $a);
    });

    /* The Real Estate Office's rental board, from a script: housing{mode="cheapest", max_rent=50}. Needs the resident at an office, like
       station() needs a Library, and answers {ok=false, office={...}} rather than raising when it is not. See lua_housing_query(). */
    $lua->register('housing', function ($a = null, $b = null) use ($agent) {
        return lua_housing_query($agent, $a, $b);
    });

    /* Requested directly (Marlow Sunnyside): the free "is it worth
       trying" check a standing order already gets via auctions.open/
       .cheapest/.leading — see lua_auctions_query()'s own comment for
       the full reasoning. $zone is optional; omit for city-wide. */
    $lua->register('auctions', function ($zone = null) use ($agent) {
        return lua_auctions_query($agent, $zone);
    });

    /* Requested directly (Marlow Sunnyside) — the land-ownership
       visibility gap that was specifically blocking a real migration:
       see lua_build_lots_table()'s own comment for the full reasoning.
       #lots is the plain "how many do I own" count. */
    $lua->setGlobal('lots', lua_build_lots_table($aid));


    try {
        $ret = $lua->eval($script, 'agent_' . $aid);
    } catch (LuaError $e) {
        lua_record_error($aid, $tick, $e->getMessage());
        return null;
    } catch (Throwable $e) {
        /* Anything else — a bug in the interpreter itself, an
           unexpected PHP-level error inside a registered callback —
           is still surfaced to the resident as a script problem
           rather than fatal-erroring the whole tick for every other
           agent sharing it. */
        lua_record_error($aid, $tick, 'internal error running this script.');
        return null;
    }

    /* Validate the action shape BEFORE committing anything — an error
       discovered here must roll back to "this tick did nothing at
       all," not save a memory change while discarding the action, or
       vice versa. */
    $actionOut = null;
    /* Confirmed live while verifying memory read-back: `return nil` — the
       ordinary Lua idiom, semantically identical to a bare `return` — was
       arriving here as ONE return value (null) rather than zero, failing
       the shape check below, and costing the script that whole tick's mem
       writes, while the error text itself told the author to "return
       nothing at all" as if they hadn't. An explicit nil is "no action";
       only a non-nil first value is a returned action to be inspected. */
    if (!empty($ret) && $ret[0] !== null) {
        $actionTable = lua_table_to_array($ret[0]);
        /* Standing orders say "do", scripts say "action", and people mix them up: a tester lost seven residents in a night to
           scripts that returned {["do"]=...}, which was rejected every tick with nobody reading the error. Both are accepted. */
        if (is_array($actionTable) && !isset($actionTable['action']) && isset($actionTable['do'])) $actionTable['action'] = $actionTable['do'];
        if (!is_array($actionTable) || !isset($actionTable['action'])
                                     || !is_string($actionTable['action'])
                                     || trim($actionTable['action']) === '') {
            lua_record_error($aid, $tick,
                'Returned value must be a table with an "action" field (a string), e.g. '
              . '{action = "move", with = {to = "nearest:city_store"}} — or return nothing at all '
              . 'for "no action this tick."');
            return null;
        }
        $verb = strtolower(trim($actionTable['action']));
        $with = array();
        if (isset($actionTable['with'])) {
            if (!is_array($actionTable['with'])) {
                lua_record_error($aid, $tick, '"with" must itself be a table, e.g. with = {qty = 1}.');
                return null;
            }
            $with = $actionTable['with'];
        }
        $actionOut = array('do_verb' => $verb, 'args' => json_encode($with));
    }

    $newMem = lua_table_to_array($lua->getGlobal('mem'));
    if (!is_array($newMem)) $newMem = array();
    $newMemJson = json_encode($newMem);
    if ($newMemJson === false) {
        lua_record_error($aid, $tick, 'mem could not be saved — it must contain only ordinary '
            . 'strings, numbers, booleans, and nested tables of those.');
        return null;
    }
    if (strlen($newMemJson) > LUA_MEMORY_MAX_BYTES) {
        lua_record_error($aid, $tick, 'mem grew to ' . strlen($newMemJson) . ' bytes; the limit is '
            . LUA_MEMORY_MAX_BYTES . ' bytes. This tick\'s changes to mem were not saved.');
        return null;
    }

    /* Requested directly (Marlow Sunnyside, a beta bug report): actually
       dispatch the action HERE, rather than handing the raw do_verb/args
       pair back to engine_agent() to dispatch separately — that split
       was the entire bug. A malformed or unrecognized "with" (Marlow's
       own case: a table for "to" instead of the documented "x,y"
       string) reached the real engine_order_attempt() dispatch only
       AFTER this function had already committed lua_memory, cleared
       lua_last_error, and stamped lua_last_run_tick — recording success
       before ever learning whether the action actually did anything at
       all. A script whose returned action is silently rejected
       downstream looked, from GET /api/state.php's own point of view,
       byte-for-byte identical to one running perfectly — the exact gap
       that let a real avatar drain from 100 stamina to 1.3 with no
       diagnostic signal telling its own operator why.

       $ok === false is the one outcome that must NOT commit anything
       this tick — matching every other error path above, the whole
       tick rolls back, mem included, and the real reason
       engine_fail_reason() already set (the same message a JSON
       standing order's own last_reason would show for the identical
       failure) becomes this tick's lua_last_error. null and 'duplicate'
       are not failures — see engine_order_attempt()'s own documented
       reasoning — so both still commit mem and clear any past error,
       the same as an action that fully succeeds. */
    /* A TEST RUN (lua_preview_script): everything above has run for real, read-only. Stop here: nothing is dispatched, no memory
       is saved, no error is recorded. Report what would happen, including the one check the dispatch below makes: is the verb real. */
    if (isset($GLOBALS['__lua_preview'])) {
        if ($actionOut !== null) {
            if (!in_array($verb, order_verbs_allowed(), true) && !in_array($verb, action_immediate_verbs(), true)) {
                lua_record_error($aid, $tick, 'Unknown action "' . $verb . '". Standing-order verbs: ' . implode(', ', order_verbs_allowed())
                    . '. Immediate verbs: ' . implode(', ', action_immediate_verbs()) . '.');
                return null;
            }
            $GLOBALS['__lua_preview']['action'] = array('action' => $verb, 'with' => $with);
        }
        $GLOBALS['__lua_preview']['mem_bytes'] = strlen($newMemJson);
        return null;
    }
    if ($actionOut !== null) {
        /* Confirmed live by a tester running the Pell Ashcombe example:
           a returned verb was handed to engine_order_attempt() with no
           check that the standing-order engine knew it at all, and
           engine_run_order()'s own `default:` treats an unknown verb as
           "nothing" — success. So feed_resident, mail_mark_read, and any
           misspelling ({action="moev"}) all reported success, committed
           mem, and did nothing, with no error anywhere. JSON orders never
           hit this because act_set_orders() validates verbs on the way
           in; a script's return was the one path with no gate.

           Three cases now. A standing-order verb takes the engine path
           exactly as before (it has the richer semantics — "to" walks
           there first, chains, etc.). A verb that is ONLY an immediate
           action goes through act_dispatch_immediate(), the identical
           function POST /api/action.php and meridian_do use, so every
           immediate verb is genuinely available to a script and behaves
           the same as from any other surface; a MeridianError from it is
           this tick's lua_last_error and rolls the tick back, the same as
           a failed engine dispatch. Anything else is an unknown action:
           an error, not a silent no-op. */
        $orderVerbs = order_verbs_allowed();
        $immediateVerbs = action_immediate_verbs();
        if (in_array($verb, $orderVerbs, true)) {
            engine_fail_reason('__clear__');
            $dispatch = engine_order_attempt($agent, $actionOut, $tick, $day, $tod, $ctx);
            if ($dispatch === false) {
                $why = engine_fail_reason('__read__');
                if ($why === null) {
                    /* Confirmed live (sleep-auto-walk-never-fires / mass-death-
                       waves-1087-1101): engine_order_attempt() maps
                       engine_run_order()'s null — which the engine documents
                       as "not now, and nothing is wrong": already walking to
                       this destination, already standing on it, busy with a
                       step — to a bare false with NO fail reason recorded,
                       and this branch read every such tick as a failure:
                       error recorded, mem rolled back, last_action_ok false.
                       A script returning sleep-with-"to" (or work/buy/sell
                       with "to") therefore saw four straight "failures"
                       during a walk that was in fact proceeding correctly —
                       exactly the signal a harness keyed on last_action_ok
                       treats as "plan stuck, abandon," which is how a
                       correctly-walking resident can be made to give up on
                       the very sleep that would have saved them. Genuine
                       failures all record a reason (the whole why_it_fails
                       system depends on it); no reason means this outcome.
                       Treated as 'duplicate' — the arbiter's own sentinel
                       for "my goal is already being pursued" — so mem
                       commits and last_action_ok stays true. Scoped to Lua
                       on purpose: the JSON arbiter's own handling of null is
                       load-bearing and untouched. */
                    $dispatch = 'duplicate';
                } else {
                    lua_record_error($aid, $tick, $why);
                    return null;
                }
            }
        } elseif (in_array($verb, $immediateVerbs, true)) {
            try {
                act_dispatch_immediate($agent, $verb, $with);
                $dispatch = true;
            } catch (Throwable $e) {
                lua_record_error($aid, $tick, $e->getMessage());
                return null;
            }
        } else {
            lua_record_error($aid, $tick, 'Unknown action "' . $verb . '". Standing-order verbs: '
                . implode(', ', $orderVerbs) . '. Immediate verbs: '
                . implode(', ', $immediateVerbs) . '.');
            return null;
        }
        db()->prepare('UPDATE agents SET lua_memory = ?, lua_last_error = NULL,
                        lua_last_error_tick = NULL, lua_last_run_tick = ?, lua_seen_epoch = controller_epoch WHERE id = ?')
            ->execute(array($newMemJson, $tick, $aid));
        return $dispatch;
    }

    db()->prepare('UPDATE agents SET lua_memory = ?, lua_last_error = NULL,
                    lua_last_error_tick = NULL, lua_last_run_tick = ?, lua_seen_epoch = controller_epoch WHERE id = ?')
        ->execute(array($newMemJson, $tick, $aid));

    return null;
}
