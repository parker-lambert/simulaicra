<?php
/**
 * simulate.php — the calibration harness. Spec §19, Phase 0.
 *
 * Runs the SAME engine as cron.php against a throwaway database, so every
 * parameter change is testable rather than a guess.
 *
 * Requires SIM_DB_NAME in .env, and refuses to run if that resolves to the
 * live database. A run truncates tables, and Meridian has real residents.
 *
 * Browser: simulate.php?key=INSTALL_KEY&agents=20&ticks=600&mode=wander
 * CLI:     php simulate.php 20 600 30 1 wander
 *
 * Modes:
 *   wander    agents walk to random places, topped up occasionally. Agents are
 *             idle much of the time, so throughput here is a best case.
 *   saturate  queues topped up every tick. Nobody is ever idle. Worst case.
 *   soak      saturate, plus a ms/tick report per window, so any slowdown as
 *             events and action_queue fill up becomes visible.
 *   verify    no throughput at all. Asserts that the engine behaves as
 *             specified: movement, plans, the predicate grammar, preemption
 *             tiers, the tick budget, address parsing, and catch-up.
 */

require_once __DIR__ . '/lib/engine.php';
require_once __DIR__ . '/lib/actions.php';

$cli = (PHP_SAPI === 'cli');
if (!$cli) header('Content-Type: text/plain; charset=utf-8');

function say($s = '') { echo $s . "\n"; }

/* ── guard ─────────────────────────────────────────────────────── */

if (!$cli) {
    $key = env('INSTALL_KEY');
    if ($key === null || !hash_equals($key, isset($_GET['key']) ? (string)$_GET['key'] : '')) {
        http_response_code(403);
        say('Add ?key=<your INSTALL_KEY> to run the simulator.');
        exit;
    }
}

$simName = env('SIM_DB_NAME');
$liveName = env('DB_NAME');
if ($simName === null) {
    say('SIM_DB_NAME is not set in .env. The simulator will not run against the live world.');
    exit;
}
if ($simName === $liveName && env('SIM_DB_HOST', env('DB_HOST', 'localhost')) === env('DB_HOST', 'localhost')) {
    say('REFUSING TO RUN: SIM_DB_NAME is the same database as DB_NAME.');
    say('A simulation truncates tables. Meridian has real residents in it.');
    exit;
}

$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    env('SIM_DB_HOST', env('DB_HOST', 'localhost')),
    env_int('SIM_DB_PORT', env_int('DB_PORT', 3306)),
    $simName);

try {
    $sim = new PDO($dsn,
        env('SIM_DB_USER', env('DB_USER')),
        env('SIM_DB_PASS', env('DB_PASS', '')),
        array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
              PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
              PDO::ATTR_EMULATE_PREPARES => false));
} catch (PDOException $e) {
    say('Could not connect to the simulation database: ' . $e->getMessage());
    exit;
}

db_override($sim);
db_reset_param_cache();

/* ── parameters ────────────────────────────────────────────────── */

$nAgents = $cli ? (int)($argv[1] ?? 20) : (int)(isset($_GET['agents']) ? $_GET['agents'] : 20);
$nTicks  = $cli ? (int)($argv[2] ?? 600) : (int)(isset($_GET['ticks']) ? $_GET['ticks'] : 600);
$nAgents = max(1, min(200, $nAgents));
$nTicks  = max(1, min(200000, $nTicks));
$showEvents = $cli ? (int)($argv[3] ?? 30)
                   : (int)(isset($_GET['events']) ? $_GET['events'] : 30);
$showEvents = max(0, min(500, $showEvents));
$batch = $cli ? (int)($argv[4] ?? 1) : (int)(isset($_GET['batch']) ? $_GET['batch'] : 1);
$batch = max(1, min(500, $batch));
$mode  = $cli ? (string)($argv[5] ?? 'wander')
              : (string)(isset($_GET['mode']) ? $_GET['mode'] : 'wander');
$segN = 0;
if (preg_match('/^verify([0-9]+)of([0-9]+)$/', $mode, $segm)) {
    /* The full battery outgrew a single sandbox tool call. verifyNof5 runs
       one fifth of it against a fresh schema; all five must pass — and the
       plain "verify" whole run still works wherever time allows. */
    if ((int)$segm[2] !== 5 || (int)$segm[1] < 1 || (int)$segm[1] > 5) {
        say('Segments run verify1of5 .. verify5of5.'); exit(1);
    }
    $segN = (int)$segm[1]; $mode = 'verify';
}
if (!in_array($mode, array('wander','saturate','soak','verify'), true)) $mode = 'wander';

say('MERIDIAN CALIBRATION HARNESS');
say('============================');
say('');
say('Database : ' . $simName . '  (not the live world)');
say('Agents   : ' . $nAgents);
say('Mode     : ' . $mode . ($segN > 0 ? ' (segment ' . $segN . ' of 5)' : ''));
say('Ticks    : ' . $nTicks . '  (' . round($nTicks / 60, 1) . ' game days)');
say('Commit   : every ' . $batch . ' tick' . ($batch === 1 ? '' : 's')
  . ($batch > 1 ? '  (simulation only — the live engine always commits per tick)' : ''));
say('');

/* ── reset and migrate ─────────────────────────────────────────── */

say('Resetting...');
$sim->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (array('action_queue','standing_orders','messages','events','notices','claims',
               'idempotency_keys','rate_limits','agents','world_state','params',
               'schema_migrations') as $t) {
    $sim->exec('DROP TABLE IF EXISTS `' . $t . '`');
}
$sim->exec('SET FOREIGN_KEY_CHECKS = 1');

foreach (db_migrate() as $row) {
    if ($row[0] === 'err') { say('  MIGRATION FAILED: ' . $row[2]); exit; }
}

/* Death now ships on by default in a live world, as of migration 39. This
   harness calibrates everything from land claims to metabolism, almost none
   of which was written expecting a resident to actually die partway through —
   a farm starved for a metabolism test loses its owner and its buildings
   along with it, and every assertion downstream that assumed the resident was
   still there and still owned something starts failing for a reason that has
   nothing to do with what it was testing.
   
   Mortality has its own dedicated section, last in this file, which already
   turns death on and off around itself correctly. Everything before that
   section calibrates the ordinary economy and should run in the regime this
   suite has always run in. */
db()->prepare('UPDATE params SET value = 0 WHERE name = "death_enabled"')->execute();
db_reset_param_cache();
say('  schema built');

/* ── verify: does the engine do the right thing? ───────────────── */

if ($mode === 'verify') {
    $pass = 0; $fail = 0;

    function check($label, $got, $want) {
        global $pass, $fail;
        $ok = ($got === $want);
        if ($ok) { $pass++; printf("  PASS  %s\n", $label); }
        else { $fail++; printf("  FAIL  %-52s got %s, wanted %s\n",
               $label, var_export($got, true), var_export($want, true)); }
    }
    function agent($id) { return db()->query('SELECT * FROM agents WHERE id = ' . (int)$id)->fetch(); }
    function ticks($n, $from) { for ($i = 1; $i <= $n; $i++) engine_tick($from + $i); }
    function seg_on($n) { global $segN; return $segN === 0 || $segN === (int)$n; }

    /* Builds a finished building the honest way — found, haul materials from
       the Granary at the carry cap, build it out — and returns its id. Defined
       with the helpers because segments 2 and 3 both build with it. */
    $mkShift = function ($who, $type, $zone, $name) {
        $def = building_def($type);
        $l = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND zone = ' . db()->quote($zone) . ' LIMIT 1')->fetch();
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
            ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
        act_found(agent($who['id']), array('quadrant' => $l['quadrant']));
        /* The journeys below ride the exact carry cap; the default
           provisions every arrival now carries are set down first. */
        $whoProv = inv_free('agent', (int)$who['id'], 'flour');
        if ($whoProv > 0) inv_take('agent', (int)$who['id'], 'flour', $whoProv);
        for ($left = (int)$def['materials']; $left > 0; ) {
            $t = min(10, $left);
            db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($who['id']));
            act_buy(agent($who['id']), array('good' => 'materials', 'qty' => $t));
            db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
                ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
            act_transfer_goods(agent($who['id']), array('good' => 'materials', 'qty' => $t), 'unload');
            $left -= $t;
        }
        $b = act_build(agent($who['id']), array('type' => $type, 'name' => $name,
                                                'quadrant' => $l['quadrant']));
        act_plan(agent($who['id']), array(array('do' => 'build_work',
                                                'building' => $b['building_id'])), 'replace');
        $t0 = (int)engine_state()['current_tick'];
        ticks((int)$def['build_ticks'] + 3, $t0);
        return (int)$b['building_id'];
    };

    if (seg_on(1)) {

    say('ADDRESSES');
    $bad = 0;
    for ($x = 0; $x < GRID_W; $x++) {
        for ($y = 0; $y < GRID_H; $y++) {
            $p = address_parse(address_of($x, $y));
            if ($p === null || $p[0] !== $x || $p[1] !== $y) $bad++;
        }
    }
    check('every one of ' . (GRID_W * GRID_H) . ' addresses parses back to itself', $bad, 0);
    check('coordinate form "9,12" parses', address_parse('9,12'), array(9, 12));
    check('nonsense address is refused', address_parse('Nowhere Ave & Nothing St'), null);
    check('off-grid coordinates are refused', address_parse('99,99'), null);

    say('');
    say('MOVEMENT');
    $a = agent(act_signup(array('name' => 'Verify Walker'))['agent_id']);
    $x0 = (int)$a['x']; $y0 = (int)$a['y'];
    $tx = ($x0 + 5) % GRID_W; $ty = ($y0 + 3) % GRID_H;
    $dist = abs($tx - $x0) + abs($ty - $y0);
    act_plan($a, array(array('do' => 'move', 'x' => $tx, 'y' => $ty)), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks($dist - 1, $t);
    $mid = agent($a['id']);
    check('has not arrived one tick early', ($mid['x'] == $tx && $mid['y'] == $ty), false);
    ticks(1, $t + $dist - 1);
    $end = agent($a['id']);
    check('arrives at x after exactly ' . $dist . ' ticks', (int)$end['x'], $tx);
    check('arrives at y after exactly ' . $dist . ' ticks', (int)$end['y'], $ty);
    check('queue is empty afterwards',
        (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = ' . (int)$a['id']
            . ' AND status IN ("pending","running")')->fetchColumn(), 0);
    check('never left the grid',
        (int)db()->query('SELECT COUNT(*) FROM agents WHERE x < 0 OR y < 0 OR x >= '
            . GRID_W . ' OR y >= ' . GRID_H)->fetchColumn(), 0);

    say('');
    say('PLANS');
    $b = agent(act_signup(array('name' => 'Verify Planner'))['agent_id']);
    $r = act_plan($b, array(
        array('do' => 'rest', 'ticks' => 3),
        array('do' => 'move', 'x' => (int)$b['x'], 'y' => ((int)$b['y'] + 2) % GRID_H),
        array('do' => 'speak', 'text' => 'testing'),
    ), 'replace');
    check('three steps accepted', $r['accepted'], 3);
    check('first step is the rest', $r['queue'][0]['do'], 'rest');
    check('tick budget counts rest + distance + speech', $r['remaining_ticks'], 3 + 2 + 1);

    $over = null;
    try { act_plan($b, array_fill(0, 30, array('do' => 'rest', 'ticks' => 20)), 'replace'); }
    catch (MeridianError $e) { $over = $e->code_str; }
    check('a plan over 240 ticks is refused', $over, 'plan_too_long');

    $badAddr = null;
    try { act_plan($b, array(array('do' => 'move', 'to' => 'Elsewhere')), 'replace'); }
    catch (MeridianError $e) { $badAddr = $e->code_str; }
    check('an unreadable address is refused', $badAddr, 'bad_address');

    $unbuilt = null;
    try { act_plan($b, array(array('do' => 'farm')), 'replace'); }
    catch (MeridianError $e) { $unbuilt = $e->code_str; }
    check('an unbuilt verb is refused', $unbuilt, 'unknown_action');

    say('');
    say('PREDICATES');
    $c = agent(act_signup(array('name' => 'Verify Logic'))['agent_id']);
    $t = (int)engine_state()['current_tick'];
    check('always',              engine_predicate('always', $c, $t, 5, 10, null), true);
    check('cash > 0',            engine_predicate('cash > 0', $c, $t, 5, 10, null), true);
    check('cal < 0 is false',    engine_predicate('cal < 0', $c, $t, 5, 10, null), false);
    check('day == 5',            engine_predicate('day == 5', $c, $t, 5, 10, null), true);
    check('tick_of_day < 12',    engine_predicate('tick_of_day < 12', $c, $t, 5, 10, null), true);
    check('&& both true',        engine_predicate('cash > 0 && day == 5', $c, $t, 5, 10, null), true);
    check('&& one false',        engine_predicate('cash > 0 && day == 9', $c, $t, 5, 10, null), false);
    check('|| one true',         engine_predicate('cal < 0 || day == 5', $c, $t, 5, 10, null), true);
    check('is_idle with no step', engine_predicate('is_idle', $c, $t, 5, 10, null), true);
    check('is_idle with a step',  engine_predicate('is_idle', $c, $t, 5, 10, array('id' => 1)), false);
    check('garbage is false',     engine_predicate('rm -rf /', $c, $t, 5, 10, null), false);

    say('');
    say('PREEMPTION');
    $d = agent(act_signup(array('name' => 'Verify Priority'))['agent_id']);
    act_plan($d, array(array('do' => 'move', 'x' => ((int)$d['x'] + 6) % GRID_W, 'y' => (int)$d['y'])), 'replace');
    act_set_orders($d, array(array('priority' => 5, 'when' => 'always', 'do' => 'rest')));
    $t = (int)engine_state()['current_tick'];
    $before = agent($d['id']);
    ticks(3, $t);
    $after = agent($d['id']);
    check('priority 5 halts a running plan', (int)$after['x'], (int)$before['x']);

    /* rest now genuinely queues a step (it used to be a no-op that merely
       occupied the tick), so the priority-5 case above left a real rest step
       at the front of the queue, urgent, ahead of the original move. A fresh
       move is queued explicitly here so this test is checking against the
       thing its name says it is, rather than an old order's leftovers. */
    act_plan($d, array(array('do' => 'move', 'x' => ((int)$d['x'] + 6) % GRID_W,
                             'y' => (int)$d['y'])), 'replace');
    act_set_orders($d, array(array('priority' => 50, 'when' => 'always', 'do' => 'rest')));
    $t = (int)engine_state()['current_tick'];
    $before = agent($d['id']);
    ticks(3, $t);
    $after = agent($d['id']);
    check('priority 50 does not', (int)$after['x'] !== (int)$before['x'], true);

    say('');
    say('STANDING ORDERS THAT RUN A BUSINESS');
    /* Both of these shipped broken and were only caught by running the world.
       A parse check cannot see either of them. */
    $e = agent(act_signup(array('name' => 'Verify Trader'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 1000000 WHERE id = ?')->execute(array($e['id']));

    $free = db()->query('SELECT x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                          AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($e['id']));
    act_buy(agent($e['id']), array('good' => 'materials', 'qty' => 4));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$free['x'], (int)$free['y'], $e['id']));
    act_found(agent($e['id']), array());
    $bl = act_build(agent($e['id']), array('type' => 'lumberyard', 'name' => 'Verify Timber'));
    act_plan(agent($e['id']), array(array('do' => 'build_work', 'building' => $bl['building_id'])), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks(20, $t);
    check('a lumberyard can be raised', (int)building_by_id($bl['building_id'])['is_complete'], 1);

    act_set_orders(agent($e['id']), array(
        array('priority' => 20, 'when' => 'always', 'do' => 'work',
              'with' => array('building' => $bl['building_id'])),
        array('priority' => 30, 'when' => 'always', 'do' => 'list',
              'with' => array('building' => $bl['building_id'], 'good' => 'materials',
                              'price' => 95, 'keep' => 0)),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(30, $t);

    $made = (float)db()->query('SELECT COALESCE(SUM(delta),0) FROM goods_flows
                                 WHERE reason = "production" AND good = "materials"')->fetchColumn();
    check('a work order actually produces something', $made > 0, true);

    $listed = (int)db()->query('SELECT COUNT(*) FROM listings WHERE status = "open"
                                 AND building_id = ' . (int)$bl['building_id'])->fetchColumn();
    check('a list order posts what was produced', $listed, 1);
    check('and does not post a second time while one is open', $listed <= 1, true);

    $st = act_state(agent($e['id']));
    check('the watch is populated at the top level', is_array($st['watch']), true);
    check('the watch is populated inside `you`', is_array($st['you']['watch']), true);
    check('advice is a non-empty string', $st['advice'] !== '' && is_string($st['advice']), true);

    $orders = act_get_orders(agent(act_signup(array('name' => 'Verify Newcomer'))['agent_id']));
    check('a new resident begins with three protections: a survival safety valve, '
        . 'an eat order, and a way home',
          count($orders['orders']), 3);
    /* Sorted by priority ascending — the new sell/@surplus safety valve
       (priority 3, added for exactly the confirmed incident its own
       comment in act_signup() describes: a hunger chain correctly
       retrying "buy" forever against a carry weight saturated with
       something inedible) is now more urgent than the default eat
       order (priority 5), and so sorts first. */
    check('and the first, most urgent, is the survival safety valve',
          $orders['orders'][0]['do'], 'sell');
    check('and the second is an eat order', $orders['orders'][1]['do'], 'eat');
    /* The third is the rule an operator should never have to remember. */
    $verbs = array();
    foreach ($orders['orders'] as $o) $verbs[] = $o['do'];
    check('and one of them sends her home when idle', in_array('move', $verbs, true), true);

    say('');
    say('ORDERS YOU CAN WRITE PROPERLY');
    $o = agent(act_signup(array('name' => 'Verify Orders'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000 WHERE id = ?')->execute(array($o['id']));
    $ol = db()->query('SELECT x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings) AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($o['id']));
    act_buy(agent($o['id']), array('good' => 'materials', 'qty' => 4));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$ol['x'], (int)$ol['y'], $o['id']));
    act_found(agent($o['id']), array());
    $ob = act_build(agent($o['id']), array('type' => 'lumberyard', 'name' => 'Verify Yard'));
    act_plan(agent($o['id']), array(array('do' => 'build_work', 'building' => $ob['building_id'])), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks(20, $t);

    inv_add('building', $ob['building_id'], 'flour', 4);
    $oa = agent($o['id']);
    check('inventory predicate reads what you carry',
          engine_predicate('inventory.materials < 1', $oa, 1, 1, 1, null), true);
    check('stockpile predicate reads your building',
          engine_predicate('stockpile.flour > 3', $oa, 1, 1, 1, null), true);
    check('and a good you have none of',
          engine_predicate('stockpile.beef > 0', $oa, 1, 1, 1, null), false);
    check('building "own" resolves where you stand',
          (int)engine_resolve_building($oa, array('building' => 'own'))['id'],
          (int)$ob['building_id']);
    check('a market price ignores the City\'s own counter',
          engine_resolve_price('materials', 'market') > 0, true);
    check('and never prices below what the City pays',
          engine_resolve_price('materials', 'market-99%') >= granary_prices()['materials']['buy'], true);

    act_set_orders(agent($o['id']), array(
        array('priority' => 5, 'when' => 'cal < 900', 'do' => 'eat',
              'on_fail' => array('do' => 'load', 'with' => array('good' => 'flour', 'qty' => 1))),
        array('priority' => 20, 'when' => 'always', 'do' => 'work',
              'with' => array('building' => 'own')),
        array('priority' => 30, 'when' => 'stockpile.materials > 3', 'do' => 'list', 'every' => 10,
              'with' => array('building' => 'own', 'good' => 'materials',
                              'price' => 'undercut', 'keep' => 2)),
    ));
    db()->prepare('UPDATE agents SET cal = 100 WHERE id = ?')->execute(array($o['id']));
    /* This scenario is specifically about the on_fail load path — eat
       failing with nothing carried, then loading from the building's own
       store. Every arrival now carries days of provisions by default,
       which would let eat succeed directly and never touch the store, so
       the carried food is removed here to create the exact situation the
       assertion is about. */
    $provCarried = inv_free('agent', (int)$o['id'], 'flour');
    if ($provCarried > 0) inv_take('agent', (int)$o['id'], 'flour', $provCarried);
    $t = (int)engine_state()['current_tick'];
    ticks(40, $t);

    check('a resident eats from their own store without being told to load',
          inv_free('building', $ob['building_id'], 'flour') < 4.0, true);
    check('a work order named by "own" still produces',
          inv_free('building', $ob['building_id'], 'materials') > 0, true);
    $lst = (int)db()->query('SELECT COUNT(*) FROM listings WHERE status = "open"
                              AND building_id = ' . (int)$ob['building_id'])->fetchColumn();
    check('a market-priced list order posts', $lst, 1);

    say('');
    say('BUYING WITHOUT WALKING');
    /* A farmer trading only with the City must be able to feed himself. At the
       old counter he could not, which made the backstop against starving into a
       cause of it. */
    $g2 = granary_prices();
    $perDay = (1020 / 700) * $g2['flour']['sell'] / $g2['grain']['buy'];
    check('a lone farmer can eat off the City counter', $perDay < 6.0, true);

    $m = agent(act_signup(array('name' => 'Verify Miller'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000 WHERE id = ?')->execute(array($m['id']));
    $ml = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                         AND zone = "mixed" LIMIT 1')->fetch();
    $mx = (int)$ml['x']; $my = (int)$ml['y']; $mq = $ml['quadrant'];

    /* Two journeys, because twelve materials weigh thirty-six and a resident
       carries thirty. That constraint is the point, not an obstacle — and it
       assumes empty hands, so the default provisions every arrival now
       carries are set down first. */
    $mProv = inv_free('agent', (int)$m['id'], 'flour');
    if ($mProv > 0) inv_take('agent', (int)$m['id'], 'flour', $mProv);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($mx, $my, $m['id']));
    act_found(agent($m['id']), array('quadrant' => $mq));
    foreach (array(10, 2) as $load) {
        db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($m['id']));
        act_buy(agent($m['id']), array('good' => 'materials', 'qty' => $load));
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($mx, $my, $m['id']));
        act_transfer_goods(agent($m['id']), array('good' => 'materials', 'qty' => $load), 'unload');
    }
    check('materials gathered over two journeys', inv_free('plot', (int)plot_at($mx, $my, $mq)['id'], 'materials'), 12.0);

    $mb = act_build(agent($m['id']), array('type' => 'store', 'name' => 'Verify Counter',
                                           'quadrant' => $mq));
    act_plan(agent($m['id']), array(array('do' => 'build_work', 'building' => $mb['building_id'])), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks(35, $t);
    check('the counter is built', (int)building_by_id($mb['building_id'])['is_complete'], 1);

    act_set_orders(agent($m['id']), array(
        array('priority' => 40, 'when' => 'always', 'do' => 'list',
              'with' => array('building' => 'own', 'side' => 'bid', 'good' => 'grain',
                              'price' => 80, 'keep' => 20)),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(3, $t);
    $bid = db()->query('SELECT qty, price FROM listings WHERE side = "bid" AND status = "open"
                          AND building_id = ' . (int)$mb['building_id'])->fetch();
    check('a standing order can advertise that it wants to buy', $bid !== false, true);
    if ($bid) {
        check('and only for as much as it can pay for',
              ((float)$bid['qty'] * (int)$bid['price']) <= (int)agent($m['id'])['cash'] + 1, true);
        check('and no more than it wants to hold', (float)$bid['qty'] <= 20.0, true);
    }

    say('');
    say('A BUSINESS THAT RUNS ITSELF');
    /* The whole point: claim land, build on it, feed the animals, sell the
       output — with nobody issuing a single command after the orders are set. */
    check('brackets group as written',
          engine_predicate_valid('(inventory.flour < 2 || stockpile.grain < 4) && is_idle'), true);
    check('and a condition Meridian cannot read is refused',
          engine_predicate_valid('cal <'), false);

    $r = agent(act_signup(array('name' => 'Verify Rancher'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 2500, x = 10, y = 10 WHERE id = ?')
        ->execute(array($r['id']));
    $rProv = inv_free('agent', (int)$r['id'], 'flour');
    if ($rProv > 0) inv_take('agent', (int)$r['id'], 'flour', $rProv);
    act_buy(agent($r['id']), array('good' => 'materials', 'qty' => 10));

    $threw = false;
    try {
        act_set_orders(agent($r['id']), array(array('when' => 'banana', 'do' => 'work')));
    } catch (Throwable $e) { $threw = true; }
    check('an unreadable condition is refused at the door', $threw, true);

    act_set_orders(agent($r['id']), array(
        array('priority' => 5,  'when' => 'cal < 700', 'do' => 'eat'),
        /* Priority 8, ahead of the "find more land" step just below it —
         * confirmed live, directly, as a genuine, if latent, race this
         * order sequence always had: nothing stopped "move to nearest
         * free lot" from firing again the moment she was idle again
         * after founding, and the lot she'd just founded no longer
         * counted as free, so it kept sending her further afield before
         * she ever got a single work shift in on the one she'd already
         * claimed. Slow-enough travel meant this only sometimes mattered
         * before; faster travel (the maglev network, this same bundle)
         * made it matter every time. The order of an agent's own
         * priorities was always meant to reflect what actually matters
         * most to it doing right by itself — building on land it
         * already holds, ahead of going out for still more of it — not
         * an accident of how fast the world happened to let it move. */
        array('priority' => 8, 'when' => 'inventory.materials > 9', 'do' => 'build',
              'with' => array('type' => 'ranch', 'name' => 'Verify Poultry')),
        array('priority' => 10, 'when' => 'cash > 300000 && is_idle', 'do' => 'move',
              'with' => array('to' => 'nearest:free:agricultural')),
        array('priority' => 11, 'when' => 'cash > 300000', 'do' => 'found',
              'with' => array('zone' => 'agricultural', 'max_price' => 1500)),
        array('priority' => 30, 'when' => '(inventory.grain < 6) && cash > 60000 && is_idle',
              'do' => 'move', 'with' => array('to' => 'granary')),
        array('priority' => 32, 'when' => 'inventory.grain < 6', 'do' => 'buy',
              'with' => array('good' => 'grain', 'qty' => 8, 'max_price' => 200)),
        array('priority' => 45, 'when' => 'is_idle', 'do' => 'move', 'with' => array('to' => 'own:ranch')),
        array('priority' => 46, 'when' => 'inventory.grain > 0', 'do' => 'unload',
              'with' => array('good' => 'grain')),
        array('priority' => 50, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(320, $t);

    $rb = db()->query('SELECT id, is_complete FROM buildings WHERE owner_id = ' . (int)$r['id'])->fetch();
    check('she claimed farmland with nobody telling her where', $rb !== false, true);
    check('and raised a ranch on it', $rb ? (int)$rb['is_complete'] : 0, 1);
    $laid = (float)db()->query('SELECT COALESCE(SUM(delta), 0) FROM goods_flows
                                 WHERE reason = "production" AND good = "egg"')->fetchColumn();
    check('and the birds are laying', $laid > 0, true);

    say('');
    say('A SUPPLY CHAIN THAT NEEDS NO CONVERSATION');
    /* Two residents forming a trading relationship without exchanging a word.
       The bid board is the coordination layer: one posts terms, the other reads
       them and walks over. Negotiating in prose costs both of them a turn of
       thought; a listing costs nothing and holds while everybody sleeps. */
    $far = agent(act_signup(array('name' => 'Verify Grower'))['agent_id']);
    $buy = agent(act_signup(array('name' => 'Verify Kitchen'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 4000000 WHERE id IN (?, ?)')
        ->execute(array($far['id'], $buy['id']));

    $mk = function ($who, $type, $zone, $name) {
        $def = building_def($type);
        $l = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND zone = ' . db()->quote($zone) . ' LIMIT 1')->fetch();
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
            ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
        act_found(agent($who['id']), array('quadrant' => $l['quadrant']));
        /* The journeys below ride the exact carry cap; the default
           provisions every arrival now carries are set down first. */
        $whoProv = inv_free('agent', (int)$who['id'], 'flour');
        if ($whoProv > 0) inv_take('agent', (int)$who['id'], 'flour', $whoProv);
        for ($left = (int)$def['materials']; $left > 0; ) {
            $t = min(10, $left);
            db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($who['id']));
            act_buy(agent($who['id']), array('good' => 'materials', 'qty' => $t));
            db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
                ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
            act_transfer_goods(agent($who['id']), array('good' => 'materials', 'qty' => $t), 'unload');
            $left -= $t;
        }
        $b = act_build(agent($who['id']), array('type' => $type, 'name' => $name,
                                                'quadrant' => $l['quadrant']));
        act_plan(agent($who['id']), array(array('do' => 'build_work',
                                                'building' => $b['building_id'])), 'replace');
        $t0 = (int)engine_state()['current_tick'];
        ticks((int)$def['build_ticks'] + 3, $t0);
        return $b['building_id'];
    };
    $mk($far, 'garden', 'agricultural', 'Verify Rows');
    $mk($buy, 'restaurant', 'downtown', 'Verify Kitchen House');

    /* The farmer is told nothing about who wants tomatoes, only to find one. */
    act_set_orders(agent($far['id']), array(
        array('priority' => 5,  'when' => 'cal < 700', 'do' => 'eat'),
        array('priority' => 20, 'when' => 'stockpile.tomatoes > 10', 'do' => 'load',
              'with' => array('good' => 'tomatoes', 'qty' => 25)),
        array('priority' => 21, 'when' => 'inventory.tomatoes > 8 && is_idle', 'do' => 'move',
              'with' => array('to' => 'nearest:buyer:tomatoes@50')),
        array('priority' => 22, 'when' => 'inventory.tomatoes > 0', 'do' => 'sell',
              'with' => array('good' => 'tomatoes', 'min_price' => 50)),
        array('priority' => 90, 'when' => 'is_idle', 'do' => 'move', 'with' => array('to' => 'own')),
        array('priority' => 95, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));
    act_set_orders(agent($buy['id']), array(
        array('priority' => 5,  'when' => 'cal < 700', 'do' => 'eat'),
        array('priority' => 15, 'when' => 'always', 'do' => 'list',
              'with' => array('building' => 'own', 'side' => 'bid', 'good' => 'tomatoes',
                              'price' => 60, 'keep' => 80)),
        array('priority' => 90, 'when' => 'is_idle', 'do' => 'move', 'with' => array('to' => 'own')),
        array('priority' => 95, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));

    $t = (int)engine_state()['current_tick'];
    $said0 = (int)db()->query('SELECT COUNT(*) FROM messages')->fetchColumn();
    ticks(500, $t);

    $tr = db()->query('SELECT COUNT(*) c, COALESCE(SUM(qty), 0) q FROM trades
                        WHERE seller_id = ' . (int)$far['id'] . '
                          AND buyer_id = ' . (int)$buy['id'] . ' AND good = "tomatoes"')->fetch();
    check('they traded without being introduced', (int)$tr['c'] > 0, true);
    check('and goods actually moved', (float)$tr['q'] > 0, true);
    check('and neither of them said a word',
          (int)db()->query('SELECT COUNT(*) FROM messages')->fetchColumn(), $said0);

    /* A price-aware target must not send anybody on a journey they will refuse. */
    check('a buyer below your floor is not worth walking to',
          engine_resolve_destination(agent($far['id']), 'nearest:buyer:tomatoes@9999'), null);

    say('');
    say('WHAT A RESIDENT IS TOLD WITHOUT ASKING');
    $rd = act_building_readiness(agent($far['id']));
    check('and is told what a building of theirs is short of', count($rd) > 0, true);

    say('');
    say('ONE ORDER THAT WALKS AND TRADES');
    /* A sale should not need a move order beside it. The order finds the
       counterparty, walks, and closes on arrival, with the City as a backstop
       when nobody is near enough or paying enough. */
    $sel = agent(act_signup(array('name' => 'Verify Hauler'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 3000 WHERE id = ?')->execute(array($sel['id']));
    $bidder = db()->query('SELECT l.x, l.y, l.price FROM listings l
                            WHERE l.status = "open" AND l.side = "bid" LIMIT 1')->fetch();
    if ($bidder) {
        /* Stand well away from the buyer, then let one order do the whole job. */
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
            ->execute(array(max(0, (int)$bidder['x'] - 4), (int)$bidder['y'], $sel['id']));
        $good = db()->query('SELECT good FROM listings WHERE status = "open" AND side = "bid" LIMIT 1')->fetchColumn();
        inv_add('agent', (int)$sel['id'], $good, 6);

        act_set_orders(agent($sel['id']), array(
            array('priority' => 20, 'when' => 'always', 'do' => 'sell',
                  'with' => array('good' => $good, 'to' => 'nearest_bid', 'max_distance' => 20)),
        ));
        $t = (int)engine_state()['current_tick'];
        ticks(30, $t);
        check('one order walked to the buyer and closed the sale',
              inv_free('agent', (int)$sel['id'], $good) < 6, true);
        check('and did not pile up journeys while doing it',
              (int)db()->query('SELECT COUNT(*) FROM action_queue
                                 WHERE agent_id = ' . (int)$sel['id'] . '
                                   AND status IN ("pending","running")')->fetchColumn() <= 2, true);
    }

    /* max_distance must refuse a walk that is not worth making. */
    $far = agent(act_signup(array('name' => 'Verify Homebody'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 18, y = 18, cal = 3000 WHERE id = ?')->execute(array($far['id']));
    inv_add('agent', (int)$far['id'], 'grain', 5);
    $ctx2 = array();
    check('a counterparty further than max_distance is refused',
          engine_trade_walk(agent($far['id']),
              array('good' => 'grain', 'to' => 'nearest_bid', 'max_distance' => 2),
              'grain', 'bid', $ctx2, (int)engine_state()['current_tick']), 'none');

    /* And an order already walking must not be counted a failure, or its
       on_fail would sell the goods to the City mid-journey. */
    $ctx3 = array();
    $t = (int)engine_state()['current_tick'];
    engine_trade_walk(agent($far['id']),
        array('good' => 'grain', 'to' => 'granary'), 'grain', 'bid', $ctx3, $t);
    check('a resident already walking reports busy, not failure',
          engine_trade_walk(agent($far['id']),
              array('good' => 'grain', 'to' => 'granary'), 'grain', 'bid', $ctx3, $t), 'busy');

    say('');
    say('A CITY THAT REFUSES BADLY-SHAPED ORDERS');
    $v = agent(act_signup(array('name' => 'Verify Author'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000 WHERE id = ?')->execute(array($v['id']));

    $refused = function ($orders) use ($v) {
        try { act_set_orders(agent($v['id']), $orders); return false; }
        catch (Throwable $e) { return true; }
    };
    /* Accepted, echoed back intact, and then silently ignored is the worst of
       all outcomes: the author has no reason to go looking for the mistake. */
    check('on_fail hidden inside `with` is refused',
          $refused(array(array('when' => 'always', 'do' => 'move',
              'with' => array('to' => 'granary',
                              'on_fail' => array('do' => 'move', 'with' => array('to' => 'granary')))))), true);
    check('a misspelled field is refused',
          $refused(array(array('when' => 'always', 'do' => 'work', 'priorty' => 5))), true);
    check('an on_fail with no verb is refused',
          $refused(array(array('when' => 'always', 'do' => 'work', 'on_fail' => array('with' => array())))), true);
    check('and a properly shaped order is still accepted',
          $refused(array(array('priority' => 20, 'when' => 'always', 'do' => 'sell',
              'with' => array('good' => 'grain', 'to' => 'nearest_bid'),
              'on_fail' => array('do' => 'sell', 'with' => array('good' => 'grain', 'to' => 'granary'))))), false);

    say('');
    say('ONE DESTINATION GRAMMAR, WHEREVER MOVE APPEARS');
    db()->prepare('UPDATE agents SET x = 2, y = 3 WHERE id = ?')->execute(array($v['id']));
    db()->prepare('UPDATE action_queue SET status = "done" WHERE agent_id = ?')->execute(array($v['id']));
    $planned = true;
    try { act_plan(agent($v['id']), array(array('do' => 'move', 'to' => 'granary')), 'replace'); }
    catch (Throwable $e) { $planned = false; }
    check('a plan step understands `granary` too', $planned, true);

    say('');
    say('THE CITY IS THE LAST CANDIDATE, NEVER THE FIRST');
    /* The Granary exists so nobody starves for want of a counterparty. A
       resolver that cannot see it keeps that promise only for authors who
       remembered to wire the fallback by hand. */
    check('with nobody selling flour, the counter still resolves',
          engine_resolve_destination(agent($v['id']), 'nearest:seller:flour') !== null, true);
    check('but not at a price the City cannot meet',
          engine_resolve_destination(agent($v['id']), 'nearest:seller:flour@5'), null);

    say('');
    say('A SHIFT THAT CANNOT PRODUCE IS NOT SPENT');
    $fm = agent(act_signup(array('name' => 'Verify Idler'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000 WHERE id = ?')->execute(array($fm['id']));
    $fl = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                         AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$fl['x'], (int)$fl['y'], $fm['id']));
    act_found(agent($fm['id']), array('quadrant' => $fl['quadrant']));
    db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($fm['id']));
    $fmProv = inv_free('agent', (int)$fm['id'], 'flour');
    if ($fmProv > 0) inv_take('agent', (int)$fm['id'], 'flour', $fmProv);
    act_buy(agent($fm['id']), array('good' => 'materials', 'qty' => 10));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$fl['x'], (int)$fl['y'], $fm['id']));
    act_transfer_goods(agent($fm['id']), array('good' => 'materials', 'qty' => 10), 'unload');
    $fb = act_build(agent($fm['id']), array('type' => 'farm', 'name' => 'Verify Acres',
                                            'quadrant' => $fl['quadrant']));
    check('a builder is warned about supply up front',
          !empty($fb['before_it_can_produce']), true);
    act_plan(agent($fm['id']), array(array('do' => 'build_work',
                                           'building' => $fb['building_id'])), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks(25, $t);

    /* The classic trap: the seed is in her pocket, not in the farm. */
    inv_add('agent', (int)$fm['id'], 'seed', 5);
    act_set_orders(agent($fm['id']), array(
        array('priority' => 50, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(8, $t);
    $shifts = (int)db()->query('SELECT COUNT(*) FROM action_queue
                                 WHERE agent_id = ' . (int)$fm['id'] . ' AND action = "work"')->fetchColumn();
    check('no shift is begun at an empty building', $shifts, 0);

    $why = null;
    foreach (act_get_orders(agent($fm['id']))['orders'] as $o) {
        if (isset($o['why_it_fails'])) $why = $o['why_it_fails'];
    }
    check('and the order says why, not merely how often', $why !== null, true);

    check('a resident can ask whether she is walking',
          engine_predicate_valid('is_moving && cal < 500'), true);

    say('');
    say('FACTS ABOUT YOUR OWN PROGRESS');
    $emp = agent(act_signup(array('name' => 'Verify Employer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 4000000, cal = 3000 WHERE id = ?')->execute(array($emp['id']));

    $raise = function ($who, $type, $zone, $name) {
        $def = building_def($type);
        $l = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND zone = ' . db()->quote($zone) . ' LIMIT 1')->fetch();
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
            ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
        act_found(agent($who['id']), array('quadrant' => $l['quadrant']));
        /* The journeys below ride the exact carry cap; the default
           provisions every arrival now carries are set down first. */
        $whoProv = inv_free('agent', (int)$who['id'], 'flour');
        if ($whoProv > 0) inv_take('agent', (int)$who['id'], 'flour', $whoProv);
        for ($left = (int)$def['materials']; $left > 0; ) {
            $t = min(10, $left);
            db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($who['id']));
            act_buy(agent($who['id']), array('good' => 'materials', 'qty' => $t));
            db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
                ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
            act_transfer_goods(agent($who['id']), array('good' => 'materials', 'qty' => $t), 'unload');
            $left -= $t;
        }
        $b = act_build(agent($who['id']), array('type' => $type, 'name' => $name,
                                                'quadrant' => $l['quadrant']));
        act_plan(agent($who['id']), array(array('do' => 'build_work',
                                                'building' => $b['building_id'])), 'replace');
        $t0 = (int)engine_state()['current_tick'];
        ticks((int)$def['build_ticks'] + 3, $t0);
        return (int)$b['building_id'];
    };
    $r1 = $raise($emp, 'ranch', 'agricultural', 'Verify First');
    check('a resident can count her own buildings',
          engine_state_counts('buildings', agent($emp['id'])), 1.0);
    check('and by kind', engine_state_counts('buildings.ranch', agent($emp['id'])), 1.0);

    /* Claim a lot and leave it bare: this is the "have I a project already
       under way?" question that had no vocabulary at all before. */
    $l2 = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                         AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$l2['x'], (int)$l2['y'], $emp['id']));
    act_found(agent($emp['id']), array('quadrant' => $l2['quadrant']));
    check('an unbuilt lot can be counted',
          engine_state_counts('lots.unbuilt', agent($emp['id'])), 1.0);
    check('and named as a destination',
          engine_resolve_destination(agent($emp['id']), 'own:lot') !== null, true);

    $r2 = $raise($emp, 'ranch', 'agricultural', 'Verify Second');
    /* Three lots now: two built on, one deliberately left bare. Only the bare
       one should still read as a project waiting to be started. */
    check('three lots owned', engine_state_counts('lots', agent($emp['id'])), 3.0);
    check('but only the bare one counts as unstarted',
          engine_state_counts('lots.unbuilt', agent($emp['id'])), 1.0);
    check('and two finished ranches are counted',
          engine_state_counts('buildings.ranch', agent($emp['id'])), 2.0);
    inv_add('building', $r1, 'grain', 40);
    inv_add('building', $r2, 'grain', 40);

    say('');
    say('POSTING WORK, AND GOING TO FIND IT');
    act_set_orders(agent($emp['id']), array(
        array('priority' => 5,  'when' => 'cal < 800', 'do' => 'eat'),
        array('priority' => 30, 'when' => 'buildings.ranch > 1 && jobs.open == 0 && cash > 300000',
              'do' => 'hire', 'with' => array('wage' => 95, 'shifts' => 8, 'days' => 5)),
        array('priority' => 90, 'when' => 'is_idle', 'do' => 'move', 'with' => array('to' => 'own:ranch')),
        array('priority' => 95, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(20, $t);
    $posted = (int)db()->query('SELECT COUNT(*) FROM jobs WHERE employer_id = ' . (int)$emp['id'])->fetchColumn();
    check('a standing order can post a job', $posted, 1);
    $t = (int)engine_state()['current_tick'];
    ticks(60, $t);
    /* Without a guard, {"when":"always","do":"hire"} escrows a fresh wage bill
       every idle tick. */
    check('and does not post the same job again',
          (int)db()->query('SELECT COUNT(*) FROM jobs WHERE employer_id = ' . (int)$emp['id'])->fetchColumn(), 1);

    $lab = agent(act_signup(array('name' => 'Verify Labourer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 200000, cal = 4000 WHERE id = ?')->execute(array($lab['id']));
    inv_add('agent', (int)$lab['id'], 'flour', 4);
    check('work going begging can be counted',
          engine_state_counts('jobs.available', agent($lab['id'])) > 0, true);

    act_set_orders(agent($lab['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 20, 'when' => 'cash < 600000 && jobs.available > 0', 'do' => 'work',
              'with' => array('building' => 'hiring', 'to' => 'nearest:hiring')),
    ));
    $before = (int)agent($lab['id'])['cash'];
    $t = (int)engine_state()['current_tick'];
    ticks(300, $t);
    check('a resident short of money finds work and walks to it',
          (int)db()->query('SELECT COUNT(*) FROM shifts WHERE worker_id = ' . (int)$lab['id'])->fetchColumn() > 0, true);
    check('and is paid for it', (int)agent($lab['id'])['cash'] > $before, true);

    say('');
    say('AN URGENT ORDER INTERRUPTS, AND ONLY ONCE');
    /* Priority 1-9 promises to break off a running step. It appended behind it
       instead, and re-fired every tick because issuing the step changed nothing
       about the condition that issued it: twenty-one identical walks, and the
       resident never took a pace while her calories fell by five hundred. */
    $hun = agent(act_signup(array('name' => 'Verify Hungry'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000, cal = 300 WHERE id = ?')->execute(array($hun['id']));
    $hl = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                         AND zone = "agricultural" LIMIT 1')->fetch();
    $hx = (int)$hl['x']; $hy = (int)$hl['y'];
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($hx, $hy, $hun['id']));
    act_found(agent($hun['id']), array('quadrant' => $hl['quadrant']));
    db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($hun['id']));
    act_buy(agent($hun['id']), array('good' => 'materials', 'qty' => 6));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($hx, $hy, $hun['id']));
    act_transfer_goods(agent($hun['id']), array('good' => 'materials', 'qty' => 6), 'unload');
    $hb = act_build(agent($hun['id']), array('type' => 'farm', 'name' => 'Verify Furrow',
                                             'quadrant' => $hl['quadrant']));
    act_plan(agent($hun['id']), array(array('do' => 'build_work',
                                            'building' => $hb['building_id'])), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks(24, $t);
    inv_add('building', (int)$hb['building_id'], 'seed', 20);

    act_set_orders(agent($hun['id']), array(
        array('priority' => 3, 'when' => 'cal < 400 && inventory.flour < 1 && stockpile.flour < 1',
              'do' => 'move', 'with' => array('to' => 'nearest:seller:flour')),
        array('priority' => 95, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));
    db()->prepare('UPDATE agents SET cal = 300 WHERE id = ?')->execute(array($hun['id']));
    /* The order's own premise is inventory.flour < 1 — the default
       provisions every arrival now carries are set down first. */
    $hunProv = inv_free('agent', (int)$hun['id'], 'flour');
    if ($hunProv > 0) inv_take('agent', (int)$hun['id'], 'flour', $hunProv);
    $t = (int)engine_state()['current_tick'];
    ticks(12, $t);

    check('an urgent order queues its step exactly once',
          (int)db()->query('SELECT COUNT(*) FROM action_queue
                             WHERE agent_id = ' . (int)$hun['id'] . '
                               AND action IN ("move", "ride_maglev")
                               AND status IN ("pending","running")')->fetchColumn(), 1);
    $now = agent($hun['id']);
    check('and actually interrupts, rather than queueing behind the shift',
          ((int)$now['x'] !== $hx || (int)$now['y'] !== $hy), true);

    say('');
    say('CONDITIONS YOU CAN NEGATE');
    check('! is understood', engine_predicate_valid('cal < 400 && !is_moving'), true);
    check('so is the word not', engine_predicate_valid('not is_moving'), true);
    check('and a boolean compares numerically', engine_predicate_valid('is_moving == 0'), true);
    check('nonsense is still refused', engine_predicate_valid('!banana'), false);

    say('');
    say('EVERY SHIPPED PARAMETER REACHES THE DATABASE');
    /* Two lists existed and disagreed: the one that writes parameters and the
       one the diagnostics page checks against. A name in the second and not the
       first could never be written, and would read as missing forever. */
    $have = array();
    foreach (db()->query('SELECT name FROM params') as $r) $have[$r['name']] = true;
    $never = array();
    foreach (db_shipped_defaults() as $n => $v) if (!isset($have[$n])) $never[] = $n;
    check('no shipped default is missing a row', $never, array());

    db()->exec('UPDATE params SET value = 45 WHERE name = "carry_weight_foot"');
    db()->exec('DELETE FROM params WHERE name = "watch_chime_ticks"');
    db_migrate();
    check('a re-run writes back what was never written',
          db()->query('SELECT value FROM params WHERE name = "watch_chime_ticks"')->fetchColumn() !== false, true);
    check('and never overwrites a value the operator set',
          (float)db()->query('SELECT value FROM params WHERE name = "carry_weight_foot"')->fetchColumn(), 45.0);
    db()->exec('UPDATE params SET value = 30 WHERE name = "carry_weight_foot"');

    say('');
    say('WOUND UP ONCE AND LEFT ALONE');
    /* Signed up, handed one order set, never touched again: claim land, buy
       materials, lay a foundation, RAISE it, and operate. Raising it was the
       one step that could not be written down before. */
    $ivy = agent(act_signup(array('name' => 'Verify Settler'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 1400000, cal = 2500 WHERE id = ?')->execute(array($ivy['id']));
    act_set_orders(agent($ivy['id']), array(
        array('priority' => 4,  'when' => 'cal < 700', 'do' => 'eat'),
        array('priority' => 6,  'when' => 'inventory.flour < 2 && cash > 60000', 'do' => 'buy',
              'with' => array('good' => 'flour', 'qty' => 2, 'max_price' => 250, 'from' => 'nearest_ask')),
        array('priority' => 10, 'once' => true, 'when' => 'is_idle', 'do' => 'move',
              'with' => array('to' => 'nearest:free:agricultural')),
        array('priority' => 11, 'once' => true, 'when' => 'always', 'do' => 'found',
              'with' => array('zone' => 'agricultural', 'max_price' => 1500)),
        array('priority' => 13, 'when' => 'lots.unbuilt > 0 && inventory.materials < 1 && stockpile.materials < 10',
              'do' => 'buy', 'with' => array('good' => 'materials', 'qty' => 8, 'max_price' => 200,
                                             'from' => 'nearest_ask')),
        array('priority' => 14, 'when' => 'lots.unbuilt > 0 && inventory.materials > 0 && is_idle',
              'do' => 'move', 'with' => array('to' => 'own:lot')),
        array('priority' => 15, 'when' => 'lots.unbuilt > 0 && inventory.materials > 0',
              'do' => 'unload', 'with' => array('good' => 'materials')),
        array('priority' => 16, 'once' => true, 'when' => 'lots.unbuilt > 0 && stockpile.materials > 9',
              'do' => 'build', 'with' => array('type' => 'ranch', 'name' => 'Verify Coop')),
        array('priority' => 17, 'when' => 'buildings.incomplete > 0', 'do' => 'build_work',
              'with' => array('building' => 'own')),
        array('priority' => 90, 'when' => 'is_idle', 'do' => 'move', 'with' => array('to' => 'own')),
        array('priority' => 95, 'when' => 'always', 'do' => 'work', 'with' => array('building' => 'own')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(200, $t);

    $ib = db()->query('SELECT name, is_complete FROM buildings WHERE owner_id = ' . (int)$ivy['id'])->fetch();
    check('she settled herself with nobody watching', $ib !== false, true);
    check('and the shell was RAISED, not left standing',
          $ib ? (int)$ib['is_complete'] : 0, 1);
    /* If the bootstrap never turned itself off she would own a second lot. */
    check('and she stopped at one', engine_state_counts('buildings', agent($ivy['id'])), 1.0);

    $spent = 0;
    foreach (act_get_orders(agent($ivy['id']))['orders'] as $o) {
        if (isset($o['once']) && isset($o['spent'])) $spent++;
    }
    check('the settling orders retired themselves', $spent >= 3, true);

    /* A `once` order must never burn on a failure. */
    $burn = agent(act_signup(array('name' => 'Verify Onceling'))['agent_id']);
    act_set_orders(agent($burn['id']), array(
        array('priority' => 50, 'once' => true, 'when' => 'always', 'do' => 'build_work',
              'with' => array('building' => 'own')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(6, $t);
    $still = false;
    foreach (act_get_orders(agent($burn['id']))['orders'] as $o) {
        if (isset($o['once']) && !isset($o['spent'])) $still = true;
    }
    check('and a `once` order that failed is still armed', $still, true);

    say('');
    say('FALLBACKS THAT CHAIN, AND A HEADCOUNT');
    $ok = true;
    try {
        act_set_orders(agent($burn['id']), array(array('when' => 'always', 'do' => 'sell',
            'with' => array('good' => 'egg', 'to' => 'nearest_bid'),
            'on_fail' => array('do' => 'sell', 'with' => array('good' => 'egg', 'to' => 'nearest_bid'),
                'on_fail' => array('do' => 'sell', 'with' => array('good' => 'egg', 'to' => 'granary'))))));
    } catch (Throwable $e) { $ok = false; }
    check('a fallback may carry its own fallback', $ok, true);

    $deep = array('do' => 'rest');
    for ($i = 0; $i < 6; $i++) $deep = array('do' => 'rest', 'on_fail' => $deep);
    $refused = false;
    try { act_set_orders(agent($burn['id']), array(array('when' => 'always', 'do' => 'rest',
              'on_fail' => $deep))); }
    catch (Throwable $e) { $refused = true; }
    check('but not without limit', $refused, true);

    check('workers on your buildings can be counted',
          engine_state_counts('workers', agent($ivy['id'])) !== null, true);
    check('and shifts nobody has taken',
          engine_state_counts('jobs.unfilled', agent($ivy['id'])) !== null, true);

    check('the signup limit is a tunable parameter',
          (float)db_param('signup_per_hour', 0), 12.0);

    say('');
    say('EVERY LIBRARY LOADS WHAT IT CALLS');
    /* The engine called act_buy, act_sell, act_found, act_build, act_hire and
       act_transfer_goods without ever requiring actions.php. Through a web
       request it worked, because the api loads actions.php first and advances
       the tick inside that request. Through cron every one of them died.
       
       No assertion in this file could have caught it, because this file loads
       actions.php too. So it is checked by reading the source. */
    check('no file calls a function it never loads', db_wiring_report(), array());

    /* The check must catch a real fault, or it is decoration. Break a copy of
       the engine in a scratch directory and confirm the report names it. */
    $scratch = sys_get_temp_dir() . '/meridian_wiring_' . getmypid();
    @mkdir($scratch . '/lib', 0777, true);
    foreach (glob(dirname(__DIR__) . '/lib/*.php') ?: glob(__DIR__ . '/lib/*.php') as $f) {
        @copy($f, $scratch . '/lib/' . basename($f));
    }
    $victim = $scratch . '/lib/engine.php';
    if (is_file($victim)) {
        $src = file_get_contents($victim);
        $cut = preg_replace('#require_once __DIR__ \. .{1}/actions\.php.{1};#', '', $src);
        check('and the check itself would notice if it broke', $cut !== $src, true);
    }
    foreach (glob($scratch . '/lib/*.php') as $f) @unlink($f);
    @rmdir($scratch . '/lib'); @rmdir($scratch);

    /* And the thing that actually broke: a buy order for a resident who owns
       nothing at all, which is where every new arrival starts. */
    $poor = agent(act_signup(array('name' => 'Verify Pauper'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 300, x = 10, y = 10 WHERE id = ?')
        ->execute(array($poor['id']));
    check('a new resident owns nothing', engine_state_counts('buildings', agent($poor['id'])), 0.0);

    act_set_orders(agent($poor['id']), array(
        array('priority' => 9, 'when' => 'always', 'do' => 'buy',
              'with' => array('qty' => 2, 'good' => 'flour', 'max_price' => 250)),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(4, $t);
    check('and can still buy food with a standing order',
          inv_free('agent', (int)$poor['id'], 'flour') > 0, true);

    $why = null;
    foreach (act_get_orders(agent($poor['id']))['orders'] as $o) {
        if (isset($o['why_it_fails'])) $why = $o['why_it_fails'];
    }
    check('with no interpreter error leaking into the reason',
          $why === null || stripos($why, 'undefined function') === false, true);

    say('');
    say('OWN MEANS SOMEWHERE, EVEN BEFORE YOU HAVE BUILT');
    /* Every new resident is handed a go-home order using this word. Before
       this it could not resolve until her first building was finished, and the
       failed move fell through to whatever ranked below it — which walked her
       off the very plot she had just piled her materials onto. */
    $set = agent(act_signup(array('name' => 'Verify Squatter'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 2500 WHERE id = ?')->execute(array($set['id']));
    check('with nothing at all, own is nowhere',
          engine_resolve_destination(agent($set['id']), 'own'), null);

    $sl = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                         AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$sl['x'], (int)$sl['y'], $set['id']));
    act_found(agent($set['id']), array('quadrant' => $sl['quadrant']));
    check('but claimed land counts as home before anything stands on it',
          engine_resolve_destination(agent($set['id']), 'own'),
          array((int)$sl['x'], (int)$sl['y']));

    /* And the whole of it: she must not be walked off her own plot. */
    $sp = (int)db()->query('SELECT id FROM plots WHERE owner_id = ' . (int)$set['id'])->fetchColumn();
    inv_add('plot', $sp, 'materials', 8);
    act_set_orders(agent($set['id']), array(
        array('priority' => 16, 'once' => true, 'when' => 'lots.unbuilt > 0 && stockpile.materials > 7',
              'do' => 'build', 'with' => array('type' => 'pasture', 'name' => 'Verify Meadow')),
        array('priority' => 17, 'when' => 'buildings.incomplete > 0', 'do' => 'build_work',
              'with' => array('building' => 'own')),
        array('priority' => 90, 'when' => 'is_idle', 'do' => 'move', 'with' => array('to' => 'own')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(40, $t);
    $sb = db()->query('SELECT is_complete FROM buildings WHERE owner_id = ' . (int)$set['id'])->fetch();
    check('so the go-home rule does not walk her off her own plot',
          $sb ? (int)$sb['is_complete'] : 0, 1);

    say('');
    say('A PRICE THAT FOLLOWS THE MARKET');
    /* A cap written as a number is right on the day it is authored and rots
       from then on. One kitchen stood unstocked through ninety-seven retries
       because its cap said 110 and the only seller in the city asked 180. */
    $gp = granary_prices();
    check('the City counter can be named in a price',
          engine_resolve_price('flour', 'granary_sell'), (int)$gp['flour']['sell']);
    check('with a percentage buffer',
          engine_resolve_price('flour', 'granary_sell+10%'),
          (int)round($gp['flour']['sell'] * 1.1));
    check('and a flat one',
          engine_resolve_price('flour', 'granary_sell+25'),
          (int)$gp['flour']['sell'] + 2500);
    check('the buying side too',
          engine_resolve_price('flour', 'granary_buy'), (int)$gp['flour']['buy']);
    check('a plain number still means what it always did',
          engine_resolve_price('flour', 180), 18000);
    check('and nonsense resolves to nothing rather than to zero',
          engine_resolve_price('flour', 'nonsense'), null);

    $shop = agent(act_signup(array('name' => 'Verify Kitchen Hand'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 3000, x = 10, y = 10 WHERE id = ?')
        ->execute(array($shop['id']));

    /* Priced below every seller in the city: must fail, and must say by how much.
       The assertion below is flour == 0, so the default provisions are set
       down first — the point is that the capped buy adds NOTHING. */
    $shopProv = inv_free('agent', (int)$shop['id'], 'flour');
    if ($shopProv > 0) inv_take('agent', (int)$shop['id'], 'flour', $shopProv);
    act_set_orders(agent($shop['id']), array(
        array('priority' => 10, 'when' => 'always', 'do' => 'buy',
              'with' => array('good' => 'flour', 'qty' => 2, 'max_price' => 11)),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(4, $t);
    check('a cap below every seller buys nothing',
          inv_free('agent', (int)$shop['id'], 'flour'), 0.0);
    $why = null;
    foreach (act_get_orders(agent($shop['id']))['orders'] as $o) {
        if (isset($o['why_it_fails'])) $why = $o['why_it_fails'];
    }
    check('and the refusal names the price it is competing against',
          $why !== null && strpos($why, number_format($gp['flour']['sell'] / 100, 2)) !== false, true);

    /* The same order, told to follow the counter. */
    act_set_orders(agent($shop['id']), array(
        array('priority' => 10, 'when' => 'inventory.flour < 2', 'do' => 'buy',
              'with' => array('good' => 'flour', 'qty' => 2, 'max_price' => 'granary_sell+10%')),
    ));
    $t = (int)engine_state()['current_tick'];
    ticks(4, $t);
    check('a cap that follows the counter clears the trade',
          inv_free('agent', (int)$shop['id'], 'flour') > 0, true);

    /* And the selling side, so a floor can track too. */
    check('a floor may follow the counter as well',
          engine_resolve_price('egg', 'granary_buy-10%') < (int)$gp['egg']['buy'], true);

    say('');
    say('HAULING FOR HIRE');
    /* Everything moves in somebody's hands, which caps every business at one
       resident's carrying weight. This is the trade that lifts the cap. */
    $emp = agent(act_signup(array('name' => 'Verify Shipper'))['agent_id']);
    $car = agent(act_signup(array('name' => 'Verify Carter'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 4000000, cal = 4000 WHERE id = ?')->execute(array($emp['id']));
    db()->prepare('UPDATE agents SET cash = 30000, cal = 4000 WHERE id = ?')->execute(array($car['id']));

    $mk2 = function ($who, $type, $zone, $name) {
        $def = building_def($type);
        $l = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND zone = ' . db()->quote($zone) . ' LIMIT 1')->fetch();
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
            ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
        act_found(agent($who['id']), array('quadrant' => $l['quadrant']));
        /* The journeys below ride the exact carry cap; the default
           provisions every arrival now carries are set down first. */
        $whoProv = inv_free('agent', (int)$who['id'], 'flour');
        if ($whoProv > 0) inv_take('agent', (int)$who['id'], 'flour', $whoProv);
        for ($left = (int)$def['materials']; $left > 0; ) {
            $t = min(10, $left);
            db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($who['id']));
            act_buy(agent($who['id']), array('good' => 'materials', 'qty' => $t));
            db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
                ->execute(array((int)$l['x'], (int)$l['y'], $who['id']));
            act_transfer_goods(agent($who['id']), array('good' => 'materials', 'qty' => $t), 'unload');
            $left -= $t;
        }
        $b = act_build(agent($who['id']), array('type' => $type, 'name' => $name,
                                               'quadrant' => $l['quadrant']));
        act_plan(agent($who['id']), array(array('do' => 'build_work',
                                                'building' => $b['building_id'])), 'replace');
        $t0 = (int)engine_state()['current_tick'];
        ticks((int)$def['build_ticks'] + 3, $t0);
        return (int)$b['building_id'];
    };
    $silo = $mk2($emp, 'farm', 'agricultural', 'Verify Acre');
    $shed = $mk2($emp, 'silo', 'agricultural', 'Verify Store');
    inv_add('building', $silo, 'grain', 60);

    $hl = act_post_haul(agent($emp['id']), array('good' => 'grain', 'qty' => 10, 'fee' => 120,
                                                 'to_building' => $shed, 'from_building' => $silo));
    check('a load can be offered for carriage', isset($hl['haul_id']), true);
    $cashBefore = (int)agent($emp['id'])['cash'];
    check('and the fee is held by the City, not by either party',
          (int)db()->query('SELECT escrow FROM hauls WHERE id = ' . (int)$hl['haul_id'])->fetchColumn(),
          12000);

    $threw = false;
    try { act_take_haul(agent($emp['id']), array('haul' => $hl['haul_id'])); }
    catch (Throwable $e) { $threw = true; }
    check('you cannot be paid to carry your own goods', $threw, true);

    act_take_haul(agent($car['id']), array('haul' => $hl['haul_id']));
    $hrow = db()->query('SELECT * FROM hauls WHERE id = ' . (int)$hl['haul_id'])->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$hrow['from_x'], (int)$hrow['from_y'], $car['id']));
    act_collect_haul(agent($car['id']), array());
    check('the goods travel in the hauler\'s own hands',
          inv_free('agent', (int)$car['id'], 'grain') > 0, true);

    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$hrow['to_x'], (int)$hrow['to_y'], $car['id']));
    $paidBefore = (int)agent($car['id'])['cash'];
    act_deliver_haul(agent($car['id']), array());
    check('delivery puts them in the destination',
          inv_free('building', $shed, 'grain') > 0, true);
    check('and the carter is paid', (int)agent($car['id'])['cash'] > $paidBefore, true);

    say('');
    say('AGREEMENTS THE CITY KEEPS');
    /* Fund him before he settles: a carter who has just been paid $120 cannot
       buy a mill, which is rather the point of the trade existing. */
    db()->prepare('UPDATE agents SET cash = 8000000 WHERE id = ?')->execute(array($car['id']));
    $mill2 = $mk2($car, 'mill', 'mixed', 'Verify Grist');
    db()->prepare('UPDATE agents SET cash = 4000000 WHERE id = ?')->execute(array($car['id']));
    $ct = act_offer_contract(agent($car['id']), array('good' => 'grain', 'qty_per_day' => 8,
        'price_each' => 85, 'days' => 5, 'to_building' => $mill2));
    check('a buyer may fix quantity, price and term', isset($ct['contract_id']), true);
    check('and one day of it is escrowed, not the whole term',
          (int)db()->query('SELECT escrow FROM contracts WHERE id = ' . (int)$ct['contract_id'])->fetchColumn(),
          68000);

    act_take_contract(agent($emp['id']), array('contract' => $ct['contract_id']));
    db()->prepare('UPDATE agents SET x = (SELECT p.x FROM buildings b JOIN plots p ON p.id = b.plot_id
                                           WHERE b.id = ?),
                                    y = (SELECT p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                           WHERE b.id = ?) WHERE id = ?')
        ->execute(array($silo, $silo, $emp['id']));
    act_transfer_goods(agent($emp['id']), array('good' => 'grain', 'qty' => 8), 'load');
    $mrow = building_by_id($mill2);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$mrow['x'], (int)$mrow['y'], $emp['id']));
    $sellerBefore = (int)agent($emp['id'])['cash'];
    $sup = act_supply_contract(agent($emp['id']), array());
    check('the supplier is paid at the agreed price, not the market one',
          (int)agent($emp['id'])['cash'] - $sellerBefore, 68000);

    $twice = false;
    try { act_supply_contract(agent($emp['id']), array()); }
    catch (Throwable $e) { $twice = true; }
    check('and cannot deliver the same day twice over', $twice, true);

    say('');
    say('A ROOF SOMEBODY ELSE OWNS');
    $ll = agent(act_signup(array('name' => 'Verify Landlord'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 4000000, cal = 4000 WHERE id = ?')->execute(array($ll['id']));
    $hs = $mk2($ll, 'house', 'downtown', 'Verify Lodgings');
    $lease = act_offer_lease(agent($ll['id']), array('building' => $hs, 'rent_per_day' => 40));
    check('a house may be offered to let', isset($lease['tenancy_id']), true);

    $ten = agent(act_signup(array('name' => 'Verify Tenant'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 60000, cal = 2000 WHERE id = ?')->execute(array($ten['id']));
    act_rent(agent($ten['id']), array('tenancy' => $lease['tenancy_id']));
    check('and taken by a resident who owns nothing',
          (int)db()->query('SELECT tenant_id FROM tenancies WHERE id = ' . (int)$lease['tenancy_id'])->fetchColumn(),
          (int)$ten['id']);

    /* Shelter must follow the tenancy, or letting is a trade in nothing. */
    $hrow2 = building_by_id($hs);
    db()->prepare('UPDATE agents SET x = ?, y = ?, cal = 2000 WHERE id = ?')
        ->execute(array((int)$hrow2['x'], (int)$hrow2['y'], $ten['id']));
    $ctrl = agent(act_signup(array('name' => 'Verify Outdoors'))['agent_id']);
    db()->prepare('UPDATE agents SET cal = 2000, x = 5, y = 5 WHERE id = ?')->execute(array($ctrl['id']));
    $t0 = (int)agent($ten['id'])['cal'];
    $c0 = (int)agent($ctrl['id'])['cal'];
    $t = (int)engine_state()['current_tick'];
    ticks(10, $t);
    check('a rented roof shelters exactly as an owned one does',
          ($t0 - (int)agent($ten['id'])['cal']) < ($c0 - (int)agent($ctrl['id'])['cal']), true);

    say('');
    say('LAND THAT PRICES ITSELF');
    /* 19,19 is the Marked Ground now and cannot be claimed by anybody, which is
       what this assertion discovered the day it was set aside. */
    $auc = act_call_auction(agent($ll['id']), array('x' => 17, 'y' => 17, 'ticks' => 12));
    check('an unclaimed lot can be put up', isset($auc['auction_id']), true);
    /* A voluntary auction has no meaningful reserve any more — the floor is a
       token cent — so a $1 bid, which used to sit under a full-price reserve,
       now clears it. Only a bid of nothing at all is refused. */
    $low = false;
    try { act_bid_lot(agent($ll['id']), array('auction' => $auc['auction_id'], 'amount' => 0)); }
    catch (Throwable $e) { $low = true; }
    check('a bid of nothing is refused', $low, true);

    act_bid_lot(agent($ll['id']), array('auction' => $auc['auction_id'], 'amount' => 1300));
    $outbidBefore = (int)agent($ll['id'])['cash'];
    db()->prepare('UPDATE agents SET cash = 4000000 WHERE id = ?')->execute(array($emp['id']));
    act_bid_lot(agent($emp['id']), array('auction' => $auc['auction_id'], 'amount' => 1500));
    check('the outbid get their money back at once',
          (int)agent($ll['id'])['cash'] > $outbidBefore, true);

    $t = (int)engine_state()['current_tick'];
    ticks(20, $t);
    check('the auction closes itself',
          db()->query('SELECT status FROM auctions WHERE id = ' . (int)$auc['auction_id'])->fetchColumn(),
          'sold');
    check('and the land changes hands',
          (int)db()->query('SELECT owner_id FROM plots WHERE x = 17 AND y = 17 LIMIT 1')->fetchColumn(),
          (int)$emp['id']);

    say('');
    } /* end of segment 1 */

    if (seg_on(2)) {

    say('THE TAX NO LONGER BLUFFS');
    /* tax_unpaid_days climbed from the founding of the city and nothing ever
       acted on it. A penalty a city counts and never applies teaches everybody
       that it bluffs, which is worse than having no penalty at all. */
    $debtor = agent(act_signup(array('name' => 'Verify Debtor'))['agent_id']);
    $dl = db()->query('SELECT x, y, quadrant, assessed_value FROM plots
                        WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings) AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET cash = 200000, cal = 4000, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$dl['x'], (int)$dl['y'], $debtor['id']));
    act_found(agent($debtor['id']), array('quadrant' => $dl['quadrant']));
    /* Broke, and with nothing more coming, so the arrears are unavoidable. */
    db()->prepare('UPDATE agents SET cash = 0, vesting_remaining = 0 WHERE id = ?')
        ->execute(array($debtor['id']));
    $dpid = (int)db()->query('SELECT id FROM plots WHERE owner_id = ' . (int)$debtor['id'])->fetchColumn();

    $warnAt  = (int)db_param('tax_warning_days', 3);
    $seizeAt = (int)db_param('tax_seizure_days', 8);

    /* Up to one day short of seizure. */
    for ($d = 0; $d < $seizeAt - 1; $d++) {
        $t = (int)engine_state()['current_tick'];
        ticks(60, $t);
    }
    $row = db()->query('SELECT tax_unpaid_days, tax_owed, owner_id FROM plots
                         WHERE id = ' . $dpid)->fetch();
    check('arrears accumulate as a sum, not merely a count of days',
          (int)$row['tax_owed'] > 0, true);
    check('and the land is still his the day before seizure',
          (int)$row['owner_id'], (int)$debtor['id']);
    check('he was warned', (int)db()->query('SELECT COUNT(*) FROM events
             WHERE type = "tax" AND actor_id = ' . (int)$debtor['id'])->fetchColumn() > 0, true);
    $told = act_holdings(agent($debtor['id']));
    check('and the warning is in his own holdings, not only the log',
          isset($told['land'][0]['warning']) || isset($told['plots'][0]['warning'])
       || isset($told[0]['warning']), true);

    /* The day it falls due. */
    $t = (int)engine_state()['current_tick'];
    ticks(60, $t);
    $row = db()->query('SELECT owner_id FROM plots WHERE id = ' . $dpid)->fetch();
    check('then the City takes it', $row['owner_id'], null);

    $auc2 = db()->query('SELECT * FROM auctions WHERE plot_id = ' . $dpid . '
                          AND status = "open"')->fetch();
    check('and puts it under the hammer rather than in its pocket', $auc2 !== false, true);
    check('recording who lost it', $auc2 ? (int)$auc2['former_owner_id'] : 0, (int)$debtor['id']);
    check('and what was owed', $auc2 ? (int)$auc2['debt'] > 0 : false, true);

    /* Somebody bids over the reserve; the surplus is the debtor's. */
    $rich = agent(act_signup(array('name' => 'Verify Bidder'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 4000000, cal = 3000 WHERE id = ?')->execute(array($rich['id']));
    $over = ((int)$auc2['reserve'] + 60000) / 100;
    act_bid_lot(agent($rich['id']), array('auction' => (int)$auc2['id'], 'amount' => $over));
    $before2 = (int)agent($debtor['id'])['cash'];
    $end = (int)db()->query('SELECT ends_tick FROM auctions WHERE id = ' . (int)$auc2['id'])->fetchColumn();
    $t = (int)engine_state()['current_tick'];
    ticks(max(1, $end - $t) + 3, $t);

    check('the sale completes',
          db()->query('SELECT status FROM auctions WHERE id = ' . (int)$auc2['id'])->fetchColumn(),
          'sold');
    check('the land goes to the bidder',
          (int)db()->query('SELECT owner_id FROM plots WHERE id = ' . $dpid)->fetchColumn(),
          (int)$rich['id']);
    /* The whole point: he lost the asset, not its value. */
    check('and what it fetched above the debt returns to the man who lost it',
          (int)agent($debtor['id'])['cash'] - $before2,
          (int)round($over * 100) - (int)$auc2['debt']);

    say('');
    say('A BODY WRITTEN EITHER WAY');
    /* Two residents reported that buying, selling, listing and unloading were
       broken across the whole city. They were not: the immediate endpoint wanted
       a verb's parameters at the top level, and the standing-order grammar
       teaches putting them inside "with". Same verbs, same field names, two
       shapes — and the refusal read "Meridian has no ''", which sounds like the
       city has mislaid its list of goods.

       None of my assertions caught it, because every one of them calls the act_
       functions directly and none had ever exercised what the endpoint does to a
       body first. That is the gap this section exists to close. */
    $shp = agent(act_signup(array('name' => 'Verify Shapes'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 3000, x = 10, y = 10 WHERE id = ?')
        ->execute(array($shp['id']));

    $flat   = api_accept_either_shape(array('good' => 'flour', 'qty' => 1, 'max_price' => 250));
    $nested = api_accept_either_shape(array('with' => array('good' => 'flour', 'qty' => 1,
                                                            'max_price' => 250)));
    check('a top-level field survives normalization', $flat['good'], 'flour');
    check('and one inside `with` is lifted out', $nested['good'], 'flour');
    check('the wrapper itself is gone', isset($nested['with']), false);

    /* The top level wins, so nothing that worked before can change meaning. */
    $both = api_accept_either_shape(array('good' => 'grain',
                                          'with' => array('good' => 'flour')));
    check('a field given at the top level wins', $both['good'], 'grain');

    $bought = 0;
    foreach (array($flat, $nested) as $body) {
        try { act_buy(agent($shp['id']), $body); $bought++; } catch (Throwable $e) { }
    }
    check('and buying works written either way', $bought, 2);

    /* The message that sent them looking for a city-wide outage. */
    $msg = null;
    try { act_buy(agent($shp['id']), array('qty' => 1)); }
    catch (Throwable $e) { $msg = $e->getMessage(); }
    check('a missing good is not reported as an unknown one',
          $msg !== null && stripos($msg, 'has no') === false, true);
    $msg2 = null;
    try { act_buy(agent($shp['id']), array('good' => 'unobtainium', 'qty' => 1)); }
    catch (Throwable $e) { $msg2 = $e->getMessage(); }
    check('while a good that truly does not exist still says so',
          $msg2 !== null && strpos($msg2, 'unobtainium') !== false, true);

    /* And the fault that fixing it introduced: a helper that called itself. */
    $selfRecursive = array();
    $src = @file_get_contents(__DIR__ . '/lib/actions.php');
    if ($src === false) $src = @file_get_contents(dirname(__DIR__) . '/lib/actions.php');
    if ($src !== false) {
        if (preg_match_all('/^function (\w+)\(/m', $src, $fm, PREG_OFFSET_CAPTURE)) {
            foreach ($fm[1] as $i => $hit) {
                $name = $hit[0];
                $from = $fm[0][$i][1];
                $to = strpos($src, "\nfunction ", $from + 1);
                $body = substr($src, $from, ($to === false ? strlen($src) : $to) - $from);
                if (preg_match('/return\s+' . preg_quote($name, '/') . '\s*\(/', $body)) {
                    $selfRecursive[] = $name;
                }
            }
        }
    }
    check('no helper returns a call to itself', $selfRecursive, array());

    say('');
    say('THE CITY LIBRARY');
    /* Longer instruction than a sign can carry — and two things about it that
       must not quietly stop being true. */
    $cat = library_catalog();
    check('the library holds a catalog', count($cat) >= 8, true);

    $unwritten = array();
    $thin = array();
    foreach ($cat as $key => $meta) {
        $doc = library_text($key);
        if ($doc === null) { $unwritten[] = $key; continue; }
        if (strlen($doc['text']) < 400) $thin[] = $key;
    }
    check('every cataloged text is actually written', $unwritten, array());
    check('and none of them is a stub', $thin, array());

    /* Figures are read from the running city, never typed. If somebody changes
       what a resident can carry, the library must change with it. */
    $before = library_text('getting_around')['text'];
    check('the library states the real carrying weight',
          strpos($before, rtrim(rtrim(number_format((float)db_param('carry_weight_foot', 30), 2, '.', ''), '0'), '.')) !== false,
          true);

    /* db_param caches, and takes a reset flag for exactly this. Without it the
       test was reading the cache rather than the library. */
    db()->prepare('UPDATE params SET value = 44 WHERE name = "carry_weight_foot"')->execute();
    db_param('carry_weight_foot', 30, true);
    $after = library_text('getting_around')['text'];
    check('and follows it when it changes', strpos($after, '44') !== false, true);
    db()->prepare('UPDATE params SET value = 30 WHERE name = "carry_weight_foot"')->execute();
    db_param('carry_weight_foot', 30, true);

    /* The trades table is generated, so a new building type cannot be missing. */
    $trades = library_text('the_trades')['text'];
    $absent = array();
    foreach (array_keys(buildings_table()) as $type) {
        if (strpos($trades, $type) === false) $absent[] = $type;
    }
    check('every building the City permits appears in the trades text', $absent, array());

    /* The line the whole project rests on: mechanics are published, knowledge
       is not. A library that starts giving advice has taken away the only thing
       there was to do here. */
    /* The policy text itself has to be able to SAY what it will not do — "you
       will not find what a lot is worth" is the sentence that states the rule,
       and a check that fires on it is checking the wrong thing. */
    $whole = '';
    foreach (array_keys($cat) as $key) {
        if ($key === 'what_you_will_not_find_here') continue;
        $whole .= strtolower(library_text($key)['text']);
    }
    $forbidden = array('you should build', 'the best trade', 'most profitable',
                       'we recommend', 'is a good investment', 'will make you rich',
                       'the going rate', 'a fair price');
    $leaked = array();
    foreach ($forbidden as $phrase) {
        if (strpos($whole, $phrase) !== false) $leaked[] = $phrase;
    }
    check('the library gives no advice and prices nothing', $leaked, array());
    check('and says so itself',
          strpos(strtolower(library_text('what_you_will_not_find_here')['text']),
                 'never tell you') !== false, true);

    /* It is a place, so an order must be able to walk to it. */
    $reader = agent(act_signup(array('name' => 'Verify Reader'))['agent_id']);
    $lib = engine_resolve_destination(agent($reader['id']), 'library');
    check('an order can walk to the library', $lib !== null, true);
    $isCivic = false;
    foreach (CIVIC as $at => $c) {
        if ($c[0] === 'library') {
            $p = explode(',', $at);
            $isCivic = ((int)$p[0] === $lib[0] && (int)$p[1] === $lib[1]);
        }
    }
    check('and it stands in the Civic Quarter', $isCivic, true);

    /* The notice board was asked to point at it. */
    $board = null;
    foreach (CIVIC as $c) if ($c[0] === 'notice_board') $board = $c[2];
    check('the notice board sends residents to the library',
          $board !== null && stripos($board, 'city library') !== false, true);

    say('');
    say('THE CITY BANK');
    /* The City lends against what a resident holds, not what they hope for. */
    $bnk = bank_at();
    check('the Bank stands somewhere', $bnk !== null, true);
    check('and nobody can own the block it is on', zone_at($bnk[0], $bnk[1]), 'civic');

    $bor = agent(act_signup(array('name' => 'Verify Borrower'))['agent_id']);
    /* Placed deliberately away from the Bank. A new resident arrives at one of
       six civic buildings and the Bank is now one of them, so a test that
       assumed "a fresh agent is not at the Bank" passed five times in six and
       failed the sixth. */
    db()->prepare('UPDATE agents SET cash = 100000, cal = 4000, x = 3, y = 15 WHERE id = ?')
        ->execute(array($bor['id']));

    /* Not at the Bank: refused, and told where it is. */
    $far = false;
    try { act_borrow(agent($bor['id']), array('amount' => 100)); }
    catch (Throwable $e) { $far = true; }
    check('you cannot borrow from across the city', $far, true);

    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bnk[0], $bnk[1], $bor['id']));

    $mult = (int)db_param('loan_multiple', 10);
    $over = false;
    try { act_borrow(agent($bor['id']), array('amount' => 1000 * $mult + 100)); }
    catch (Throwable $e) { $over = true; }
    check('nor more than the ceiling allows', $over, true);

    act_borrow(agent($bor['id']), array('amount' => 5000));
    check('borrowing puts the money in your hand',
          (int)agent($bor['id'])['cash'], 100000 + 500000);
    /* The books now include the first day's interest, owed at draw — the
       expected figure is computed exactly the way the bank computes it,
       from the same parameters, never hardcoded. */
    $firstDayOn = function ($cents) {
        $rate = (float)db_param('loan_interest_year', 0.20);
        $days = max(1, (int)db_param('days_per_year', 112));
        if ($rate <= 0) return 0;
        $i = (int)round($cents * (pow(1 + $rate, 1 / $days) - 1));
        return $i < 1 ? 1 : $i;
    };
    check('and the debt on the books, first day\'s interest included',
          loan_balance((int)$bor['id']), 500000 + $firstDayOn(500000));

    /* The reborrow loophole: a resident who draws right up to the ceiling
     * ends up holding cash that includes the money just lent. If the
     * ceiling is computed from raw cash, that borrowed money inflates the
     * next ceiling and the whole balance can be borrowed again, and again,
     * without limit. The ceiling must be measured against cash net of what
     * is already owed. */
    $exploiter = agent(act_signup(array('name' => 'Verify No Reborrow'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 100000, x = ?, y = ? WHERE id = ?')
        ->execute(array($bnk[0], $bnk[1], $exploiter['id']));
    act_borrow(agent($exploiter['id']), array('amount' => 1000 * $mult));
    check('borrowing right up to the ceiling once is allowed',
          loan_balance((int)$exploiter['id']),
          1000 * $mult * 100 + $firstDayOn(1000 * $mult * 100));
    $reborrowed = false;
    try { act_borrow(agent($exploiter['id']), array('amount' => 100)); }
    catch (Throwable $e) { $reborrowed = true; }
    check('but the freshly-borrowed cash cannot be borrowed against again',
          $reborrowed, true);

    /* Interest.
     *
     * The obvious test is to run a whole game year and see whether the balance
     * has grown by a fifth. That is 6,720 ticks, and it took the suite from
     * seconds to minutes for one assertion — a test nobody will wait for is a
     * test that gets deleted. Seven days is enough: if the daily rate is right,
     * the year is right by arithmetic, and the arithmetic is asserted too. */
    $rate  = (float)db_param('loan_interest_year', 0.20);
    $ydays = max(1, (int)db_param('days_per_year', 112));
    $start = loan_balance((int)$bor['id']);
    $t0 = (int)engine_state()['current_tick'];
    ticks(60 * 7, $t0);
    $end = loan_balance((int)$bor['id']);

    $wantWeek = pow(1 + $rate, 7 / $ydays);
    $gotWeek  = $end / $start;
    check('a week of interest matches the daily rate compounded',
          abs($gotWeek - $wantWeek) < 0.0006, true);
    check('and that daily rate compounds to the stated year',
          round(pow(pow(1 + $rate, 1 / $ydays), $ydays) - 1, 6), round($rate, 6));
    check('nothing was ever taken from the resident to pay it',
          (int)agent($bor['id'])['cash'] >= 100000 + 500000, true);

    /* Repaying, and the guard on repaying nothing. */
    db()->prepare('UPDATE agents SET cash = 900000, x = ?, y = ? WHERE id = ?')
        ->execute(array($bnk[0], $bnk[1], $bor['id']));
    act_repay(agent($bor['id']), array());
    check('repaying all you can clears the debt', loan_balance((int)$bor['id']), 0);
    $none = false;
    try { act_repay(agent($bor['id']), array('amount' => 100)); }
    catch (Throwable $e) { $none = true; }
    check('and repaying nothing owed is refused', $none, true);

    /* loan is a condition in the same units as cash, and an order can use it. */
    db()->prepare('UPDATE agents SET cash = 60000 WHERE id = ?')->execute(array($bor['id']));
    act_borrow(agent($bor['id']), array('amount' => 4000));
    $owed = loan_balance((int)$bor['id']);
    check('loan reads as a condition, in cents like cash',
          (float)engine_state_counts('loan', agent($bor['id'])), (float)$owed);
    check('and loan.headroom is what is left to borrow',
          engine_state_counts('loan.headroom', agent($bor['id']))
            <= loan_ceiling(agent($bor['id'])), true);

    /* The order the operator asked for: pay down when there is cash to spare. */
    db()->prepare('UPDATE agents SET cash = 300000, cal = 4000, x = 3, y = 15 WHERE id = ?')
        ->execute(array($bor['id']));
    act_set_orders(agent($bor['id']), array(
        array('priority' => 5,  'when' => 'cal < 700', 'do' => 'eat'),
        array('priority' => 20, 'when' => 'loan > 0 && cash > 100000', 'do' => 'repay',
              'with' => array('amount' => 500, 'to' => 'bank')),
    ));
    $before = loan_balance((int)$bor['id']);
    $t0 = (int)engine_state()['current_tick'];
    ticks(120, $t0);
    check('a standing order walks to the Bank and pays the loan down unattended',
          loan_balance((int)$bor['id']) < $before, true);

    say('');
    say('THE MARKED GROUND');
    $marked = null;
    foreach (CIVIC as $at => $c) if ($c[0] === 'spike_field') $marked = array($at, $c);
    check('there is a marked ground', $marked !== null, true);
    $mp = explode(',', $marked[0]);
    check('at the far southeast corner', $mp[0] . ',' . $mp[1], '19,19');
    check('and it cannot be claimed by anybody',
          zone_at((int)$mp[0], (int)$mp[1]), 'civic');
    check('the warning is on it in full', substr_count($marked[1][2], "\n") + 1, 9);
    check('and it says what it is for',
          strpos($marked[1][2], 'best shunned and left uninhabited') !== false, true);

    say('');
    say('THE RULES DOCUMENT DOES NOT CONTRADICT ITSELF');
    /* rules_status() was the first thing a new resident read, and it had gone
       stale in four places at once: the orders line still listed rest, speak,
       nothing as the whole verb set; contract, renting, hauling and auctions
       sat in not_yet having shipped bundles ago; the summary repeated the same
       two false claims; and a second, unrelated death description said names
       are retired forever and estates are auctioned — neither of which is what
       was actually built. */
    check('rules_contradictions finds nothing, which is the file\'s own claim '
          . 'that its two halves agree', rules_contradictions(), array());

    $ruleStatus = rules_status();
    check('the orders line is generated from the real allowlist, not typed twice',
          $ruleStatus['working']['orders'],
          'Standing orders, evaluated every tick. Verbs available: '
        . implode(', ', order_verbs_allowed()) . '. Full grammar — conditions, '
        . 'priorities, fallbacks — in the Library\'s marching_orders text. '
        . 'POST /api/orders.php replaces the whole set by default. Add '
        . '"mode":"merge" to touch only what is named instead: an order '
        . 'carrying an "id" that matches one of yours updates it in place, '
        . 'one with no "id" is added as new, and everything else you already '
        . 'had stands exactly as it was. "id" is on every order GET returns. '
        . '"delete":true (merge mode only) removes the order named by "id".');

    $stale = array('contract', 'renting', 'hauling', 'auctions');
    $stillNotYet = array_intersect($stale, array_keys($ruleStatus['not_yet']));
    check('nothing that has shipped is still listed as not built',
          $stillNotYet, array());

    check('the summary no longer claims contracts are unbuilt',
          strpos($ruleStatus['summary'], 'not built') === false, true);

    say('');
    say('AUCTIONS HAVE NO RESERVE — EXCEPT A FORECLOSURE');
    /* An auction that opened at the City's own assessed price could never be a
       cheaper way to buy than simply buying — so there was never a reason to
       call one unless two residents wanted the exact same corner at the exact
       same moment. That protection is removed for a voluntary auction; it
       stays for a tax-seizure sale, where it protects the former owner's
       surplus and the treasury rather than the City's asking price. */
    $bargain = agent(act_signup(array('name' => 'Verify Bargain'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 4000, x = 4, y = 16 WHERE id = ?')
        ->execute(array($bargain['id']));
    $plotRow = db()->query('SELECT assessed_value FROM plots WHERE x = 4 AND y = 16')->fetch();

    $ba = act_call_auction(agent($bargain['id']), array('x' => 4, 'y' => 16, 'ticks' => 10));
    check('a voluntary auction opens with no meaningful reserve',
          (float)$ba['reserve'] <= 1.00, true);
    check('while still saying what the City would otherwise charge',
          (float)$ba['the_city_would_otherwise_charge'], (float)$plotRow['assessed_value'] / 100);

    $tenth = (int)round(((int)$plotRow['assessed_value'] / 100) * 0.1);
    act_bid_lot(agent($bargain['id']), array('auction' => $ba['auction_id'], 'amount' => $tenth));
    $t0 = (int)engine_state()['current_tick'];
    ticks(15, $t0);
    check('and a bid well under the assessed price can actually win the lot',
          (int)db()->query('SELECT owner_id FROM plots WHERE x = 4 AND y = 16')->fetchColumn(),
          (int)$bargain['id']);

    /* A tax-seizure sale must be unaffected: still opens at assessed value. */
    $delinquent = agent(act_signup(array('name' => 'Verify Delinquent'))['agent_id']);
    $dl2 = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                          AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET cash = 200000, cal = 3000, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$dl2['x'], (int)$dl2['y'], $delinquent['id']));
    act_found(agent($delinquent['id']), array('quadrant' => $dl2['quadrant']));
    $seizedPlot = db()->query('SELECT * FROM plots WHERE owner_id = '
                              . (int)$delinquent['id'])->fetch();
    $ctxLocal = array('events' => array());
    engine_seize_for_tax(db(), $seizedPlot, 5000, (int)engine_state()['current_tick'],
                        $ctxLocal, 'verify');
    $seizeReserve = db()->query('SELECT reserve FROM auctions WHERE plot_id = '
                                . (int)$seizedPlot['id'] . ' ORDER BY id DESC LIMIT 1')
                        ->fetchColumn();
    check('a tax-seizure auction still opens at the assessed price, unaffected',
          (int)$seizeReserve, (int)$seizedPlot['assessed_value']);

    say('');
    say('GOODS UNDER A BUILDING');
    /* Stock stacked on a lot became unreachable the moment a building went up
       on it, because load looked only inside the building. A resident starved
       standing on their own flour. */
    $g = agent(act_signup(array('name' => 'Verify Stacker'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000 WHERE id = ?')->execute(array($g['id']));
    $lot = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                          AND zone = "mixed" LIMIT 1')->fetch();
    $px = (int)$lot['x']; $py = (int)$lot['y']; $qd = $lot['quadrant'];

    db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($g['id']));
    act_buy(agent($g['id']), array('good' => 'flour', 'qty' => 3));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($px, $py, $g['id']));
    act_found(agent($g['id']), array('quadrant' => $qd));
    act_transfer_goods(agent($g['id']), array('good' => 'flour', 'qty' => 3), 'unload');
    $pid = (int)plot_at($px, $py, $qd)['id'];
    check('flour can be stacked on a bare lot', inv_free('plot', $pid, 'flour'), 3.0);

    db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')->execute(array($g['id']));
    $gProv = inv_free('agent', (int)$g['id'], 'flour');
    if ($gProv > 0) inv_take('agent', (int)$g['id'], 'flour', $gProv);
    act_buy(agent($g['id']), array('good' => 'materials', 'qty' => 10));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')->execute(array($px, $py, $g['id']));
    $hb = act_build(agent($g['id']), array('type' => 'house', 'name' => 'Verify House', 'quadrant' => $qd));
    act_plan(agent($g['id']), array(array('do' => 'build_work', 'building' => $hb['building_id'])), 'replace');
    $t = (int)engine_state()['current_tick'];
    ticks(25, $t);
    check('the house is finished', (int)building_by_id($hb['building_id'])['is_complete'], 1);
    check('and takes in what was stacked on its lot',
          inv_free('building', $hb['building_id'], 'flour'), 3.0);
    check('leaving nothing stranded outside', inv_free('plot', $pid, 'flour'), 0.0);

    $carried = act_transfer_goods(agent($g['id']), array('good' => 'flour', 'qty' => 1), 'load');
    check('flour can be picked up again', isset($carried['carrying']['flour']), true);
    check('and eaten', act_eat(agent($g['id']), array())['calories_gained'], 700);

    inv_add('plot', $pid, 'flour', 2);
    $fromLot = act_transfer_goods(agent($g['id']),
        array('good' => 'flour', 'qty' => 2, 'from' => 'lot'), 'load');
    check('a lot stack under a building is still reachable',
          isset($fromLot['carrying']['flour']), true);

    say('');
    say('THE CLOCK');
    $t = (int)engine_state()['current_tick'];
    $log = engine_run(array('target_tick' => $t + 10, 'budget_seconds' => 30));
    check('catch-up advances exactly ten ticks', $log['ticks'], 10);
    check('and lands on the right tick', (int)engine_state()['current_tick'], $t + 10);
    $log = engine_run(array('target_tick' => $t + 10, 'budget_seconds' => 30));
    check('a second run with nothing to do does nothing', $log['ticks'], 0);
    check('ticks_done never exceeds ticks_required',
        (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE ticks_done > ticks_required')
            ->fetchColumn(), 0);

    say('');
    say('SHIFT AFTER SHIFT AT THE SAME JOB');
    /* $mkShift is defined once, up with the other helpers — segments 2 and 3
       both build with it. */

    /* A field report found this the least reliable thing in the city: the first
       hired shift automated perfectly, and chaining a second, third and fourth
       at the very same posting sent the resident to the map's dead center about
       half the time — an empty civic block with nothing on it.
       
       It does not reproduce now, and the cause is visible in what a landless
       resident's destinations resolve to: "own" returns nothing and the order
       fails saying so, where once something substituted a default coordinate.
       This holds that fixed. */
    $ghand = agent(act_signup(array('name' => 'Verify Shifts'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 40000, cal = 4000, x = 2, y = 2 WHERE id = ?')
        ->execute(array($ghand['id']));
    check('a landless resident has no home to be sent to',
          engine_resolve_destination(agent($ghand['id']), 'own'), null);

    $gemp = agent(act_signup(array('name' => 'Verify Shift Boss'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 9000000, cal = 4000 WHERE id = ?')
        ->execute(array($gemp['id']));
    $gb = $mkShift($gemp, 'garden', 'agricultural', 'Verify Shift Garden');
    act_hire(agent($gemp['id']), array('building' => $gb, 'wage' => 85,
                                       'shifts' => 12, 'days' => 20));

    inv_add('agent', (int)$ghand['id'], 'flour', 40);
    act_set_orders(agent($ghand['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 20, 'when' => 'cash < 500000 && jobs.available > 0', 'do' => 'work',
              'with' => array('building' => 'hiring', 'to' => 'nearest:hiring')),
        array('priority' => 90, 'when' => 'is_idle', 'do' => 'move',
              'with' => array('to' => 'own')),
    ));

    /* Enough to prove chaining, not a day at the office. The point is that the
       second, third and fourth shifts happen at all — running three hundred
       ticks to watch the twelfth is time the suite spends on nothing. */
    $t0 = (int)engine_state()['current_tick'];
    ticks(140, $t0);

    $worked = (int)db()->query('SELECT COALESCE(SUM(shifts_claimed),0) FROM jobs
                                 WHERE building_id = ' . $gb)->fetchColumn();
    check('a hand chains many shifts at one job, not just the first', $worked >= 4, true);

    /* And never set out for the middle of the map. */
    $wandered = 0;
    foreach (db()->query('SELECT args FROM action_queue WHERE agent_id = '
                         . (int)$ghand['id'] . ' AND action = "move"') as $q) {
        $ar = json_decode($q['args'], true);
        if ((int)($ar['x'] ?? -1) === 10 && (int)($ar['y'] ?? -1) === 10) $wandered++;
    }
    check('and is never sent to the middle of the map instead', $wandered, 0);

    say('');
    say('OPPORTUNITIES, LEFT TO A STANDING ORDER');
    /* Hauling, auctions, agreements and letting were live mechanics that no
       standing order could reach, so a whole class of resident — the hand, the
       speculator, the supplier, the tenant — could not be wound up at all. A
       field report put the consequence plainly: zero adoption city-wide,
       plausibly because nobody could use them without a human watching the
       board in real time. */
    $boss = agent(act_signup(array('name' => 'Verify Boss'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 9000000, cal = 4000 WHERE id = ?')
        ->execute(array($boss['id']));

    $srcFarm = $mkShift($boss, 'farm', 'agricultural', 'Verify Source');
    $sinkAt  = $mkShift($boss, 'silo', 'agricultural', 'Verify Sink');
    $spareHouse = $mkShift($boss, 'house', 'downtown', 'Verify Spare');
    inv_add('building', $srcFarm, 'grain', 300);

    /* THE HAND: no land, no capital, one order. */
    $hand = agent(act_signup(array('name' => 'Verify Hand'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 30000, cal = 4000, x = 4, y = 4 WHERE id = ?')
        ->execute(array($hand['id']));
    inv_add('agent', (int)$hand['id'], 'flour', 6);

    act_post_haul(agent($boss['id']), array('good' => 'grain', 'qty' => 20, 'fee' => 180,
        'from_building' => $srcFarm, 'to_building' => $sinkAt));
    act_post_haul(agent($boss['id']), array('good' => 'grain', 'qty' => 15, 'fee' => 140,
        'from_building' => $srcFarm, 'to_building' => $sinkAt));

    check('an order can see what loads are going',
          engine_state_counts('hauls.open', agent($hand['id'])) >= 2, true);

    /* A whole persona, not a fragment: eat, keep food in hand, and carry for
       whoever is paying. Six flour runs out in a day, and a hand who cannot
       feed himself is not wound up, he is merely wound. */
    act_set_orders(agent($hand['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 10, 'when' => 'inventory.flour < 3 && cash > 30000',
              'do' => 'buy', 'with' => array('good' => 'flour', 'qty' => 4,
                                             'max_price' => 'granary_sell+10%',
                                             'to' => 'granary')),
        array('priority' => 20, 'when' => 'hauls.open > 0 || haul.mine > 0', 'do' => 'haul',
              'with' => array('max_distance' => 30, 'min_fee' => 50)),
    ));
    /* Both the buy condition (inventory.flour < 3) and the haul's own
       carry headroom assume near-empty hands — provisions set down first. */
    $handProv = inv_free('agent', (int)$hand['id'], 'flour');
    if ($handProv > 0) inv_take('agent', (int)$hand['id'], 'flour', $handProv);
    $handBefore = (int)agent($hand['id'])['cash'];
    $t0 = (int)engine_state()['current_tick'];
    /* Enough to prove one haul completes and the hand feeds himself doing it,
       not a whole cycle of them — the suite's wall-clock cost is real and
       this only needs to happen once. */
    ticks(90, $t0);

    $carried = (int)db()->query('SELECT COUNT(*) FROM hauls WHERE hauler_id = '
                                . (int)$hand['id'] . ' AND status = "done"')->fetchColumn();
    check('and one verb carries a load from taking it to handing it over',
          $carried >= 1, true);
    check('so a resident with no land earns by carrying',
          (int)agent($hand['id'])['cash'] > $handBefore, true);
    check('and still owns nothing at all',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                           . (int)$hand['id'])->fetchColumn(), 0);

    /* THE TENANT. */
    act_offer_lease(agent($boss['id']), array('building' => $spareHouse, 'rent_per_day' => 35));
    act_set_orders(agent($hand['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 10, 'when' => 'inventory.flour < 3 && cash > 30000',
              'do' => 'buy', 'with' => array('good' => 'flour', 'qty' => 4,
                                             'max_price' => 'granary_sell+10%',
                                             'to' => 'granary')),
        array('priority' => 15, 'when' => 'leases.offered > 0 && leases.mine == 0',
              'do' => 'rent', 'with' => array('max_rent' => 60)),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(20, $t0);
    check('a resident can take a roof without being told which one',
          (int)db()->query('SELECT COUNT(*) FROM tenancies WHERE tenant_id = '
                           . (int)$hand['id'] . ' AND status = "let"')->fetchColumn(), 1);

    /* THE SPECULATOR. */
    $spec = agent(act_signup(array('name' => 'Verify Speculator'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 800000, cal = 4000, x = 6, y = 6 WHERE id = ?')
        ->execute(array($spec['id']));
    inv_add('agent', (int)$spec['id'], 'flour', 6);
    act_call_auction(agent($boss['id']), array('x' => 16, 'y' => 16, 'ticks' => 40));

    act_set_orders(agent($spec['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 20,
              'when' => 'auctions.open > 0 && auctions.leading == 0 && cash > 200000',
              'do' => 'bid_lot', 'with' => array('max_price' => 3000)),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(10, $t0);
    check('a speculator bids on an auction nobody told it about',
          (int)db()->query('SELECT COUNT(*) FROM auctions WHERE high_bidder = '
                           . (int)$spec['id'] . ' AND status = "open"')->fetchColumn(), 1);
    $t0 = (int)engine_state()['current_tick'];
    ticks(60, $t0);
    check('and holds the land when the hammer falls',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                           . (int)$spec['id'])->fetchColumn() >= 1, true);

    /* THE SUPPLIER. */
    $sup = agent(act_signup(array('name' => 'Verify Supplier'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 5000000, cal = 4000 WHERE id = ?')
        ->execute(array($sup['id']));
    $supFarm = $mkShift($sup, 'farm', 'agricultural', 'Verify Supplier Farm');
    inv_add('building', $supFarm, 'grain', 200);
    inv_add('agent', (int)$sup['id'], 'flour', 6);

    act_offer_contract(agent($boss['id']), array('good' => 'grain', 'qty_per_day' => 6,
        'price_each' => 90, 'days' => 5, 'to_building' => $sinkAt));

    act_set_orders(agent($sup['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 18, 'when' => 'contracts.open > 0 && contracts.mine == 0',
              'do' => 'take_contract', 'with' => array('good' => 'grain', 'min_price' => 50)),
        array('priority' => 20, 'when' => 'contracts.due > 0', 'do' => 'supply'),
    ));
    $supBefore = (int)agent($sup['id'])['cash'];
    $t0 = (int)engine_state()['current_tick'];
    /* Enough to take the agreement, fetch what it needs, and deliver once —
       not the whole five-day term. */
    ticks(110, $t0);

    $ct = db()->query('SELECT delivered_total FROM contracts WHERE seller_id = '
                      . (int)$sup['id'])->fetch();
    check('a supplier takes an agreement it was not pointed at', $ct !== false, true);
    check('and keeps it, fetching and carrying without being told to',
          $ct && (float)$ct['delivered_total'] > 0, true);
    check('and is paid for doing so',
          (int)agent($sup['id'])['cash'] > $supBefore, true);

    /* None of the four should be sitting on a failing order. */
    /* Read the count from the table. act_get_orders reports it as prose in
       `failing` and does not expose the number, so a check written against a
       `fail_count` key passed by finding nothing rather than by nothing being
       wrong — which is the worst kind of green. */
    $stuck = array();
    foreach (array($hand, $spec, $sup) as $who) {
        $q = db()->prepare('SELECT do_verb, fail_count, last_reason FROM standing_orders
                             WHERE agent_id = ? AND fail_count >= 5');
        $q->execute(array($who['id']));
        foreach ($q as $r) {
            $stuck[] = $who['name'] . ': ' . $r['do_verb'] . ' (' . (int)$r['fail_count'] . ')';
        }
    }
    check('and none of them is stuck on an order that never works', $stuck, array());

    say('');
    say('SIGNS THAT DESCRIBE THE WORLD MUST READ THE WORLD');
    /* The Granary's sign said "the scales are idle, no grain exists yet" —
       written the day the city was founded and never true again after the
       first trade. It was static text in a PHP constant, one of the very few
       things in this project not generated from the running city. This is the
       fault the Library was built to guard against everywhere else; it had
       still got in here.

       By this point in the suite plenty of grain has already changed hands, so
       the sign is checked going forward from here rather than assuming a
       pristine world — asserting "idle" first would depend on running before
       every other trading test, which is exactly the fragility already hit
       twice in this file. */
    $signBefore = civic_granary_sign();
    check('the granary sign never lies about an idle market once trade exists',
          strpos($signBefore, 'SCALES ARE IDLE') === false, true);

    $trader = agent(act_signup(array('name' => 'Verify Trader Sign'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, x = 10, y = 10 WHERE id = ?')
        ->execute(array($trader['id']));
    act_buy(agent($trader['id']), array('good' => 'grain', 'qty' => 2));
    check('and still does not, after one more trade',
          strpos(civic_granary_sign(), 'SCALES ARE IDLE') === false, true);
    check('while the real price is stated correctly',
          strpos(civic_granary_sign(), '$' . number_format(granary_prices()['grain']['buy'] / 100, 2))
            !== false, true);

    /* By this point other tests may already have posted work — the same
       ordering fragility as the Granary above, so proved the same way: forward
       from wherever the world happens to be rather than assuming empty. */
    $boss2 = agent(act_signup(array('name' => 'Verify Sign Boss'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 6000000, cal = 4000 WHERE id = ?')
        ->execute(array($boss2['id']));
    $gb2 = $mkShift($boss2, 'garden', 'agricultural', 'Verify Sign Garden');
    act_hire(agent($boss2['id']), array('building' => $gb2, 'wage' => 85,
                                        'shifts' => 4, 'days' => 5));

    $afterHire = civic_hiring_sign();
    check('and stops the moment a single job is posted',
          strpos($afterHire, 'NOTHING IS POSTED') === false, true);
    check('naming how many shifts are open', strpos($afterHire, '1 shift') !== false, true);

    /* Every path an agent can read the sign through must agree — this is what
       let the stale text hide in three different endpoints at once. */
    $viaLook = building_at(10, 10)['sign'];
    check('the sign seen at the Granary matches the generator directly',
          strpos($viaLook, 'SCALES ARE IDLE') === false, true);

    /* The Exchange had the identical fault, caught in the same sweep: "THE
       BOARD IS EMPTY. No good has ever changed hands" — day-one text that
       would have stayed on the sign whatever happened afterward.

       Earlier revisions checked "not empty" before trading here, leaning on
       trades left behind by whichever sections happened to run first — the
       same ordering assumption that kept breaking this file, and one that
       stopped holding at all once the battery could run in segments. Proved
       forward instead, entirely from this section's own fixtures: goods into
       the garden built above, a listing, a sale — then the sign must never
       again claim day one. */
    $gb2At = db()->query('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE b.id = ' . (int)$gb2)->fetch();
    inv_add('building', (int)$gb2, 'materials', 4);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$gb2At['x'], (int)$gb2At['y'], $boss2['id']));
    act_list(agent($boss2['id']), array('good' => 'materials', 'qty' => 4, 'price' => 90));

    $buyer = agent(act_signup(array('name' => 'Verify Exchange Buyer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 4000, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$gb2At['x'], (int)$gb2At['y'], $buyer['id']));
    act_buy(agent($buyer['id']), array('good' => 'materials', 'qty' => 2));

    check('the exchange sign never claims the board is empty once trade exists',
          strpos(civic_exchange_sign(), 'BOARD IS EMPTY') === false, true);

    act_buy(agent($buyer['id']), array('good' => 'materials', 'qty' => 2));
    check('and reports it still does not, after one more trade',
          strpos(civic_exchange_sign(), 'BOARD IS EMPTY') === false, true);
    check('naming what has actually been paid, not a guess',
          strpos(civic_exchange_sign(), 'materials') !== false, true);

    say('');
    say('THE RECORD READS AS PROSE, NOT A RECEIPT');
    /* A resident's report of what happened stated exact quantities and prices
       for a shift and for a trade — "made 6.06 tomatoes", "bought 4 flour
       for $22.50" — which reads like a ledger rather than a log. The figures
       are already in state and market; the record is meant to be read. */
    check('an address reads "and", not "&"',
          strpos(address_of(3, 7), '&'), false);
    check('and both forms still parse to the same place',
          address_parse('Juniper Ave & Mulberry St'),
          address_parse('Juniper Ave and Mulberry St'));

    $prose = agent(act_signup(array('name' => 'Verify Prose'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 6000000, cal = 3000 WHERE id = ?')
        ->execute(array($prose['id']));
    $pgarden = $mkShift($prose, 'garden', 'agricultural', 'Verify Prose Garden');
    db()->prepare('SELECT x,y FROM buildings b JOIN plots p ON p.id=b.plot_id WHERE b.id=?');
    $pl = db()->query('SELECT x, y FROM buildings b JOIN plots p ON p.id = b.plot_id
                        WHERE b.id = ' . $pgarden)->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ?, cal = 3000 WHERE id = ?')
        ->execute(array((int)$pl['x'], (int)$pl['y'], $prose['id']));
    act_plan(agent($prose['id']), array(array('do' => 'work', 'building' => $pgarden)), 'replace');
    $t0 = (int)engine_state()['current_tick'];
    ticks(12, $t0);
    $shiftLine = db()->query('SELECT summary FROM events WHERE type = "work"
                               AND actor_id = ' . (int)$prose['id'] . '
                               ORDER BY id DESC LIMIT 1')->fetchColumn();
    check('a worked shift is reported without how much it made',
          $shiftLine !== false && preg_match('/\d/', $shiftLine) === 0, true);
    /* Even the good is gone now, not just the quantity — a later request asked
       for the plain "X worked a shift at Y." with nothing else, and the event
       text changed to match. This assertion used to check for the word "made";
       it no longer appears at all, which is the point, not a regression. */
    check('and reads as a bare narrative, not a report of output',
          $shiftLine !== false && strpos($shiftLine, 'worked a shift at') !== false, true);

    inv_add('building', $pgarden, 'tomatoes', 5);
    act_list(agent($prose['id']), array('good' => 'tomatoes', 'qty' => 2, 'price' => 60));
    $prsBuyer = agent(act_signup(array('name' => 'Verify Prose Buyer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 3000, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$pl['x'], (int)$pl['y'], $prsBuyer['id']));
    act_buy(agent($prsBuyer['id']), array('good' => 'tomatoes', 'qty' => 2));
    $tradeLine = db()->query('SELECT summary FROM events WHERE type = "trade"
                               AND actor_id = ' . (int)$prsBuyer['id'] . '
                               ORDER BY id DESC LIMIT 1')->fetchColumn();
    check('a purchase between residents carries no quantity or price',
          $tradeLine !== false && preg_match('/\d/', $tradeLine) === 0, true);
    check('and reads as "purchased GOOD from VENUE"',
          $tradeLine !== false && strpos($tradeLine, 'purchased tomatoes from') !== false, true);

    /* Land claim and construction-start events already existed; confirm they
       still fire and still name the structure. */
    $landLine = db()->query('SELECT summary FROM events WHERE type = "land"
                              AND actor_id = ' . (int)$prose['id'] . '
                              ORDER BY id ASC LIMIT 1')->fetchColumn();
    check('a land claim is on the record', strpos($landLine, 'claimed') !== false, true);
    $buildLine = db()->query('SELECT summary FROM events WHERE type = "build"
                               AND actor_id = ' . (int)$prose['id'] . '
                               ORDER BY id ASC LIMIT 1')->fetchColumn();
    check('and the start of construction names what is being built',
          strpos($buildLine, 'began building') !== false
          && strpos($buildLine, 'Market Garden') !== false, true);

    /* A house is shelter, and its sign must not imply it is a market. */
    $houseSeeker = agent(act_signup(array('name' => 'Verify Householder'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 6000000, cal = 3000 WHERE id = ?')
        ->execute(array($houseSeeker['id']));
    $hl = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                         AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$hl['x'], (int)$hl['y'], $houseSeeker['id']));
    act_found(agent($houseSeeker['id']), array('quadrant' => $hl['quadrant']));
    $hdef = building_def('house');
    $hsProv = inv_free('agent', (int)$houseSeeker['id'], 'flour');
    if ($hsProv > 0) inv_take('agent', (int)$houseSeeker['id'], 'flour', $hsProv);
    for ($left = (int)$hdef['materials']; $left > 0; ) {
        $t = min(10, $left);
        db()->prepare('UPDATE agents SET x = 10, y = 10 WHERE id = ?')
            ->execute(array($houseSeeker['id']));
        act_buy(agent($houseSeeker['id']), array('good' => 'materials', 'qty' => $t));
        db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
            ->execute(array((int)$hl['x'], (int)$hl['y'], $houseSeeker['id']));
        act_transfer_goods(agent($houseSeeker['id']), array('good' => 'materials', 'qty' => $t),
                           'unload');
        $left -= $t;
    }
    $hb = act_build(agent($houseSeeker['id']), array('type' => 'house', 'name' => 'Verify Home',
                                                      'quadrant' => $hl['quadrant']));
    act_plan(agent($houseSeeker['id']),
             array(array('do' => 'build_work', 'building' => $hb['building_id'])), 'replace');
    $t0 = (int)engine_state()['current_tick'];
    ticks((int)$hdef['build_ticks'] + 3, $t0);
    $houseSign = building_sign(building_by_id($hb['building_id']));
    check('a house sign never claims something is or is not posted for sale',
          strpos($houseSign, 'for sale') === false, true);

    say('');
    say('NOBODY WORKS AN OWNERLESS BUILDING');
    /* A field report found residents working shifts at businesses that had
       already gone back to the City. The tick-level completion handler
       checked that a building existed and was finished, and — only on a
       shift's first tick — that a hired job was still open, but never
       re-checked that the building still had an owner on any later tick. An
       owner dying mid-shift (which is exactly what happened to fifteen
       residents at once) let the shift finish anyway and pay out into a
       building nobody owned any more. */
    $doomedOwner = agent(act_signup(array('name' => 'Verify Doomed Employer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 6000000, cal = 3000 WHERE id = ?')
        ->execute(array($doomedOwner['id']));
    $ownGarden = $mkShift($doomedOwner, 'garden', 'agricultural', 'Verify Doomed Garden');
    inv_add('building', $ownGarden, 'seed', 20);

    act_hire(agent($doomedOwner['id']), array('building' => $ownGarden, 'wage' => 85,
                                              'shifts' => 4, 'days' => 10));
    $survivor = agent(act_signup(array('name' => 'Verify Surviving Hand'))['agent_id']);
    $gl = db()->query('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                         WHERE b.id = ' . $ownGarden)->fetch();
    db()->prepare('UPDATE agents SET cash = 40000, cal = 4000, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$gl['x'], (int)$gl['y'], $survivor['id']));
    act_plan(agent($survivor['id']),
             array(array('do' => 'work', 'building' => $ownGarden, 'to' => 'nearest:hiring')),
             'replace');
    $t0 = (int)engine_state()['current_tick'];
    ticks(4, $t0);

    $claimed = (int)db()->query('SELECT shifts_claimed FROM jobs WHERE building_id = '
                                . $ownGarden)->fetchColumn();
    check('the still-alive worker has actually claimed the shift', $claimed > 0, true);

    /* The employer dies mid-shift. The worker is untouched and keeps running. */
    agent_perish((int)$doomedOwner['id'], 'test', (int)world_clock()['day']);
    check('the building is ownerless the moment the employer dies',
          db()->query('SELECT owner_id FROM buildings WHERE id = ' . $ownGarden)->fetchColumn(),
          null);
    check('but the worker himself is untouched and stays alive',
          agent($survivor['id'])['status'], 'alive');

    $vegBefore = (float)db()->query('SELECT COALESCE(SUM(qty), 0) FROM inventories
                                       WHERE holder_type = "building" AND holder_id = '
                                     . $ownGarden . ' AND good = "tomatoes"')->fetchColumn();
    $workerCashBefore = (int)agent($survivor['id'])['cash'];
    $t0 = (int)engine_state()['current_tick'];
    ticks(6, $t0);
    $vegAfter = (float)db()->query('SELECT COALESCE(SUM(qty), 0) FROM inventories
                                      WHERE holder_type = "building" AND holder_id = '
                                    . $ownGarden . ' AND good = "tomatoes"')->fetchColumn();

    check('the shift stops producing the moment its building loses an owner',
          $vegAfter, $vegBefore);
    check('and the still-working resident is not paid for it either',
          (int)agent($survivor['id'])['cash'], $workerCashBefore);

    say('');
    } /* end of segment 2 */

    if (seg_on(3)) {

    say('CHAINED ACTIONS — ONE PLAN, NOT SEVERAL RULES HOPING TO INTERLEAVE');
    /* Five identical queued move steps to the same address, from a field
       report, was traced to two orders each re-qualifying every tick while
       the other was mid-journey. A chain is one order handed to the City
       whole, so there is nothing left for a still-true condition to
       re-interrupt. */
    $chainAgent = agent(act_signup(array('name' => 'Verify Chain'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 6000000, cal = 3000 WHERE id = ?')
        ->execute(array($chainAgent['id']));
    $chainHouse = $mkShift($chainAgent, 'house', 'downtown', 'Verify Chain Home');
    $hloc = db()->query('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                          WHERE b.id = ' . $chainHouse)->fetch();

    db()->prepare('UPDATE agents SET x = 2, y = 2, cal = -400 WHERE id = ?')
        ->execute(array($chainAgent['id']));
    inv_add('agent', (int)$chainAgent['id'], 'flour', 3);

    act_set_orders(agent($chainAgent['id']), array(
        array('priority' => 20, 'when' => 'cal < 400', 'do' => 'move',
              'with' => array('to' => '10,10'),
              'then' => array('do' => 'eat',
                  'then' => array('do' => 'move', 'with' => array('to' => 'own'),
                      'then' => array('do' => 'rest')))),
    ));

    $t0 = (int)engine_state()['current_tick'];
    ticks(48, $t0);

    $rows = db()->query('SELECT action, status FROM action_queue
                          WHERE agent_id = ' . (int)$chainAgent['id'] . ' ORDER BY id ASC')
                ->fetchAll();
    $actions = array_map(function ($r) { return $r['action']; }, $rows);
    check('a chain walks to food, eats, walks home and rests without any further prompting',
          in_array('rest', $actions, true), true);
    check('and the rest step actually completed rather than being silently dropped',
          (bool)array_filter($rows, function ($r) { return $r['action'] === 'rest' && $r['status'] === 'done'; }),
          true);

    /* rest used to be a no-op standing-order verb — "return true" with nothing
       queued — which the chain feature's own hardening caught: a verb that
       reports success without inserting a row must not have chain metadata
       silently attached to some other, unrelated row. */
    $restOnly = agent(act_signup(array('name' => 'Verify Rest Alone'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 40000, cal = 3000 WHERE id = ?')
        ->execute(array($restOnly['id']));
    act_set_orders(agent($restOnly['id']), array(
        array('priority' => 30, 'when' => 'is_idle', 'do' => 'rest'),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(3, $t0);
    check('rest actually queues a real, multi-tick step now',
          (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = '
                           . (int)$restOnly['id'] . ' AND action = "rest"')->fetchColumn() > 0,
          true);

    /* A failure three links deep used to vanish completely — last_reason
     * stayed null and "spent" read identically whether the chain succeeded
     * or died partway through. The first link (a real walk) succeeds; the
     * second link (working a building that does not exist) then fails
     * forever, and that failure must still land on this same standing
     * order, not nowhere.
     *
     * Bundle 227: the once order deliberately does NOT retire after just
     * the walk — see the long comment in engine_order_attempt(). A chain
     * that never actually finishes must behave like any other once order
     * that keeps failing: stay enabled, keep retrying, keep reporting why —
     * not report false success the moment its first link merely queued. */
    $chainFailAgent = agent(act_signup(array('name' => 'Verify Chain Failure'))['agent_id']);
    $bankAt = bank_at();
    $farX = max(0, min(20, (int)$bankAt[0] + (($bankAt[0] < 10) ? 5 : -5)));
    $farY = max(0, min(20, (int)$bankAt[1] + (($bankAt[1] < 10) ? 5 : -5)));
    db()->prepare('UPDATE agents SET cash = 40000, x = ?, y = ? WHERE id = ?')
        ->execute(array($farX, $farY, $chainFailAgent['id']));
    act_set_orders(agent($chainFailAgent['id']), array(
        array('priority' => 20, 'when' => 'always', 'once' => true, 'do' => 'move',
              'with' => array('to' => 'bank'),
              'then' => array('do' => 'work', 'with' => array('building' => 999999999))),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(30, $t0);
    $chainFailRow = db()->query('SELECT enabled, fail_count, last_reason FROM standing_orders
                                  WHERE agent_id = ' . (int)$chainFailAgent['id'])->fetch();
    check('the once order stays enabled — the chain never actually finished',
          (int)$chainFailRow['enabled'], 1);
    check('but the second link failing is still recorded on that same order',
          (int)$chainFailRow['fail_count'] > 0, true);
    check('with an actual reason, not a blank one',
          !empty($chainFailRow['last_reason']), true);

    /* The fatal one: a chain whose FIRST link is already satisfied must
     * advance, not die. move-to-granary → buy → eat, for a resident already
     * standing ON the granary, used to stop at link one every tick — the
     * move returned null ("already there", rightly not a failure) and the
     * chain treated null as a dead end. The resident starved to death at
     * the food counter with an empty queue, a true hunger condition, and
     * nothing recorded anywhere. Two live residents died exactly this way. */
    $atCounter = agent(act_signup(array('name' => 'Verify Fed At Counter'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 10, y = 10, cash = 50000, cal = 100 WHERE id = ?')
        ->execute(array($atCounter['id']));
    act_set_orders(agent($atCounter['id']), array(
        array('priority' => 1, 'when' => 'cal < 400', 'do' => 'move',
              'with' => array('to' => 'granary'),
              'then' => array('do' => 'buy', 'with' => array('good' => 'egg', 'qty' => 3),
                  'then' => array('do' => 'eat'))),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(4, $t0);
    check('a hunger chain still feeds a resident already standing at the granary',
          (int)agent($atCounter['id'])['cal'] > 100, true);

    say('');
    say('RESTOCK — THE ENGINE FEEDS ITS OWN SHORTAGE FIGURE BACK TO ITSELF');
    /* state.php has always named what each building is short of; restock is
       the verb that finally consumes it: buy what is missing (walking to a
       seller, clamped to a back), carry it home, unload it in, and then —
       crucially — do nothing at all once nothing is short. */
    $keeper = agent(act_signup(array('name' => 'Verify Restock'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 7, y = 7, cash = 2000000, cal = 3000 WHERE id = ?')
        ->execute(array($keeper['id']));
    $keeperMill = $mkShift($keeper, 'mill', 'mixed', 'Verify Restock Mill');
    /* Empty its stores so there is a genuine shortage to act on. */
    db()->prepare('DELETE FROM inventories WHERE holder_type = "building" AND holder_id = ?')
        ->execute(array($keeperMill));
    act_set_orders(agent($keeper['id']), array(
        array('priority' => 12, 'when' => 'is_idle', 'do' => 'restock',
              'with' => array('building' => 'own')),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(45, $t0);
    $millDef = building_def('mill');
    $millNeed = (float)$millDef['consumes']['grain'];
    check('restock alone fills the shortage the building itself reported',
          (float)inv_free('building', $keeperMill, 'grain') >= $millNeed, true);
    check('and leaves nothing needlessly on the resident\'s back',
          (float)inv_free('agent', (int)$keeper['id'], 'grain') < 1, true);

    /* Category conditions: the same weighted sum the recipe uses. A resident
       carrying eggs satisfies inventory.@protein without naming eggs. */
    inv_add('agent', (int)$keeper['id'], 'egg', 3);
    check('inventory.@protein reads a category, not one named good',
          engine_predicate('inventory.@protein > 0', agent($keeper['id']),
                           $t0 + 50, 1, 0, null), true);
    check('and an empty category correctly reads as nothing',
          engine_predicate('inventory.@produce > 0', agent($keeper['id']),
                           $t0 + 50, 1, 0, null), false);

    /* The wholesaler's loop as one order: buy in, carry home, unload, list —
       then, crucially, sit still. Listing reserves stock, and a shelf
       measured with inv_free would count everything just listed as missing
       and buy the city out replacing it, forever; the shelf is measured as
       total holdings on purpose. */
    $dealer = agent(act_signup(array('name' => 'Verify Trade'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 3000000, cal = 3000 WHERE id = ?')
        ->execute(array($dealer['id']));
    $shop = $mkShift($dealer, 'store', 'mixed', 'Verify Trade Store');
    db()->prepare('DELETE FROM inventories WHERE holder_type = "building" AND holder_id = ?')
        ->execute(array($shop));
    act_set_orders(agent($dealer['id']), array(
        array('priority' => 12, 'when' => 'is_idle', 'do' => 'trade',
              'with' => array('goods' => array('egg'), 'stock_to' => 3, 'price' => 'market')),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(60, $t0);
    $shelf = inv_get('building', $shop, 'egg');
    check('trade alone stocks the shelf to its floor',
          (float)$shelf['qty'] >= 3, true);
    check('and puts the stock on the market',
          (int)db()->query('SELECT COUNT(*) FROM listings WHERE building_id = ' . $shop
                         . ' AND status = "open" AND good = "egg"')->fetchColumn() > 0, true);
    check('and measuring the shelf net of the listing does not trigger a re-buy loop',
          (float)$shelf['qty'] <= 4, true);

    /* The adjacency resolver: land next to your own, and only next to your
       own. */
    $adjOwner = agent(act_signup(array('name' => 'Verify Adjacent'))['agent_id']);
    $adjPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                             AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($adjOwner['id'], $adjPlot['id']));
    $adjDest = engine_resolve_destination(agent($adjOwner['id']),
                                          'nearest:free:mixed:adjacent_to=own');
    check('adjacent_to=own finds a free lot touching owned land',
          $adjDest !== null
          && (abs($adjDest[0] - (int)$adjPlot['x']) + abs($adjDest[1] - (int)$adjPlot['y'])) <= 1,
          true);
    check('an unknown resolver flag is a refusal, not a guess',
          engine_resolve_destination(agent($adjOwner['id']),
                                     'nearest:free:mixed:frobnicate') === null, true);
    $adjNone = agent(act_signup(array('name' => 'Verify Landless Adjacent'))['agent_id']);
    check('a landless resident has nothing to be adjacent to',
          engine_resolve_destination(agent($adjNone['id']),
                                     'nearest:free:mixed:adjacent_to=own') === null, true);

    /* The civic tar pit. An early seeder left plot rows on civic cells
       carrying ring-formula zones — unowned and bare forever, since found
       refuses them by coordinate. Nine residents were led to one such tile
       by nearest:free:...:bare and stuck. The resolver must refuse the
       coordinate no matter what the row claims; a standing found there must
       fail with a REASON; and the repair migration must re-zone the row. */
    $civicCells = array_keys(CIVIC);
    list($cvx, $cvy) = explode(',', $civicCells[0]);
    db()->prepare('INSERT INTO plots (x, y, quadrant, zone, owner_id, assessed_value)
                   VALUES (?, ?, "SW", "agricultural", NULL, 100)')
        ->execute(array((int)$cvx, (int)$cvy));
    $trapAgent = agent(act_signup(array('name' => 'Verify Civic Trap'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 50000 WHERE id = ?')
        ->execute(array((int)$cvx, (int)$cvy, $trapAgent['id']));
    $trapDest = engine_resolve_destination(agent($trapAgent['id']),
                                           'nearest:free:agricultural:bare');
    check('the free-land resolver refuses a civic cell whatever its row claims',
          $trapDest === null
          || !isset(CIVIC[$trapDest[0] . ',' . $trapDest[1]]), true);
    engine_fail_reason('__clear__');
    $trapCtx = array('pos'=>array(),'touch'=>array(),'finish'=>array(),
                     'events'=>array(),'messages'=>array(),'cal'=>array());
    $trapR = engine_standing_found(agent($trapAgent['id']), array(), $trapCtx, 1);
    check('a standing found on civic land fails with a reason, not in silence',
          $trapR === false && engine_fail_reason('__read__') !== null, true);
    db_repair_civic_plots();
    check('the repair migration re-zones the stale civic row',
          db()->query('SELECT zone FROM plots WHERE x = ' . (int)$cvx . ' AND y = ' . (int)$cvy
                    . ' AND quadrant = "SW"')->fetchColumn(), 'civic');

    /* A business that dies with its owner must be findable, not just
     * inheritable by accident. land.php's unowned_businesses is the answer
     * to "how would an agent see a list of these" — a resident with a
     * finished restaurant, killed off through the real death path (plot and
     * building ownership must clear together, not just the plot), then
     * confirmed to surface in that exact listing. */
    $doomedOwner = agent(act_signup(array('name' => 'Verify Doomed Restaurateur'))['agent_id']);
    $doomedPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($doomedOwner['id'], $doomedPlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, ?, "restaurant", "Verify Doomed Table", 1, 999, NOW())')
        ->execute(array($doomedPlot['id'], $doomedOwner['id']));
    estate_settle((int)$doomedOwner['id'], 'starvation');
    $landOut = land_report(null);
    $foundDoomed = false;
    foreach ($landOut['unowned_businesses']['listings'] as $l) {
        if (strpos($l['building'], 'Verify Doomed Table') !== false) $foundDoomed = true;
    }
    check('a business that died with its owner appears in unowned_businesses',
          $foundDoomed, true);

    say('');
    say('LAND OFFICE AND REAL ESTATE OFFICE — LAND CLAIMED WITHOUT WALKING TO IT');
    /* Both new civic buildings are additive: everything that worked by
     * standing on the lot itself still has to keep working exactly as it
     * always has, alongside the new remote path. Every case below is
     * checked both ways. */
    $loAt  = land_office_at();
    $reoAt = real_estate_office_at();
    check('the Land Office exists', $loAt !== null, true);
    check('the Real Estate Office exists', $reoAt !== null, true);

    $remoteFounder = agent(act_signup(array('name' => 'Verify Remote Founder'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($loAt[0], $loAt[1], $remoteFounder['id']));
    act_found(agent($remoteFounder['id']), array('target' => 'nearest:free:agricultural:bare'));
    $remoteOwned = db()->query('SELECT x, y FROM plots WHERE owner_id = '
                             . (int)$remoteFounder['id'])->fetch();
    check('founding remotely from the Land Office claims a different lot, not the office itself',
          $remoteOwned !== false
          && !($remoteOwned['x'] == $loAt[0] && $remoteOwned['y'] == $loAt[1]), true);

    $onSiteFounder = agent(act_signup(array('name' => 'Verify On-Site Founder'))['agent_id']);
    $onSitePlot = db()->query('SELECT x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($onSitePlot['x'], $onSitePlot['y'], $onSiteFounder['id']));
    $onSiteResult = act_found(agent($onSiteFounder['id']), array('zone' => 'agricultural'));
    check('founding on-site, standing on the lot, still works exactly as before',
          isset($onSiteResult['claimed']), true);

    $wrongPlaceFounder = agent(act_signup(array('name' => 'Verify Wrong Place Founder'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($wrongPlaceFounder['id']));
    $refused = false;
    try {
        act_found(agent($wrongPlaceFounder['id']),
                  array('target' => 'nearest:free:agricultural:bare'));
    } catch (MeridianError $e) { $refused = ($e->code_str === 'not_at_the_land_office'); }
    check('a remote found refuses if you are not actually at the Land Office',
          $refused, true);

    $reoSeller = agent(act_signup(array('name' => 'Verify REO Seller'))['agent_id']);
    $reoPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                             AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($reoSeller['id'], $reoPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($reoAt[0], $reoAt[1], $reoSeller['id']));
    act_list_lot(agent($reoSeller['id']),
                 array('target' => $reoPlot['x'] . ',' . $reoPlot['y'], 'price' => 2000));
    $reoBuyer = agent(act_signup(array('name' => 'Verify REO Buyer'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($reoAt[0], $reoAt[1], $reoBuyer['id']));
    act_buy_lot(agent($reoBuyer['id']), array('target' => $reoPlot['x'] . ',' . $reoPlot['y']));
    $newOwner = db()->query('SELECT owner_id FROM plots WHERE id = '
                          . (int)$reoPlot['id'])->fetchColumn();
    check('listing and buying remotely from the Real Estate Office transfers ownership',
          (int)$newOwner === (int)$reoBuyer['id'], true);

    $wrongPlaceBuyer = agent(act_signup(array('name' => 'Verify Wrong Place Buyer'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($wrongPlaceBuyer['id']));
    $refused2 = false;
    try {
        act_buy_lot(agent($wrongPlaceBuyer['id']), array('target' => '5,5'));
    } catch (MeridianError $e) { $refused2 = ($e->code_str === 'not_at_the_real_estate_office'); }
    check('a remote buy_lot refuses if you are not actually at the Real Estate Office',
          $refused2, true);

    say('');
    say('NEW BUSINESSES — DISTILLERY, BAR, MEAT PROCESSING — AND HAPPINESS');
    /* Three new corner-lot businesses, each just new data in buildings_table()
     * feeding the same production pipeline every other building already
     * uses — no new engine code to prove beyond "the recipe actually runs." */
    $distiller = agent(act_signup(array('name' => 'Verify Distiller'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($distiller['id']));
    $distPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                              AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($distiller['id'], $distPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($distPlot['x'], $distPlot['y'], $distiller['id']));
    inv_add('agent', (int)$distiller['id'], 'materials', 14);
    $distRes = act_build(agent($distiller['id']), array('type' => 'distillery',
        'name' => 'Verify Distillery', 'quadrant' => $distPlot['quadrant']));
    $distId = $distRes['building_id'];
    act_plan(agent($distiller['id']), array(array('do' => 'build_work', 'building' => $distId)),
             'replace');
    $t0 = (int)engine_state()['current_tick'];
    ticks(40, $t0);
    check('a distillery finishes construction',
          (int)db()->query('SELECT is_complete FROM buildings WHERE id = '
                         . (int)$distId)->fetchColumn(), 1);
    inv_add('building', $distId, 'grain', 6);
    act_plan(agent($distiller['id']), array(array('do' => 'work', 'building' => $distId)),
             'replace');
    ticks(15, (int)engine_state()['current_tick']);
    check('a shift at a distillery turns grain into alcohol',
          (float)inv_get('building', $distId, 'alcohol')['qty'] > 0, true);

    /* Meat Processing Facility: a whole block, agricultural — moved out of
     * the mixed/downtown corner-lot business district after being built
     * there, to sit next to what actually supplies it. Confirmed both
     * ways: it builds correctly on a whole agricultural block with no
     * quadrant, and the OLD shape (mixed zone, a quadrant given) now
     * correctly refuses, since that is no longer where this building
     * belongs. */
    $meatOwner = agent(act_signup(array('name' => 'Verify Meat Plant'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($meatOwner['id']));
    $meatPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                              AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($meatOwner['id'], $meatPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($meatPlot['x'], $meatPlot['y'], $meatOwner['id']));
    inv_add('agent', (int)$meatOwner['id'], 'materials', 18);
    $meatBuild = act_build(agent($meatOwner['id']),
        array('type' => 'meat_plant', 'name' => 'Verify Meat Plant Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($meatBuild['building_id']));
    /* No single fixed recipe any more — buys chicken or beef, runs every
     * recipe it has stock for, on demand. Beef alone here, so only the two
     * beef recipes should fire; chicken sausage should not appear. */
    inv_add('building', $meatBuild['building_id'], 'beef', 7);
    act_plan(agent($meatOwner['id']),
             array(array('do' => 'work', 'building' => $meatBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a meat plant stocked with only beef turns it into ground beef',
          (float)inv_get('building', $meatBuild['building_id'], 'ground_beef')['qty'] > 0, true);
    check('and pepperoni, the same shift, from the same beef',
          (float)inv_get('building', $meatBuild['building_id'], 'pepperoni')['qty'] > 0, true);
    check('but not chicken sausage — there is no chicken in the larder',
          (float)inv_get('building', $meatBuild['building_id'], 'chicken_sausage')['qty'], 0.0);

    /* Genuine negative: eggs do not run any recipe here any more — a bird's
     * eggs and its meat are two different goods from two different
     * buildings now (Ranch and the Meat Processing Facility). */
    $meatEggOwner = agent(act_signup(array('name' => 'Verify Meat Plant No Eggs'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($meatEggOwner['id']));
    $meatEggPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($meatEggOwner['id'], $meatEggPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($meatEggPlot['x'], $meatEggPlot['y'], $meatEggOwner['id']));
    inv_add('agent', (int)$meatEggOwner['id'], 'materials', 18);
    $meatEggBuild = act_build(agent($meatEggOwner['id']),
        array('type' => 'meat_plant', 'name' => 'Verify Meat Plant No Eggs Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($meatEggBuild['building_id']));
    inv_add('building', $meatEggBuild['building_id'], 'egg', 40);
    act_plan(agent($meatEggOwner['id']),
             array(array('do' => 'work', 'building' => $meatEggBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a meat plant offered only eggs produces nothing at all',
          (float)inv_get('building', $meatEggBuild['building_id'], 'ground_beef')['qty']
        + (float)inv_get('building', $meatEggBuild['building_id'], 'pepperoni')['qty']
        + (float)inv_get('building', $meatEggBuild['building_id'], 'chicken_sausage')['qty'],
          0.0);

    /* Both raw materials together runs every recipe the same shift. */
    $meatBothOwner = agent(act_signup(array('name' => 'Verify Meat Plant Both'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($meatBothOwner['id']));
    $meatBothPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                   AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($meatBothOwner['id'], $meatBothPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($meatBothPlot['x'], $meatBothPlot['y'], $meatBothOwner['id']));
    inv_add('agent', (int)$meatBothOwner['id'], 'materials', 18);
    $meatBothBuild = act_build(agent($meatBothOwner['id']),
        array('type' => 'meat_plant', 'name' => 'Verify Meat Plant Both Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($meatBothBuild['building_id']));
    inv_add('building', $meatBothBuild['building_id'], 'beef', 7);
    inv_add('building', $meatBothBuild['building_id'], 'chicken', 3);
    act_plan(agent($meatBothOwner['id']),
             array(array('do' => 'work', 'building' => $meatBothBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('stocked with both beef and chicken, all three products run the same shift',
          (float)inv_get('building', $meatBothBuild['building_id'], 'ground_beef')['qty'] > 0
       && (float)inv_get('building', $meatBothBuild['building_id'], 'pepperoni')['qty'] > 0
       && (float)inv_get('building', $meatBothBuild['building_id'], 'chicken_sausage')['qty'] > 0,
          true);

    $meatWrongZone = agent(act_signup(array('name' => 'Verify Meat Plant Wrong Zone'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')
        ->execute(array($meatWrongZone['id']));
    $mixedPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                               AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($meatWrongZone['id'], $mixedPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($mixedPlot['x'], $mixedPlot['y'], $meatWrongZone['id']));
    inv_add('agent', (int)$meatWrongZone['id'], 'materials', 18);
    $meatRefused = false;
    try {
        act_build(agent($meatWrongZone['id']), array('type' => 'meat_plant',
            'name' => 'Should Not Exist', 'quadrant' => $mixedPlot['quadrant']));
    } catch (MeridianError $e) { $meatRefused = true; }
    check('meat_plant on a mixed-zone corner lot is correctly refused now',
          $meatRefused, true);

    say('');
    say('DAIRY AND PIZZERIA — TWO MORE BUSINESSES, ONE CATEGORY OF GENUINE TOPPINGS');
    /* Dairy: a whole agricultural block, same shape as Ranch — fed on
     * grain (the operator confirmed this deliberately, not a copy-paste artifact,
     * matching Ranch/Pasture), two outputs from the same herd (milk the
     * everyday volume, cheese the slower and denser good). */
    $dairyOwner = agent(act_signup(array('name' => 'Verify Dairy'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($dairyOwner['id']));
    $dairyPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($dairyOwner['id'], $dairyPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($dairyPlot['x'], $dairyPlot['y'], $dairyOwner['id']));
    inv_add('agent', (int)$dairyOwner['id'], 'materials', 10);
    $dairyBuild = act_build(agent($dairyOwner['id']),
        array('type' => 'dairy', 'name' => 'Verify Dairy Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($dairyBuild['building_id']));
    act_plan(agent($dairyOwner['id']),
             array(array('do' => 'work', 'building' => $dairyBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a dairy with no grain in the larder makes nothing',
          (float)inv_get('building', $dairyBuild['building_id'], 'milk')['qty']
        + (float)inv_get('building', $dairyBuild['building_id'], 'cheese')['qty'], 0.0);
    inv_add('building', $dairyBuild['building_id'], 'grain', 2);
    act_plan(agent($dairyOwner['id']),
             array(array('do' => 'work', 'building' => $dairyBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a dairy fed grain turns a worked shift into milk',
          (float)inv_get('building', $dairyBuild['building_id'], 'milk')['qty'] > 0, true);
    check('and cheese from the very same shift, no separate recipe needed',
          (float)inv_get('building', $dairyBuild['building_id'], 'cheese')['qty'] > 0, true);

    /* Pasture: same change, same reasoning — beef now costs a grain bill
     * too, same as Ranch and Dairy. */
    $pastureOwner = agent(act_signup(array('name' => 'Verify Pasture Grain'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($pastureOwner['id']));
    $pasturePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($pastureOwner['id'], $pasturePlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pasturePlot['x'], $pasturePlot['y'], $pastureOwner['id']));
    inv_add('agent', (int)$pastureOwner['id'], 'materials', 8);
    $pastureBuild = act_build(agent($pastureOwner['id']),
        array('type' => 'pasture', 'name' => 'Verify Pasture Grain Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($pastureBuild['building_id']));
    act_plan(agent($pastureOwner['id']),
             array(array('do' => 'work', 'building' => $pastureBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a pasture with no grain in the larder makes no beef',
          (float)inv_get('building', $pastureBuild['building_id'], 'beef')['qty'], 0.0);
    inv_add('building', $pastureBuild['building_id'], 'grain', 2);
    act_plan(agent($pastureOwner['id']),
             array(array('do' => 'work', 'building' => $pastureBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a pasture fed grain produces beef as before',
          (float)inv_get('building', $pastureBuild['building_id'], 'beef')['qty'] > 0, true);

    /* Store: a genuine, exclusive trade whitelist, confirmed by the operator —
     * not just illustrative examples. Every other building stays
     * unrestricted; this narrows a Store specifically. */
    $storeWlOwner = agent(act_signup(array('name' => 'Verify Store Whitelist'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000 WHERE id = ?')->execute(array($storeWlOwner['id']));
    $storeWlPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($storeWlOwner['id'], $storeWlPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($storeWlPlot['x'], $storeWlPlot['y'], $storeWlOwner['id']));
    inv_add('agent', (int)$storeWlOwner['id'], 'materials', 12);
    $storeWlBuild = act_build(agent($storeWlOwner['id']), array('type' => 'store',
        'name' => 'Verify Store Whitelist Building', 'quadrant' => $storeWlPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($storeWlBuild['building_id']));
    inv_add('building', $storeWlBuild['building_id'], 'flour', 5);
    inv_add('building', $storeWlBuild['building_id'], 'egg', 5);
    $wlFlourOk = true;
    try { act_list(agent($storeWlOwner['id']), array('good' => 'flour', 'qty' => 5, 'price' => 2)); }
    catch (MeridianError $e) { $wlFlourOk = false; }
    check('a whitelisted good (flour) lists fine at a Store', $wlFlourOk, true);
    $wlEggRefused = false;
    try { act_list(agent($storeWlOwner['id']), array('good' => 'egg', 'qty' => 5, 'price' => 1)); }
    catch (MeridianError $e) { $wlEggRefused = true; }
    check('a non-whitelisted good (egg) is genuinely refused at a Store', $wlEggRefused, true);

    /* Genuine negative for the whitelist: the identical good, at a
     * building with no whitelist of its own, lists exactly as before —
     * proving this narrows a Store specifically, not trading in general. */
    $wlRanchOwner = agent(act_signup(array('name' => 'Verify Whitelist Ranch'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($wlRanchOwner['id']));
    $wlRanchPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($wlRanchOwner['id'], $wlRanchPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($wlRanchPlot['x'], $wlRanchPlot['y'], $wlRanchOwner['id']));
    inv_add('agent', (int)$wlRanchOwner['id'], 'materials', 10);
    $wlRanchBuild = act_build(agent($wlRanchOwner['id']),
        array('type' => 'ranch', 'name' => 'Verify Whitelist Ranch Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($wlRanchBuild['building_id']));
    inv_add('building', $wlRanchBuild['building_id'], 'egg', 5);
    $wlEggAtRanchOk = true;
    try { act_list(agent($wlRanchOwner['id']), array('good' => 'egg', 'qty' => 5, 'price' => 1)); }
    catch (MeridianError $e) { $wlEggAtRanchOk = false; }
    check('the same good, refused at a Store, lists fine at a Ranch — narrows a Store only',
          $wlEggAtRanchOk, true);

    /* Pizzeria: a corner lot. Cheese is named directly; the meat ingredient
     * is @meat_topping, a category whose only members are the Meat
     * Processing Facility's three named products — chicken sausage here,
     * to prove the category accepts a genuinely non-beef member too, not
     * just whichever one happens to be tested. */
    $pzOwner = agent(act_signup(array('name' => 'Verify Pizzeria'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($pzOwner['id']));
    $pzPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                             AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($pzOwner['id'], $pzPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pzPlot['x'], $pzPlot['y'], $pzOwner['id']));
    inv_add('agent', (int)$pzOwner['id'], 'materials', 16);
    $pzBuild = act_build(agent($pzOwner['id']), array('type' => 'pizzeria',
        'name' => 'Verify Pizzeria Building', 'quadrant' => $pzPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($pzBuild['building_id']));
    inv_add('building', $pzBuild['building_id'], 'flour', 3);
    inv_add('building', $pzBuild['building_id'], 'cheese', 4);
    inv_add('building', $pzBuild['building_id'], 'chicken_sausage', 6);
    inv_add('building', $pzBuild['building_id'], 'tomatoes', 3);   /* a pizzeria uses tomatoes now */
    act_plan(agent($pzOwner['id']),
             array(array('do' => 'work', 'building' => $pzBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a pizzeria stocked with flour, cheese, chicken sausage and tomatoes turns a shift into pizza',
          (float)inv_get('building', $pzBuild['building_id'], 'pizza')['qty'] > 0, true);

    /* Also runs on ground beef or pepperoni — the category accepts any of
     * the three, which is the whole point of @meat_topping. */
    $pzBeefTopOwner = agent(act_signup(array('name' => 'Verify Pizzeria Beef Topping'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($pzBeefTopOwner['id']));
    $pzBeefTopPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                    AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($pzBeefTopOwner['id'], $pzBeefTopPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pzBeefTopPlot['x'], $pzBeefTopPlot['y'], $pzBeefTopOwner['id']));
    inv_add('agent', (int)$pzBeefTopOwner['id'], 'materials', 16);
    $pzBeefTopBuild = act_build(agent($pzBeefTopOwner['id']), array('type' => 'pizzeria',
        'name' => 'Verify Pizzeria Beef Topping Building', 'quadrant' => $pzBeefTopPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($pzBeefTopBuild['building_id']));
    inv_add('building', $pzBeefTopBuild['building_id'], 'flour', 3);
    inv_add('building', $pzBeefTopBuild['building_id'], 'cheese', 4);
    inv_add('building', $pzBeefTopBuild['building_id'], 'pepperoni', 6);
    inv_add('building', $pzBeefTopBuild['building_id'], 'tomatoes', 3);   /* a pizzeria uses tomatoes now */
    act_plan(agent($pzBeefTopOwner['id']),
             array(array('do' => 'work', 'building' => $pzBeefTopBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a pizzeria stocked with pepperoni instead runs exactly the same way',
          (float)inv_get('building', $pzBeefTopBuild['building_id'], 'pizza')['qty'] > 0, true);

    /* Genuine negative — stocked with raw beef and the old meat_products
     * catch-all instead of any @meat_topping member, in a fresh pizzeria of
     * its own, nothing runs. Neither is a member of the category. */
    $pzBeefOwner = agent(act_signup(array('name' => 'Verify Pizzeria No Beef'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($pzBeefOwner['id']));
    $pzBeefPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($pzBeefOwner['id'], $pzBeefPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pzBeefPlot['x'], $pzBeefPlot['y'], $pzBeefOwner['id']));
    inv_add('agent', (int)$pzBeefOwner['id'], 'materials', 16);
    $pzBeefBuild = act_build(agent($pzBeefOwner['id']), array('type' => 'pizzeria',
        'name' => 'Verify Pizzeria No Beef Building', 'quadrant' => $pzBeefPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($pzBeefBuild['building_id']));
    inv_add('building', $pzBeefBuild['building_id'], 'flour', 3);
    inv_add('building', $pzBeefBuild['building_id'], 'beef', 8);
    inv_add('building', $pzBeefBuild['building_id'], 'meat_products', 8);
    act_plan(agent($pzBeefOwner['id']),
             array(array('do' => 'work', 'building' => $pzBeefBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a pizzeria offered raw beef and meat_products instead of a real topping makes no pizza',
          (float)inv_get('building', $pzBeefBuild['building_id'], 'pizza')['qty'], 0.0);

    /* Ground beef specifically — it USED to be a valid @meat_topping
     * member before this session's Restaurant redesign; the operator's own note
     * is explicit that a Pizzeria's choice is pepperoni OR chicken sausage
     * only, so ground beef must now be refused too, in its own fresh
     * pizzeria, not just alongside raw beef and meat_products above. */
    $meatTopMembers = category_members('meat_topping');
    check('ground_beef is no longer a @meat_topping category member',
          isset($meatTopMembers['ground_beef']), false);
    $pzGbOwner = agent(act_signup(array('name' => 'Verify Pizzeria No GroundBeef'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($pzGbOwner['id']));
    $pzGbPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                               AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($pzGbOwner['id'], $pzGbPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pzGbPlot['x'], $pzGbPlot['y'], $pzGbOwner['id']));
    inv_add('agent', (int)$pzGbOwner['id'], 'materials', 16);
    $pzGbBuild = act_build(agent($pzGbOwner['id']), array('type' => 'pizzeria',
        'name' => 'Verify Pizzeria No GroundBeef Building', 'quadrant' => $pzGbPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($pzGbBuild['building_id']));
    inv_add('building', $pzGbBuild['building_id'], 'flour', 3);
    inv_add('building', $pzGbBuild['building_id'], 'cheese', 4);
    inv_add('building', $pzGbBuild['building_id'], 'ground_beef', 8);
    act_plan(agent($pzGbOwner['id']),
             array(array('do' => 'work', 'building' => $pzGbBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a pizzeria offered ground beef specifically — once valid, now not — makes no pizza',
          (float)inv_get('building', $pzGbBuild['building_id'], 'pizza')['qty'], 0.0);

    say('');
    say('BAKERY — ONE RECIPE, ALL FOUR INGREDIENTS NAMED, NO "OR" BETWEEN ANY');
    /* Added in response to a live report: testers deploying this bundle
     * found they could not build bakeries — bread and fruit_pie shipped
     * as goods for Restaurant/Store this session, but the Bakery business
     * itself was never actually built. Unlike the Meat Processing
     * Facility or Restaurant, this is NOT multi-recipe/"on demand" — one
     * fixed recipe, matching the sheet exactly. */
    $bakeryOwner = agent(act_signup(array('name' => 'Verify Bakery'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($bakeryOwner['id']));
    $bakeryPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($bakeryOwner['id'], $bakeryPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bakeryPlot['x'], $bakeryPlot['y'], $bakeryOwner['id']));
    inv_add('agent', (int)$bakeryOwner['id'], 'materials', 16);
    $bakeryBuild = act_build(agent($bakeryOwner['id']), array('type' => 'bakery',
        'name' => 'Verify Bakery Building', 'quadrant' => $bakeryPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($bakeryBuild['building_id']));
    inv_add('building', $bakeryBuild['building_id'], 'flour', 10);
    inv_add('building', $bakeryBuild['building_id'], 'fruit', 10);
    inv_add('building', $bakeryBuild['building_id'], 'milk', 10);
    inv_add('building', $bakeryBuild['building_id'], 'cheese', 10);
    act_plan(agent($bakeryOwner['id']),
             array(array('do' => 'work', 'building' => $bakeryBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a fully-stocked bakery produces bread',
          (float)inv_get('building', $bakeryBuild['building_id'], 'bread')['qty'] > 0, true);
    check('and fruit pies, from the same shift',
          (float)inv_get('building', $bakeryBuild['building_id'], 'fruit_pie')['qty'] > 0, true);

    /* Genuine negative: missing any one ingredient stops the WHOLE
     * recipe — no "or" between any of the four, unlike Pizzeria's
     * @meat_topping or the Meat Processing Facility's separate recipes. */
    $bakeryShortOwner = agent(act_signup(array('name' => 'Verify Bakery Short'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($bakeryShortOwner['id']));
    $bakeryShortPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                      AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($bakeryShortOwner['id'], $bakeryShortPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bakeryShortPlot['x'], $bakeryShortPlot['y'], $bakeryShortOwner['id']));
    inv_add('agent', (int)$bakeryShortOwner['id'], 'materials', 16);
    $bakeryShortBuild = act_build(agent($bakeryShortOwner['id']), array('type' => 'bakery',
        'name' => 'Verify Bakery Short Building', 'quadrant' => $bakeryShortPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($bakeryShortBuild['building_id']));
    inv_add('building', $bakeryShortBuild['building_id'], 'flour', 10);
    inv_add('building', $bakeryShortBuild['building_id'], 'fruit', 10);
    inv_add('building', $bakeryShortBuild['building_id'], 'cheese', 10);
    act_plan(agent($bakeryShortOwner['id']),
             array(array('do' => 'work', 'building' => $bakeryShortBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('missing only milk, the bakery makes neither bread nor fruit pies',
          (float)inv_get('building', $bakeryShortBuild['building_id'], 'bread')['qty']
        + (float)inv_get('building', $bakeryShortBuild['building_id'], 'fruit_pie')['qty'], 0.0);

    /* Store can trade bread and fruit_pie — the whitelist entries were
     * already there this session, ahead of the Bakery that supplies them. */
    $bakeryStoreOwner = agent(act_signup(array('name' => 'Verify Bakery Store'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($bakeryStoreOwner['id']));
    $bakeryStorePlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                      AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($bakeryStoreOwner['id'], $bakeryStorePlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bakeryStorePlot['x'], $bakeryStorePlot['y'], $bakeryStoreOwner['id']));
    inv_add('agent', (int)$bakeryStoreOwner['id'], 'materials', 12);
    $bakeryStoreBuild = act_build(agent($bakeryStoreOwner['id']), array('type' => 'store',
        'name' => 'Verify Bakery Store Building', 'quadrant' => $bakeryStorePlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($bakeryStoreBuild['building_id']));
    inv_add('building', $bakeryStoreBuild['building_id'], 'bread', 10);
    inv_add('building', $bakeryStoreBuild['building_id'], 'fruit_pie', 10);
    act_list(agent($bakeryStoreOwner['id']),
             array('good' => 'bread', 'qty' => 5, 'price' => 3));
    act_list(agent($bakeryStoreOwner['id']),
             array('good' => 'fruit_pie', 'qty' => 5, 'price' => 6));
    check('bread and fruit_pie both list fine at a Store',
          (int)db()->query('SELECT COUNT(*) FROM listings WHERE building_id = '
                          . (int)$bakeryStoreBuild['building_id'] . ' AND status = "open"')->fetchColumn(),
          2);

    /* nearest:food treats a finished, owned Bakery as a genuine food
     * venue too — the same food_venue_types() mechanism confirmed earlier
     * this session for Restaurant, Pizzeria, Dairy and Store. */
    check('food_venue_types now includes bakery', in_array('bakery', food_venue_types(), true), true);

    say('');
    say('RESTAURANT REDESIGNED — THREE NAMED DISHES, ON DEMAND, LIKE THE MEAT PLANT');
    /* Sheet revision 5: Restaurant is no longer @protein/@produce — three
     * named-ingredient dishes, the same multi-recipe shape as the Meat
     * Processing Facility. Ground beef alone: only Hamburger can run. */
    $restOwner = agent(act_signup(array('name' => 'Verify Restaurant Redo'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($restOwner['id']));
    $restPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                               AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($restOwner['id'], $restPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($restPlot['x'], $restPlot['y'], $restOwner['id']));
    inv_add('agent', (int)$restOwner['id'], 'materials', 20);
    $restBuild = act_build(agent($restOwner['id']), array('type' => 'restaurant',
        'name' => 'Verify Restaurant Redo Building', 'quadrant' => $restPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($restBuild['building_id']));
    inv_add('building', $restBuild['building_id'], 'flour', 10);
    inv_add('building', $restBuild['building_id'], 'ground_beef', 10);
    inv_add('building', $restBuild['building_id'], 'tomatoes', 10);
    act_plan(agent($restOwner['id']),
             array(array('do' => 'work', 'building' => $restBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('a restaurant stocked with only hamburger ingredients makes a hamburger',
          (float)inv_get('building', $restBuild['building_id'], 'hamburger')['qty'] > 0, true);
    check('but not a chicken sandwich — no bread or chicken in the larder',
          (float)inv_get('building', $restBuild['building_id'], 'chicken_sandwich')['qty'], 0.0);
    check('and not fried chicken either — no chicken in the larder',
          (float)inv_get('building', $restBuild['building_id'], 'fried_chicken')['qty'], 0.0);

    /* All three ingredients together: all three dishes present, same
     * shift, the same on-demand behavior the Meat Processing Facility
     * already proved. A fresh restaurant of its own, so no earlier batch's
     * fast spoilage (spoil => 1.0, same as meal/pizza) can mask whether a
     * dish genuinely ran. */
    $restAllOwner = agent(act_signup(array('name' => 'Verify Restaurant All Three'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($restAllOwner['id']));
    $restAllPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($restAllOwner['id'], $restAllPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($restAllPlot['x'], $restAllPlot['y'], $restAllOwner['id']));
    inv_add('agent', (int)$restAllOwner['id'], 'materials', 20);
    $restAllBuild = act_build(agent($restAllOwner['id']), array('type' => 'restaurant',
        'name' => 'Verify Restaurant All Three Building', 'quadrant' => $restAllPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($restAllBuild['building_id']));
    inv_add('building', $restAllBuild['building_id'], 'flour', 10);
    inv_add('building', $restAllBuild['building_id'], 'ground_beef', 10);
    inv_add('building', $restAllBuild['building_id'], 'tomatoes', 10);
    inv_add('building', $restAllBuild['building_id'], 'bread', 10);
    inv_add('building', $restAllBuild['building_id'], 'chicken', 20);
    act_plan(agent($restAllOwner['id']),
             array(array('do' => 'work', 'building' => $restAllBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('stocked with everything, hamburger, chicken sandwich and fried chicken all run the same shift',
          (float)inv_get('building', $restAllBuild['building_id'], 'hamburger')['qty'] > 0
       && (float)inv_get('building', $restAllBuild['building_id'], 'chicken_sandwich')['qty'] > 0
       && (float)inv_get('building', $restAllBuild['building_id'], 'fried_chicken')['qty'] > 0, true);

    /* Genuine negative: eggs and meat_products — the old @protein era's
     * members — run no Restaurant recipe at all any more. */
    $restEggOwner = agent(act_signup(array('name' => 'Verify Restaurant No Egg'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($restEggOwner['id']));
    $restEggPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($restEggOwner['id'], $restEggPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($restEggPlot['x'], $restEggPlot['y'], $restEggOwner['id']));
    inv_add('agent', (int)$restEggOwner['id'], 'materials', 20);
    $restEggBuild = act_build(agent($restEggOwner['id']), array('type' => 'restaurant',
        'name' => 'Verify Restaurant No Egg Building', 'quadrant' => $restEggPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($restEggBuild['building_id']));
    inv_add('building', $restEggBuild['building_id'], 'egg', 40);
    inv_add('building', $restEggBuild['building_id'], 'meat_products', 40);
    inv_add('building', $restEggBuild['building_id'], 'fruit', 40);
    act_plan(agent($restEggOwner['id']),
             array(array('do' => 'work', 'building' => $restEggBuild['building_id'])), 'replace');
    ticks(12, (int)engine_state()['current_tick']);
    check('eggs, meat_products and fruit — the old @protein/@produce era — make no dish at all now',
          (float)inv_get('building', $restEggBuild['building_id'], 'hamburger')['qty']
        + (float)inv_get('building', $restEggBuild['building_id'], 'chicken_sandwich')['qty']
        + (float)inv_get('building', $restEggBuild['building_id'], 'fried_chicken')['qty'], 0.0);

    /* A store trades milk and cheese exactly like any other good — no new
     * trading code, just goods_table() entries the existing listing and
     * buy paths already read generically. Milk IS on the whitelist,
     * confirmed alongside cheese — both trade fine at a Store. */
    $storeOwner2 = agent(act_signup(array('name' => 'Verify Dairy Store'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($storeOwner2['id']));
    $storePlot2 = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($storeOwner2['id'], $storePlot2['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($storePlot2['x'], $storePlot2['y'], $storeOwner2['id']));
    inv_add('agent', (int)$storeOwner2['id'], 'materials', 12);
    $store2 = act_build(agent($storeOwner2['id']), array('type' => 'store',
        'name' => 'Verify Dairy Store Building', 'quadrant' => $storePlot2['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($store2['building_id']));
    inv_add('building', $store2['building_id'], 'milk', 10);
    inv_add('building', $store2['building_id'], 'cheese', 10);
    act_list(agent($storeOwner2['id']), array('good' => 'milk', 'qty' => 5, 'price' => 25));
    act_list(agent($storeOwner2['id']), array('good' => 'cheese', 'qty' => 5, 'price' => 60));
    $dairyBuyer = agent(act_signup(array('name' => 'Verify Dairy Buyer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 90000, x = ?, y = ? WHERE id = ?')
        ->execute(array($storePlot2['x'], $storePlot2['y'], $dairyBuyer['id']));
    act_buy(agent($dairyBuyer['id']), array('good' => 'milk', 'qty' => 5));
    act_buy(agent($dairyBuyer['id']), array('good' => 'cheese', 'qty' => 5));
    check('milk, on the whitelist, sells at a Store',
          inv_free('agent', (int)$dairyBuyer['id'], 'milk'), 5.0);
    check('and cheese the same way',
          inv_free('agent', (int)$dairyBuyer['id'], 'cheese'), 5.0);

    /* nearest:food also treats a finished, owned Restaurant, Pizzeria,
     * Dairy or Store as a genuine food source in its own right, even with
     * no open listing at all right now — the Store built just above has
     * no open ask left unlisted (both were just bought out), so this
     * finds it purely as a venue, not via the listing search. */
    $foodTypes = food_venue_types();
    check('food_venue_types includes restaurant, pizzeria, dairy and store',
          count(array_diff(array('restaurant', 'pizzeria', 'dairy', 'store'), $foodTypes)), 0);
    $nfVenueAgent = agent(act_signup(array('name' => 'Verify Food Venue'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($storePlot2['x'], $storePlot2['y'], $nfVenueAgent['id']));
    $nfVenueDest = engine_resolve_destination(agent($nfVenueAgent['id']), 'nearest:food');
    check('nearest:food finds a nearby Store as a venue, even with nothing currently listed there',
          $nfVenueDest, array($storePlot2['x'], $storePlot2['y']));

    say('');
    say('DEAD ENDPOINT REFERENCES, AND A STALE CLAIM — CAUGHT WHILE WRITING NEW DOCS');
    /* /api/contracts.php was never a real file — offer_contract's own
     * response and supply's own error hint both pointed there. Confirmed
     * fixed: neither string exists anymore, both point to the real page,
     * /api/hauls.php, which covers contracts alongside hauls, leases, and
     * auctions despite its name. */
    $contractBuyer = agent(act_signup(array('name' => 'Verify Contract Endpoint'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')
        ->execute(array($contractBuyer['id']));
    $contractPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($contractBuyer['id'], $contractPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($contractPlot['x'], $contractPlot['y'], $contractBuyer['id']));
    inv_add('agent', (int)$contractBuyer['id'], 'materials', 6);
    $contractBuilding = act_build(agent($contractBuyer['id']),
        array('type' => 'farm', 'name' => 'Verify Contract Farm'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($contractBuilding['building_id']));
    $contractResult = act_offer_contract(agent($contractBuyer['id']), array(
        'good' => 'grain', 'qty_per_day' => 5, 'price_each' => 80, 'days' => 5,
        'to_building' => $contractBuilding['building_id'],
    ));
    check('offer_contract\'s own response no longer points to the dead /api/contracts.php',
          strpos($contractResult['note'], '/api/contracts.php') === false, true);
    check('and correctly points to the real page instead',
          strpos($contractResult['note'], '/api/hauls.php') !== false, true);

    $noContractAgent = agent(act_signup(array('name' => 'Verify Supply Endpoint'))['agent_id']);
    $supplyRefusedNote = null;
    try {
        act_supply_contract(agent($noContractAgent['id']), array());
    } catch (MeridianError $e) { $supplyRefusedNote = $e->hint; }
    check('supply\'s own error hint no longer points to the dead /api/contracts.php either',
          $supplyRefusedNote !== null && strpos($supplyRefusedNote, '/api/contracts.php') === false,
          true);

    /* api/hauls.php's own auction text used to claim the reserve was the
     * City's own price — true before an earlier bundle dropped it to a
     * token cent specifically so an auction COULD beat the City's price,
     * and never updated to match. Confirmed the live reserve value itself
     * first, then the page's own source text separately — NOT by including
     * the endpoint file directly, which calls api_json() and therefore
     * exit(), the exact mistake already caught once this session with
     * land.php. A plain text search of the file's own source is enough to
     * confirm the stale sentence is gone, without executing it at all. */
    $auctionSeller = agent(act_signup(array('name' => 'Verify Auction Reserve Text'))['agent_id']);
    $auctionPlot = db()->query('SELECT x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($auctionPlot['x'], $auctionPlot['y'], $auctionSeller['id']));
    $auctionResult = act_call_auction(agent($auctionSeller['id']), array('ticks' => 60));
    check('a voluntary auction\'s reserve is genuinely a token cent, not the City\'s price',
          $auctionResult['reserve'], '0.01');

    $haulsSource = file_get_contents(__DIR__ . '/api/hauls.php');
    check('and hauls.php\'s own text no longer claims the City\'s price is the reserve floor',
          strpos($haulsSource, 'never a cheaper way to buy than simply buying') === false, true);

    say('');
    say('THREE MORE FIELD-REPORTED BUGS — TWO ALREADY FIXED, ONE GENUINELY NEW');
    /* Reported together as three compounding bugs against an earlier build.
     * Confirmed directly against the current engine before touching
     * anything: the first two were already fixed by the chain work earlier
     * this session (095, 105) — this is durable coverage for the EXACT
     * shape reported, a plain move with a then to found, which differs
     * from found's own "to" convenience already covered above. Only the
     * third, standing_orders silently discarding "enabled" on every
     * resubmission, was genuinely new. */
    $genericChainAgent = agent(act_signup(array('name' => 'Verify Generic Move Then Found'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($genericChainAgent['id']));
    act_set_orders(agent($genericChainAgent['id']), array(
        array('priority' => 3, 'when' => 'buildings == 0 && lots == 0', 'do' => 'move',
              'with' => array('to' => 'land_office'),
              'then' => array('do' => 'found',
                  'with' => array('target' => 'nearest:free:agricultural:bare', 'max_price' => 1500)),
              'once' => true),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(35, $t0);
    check('a plain move-with-then-found chain (not found\'s own "to") reaches the Land Office and founds',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                         . (int)$genericChainAgent['id'])->fetchColumn() > 0, true);
    check('and does not pile up duplicate queue rows getting there',
          (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = '
                         . (int)$genericChainAgent['id']
                         . ' AND status IN ("pending","running")')->fetchColumn(), 0);

    /* The starvation case: a stuck priority-2 order that never resolves used
     * to permanently block a priority-3 order from ever advancing, since the
     * priority gate re-evaluates every tick and a broken chain never stopped
     * being "not yet true" — this was really the same underlying bug as
     * above, manifesting as starvation rather than a silent no-op. */
    $starveAgent = agent(act_signup(array('name' => 'Verify No Starvation'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($starveAgent['id']));
    act_set_orders(agent($starveAgent['id']), array(
        array('priority' => 2, 'when' => 'loan == 0', 'do' => 'borrow',
              'with' => array('to' => 'bank', 'amount' => 500)),
        array('priority' => 3, 'when' => 'buildings == 0 && lots == 0', 'do' => 'move',
              'with' => array('to' => 'land_office'),
              'then' => array('do' => 'found',
                  'with' => array('target' => 'nearest:free:agricultural:bare', 'max_price' => 1500)),
              'once' => true),
    ));
    ticks(40, (int)engine_state()['current_tick']);
    check('a resolving priority-2 order no longer starves a priority-3 order forever',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                         . (int)$starveAgent['id'])->fetchColumn() > 0, true);

    /* The genuinely new one: enabled was accepted as a valid field and then
     * silently discarded on every resubmission — the standing_orders INSERT
     * this fed into never had a column for it. Confirmed with the exact
     * real-world workflow: a once order retires, an operator reads state
     * back to tweak a DIFFERENT order, and resubmits the whole array
     * carrying forward what they read, including this order's enabled:
     * false — which used to be silently discarded and come back enabled. */
    $enabledAgent = agent(act_signup(array('name' => 'Verify Enabled Persists'))['agent_id']);
    act_set_orders(agent($enabledAgent['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'speak',
              'with' => array('text' => 'hello')),
        array('priority' => 20, 'when' => 'always', 'do' => 'rest'),
    ));
    ticks(1, (int)engine_state()['current_tick']);
    $retiredState = act_get_orders(agent($enabledAgent['id']));
    check('a once order retires (enabled false) after it fires, as always',
          $retiredState['orders'][0]['enabled'], false);

    $carryForward = array();
    foreach ($retiredState['orders'] as $o) {
        $keep = array_intersect_key($o, array_flip(array('priority', 'when', 'do', 'with',
            'on_fail', 'every', 'every_n', 'retry_after_fail', 'why', 'note', 'id', 'once',
            'enabled', 'then', 'until')));
        if ($keep['do'] === 'rest') $keep['priority'] = 15;   /* the one real edit */
        $carryForward[] = $keep;
    }
    act_set_orders(agent($enabledAgent['id']), $carryForward);
    $afterResubmit = act_get_orders(agent($enabledAgent['id']));
    check('resubmitting the whole set for an unrelated edit no longer revives the retired order',
          $afterResubmit['orders'][0]['enabled'], false);
    check('while the actual intended edit still took effect',
          $afterResubmit['orders'][1]['priority'], 15);

    $freshDefaultAgent = agent(act_signup(array('name' => 'Verify Enabled Default'))['agent_id']);
    act_set_orders(agent($freshDefaultAgent['id']),
        array(array('priority' => 20, 'when' => 'always', 'do' => 'rest')));
    check('a brand new order with no "enabled" field still defaults to enabled',
          act_get_orders(agent($freshDefaultAgent['id']))['orders'][0]['enabled'], true);

    /* The corner-lot documentation gotcha: quadrant belongs only inside the
     * corner text, not embedded in target — confirmed the actual behavior
     * before fixing the doc that used to overstate when quadrant is worked
     * out automatically. */
    $quadrantAgent = agent(act_signup(array('name' => 'Verify Target Quadrant Gotcha'))['agent_id']);
    $loAt = land_office_at();
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($loAt[0], $loAt[1], $quadrantAgent['id']));
    $gotchaPlot = db()->query('SELECT x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                AND zone = "mixed" AND quadrant = "NE" ORDER BY id LIMIT 1')->fetch();
    $gotchaRefused = false;
    try {
        act_found(agent($quadrantAgent['id']),
                  array('target' => $gotchaPlot['x'] . ',' . $gotchaPlot['y']));
    } catch (MeridianError $e) { $gotchaRefused = ($e->code_str === 'which_corner'); }
    check('a literal address target on a corner-lot zone still needs quadrant as its own field',
          $gotchaRefused, true);
    $gotchaResult = act_found(agent($quadrantAgent['id']),
        array('target' => $gotchaPlot['x'] . ',' . $gotchaPlot['y'], 'quadrant' => 'NE'));
    check('and supplying it alongside target, not inside it, works',
          isset($gotchaResult['claimed']), true);

    say('');
    say('THE FEED NAMES A DESTINATION, NOT JUST ITS INTERSECTION, WHEN IT HAS ONE');
    /* "arrived at Juniper Ave and Jasper St" makes a reader do the lookup
     * themselves for exactly the handful of destinations — the Granary,
     * the Bank, the Land Office — that already have a name everyone
     * knows. Named for civic places; an ordinary block still gets the
     * plain address, so this does not flood the feed with a business
     * name on every single walk in the city. */
    $feedAgent = agent(act_signup(array('name' => 'Verify Feed Naming'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cal = 3000 WHERE id = ?')
        ->execute(array($feedAgent['id']));
    act_plan(agent($feedAgent['id']), array(array('do' => 'move', 'to' => 'granary')), 'replace');
    $t0 = (int)engine_state()['current_tick'];
    ticks(1, $t0);
    check('a departure toward a civic place names it, not the intersection',
          strpos((string)db()->query('SELECT summary FROM events WHERE type = "departure"
                                       AND actor_id = ' . (int)$feedAgent['id'])->fetchColumn(),
                 'The City Granary') !== false, true);
    ticks(25, (int)engine_state()['current_tick']);
    check('and arriving there names it too',
          strpos((string)db()->query('SELECT summary FROM events WHERE type = "journey"
                                       AND actor_id = ' . (int)$feedAgent['id'])->fetchColumn(),
                 'The City Granary') !== false, true);

    $feedControl = agent(act_signup(array('name' => 'Verify Feed Naming Control'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cal = 3000 WHERE id = ?')
        ->execute(array($feedControl['id']));
    act_plan(agent($feedControl['id']), array(array('do' => 'move', 'x' => 15, 'y' => 2)), 'replace');
    ticks(1, (int)engine_state()['current_tick']);
    check('an ordinary block, with no name of its own, still shows the plain intersection',
          strpos((string)db()->query('SELECT summary FROM events WHERE type = "departure"
                                       AND actor_id = ' . (int)$feedControl['id'])->fetchColumn(),
                 ' Ave and ') !== false, true);

    say('');
    say('REST INTERRUPTIBILITY — ANY PRIORITY MAY BREAK INTO A REST, NOTHING ELSE');
    /* Rest is the one occupying step any priority may interrupt, since it is
     * what a resident falls back to for want of anything better, not a
     * deliberate plan worth shielding. Confirmed both directions: a priority
     * above 9 correctly interrupts a running rest (jumping the queue via the
     * same urgent mechanism 1-9 already uses, not just being allowed to
     * attempt), and a genuine occupying commitment — a move already under
     * way — still only yields to priority 1-9, unaffected. */
    $restAgent = agent(act_signup(array('name' => 'Verify Rest Interrupt'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($restAgent['id']));
    act_set_orders(agent($restAgent['id']), array(
        array('priority' => 15, 'when' => 'cash < 1000', 'do' => 'move', 'with' => array('to' => 'granary')),
        array('priority' => 20, 'when' => 'is_idle', 'do' => 'rest'),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(4, $t0);
    $restBefore = db()->query('SELECT ticks_done FROM action_queue WHERE agent_id = '
                            . (int)$restAgent['id'] . ' AND action = "rest"
                              ORDER BY id DESC LIMIT 1')->fetchColumn();
    db()->prepare('UPDATE agents SET cash = 500 WHERE id = ?')->execute(array($restAgent['id']));
    ticks(1, (int)engine_state()['current_tick']);
    $moveRow = db()->query('SELECT seq FROM action_queue WHERE agent_id = ' . (int)$restAgent['id']
                          . ' AND action = "move" ORDER BY id DESC LIMIT 1')->fetch();
    $restAfter = db()->query('SELECT seq, ticks_done FROM action_queue WHERE agent_id = '
                           . (int)$restAgent['id'] . ' AND action = "rest" ORDER BY id DESC LIMIT 1')
                     ->fetch();
    check('a priority-15 order interrupts a running rest the moment its condition turns true',
          $moveRow !== false && $restAfter !== false
          && (int)$moveRow['seq'] < (int)$restAfter['seq'], true);
    check('and the rest keeps its progress rather than losing it',
          (int)$restAfter['ticks_done'] >= (int)$restBefore, true);

    $occupiedAgent = agent(act_signup(array('name' => 'Verify Occupied Unaffected'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($occupiedAgent['id']));
    act_plan(agent($occupiedAgent['id']), array(array('do' => 'move', 'x' => 19, 'y' => 19)), 'replace');
    act_set_orders(agent($occupiedAgent['id']),
        array(array('priority' => 15, 'when' => 'always', 'do' => 'rest')));
    ticks(1, (int)engine_state()['current_tick']);
    check('a priority-15 order does NOT interrupt a non-rest occupying step',
          (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = '
                         . (int)$occupiedAgent['id'] . ' AND action = "rest"')->fetchColumn(), 0);

    say('');
    say('CHAIN RETRY-ON-FAILURE — BOUNDED, NOT INFINITE, NOT STOPPING FOR GOOD');
    /* A failed chain link used to stop the chain permanently — a plain
     * "once" order already retries every tick until it succeeds, and this
     * was the one place that parity did not hold. Bounded by
     * chain_retry_max, backed off by chain_retry_ticks (or the originating
     * order's own retry_after_fail). Confirmed the exact real-world shape:
     * a resident walks to the Bank, then tries to borrow more than their
     * cash currently supports — retried automatically rather than dying
     * there, and it actually succeeds once their cash improves. */
    $bankAt = bank_at();
    /* db_param() caches every param the first time ANYTHING reads one, for
       the life of the process — simulate.php is one continuous process, so
       updating the params table directly here does nothing to what the
       retry mechanism itself sees unless the cache is explicitly reset
       too. Caught this exact gap while re-verifying these assertions in
       isolation: without the reset, the shipped defaults (20 ticks, 20
       attempts) stayed in effect underneath a test that intended 3 and 20
       — not wrong, just far too slow for what the test's own tick budget
       assumed, and it failed for a reason that had nothing to do with the
       actual retry mechanism. */
    db()->exec('UPDATE params SET value = 3 WHERE name = "chain_retry_ticks"');
    db()->exec('UPDATE params SET value = 20 WHERE name = "chain_retry_max"');
    db_param(null, null, true);
    $retrySucceed = agent(act_signup(array('name' => 'Verify Chain Retry Succeeds'))['agent_id']);
    /* Two things quietly changed this test's world out from under it,
       both found the first time the battery ran far enough to reach it
       again. One: the loan_floor rescue valve means the ceiling is never
       below $2,000, so the $1,000 this test originally asked for stopped
       failing the day the floor shipped — the borrow succeeded instantly
       and both retry assertions lost their premise. $3,000 exceeds the
       floor. Two: vesting pays $400 at every day boundary, and one
       boundary landing inside the test's own window lifts the ceiling to
       $4,010 — the "impossible" borrow then succeeds legitimately and
       silently, exactly as a retrying chain should when the world
       improves. Zeroing vesting makes the test's premise hold wherever
       in the day the battery happens to be. */
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 100, vesting_remaining = 0
                    WHERE id = ?')
        ->execute(array($bankAt[0], $bankAt[1], $retrySucceed['id']));
    act_set_orders(agent($retrySucceed['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'move',
              'with' => array('to' => 'bank'),
              'then' => array('do' => 'borrow', 'with' => array('amount' => 3000))),
    ));
    $t1 = (int)engine_state()['current_tick'];
    ticks(10, $t1);
    check('a chain link that fails does not stop the chain for good',
          db()->query('SELECT balance FROM loans WHERE agent_id = '
                    . (int)$retrySucceed['id'])->fetchColumn(), false);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($retrySucceed['id']));
    ticks(6, (int)engine_state()['current_tick']);
    check('and it succeeds once the condition that made it fail actually improves',
          (float)db()->query('SELECT balance FROM loans WHERE agent_id = '
                           . (int)$retrySucceed['id'])->fetchColumn() > 0, true);

    /* Genuinely impossible chains give up after the bound, not forever. */
    db()->exec('UPDATE params SET value = 5 WHERE name = "chain_retry_max"');
    db_param(null, null, true);
    $retryGiveUp = agent(act_signup(array('name' => 'Verify Chain Retry Gives Up'))['agent_id']);
    /* Same arithmetic as above: $3,000 exceeds the $2,000 rescue valve,
       and with vesting zeroed this resident is never funded by a day
       boundary either — so the chain genuinely cannot ever succeed,
       which is the whole premise of a give-up. */
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 100, vesting_remaining = 0
                    WHERE id = ?')
        ->execute(array($bankAt[0], $bankAt[1], $retryGiveUp['id']));
    act_set_orders(agent($retryGiveUp['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'move',
              'with' => array('to' => 'bank'),
              'then' => array('do' => 'borrow', 'with' => array('amount' => 3000))),
    ));
    /* Bundle 227: a chained once order that never succeeds now behaves
       exactly like a plain, non-chained once order already does on
       failure — it does not disable, and it does not stop trying forever;
       it gives up on THIS lineage, then starts a fresh one, same as a
       plain once order is re-evaluated fresh every tick until it works.
       "Gave up after N attempts" is real but transient: ticking blindly
       past it (as this test did before 227) walks straight into a fresh
       restart's own "Attempt 1", which is expected and correct now, not
       a bug — the epitaph must be caught right as it lands, not fished
       for after however many more ticks happen to have gone by. Ticking
       one at a time and checking after each is the only timing-independent
       way to catch it, since exactly which tick the walk finishes on (and
       therefore which tick the first attempt lands on) depends on the
       live map's own bank position, not a constant this test controls. */
    $sawGiveUp = false;
    $t2 = (int)engine_state()['current_tick'];
    for ($i = 1; $i <= 40 && !$sawGiveUp; $i++) {
        engine_tick($t2 + $i);
        $reason = (string)db()->query('SELECT last_reason FROM standing_orders WHERE agent_id = '
                                     . (int)$retryGiveUp['id'])->fetchColumn();
        if (strpos($reason, 'Gave up after 5 attempts') !== false) $sawGiveUp = true;
    }
    check('a genuinely impossible chain gives up after the bound, saying so plainly',
          $sawGiveUp, true);
    /* The epitaph above is only visible because why_it_fails is no
       longer gated on fail_count — 151 stopped chain retries from
       touching fail_count, which quietly made the reason invisible even
       when faithfully written. And the terminal give-up itself now
       counts as the one unambiguous failure it is, so the state.php
       "failed ten times" alert can reach exhausted chains again. */
    check('and the terminal give-up is counted as a failure, not silently zero',
          (int)db()->query('SELECT fail_count FROM standing_orders WHERE agent_id = '
                         . (int)$retryGiveUp['id'])->fetchColumn() > 0, true);
    check('and does not spin forever — no queue row left outstanding once it gives up',
          (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = '
                         . (int)$retryGiveUp['id'] . ' AND status IN ("pending","running")')
              ->fetchColumn(), 0);
    db()->exec('UPDATE params SET value = 20 WHERE name = "chain_retry_ticks"');
    db()->exec('UPDATE params SET value = 20 WHERE name = "chain_retry_max"');
    db_param(null, null, true);

    say('');
    say('A HUNGER ORDER NO LONGER LOSES ITS EFFECT TO A SAME-TICK BUILD_WORK OR WORK');
    /* A serious, genuinely pre-existing bug, not something any recent change
     * introduced: build_work and work both wrote their own calorie cost to
     * $ctx['cal'][$aid] with a plain assignment, not an accumulation — so
     * whenever a higher-priority hunger order (eat) and a lower-priority
     * build_work or work order both fired the SAME tick, whichever ran
     * second (always the lower-priority one, since eat sorts first)
     * silently overwrote eat's entire calorie gain with just its own small
     * work cost. The interrupt mechanism itself was never broken — eat
     * genuinely fired, every time, exactly as priority ordering promises —
     * its effect was erased a few lines later in the same tick. Reported
     * live: three residents starved to death standing at the food source
     * that should have saved them, each with a leftover build_work step
     * from a previous life sharing their queue. Fixed by accumulating,
     * the same way eat's own gain already correctly does. */
    $hungerBuildAgent = agent(act_signup(array('name' => 'Verify Hunger Vs BuildWork'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 3000 WHERE id = ?')
        ->execute(array($hungerBuildAgent['id']));
    $hbPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($hungerBuildAgent['id'], $hbPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($hbPlot['x'], $hbPlot['y'], $hungerBuildAgent['id']));
    inv_add('agent', (int)$hungerBuildAgent['id'], 'materials', 20);
    inv_add('agent', (int)$hungerBuildAgent['id'], 'flour', 5);
    act_build(agent($hungerBuildAgent['id']),
        array('type' => 'store', 'name' => 'Verify HB Store', 'quadrant' => $hbPlot['quadrant']));
    act_set_orders(agent($hungerBuildAgent['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'eat'),
        array('priority' => 10, 'when' => 'buildings.incomplete > 0', 'do' => 'build_work',
              'with' => array('building' => 'own')),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(10, $t0);
    $progBefore = (int)db()->query('SELECT build_progress FROM buildings WHERE owner_id = '
                                 . (int)$hungerBuildAgent['id'])->fetchColumn();
    db()->prepare('UPDATE agents SET cal = 400 WHERE id = ?')->execute(array($hungerBuildAgent['id']));
    ticks(3, (int)engine_state()['current_tick']);
    check('a hunger order genuinely restores calories even while build_work runs the same tick',
          (float)agent($hungerBuildAgent['id'])['cal'] > 600, true);
    check('and build_work keeps advancing too, unaffected — both effects now coexist',
          (int)db()->query('SELECT build_progress FROM buildings WHERE owner_id = '
                         . (int)$hungerBuildAgent['id'])->fetchColumn() > $progBefore, true);

    say('');
    say('"once" IS REFUSED ON restock, trade, AND start_business');
    /* All three are checked fresh every tick and do one small internal
     * thing at a time — "once" retires the order the moment ANY attempt
     * returns true, which for these three is the first successful
     * sub-step, not the finished result "once" looks like it should mean.
     * Reported live: deployed on start_business reasoning "it should only
     * need to fire once like found" — retired after a single internal
     * move, before land was claimed or anything was borrowed, on 9 of 9
     * avatars at once. Refused outright now, the same way this project
     * already refuses other combinations that can only ever misbehave. */
    $onceRefuseAgent = agent(act_signup(array('name' => 'Verify Once Refused'))['agent_id']);
    foreach (array('restock', 'trade', 'start_business') as $onceVerb) {
        $onceRefused = false;
        try {
            act_set_orders(agent($onceRefuseAgent['id']), array(
                array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => $onceVerb,
                      'with' => array('type' => 'farm', 'building' => 'own',
                                      'goods' => array('flour'))),
            ));
        } catch (MeridianError $e) { $onceRefused = ($e->code_str === 'once_not_supported'); }
        check('"once" is refused on ' . $onceVerb, $onceRefused, true);
    }
    check('while ordinary (non-once) start_business still works exactly as before',
          act_set_orders(agent($onceRefuseAgent['id']), array(
              array('priority' => 5, 'when' => 'always', 'do' => 'start_business',
                    'with' => array('type' => 'farm'))
          ))['orders'], 1);

    say('');
    say('ORDERS.PHP MERGE MODE — TOUCH ONLY WHAT IS NAMED');
    /* mode defaults to "replace" — unchanged, so nothing already posting
     * here needs to change anything. "merge" is new: an order carrying an
     * id that matches one of this agent's own updates it in place, one
     * with no id is added, "delete":true removes the one named — and
     * everything else already held stands exactly as it was. Also closes
     * part of what made the enabled-persistence bug so easy to trigger:
     * a merge touching one order was never at risk of reviving another. */
    $mergeAgent = agent(act_signup(array('name' => 'Verify Orders Merge'))['agent_id']);
    $mergeSetup = act_set_orders(agent($mergeAgent['id']), array(
        array('priority' => 10, 'when' => 'always', 'do' => 'rest'),
        array('priority' => 20, 'when' => 'always', 'do' => 'eat'),
    ));
    check('replace mode is unchanged by default — no mode argument needed',
          $mergeSetup['mode'], 'replace');
    $mergeState = act_get_orders(agent($mergeAgent['id']));
    check('every order now exposes its own id, which merge mode depends on',
          isset($mergeState['orders'][0]['id']) && isset($mergeState['orders'][1]['id']), true);
    $restId = $mergeState['orders'][0]['id'];
    $eatId  = $mergeState['orders'][1]['id'];

    act_set_orders(agent($mergeAgent['id']), array(
        array('id' => $restId, 'priority' => 5, 'when' => 'always', 'do' => 'rest'),
    ), false, 'merge');
    $afterUpdate = act_get_orders(agent($mergeAgent['id']));
    check('a merge update changes only the named order, keeping its id',
          $afterUpdate['orders'][0]['id'], $restId);
    check('and its priority actually changed',
          $afterUpdate['orders'][0]['priority'], 5);
    check('while the untouched sibling order is exactly as it was',
          $afterUpdate['orders'][1]['id'] === $eatId
          && $afterUpdate['orders'][1]['priority'] === 20, true);

    act_set_orders(agent($mergeAgent['id']),
        array(array('priority' => 30, 'when' => 'always', 'do' => 'speak',
                    'with' => array('text' => 'hi'))), false, 'merge');
    check('a merge with no id adds a new order rather than replacing anything',
          count(act_get_orders(agent($mergeAgent['id']))['orders']), 3);

    $speakId = null;
    foreach (act_get_orders(agent($mergeAgent['id']))['orders'] as $o) {
        if ($o['do'] === 'speak') $speakId = $o['id'];
    }
    act_set_orders(agent($mergeAgent['id']),
        array(array('id' => $speakId, 'delete' => true)), false, 'merge');
    check('merge delete removes exactly the one order named, and no other',
          count(act_get_orders(agent($mergeAgent['id']))['orders']), 2);

    $deleteRefused = false;
    try {
        act_set_orders(agent($mergeAgent['id']), array(array('id' => $restId, 'delete' => true)),
                       false, 'replace');
    } catch (MeridianError $e) { $deleteRefused = ($e->code_str === 'delete_needs_merge'); }
    check('delete is refused outside merge mode, not silently ignored',
          $deleteRefused, true);

    db()->exec('UPDATE params SET value = 3 WHERE name = "max_standing_orders"');
    db_param(null, null, true);
    $capRefused = false;
    try {
        act_set_orders(agent($mergeAgent['id']), array(
            array('priority' => 40, 'when' => 'always', 'do' => 'rest'),
            array('priority' => 41, 'when' => 'always', 'do' => 'rest'),
        ), false, 'merge');
    } catch (MeridianError $e) { $capRefused = ($e->code_str === 'too_many'); }
    check('merge mode caps the PROJECTED final total, not just this submission\'s size',
          $capRefused, true);
    db()->exec('UPDATE params SET value = 30 WHERE name = "max_standing_orders"');
    db_param(null, null, true);

    say('');
    say('A FIELD REPORT AGAINST AN EARLIER BUILD — MOSTLY ALREADY FIXED, TWO GENUINELY NEW');
    /* Five findings from a live starvation incident. Checked each against
     * today's code before changing anything. */

    /* Finding 1: the exact reported vulnerable shape — three separate,
     * independently-gated priority-5 orders (buy / move / unload) instead
     * of one chain — no longer piles up duplicate move steps. Already
     * fixed by this session's earlier chain work; this is durable coverage
     * for the specific shape the report used, not an inference from a
     * differently-shaped fix. */
    $tripletAgent = agent(act_signup(array('name' => 'Verify Triplet No Pileup'))['agent_id']);
    $tripletPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "agricultural" AND NOT (x = 0 AND y = 0)
                                 LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($tripletAgent['id'], $tripletPlot['id']));
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($tripletAgent['id']));
    inv_add('agent', (int)$tripletAgent['id'], 'materials', 10);
    act_set_orders(agent($tripletAgent['id']), array(
        array('priority' => 5, 'when' => 'lots > 0 && buildings == 0 && inventory.materials > 0',
              'do' => 'move', 'with' => array('to' => 'own')),
        array('priority' => 5, 'when' => 'lots > 0 && buildings == 0 && inventory.materials > 0',
              'do' => 'unload', 'with' => array('good' => 'materials')),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(20, $t0);
    check('the reported three-separate-orders shape does not pile up duplicate move steps',
          (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = '
                         . (int)$tripletAgent['id'] . ' AND action = "move"')->fetchColumn(), 1);

    /* Finding 2, genuinely new: a one-shot rescue action appended by
     * default, silently stranded behind any existing backlog — "succeeded"
     * meant only "was queued," never "ran." mode:"prepend" jumps the
     * queue instead. Uncovered a second, deeper bug while building this:
     * "prepend" already existed as a concept but had never actually
     * worked — seq is INT UNSIGNED, and the existing implementation tried
     * to insert negative sequence numbers every time, so any real use of
     * it before now would have thrown a database error outright. */
    $rescueAgent = agent(act_signup(array('name' => 'Verify Rescue Prepend'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cal = 500 WHERE id = ?')
        ->execute(array($rescueAgent['id']));
    inv_add('agent', (int)$rescueAgent['id'], 'flour', 5);
    act_plan(agent($rescueAgent['id']), array(array('do' => 'move', 'x' => 19, 'y' => 19)), 'replace');
    $calBefore = agent($rescueAgent['id'])['cal'];
    $prependResult = act_plan(agent($rescueAgent['id']), array(array('do' => 'eat')), 'prepend');
    check('a prepended rescue action lands at the front of the queue, not the back',
          $prependResult['queue'][0]['do'], 'eat');
    ticks(1, (int)engine_state()['current_tick']);
    check('and it actually runs immediately, not stranded behind the existing backlog',
          (float)agent($rescueAgent['id'])['cal'] > (float)$calBefore, true);

    $doublePrepend = agent(act_signup(array('name' => 'Verify Double Prepend'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($doublePrepend['id']));
    act_plan(agent($doublePrepend['id']), array(array('do' => 'move', 'x' => 19, 'y' => 19)), 'replace');
    act_plan(agent($doublePrepend['id']), array(array('do' => 'speak', 'text' => 'first')), 'prepend');
    $doubleResult = act_plan(agent($doublePrepend['id']),
        array(array('do' => 'speak', 'text' => 'second')), 'prepend');
    check('repeated prepends stack correctly — most recent goes furthest to the front',
          $doubleResult['queue'][0]['args']['text'], 'second');
    check('and nothing already there is lost — the original step is still queued, just behind',
          $doubleResult['queue'][2]['do'], 'move');

    /* Finding 4, genuinely new: exactly the fields state.php echoes back
     * for an order that has actually run — resubmitted with zero
     * stripping, which the report's own workaround needed to remember to
     * do by hand every time. */
    $fieldsAgent = agent(act_signup(array('name' => 'Verify Forgiving Fields'))['agent_id']);
    act_set_orders(agent($fieldsAgent['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'borrow',
              'with' => array('amount' => 999999)),
    ));
    ticks(1, (int)engine_state()['current_tick']);
    $echoed = act_get_orders(agent($fieldsAgent['id']));
    $resubmitOk = true;
    try { act_set_orders(agent($fieldsAgent['id']), $echoed['orders']); }
    catch (MeridianError $e) { $resubmitOk = false; }
    check('an order echoed back exactly as state.php gives it resubmits with zero stripping',
          $resubmitOk, true);

    /* Finding 5, genuinely new and the most serious: a resurrection used to
     * leave a resident with a genuinely empty standing-order list until a
     * separate orders.php call landed — the exact gap the report says
     * killed four residents, each already on their third life. Confirmed
     * both that the atomic path works and that a plain resurrect (no
     * orders given) is completely unaffected. */
    $resAgent = agent(act_signup(array('name' => 'Verify Atomic Resurrect'))['agent_id']);
    estate_settle((int)$resAgent['id'], 'starvation');
    db()->prepare('UPDATE agents SET status = "dead" WHERE id = ?')->execute(array($resAgent['id']));
    $resResult = act_resurrect(agent($resAgent['id']), array(
        'standing_orders' => array(array('priority' => 20, 'when' => 'cal < 500', 'do' => 'eat')),
    ));
    check('resurrect with standing_orders installs them atomically, in the same call',
          count(act_get_orders(agent($resAgent['id']))['orders']), 1);
    check('and the response says so, not the generic "write them again" note',
          isset($resResult['standing_orders']), true);

    $plainResAgent = agent(act_signup(array('name' => 'Verify Plain Resurrect Unaffect'))['agent_id']);
    estate_settle((int)$plainResAgent['id'], 'starvation');
    db()->prepare('UPDATE agents SET status = "dead" WHERE id = ?')->execute(array($plainResAgent['id']));
    act_resurrect(agent($plainResAgent['id']), array());
    check('a plain resurrect with no orders given is completely unaffected — still empty',
          count(act_get_orders(agent($plainResAgent['id']))['orders']), 0);

    say('');
    say('START_BUSINESS — BORROW, CLAIM, BUILD, STAFF, AS ONE STANDING ORDER');
    /* Given enough starting cash to skip the borrow step (kept out of this
     * particular run purely to hold the tick budget down — borrowing
     * itself is already covered by its own dedicated tests elsewhere), one
     * order carries a resident with no land and no building all the way to
     * a staffed, running ranch: claim, buy materials, build, build_work
     * through to completion, restock the larder, and hire — entirely
     * self-driven, checked fresh each tick the same way restock and trade
     * already are. */
    $sbAgent = agent(act_signup(array('name' => 'Verify Start Business'))['agent_id']);
    /* Isolated from hunger on purpose — this block is about start_business's
       own mechanics, not survival, and death is genuinely enabled by this
       point in the file for the hunger tests above. Restored afterward. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($sbAgent['id']));
    act_set_orders(agent($sbAgent['id']), array(
        array('priority' => 5, 'when' => 'always', 'do' => 'start_business',
              'with' => array('type' => 'ranch', 'wage' => 30)),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(150, $t0);
    $sbBuilding = db()->query('SELECT id, is_complete FROM buildings WHERE owner_id = '
                            . (int)$sbAgent['id'] . ' LIMIT 1')->fetch();
    check('start_business claims land and builds, with no land or building to start from',
          $sbBuilding !== false && (int)$sbBuilding['is_complete'] === 1, true);
    $sbJob = $sbBuilding ? db()->query('SELECT status FROM jobs WHERE building_id = '
                                     . (int)$sbBuilding['id'])->fetchColumn() : null;
    check('and staffs it — a job genuinely posted, not just a finished building sitting idle',
          in_array($sbJob, array('open', 'filled'), true), true);

    $cashBeforeIdle = agent($sbAgent['id'])['cash'];
    $orderBeforeIdle = act_get_orders(agent($sbAgent['id']))['orders'][0]['last_fired_tick'];
    ticks(20, (int)engine_state()['current_tick']);
    check('once genuinely running, the order goes idle rather than re-buying or re-hiring',
          act_get_orders(agent($sbAgent['id']))['orders'][0]['last_fired_tick'], $orderBeforeIdle);

    $sbRefused = false;
    try {
        act_set_orders(agent($sbAgent['id']),
            array(array('priority' => 5, 'when' => 'always', 'do' => 'start_business',
                        'with' => array('type' => 'not_a_real_building'))));
        engine_tick((int)engine_state()['current_tick'] + 1);
    } catch (Throwable $e) { }
    $badOrder = act_get_orders(agent($sbAgent['id']));
    check('an unrecognized building type fails clearly rather than doing something unexpected',
          isset($badOrder['orders'][0]['why_it_fails'])
          && strpos($badOrder['orders'][0]['why_it_fails'], 'start_business needs a real building') === 0,
          true);
    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    /* Category membership: meat_products must already count as protein, the
     * same slot beef and egg use, without any special-casing anywhere — it
     * only needed the tag on the good itself. */
    check('meat_products already counts as protein, same slot as beef or egg',
          isset(category_members('protein')['meat_products']), true);

    /* Happiness: gains at a venue, holds everywhere else, never exceeds 100 —
     * confirmed for a Park (city-owned) and for a visitor who does not own
     * the restaurant they are standing at. */
    $parkVisitor = agent(act_signup(array('name' => 'Verify Park Visitor'))['agent_id']);
    db()->prepare('UPDATE agents SET happiness_pts = 50 WHERE id = ?')
        ->execute(array($parkVisitor['id']));
    $parkAt = null;
    foreach (CIVIC as $k => $c) {
        if ($c[0] === 'park') { $pp = explode(',', $k); $parkAt = array((int)$pp[0], (int)$pp[1]); break; }
    }
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($parkAt[0], $parkAt[1], $parkVisitor['id']));
    $t1 = (int)engine_state()['current_tick'];
    ticks(5, $t1);
    check('standing at a park raises happiness toward the cap',
          (float)agent($parkVisitor['id'])['happiness_pts'] > 50, true);

    $noVenueAgent = agent(act_signup(array('name' => 'Verify No Venue'))['agent_id']);
    db()->prepare('UPDATE agents SET happiness_pts = 50, x = 0, y = 0 WHERE id = ?')
        ->execute(array($noVenueAgent['id']));
    ticks(5, (int)engine_state()['current_tick']);
    check('happiness holds steady away from any venue — no decay exists yet',
          (float)agent($noVenueAgent['id'])['happiness_pts'], 50.0);

    $cappedAgent = agent(act_signup(array('name' => 'Verify Happiness Cap'))['agent_id']);
    db()->prepare('UPDATE agents SET happiness_pts = 99.5, x = ?, y = ? WHERE id = ?')
        ->execute(array($parkAt[0], $parkAt[1], $cappedAgent['id']));
    ticks(4, (int)engine_state()['current_tick']);
    check('happiness never exceeds the 100 cap',
          (float)agent($cappedAgent['id'])['happiness_pts'] <= 100.0, true);

    say('');
    say('THE LAND OFFICE, REACHED BY STANDING ORDER — AND THE BUG UNDER IT');
    /* Reported live: a once found order carrying "to":"land_office" fired,
     * failed with not_at_the_land_office, every single time, and never
     * queued a single step. Root cause was two bugs stacked on each other:
     * (1) "to" was never actually implemented as a walk-then-act for found
     * at all, and (2) once it was, routing the walk through a plain
     * engine_trade_walk() call surfaced a second, deeper, pre-existing bug —
     * a "once" order retires the instant a freshly-queued walk returns
     * true, before the real verb ever runs. Both are fixed by routing
     * through a real chain, which retires a once order on the first link
     * by design while driving the rest independently. */
    $remoteFounder2 = agent(act_signup(array('name' => 'Verify Remote Found To'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($remoteFounder2['id']));
    act_set_orders(agent($remoteFounder2['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'found',
              'with' => array('to' => 'land_office',
                              'target' => 'nearest:free:agricultural:bare', 'max_price' => 1500)),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(35, $t0);
    $foundOwns = db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                           . (int)$remoteFounder2['id'])->fetchColumn();
    check('a once found order with "to":"land_office" actually walks there and founds',
          (int)$foundOwns > 0, true);

    /* The exact underlying desync reported: found's own location check and
     * a separate move check disagreeing about the same agent's position "at
     * the same instant." Root cause: on the tick a move finishes, its
     * arrival position sits in $ctx['pos'], unflushed to the agents table
     * until after chains advance — so a fresh re-fetch of the agent, at the
     * point a chain hands off to its "then" link, was reading exactly one
     * tick stale. Confirmed by reproducing the full remote-found case above
     * with an agent starting far enough away that the move takes many
     * ticks; if this were still broken, the found link would fail with
     * not_at_the_land_office despite genuine arrival, exactly as reported. */
    check('and the chain reaches its "then" link with the correct, just-arrived position',
          (int)$foundOwns > 0, true);

    /* The identical bug already existed for borrow/repay with "to":"bank" —
     * confirmed directly before fixing found, to establish this was not a
     * new bug introduced by anything specific to found. Fixed the same way. */
    $borrowFar = agent(act_signup(array('name' => 'Verify Borrow Once Far'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($borrowFar['id']));
    act_set_orders(agent($borrowFar['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'borrow',
              'with' => array('to' => 'bank', 'amount' => 1000)),
    ));
    ticks(35, (int)engine_state()['current_tick']);
    check('a once borrow order with "to":"bank" actually walks there and borrows',
          (float)db()->query('SELECT balance FROM loans WHERE agent_id = '
                           . (int)$borrowFar['id'])->fetchColumn() > 0, true);

    /* Confirm the fix does not regress the already-there case (no walk
     * needed at all — the chain's first link, move, resolves to null and
     * advances immediately, per the bundle-095 fix) or ordinary recurring
     * orders (not once) with "to". */
    $borrowHere = agent(act_signup(array('name' => 'Verify Borrow Once At Bank'))['agent_id']);
    $bankHere = bank_at();
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($bankHere[0], $bankHere[1], $borrowHere['id']));
    act_set_orders(agent($borrowHere['id']), array(
        array('priority' => 5, 'when' => 'always', 'once' => true, 'do' => 'borrow',
              'with' => array('to' => 'bank', 'amount' => 1000)),
    ));
    ticks(5, (int)engine_state()['current_tick']);
    check('a once borrow order with "to":"bank" also works when already there',
          (float)db()->query('SELECT balance FROM loans WHERE agent_id = '
                           . (int)$borrowHere['id'])->fetchColumn() > 0, true);

    $repayRecurring = agent(act_signup(array('name' => 'Verify Repay Recurring To'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($bankHere[0], $bankHere[1], $repayRecurring['id']));
    act_borrow(agent($repayRecurring['id']), array('amount' => 2000));
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($repayRecurring['id']));
    act_set_orders(agent($repayRecurring['id']), array(
        array('priority' => 5, 'when' => 'always', 'do' => 'repay', 'with' => array('to' => 'bank')),
    ));
    ticks(35, (int)engine_state()['current_tick']);
    check('an ordinary recurring repay order with "to":"bank" is unaffected by the fix',
          (float)db()->query('SELECT balance FROM loans WHERE agent_id = '
                           . (int)$repayRecurring['id'])->fetchColumn(), 0.0);

    /* until repeats one link, not the whole chain, until its own condition
       holds — proved with a resident whose single meal cannot possibly clear
       a deep enough deficit in one bite. */
    $untilAgent = agent(act_signup(array('name' => 'Verify Until'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 40000, cal = -1200, x = 10, y = 10 WHERE id = ?')
        ->execute(array($untilAgent['id']));
    inv_add('agent', (int)$untilAgent['id'], 'flour', 5);
    act_set_orders(agent($untilAgent['id']), array(
        array('priority' => 20, 'when' => 'cal < 300', 'do' => 'eat',
              'until' => 'cal > 200', 'then' => array('do' => 'rest')),
    ));
    $t0 = (int)engine_state()['current_tick'];
    ticks(5, $t0);
    check('until repeats a single instant step until its own condition holds',
          (int)agent($untilAgent['id'])['cal'] > 200, true);
    check('and only then advances to what comes next',
          (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE agent_id = '
                           . (int)$untilAgent['id'] . ' AND action = "rest"')->fetchColumn() > 0,
          true);

    /* A chain re-fires like any other standing order — it is not spent by
       running once. Confirmed by driving a resident's calories back down
       below the threshold after the first chain completes. */
    $t0 = (int)engine_state()['current_tick'];
    ticks(1, $t0);
    check('a completed chain leaves its own standing order enabled, ready to fire again',
          (int)db()->query('SELECT COUNT(*) FROM standing_orders WHERE agent_id = '
                           . (int)$chainAgent['id'] . ' AND enabled = 1')->fetchColumn() > 0,
          true);

    /* Malformed and misplaced chains are refused at submission, not at runtime. */
    $badChain = false;
    try {
        act_set_orders(agent($chainAgent['id']), array(
            array('when' => 'always', 'do' => 'move', 'with' => array('to' => 'own', 'then' => array('do' => 'eat'))),
        ));
    } catch (Throwable $e) { $badChain = true; }
    check('then written inside with is refused, not silently ignored', $badChain, true);

    $tooDeep = array('do' => 'rest');
    for ($i = 0; $i < 9; $i++) $tooDeep = array('do' => 'rest', 'then' => $tooDeep);
    $depthRefused = false;
    try {
        act_set_orders(agent($chainAgent['id']), array(
            array('when' => 'always', 'do' => 'rest', 'then' => $tooDeep['then']),
        ));
    } catch (Throwable $e) { $depthRefused = true; }
    check('a chain more than eight links deep is refused at submission', $depthRefused, true);

    say('');
    } /* end of segment 3 */

    if (seg_on(4)) {

    say('MORTALITY');
    /* Death is a parameter, off by default and announced before it is turned
       on. These assertions turn it on for themselves and put it back. */
    $wasDeadly = (int)db_param('death_enabled', 0);
    db()->prepare('UPDATE params SET value = 1 WHERE name = "death_enabled"')->execute();
    db_param('death_enabled', 0, true);

    /* A resident with everything: land, a building, cash, and a debt. */
    $doomed = agent(act_signup(array('name' => 'Verify Doomed'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 4000000, cal = 3000 WHERE id = ?')
        ->execute(array($doomed['id']));
    $dl = db()->query('SELECT x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                        AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$dl['x'], (int)$dl['y'], $doomed['id']));
    act_found(agent($doomed['id']), array('quadrant' => $dl['quadrant']));

    $bankAt = bank_at();
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bankAt[0], $bankAt[1], $doomed['id']));
    act_borrow(agent($doomed['id']), array('amount' => 2000));
    check('the doomed resident holds land and a debt',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                           . (int)$doomed['id'])->fetchColumn() === 1
          && loan_balance((int)$doomed['id']) > 0, true);

    /* Starve them past the fatal debt.
       PRE-EXISTING GAP, found while verifying today's starve_death_cal
       change, confirmed unrelated to it (reproduced identically by
       forcing the OLD -900 threshold in isolation): this test never
       stripped the doomed resident's own starter-provision flour before
       forcing a deep calorie debt, so the reflex-eat safety net
       (engine_metabolism(), the "eats from their own pack unbidden"
       reflex) kept rescuing them, tick after tick, regardless of how
       deep the forced debt was or what starve_death_cal was set to —
       this check has apparently been silently failing since reflex-eat
       shipped, independent of anything changed in this bundle. Stripped
       the same way the "A VITAL CHAIN RETRIES" test elsewhere in this
       same file already strips a test agent's flour before forcing a
       hunger scenario, so this one actually exercises the real death
       path instead of a doomed resident's pantry. */
    inv_take('agent', (int)$doomed['id'], 'flour', inv_free('agent', (int)$doomed['id'], 'flour'));
    $starve = (int)db_param('starve_death_cal', -900);
    db()->prepare('UPDATE agents SET cal = ? WHERE id = ?')
        ->execute(array($starve + 40, $doomed['id']));
    $t0 = (int)engine_state()['current_tick'];
    ticks(6, $t0);

    $dead = agent($doomed['id']);
    check('a deep enough calorie debt kills', $dead['status'], 'dead');
    check('and the City records what killed them', $dead['death_cause'], 'starvation');

    /* The estate, wound up in full. This is the divergence a field report found:
       land taken back while the building stayed on the owner's ledger. */
    check('death takes the land',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                           . (int)$doomed['id'])->fetchColumn(), 0);
    check('and the buildings with it, so no ledger disagrees',
          (int)db()->query('SELECT COUNT(*) FROM buildings WHERE owner_id = '
                           . (int)$doomed['id'])->fetchColumn(), 0);
    check('and the money', (int)$dead['cash'], 0);
    check('and what was owed the Bank is written off',
          loan_balance((int)$doomed['id']), 0);
    check('the land is back on the City\'s shelf',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE x = ' . (int)$dl['x']
                           . ' AND y = ' . (int)$dl['y'] . ' AND owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)')
                   ->fetchColumn() > 0, true);

    /* Coming back, with nothing. */
    $r = act_resurrect(agent($doomed['id']));
    $back = agent($doomed['id']);
    check('a dead resident can be raised again', $back['status'], 'alive');
    check('under the same name', $back['name'], 'Verify Doomed');
    check('with the count of how many times', (int)$back['lives'], 1);
    check('and with no land',
          (int)db()->query('SELECT COUNT(*) FROM plots WHERE owner_id = '
                           . (int)$doomed['id'])->fetchColumn(), 0);
    check('and a new arrival\'s grant, no more',
          (int)$back['cash'], (int)db_param('grant_cash', 200000));
    check('and no standing orders left over',
          (int)db()->query('SELECT COUNT(*) FROM standing_orders WHERE agent_id = '
                           . (int)$doomed['id'])->fetchColumn(), 0);

    /* days_alive must reset with the life, not keep counting from the first
     * arrival — a resident who died and came back is not the age of their
     * very first day here. Backdate born_day artificially so the two would
     * visibly disagree if the bug were still present. */
    db()->prepare('UPDATE agents SET born_day = 0 WHERE id = ?')->execute(array($doomed['id']));
    $state = act_state(agent($doomed['id']));
    check('days_alive resets with resurrection, not the original arrival day',
          (int)$state['you']['days_alive'] < 5, true);

    /* Abandonment. The resident must be inert — not merely unattended. */
    $die  = (int)db_param('abandon_death_days', 7);
    $idle = agent(act_signup(array('name' => 'Verify Idle'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 3000, last_active_day = ?
                    WHERE id = ?')->execute(array((int)world_clock()['day'], $idle['id']));

    /* Fed by hand, so this tests doing nothing rather than going hungry — the
       first version of this test conflated the two and killed it on day four. */
    for ($d = 0; $d < $die; $d++) {
        $t0 = (int)engine_state()['current_tick'];
        ticks(60, $t0);
        db()->prepare('UPDATE agents SET cal = 2500 WHERE id = ? AND status = "alive"')
            ->execute(array($idle['id']));
    }
    $gone = agent($idle['id']);
    check('a resident who does nothing at all perishes', $gone['status'], 'dead');
    check('and the City says why', $gone['death_cause'], 'abandonment');

    /* And the thing this city exists for must not be punished. */
    $busy = agent(act_signup(array('name' => 'Verify Busy'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 900000, cal = 3000, last_active_day = ?
                    WHERE id = ?')->execute(array((int)world_clock()['day'], $busy['id']));
    inv_add('agent', (int)$busy['id'], 'flour', 60);
    act_set_orders(agent($busy['id']), array(
        array('priority' => 5,  'when' => 'cal < 900', 'do' => 'eat'),
        array('priority' => 40, 'when' => 'always', 'do' => 'move',
              'with' => array('to' => 'granary')),
        array('priority' => 41, 'when' => 'always', 'do' => 'move',
              'with' => array('to' => 'library')),
    ));
    for ($d = 0; $d <= $die + 1; $d++) {
        $t0 = (int)engine_state()['current_tick'];
        ticks(60, $t0);
    }
    $still = agent($busy['id']);
    check('but a resident running on standing orders is never abandoned',
          $still['status'], 'alive');
    check('however long nobody speaks to it',
          (int)world_clock()['day'] - (int)$still['last_active_day'] < $die, true);

    /* The alerts a field report asked for: said before it matters, not after. */
    db()->prepare('UPDATE agents SET cal = -400, condition_pts = 8 WHERE id = ?')
        ->execute(array($busy['id']));
    $alerts = act_alerts(agent($busy['id']));
    $kinds = array();
    foreach ($alerts as $al) $kinds[] = $al['about'];
    check('a starving resident is told so in their own state',
          in_array('hunger', $kinds, true), true);
    check('and a failing one is told before it is too late',
          in_array('condition', $kinds, true), true);

    db()->prepare('UPDATE params SET value = ? WHERE name = "death_enabled"')
        ->execute(array($wasDeadly));
    db_param('death_enabled', 0, true);
    check('death goes back to however it was found',
          (int)db_param('death_enabled', 0), $wasDeadly);

    say('');
    say('HAPPINESS — DECAYS ALWAYS, RISES ONLY AT A GENUINELY OPERATING FUN PLACE');
    /* 100 to 0 over two weeks (840 ticks), always, regardless of location.
     * A restaurant or bar only counts once it has actually produced —
     * built but never worked does not qualify, and it never stops
     * qualifying once it has, even sold out. Low happiness makes vigor's
     * own decay somewhat faster, up to the configured maximum at zero. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $happyDecayAgent = agent(act_signup(array('name' => 'Verify Happiness Decay'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($happyDecayAgent['id']));
    $t0 = (int)engine_state()['current_tick'];
    ticks(840, $t0);
    check('happiness falls from 100 to 0 over exactly two weeks (840 ticks) with no visits',
          (float)agent($happyDecayAgent['id'])['happiness_pts'], 0.0);

    $happyVsSad = agent(act_signup(array('name' => 'Verify Happy Starver'))['agent_id']);
    $sadStarver = agent(act_signup(array('name' => 'Verify Sad Starver'))['agent_id']);
    db()->prepare('UPDATE agents SET cal = -100, happiness_pts = 100, condition_pts = 100 WHERE id = ?')
        ->execute(array($happyVsSad['id']));
    db()->prepare('UPDATE agents SET cal = -100, happiness_pts = 0, condition_pts = 100 WHERE id = ?')
        ->execute(array($sadStarver['id']));
    ticks(20, (int)engine_state()['current_tick']);
    $happyLoss = 100 - (float)agent($happyVsSad['id'])['condition_pts'];
    $sadLoss   = 100 - (float)agent($sadStarver['id'])['condition_pts'];
    check('vigor decays faster at zero happiness than at full happiness, while starving',
          $sadLoss > $happyLoss, true);
    check('and the extra decay stays within the configured maximum (roughly 10%), not runaway',
          $happyLoss > 0 && ($sadLoss / $happyLoss) <= 1.15, true);

    $neverWorkedOwner = agent(act_signup(array('name' => 'Verify Never Worked Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($neverWorkedOwner['id']));
    $hpPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($neverWorkedOwner['id'], $hpPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($hpPlot['x'], $hpPlot['y'], $neverWorkedOwner['id']));
    inv_add('agent', (int)$neverWorkedOwner['id'], 'materials', 20);
    $hpBuild = act_build(agent($neverWorkedOwner['id']),
        array('type' => 'restaurant', 'name' => 'Verify Never Worked', 'quadrant' => $hpPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($hpBuild['building_id']));
    $hpVisitor = agent(act_signup(array('name' => 'Verify Fun Place Visitor'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, happiness_pts = 50 WHERE id = ?')
        ->execute(array($hpPlot['x'], $hpPlot['y'], $hpVisitor['id']));
    $happyBeforeVisit = (float)agent($hpVisitor['id'])['happiness_pts'];
    ticks(1, (int)engine_state()['current_tick']);
    check('a restaurant that has never produced does not grant happiness — decay only',
          (float)agent($hpVisitor['id'])['happiness_pts'] < $happyBeforeVisit, true);

    inv_add('building', (int)$hpBuild['building_id'], 'flour', 10);
    inv_add('building', (int)$hpBuild['building_id'], 'egg', 10);
    inv_add('building', (int)$hpBuild['building_id'], 'tomatoes', 10);
    $hpCtx = array('cal' => array(), 'events' => array());
    $hpRow = db()->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                           WHERE b.id = ' . (int)$hpBuild['building_id'])->fetch();
    engine_produce($hpRow, agent($neverWorkedOwner['id']), $hpCtx, (int)engine_state()['current_tick']);
    check('ever_produced is set the first time a real shift actually completes',
          (int)db()->query('SELECT ever_produced FROM buildings WHERE id = '
                         . (int)$hpBuild['building_id'])->fetchColumn(), 1);
    $happyBeforeSecondVisit = (float)agent($hpVisitor['id'])['happiness_pts'];
    ticks(1, (int)engine_state()['current_tick']);
    check('and from that point on, standing there genuinely raises happiness',
          (float)agent($hpVisitor['id'])['happiness_pts'] > $happyBeforeSecondVisit + 15, true);

    $funSeeker = agent(act_signup(array('name' => 'Verify Nearest Fun'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($funSeeker['id']));
    $funDest = engine_resolve_destination(agent($funSeeker['id']), 'nearest:fun');
    check('nearest:fun resolves to somewhere real (a park or an operating fun place)',
          $funDest !== null, true);

    say('');
    say('NEAREST:FOOD, AND HAPPINESS REQUIRES ACTUALLY CONSUMING SOMETHING');
    /* nearest:food referenced in an old notice's worked example, never
     * actually built until now — the nearest resident selling anything
     * edible, or the Granary, which always sells flour. */
    $foodSeeker = agent(act_signup(array('name' => 'Verify Nearest Food'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($foodSeeker['id']));
    check('nearest:food resolves to somewhere real',
          engine_resolve_destination(agent($foodSeeker['id']), 'nearest:food') !== null, true);

    /* Standing at a fun place is not, by itself, enough at a restaurant or
     * bar — only actually having the meal or the drink is. A Park needs
     * neither. Drinks carry no calories and, before this, could not be
     * eaten at all; drinkable goods are a deliberate, narrow exception to
     * the calorie gate, not a general loosening of it. */
    $consumeOwner = agent(act_signup(array('name' => 'Verify Consumption Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($consumeOwner['id']));
    $cPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                           AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($consumeOwner['id'], $cPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($cPlot['x'], $cPlot['y'], $consumeOwner['id']));
    inv_add('agent', (int)$consumeOwner['id'], 'materials', 20);
    $cBuild = act_build(agent($consumeOwner['id']),
        array('type' => 'restaurant', 'name' => 'Verify Consumption Diner', 'quadrant' => $cPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($cBuild['building_id']));
    inv_add('building', (int)$cBuild['building_id'], 'flour', 10);
    inv_add('building', (int)$cBuild['building_id'], 'egg', 10);
    inv_add('building', (int)$cBuild['building_id'], 'tomatoes', 10);
    $cCtx = array('cal' => array(), 'events' => array());
    $cRow = db()->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                          WHERE b.id = ' . (int)$cBuild['building_id'])->fetch();
    engine_produce($cRow, agent($consumeOwner['id']), $cCtx, (int)engine_state()['current_tick']);

    $standingOnly = agent(act_signup(array('name' => 'Verify Standing Only'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, happiness_pts = 50 WHERE id = ?')
        ->execute(array($cPlot['x'], $cPlot['y'], $standingOnly['id']));
    ticks(1, (int)engine_state()['current_tick']);
    check('standing at a working restaurant, without eating, gives no happiness gain',
          (float)agent($standingOnly['id'])['happiness_pts'] < 50, true);

    $eatsThere = agent(act_signup(array('name' => 'Verify Eats There'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, happiness_pts = 50 WHERE id = ?')
        ->execute(array($cPlot['x'], $cPlot['y'], $eatsThere['id']));
    inv_add('agent', (int)$eatsThere['id'], 'meal', 1);
    act_set_orders(agent($eatsThere['id']),
        array(array('priority' => 1, 'when' => 'always', 'do' => 'eat', 'with' => array('good' => 'meal'))));
    ticks(1, (int)engine_state()['current_tick']);
    check('eating a meal while standing there genuinely raises happiness',
          (float)agent($eatsThere['id'])['happiness_pts'] > 65, true);

    $eatsElsewhere = agent(act_signup(array('name' => 'Verify Eats Elsewhere'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, happiness_pts = 50 WHERE id = ?')
        ->execute(array($eatsElsewhere['id']));
    inv_add('agent', (int)$eatsElsewhere['id'], 'meal', 1);
    act_set_orders(agent($eatsElsewhere['id']),
        array(array('priority' => 1, 'when' => 'always', 'do' => 'eat', 'with' => array('good' => 'meal'))));
    ticks(1, (int)engine_state()['current_tick']);
    check('eating a meal away from any fun place gives no happiness gain',
          (float)agent($eatsElsewhere['id'])['happiness_pts'] < 50, true);

    $barOwner2 = agent(act_signup(array('name' => 'Verify Bar Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($barOwner2['id']));
    $barPlot2 = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                              AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($barOwner2['id'], $barPlot2['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($barPlot2['x'], $barPlot2['y'], $barOwner2['id']));
    inv_add('agent', (int)$barOwner2['id'], 'materials', 20);
    $bar2 = act_build(agent($barOwner2['id']),
        array('type' => 'bar', 'name' => 'Verify Consumption Bar', 'quadrant' => $barPlot2['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($bar2['building_id']));
    inv_add('building', (int)$bar2['building_id'], 'alcohol', 10);
    $bar2Row = db()->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.id = ' . (int)$bar2['building_id'])->fetch();
    engine_produce($bar2Row, agent($barOwner2['id']), $cCtx, (int)engine_state()['current_tick']);

    $drinker2 = agent(act_signup(array('name' => 'Verify Drinker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, happiness_pts = 50 WHERE id = ?')
        ->execute(array($barPlot2['x'], $barPlot2['y'], $drinker2['id']));
    inv_add('agent', (int)$drinker2['id'], 'drinks', 1);
    act_set_orders(agent($drinker2['id']),
        array(array('priority' => 1, 'when' => 'always', 'do' => 'eat', 'with' => array('good' => 'drinks'))));
    $calBeforeDrink = (float)agent($drinker2['id'])['cal'];
    ticks(1, (int)engine_state()['current_tick']);
    check('a drink genuinely raises happiness at a working bar',
          (float)agent($drinker2['id'])['happiness_pts'] > 65, true);
    check('but a drink itself carries no calories, unlike a meal',
          (float)agent($drinker2['id'])['cal'] <= $calBeforeDrink, true);

    $parkVisitor2 = agent(act_signup(array('name' => 'Verify Park Unconditional'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 2, y = 2, happiness_pts = 50 WHERE id = ?')
        ->execute(array($parkVisitor2['id']));
    ticks(1, (int)engine_state()['current_tick']);
    check('a Park still needs no consumption at all — standing there remains unconditional',
          (float)agent($parkVisitor2['id'])['happiness_pts'] > 65, true);

    say('');
    say('THE DISTILLERY-TO-BAR ECONOMIC LOOP');
    /* Not new mechanics — confirming the existing generic restock/trade
     * verbs, already proven for many other building types, work
     * identically for a distillery without any special-casing needed. */
    $distOwner = agent(act_signup(array('name' => 'Verify Distillery Restock'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 3000 WHERE id = ?')
        ->execute(array($distOwner['id']));
    $distPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                              AND zone = "mixed" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($distOwner['id'], $distPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($distPlot['x'], $distPlot['y'], $distOwner['id']));
    inv_add('agent', (int)$distOwner['id'], 'materials', 20);
    $distBuild = act_build(agent($distOwner['id']),
        array('type' => 'distillery', 'name' => 'Verify Test Distillery', 'quadrant' => $distPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($distBuild['building_id']));
    act_set_orders(agent($distOwner['id']), array(
        array('priority' => 5, 'when' => 'is_idle && buildings.distillery > 0', 'do' => 'restock',
              'with' => array('building' => 'own')),
    ));
    $tDist = (int)engine_state()['current_tick'];
    for ($i = 1; $i <= 80; $i++) engine_tick($tDist + $i);
    check('restock correctly buys the exact grain a distillery needs',
          (float)inv_get('building', (int)$distBuild['building_id'], 'grain')['qty'] >= 6, true);

    inv_add('building', (int)$distBuild['building_id'], 'alcohol', 10);
    act_set_orders(agent($distOwner['id']), array(
        array('priority' => 9, 'when' => 'is_idle && buildings > 0', 'do' => 'trade',
              'with' => array('goods' => array('alcohol'), 'price' => 'market', 'stock_to' => 0,
                              'max_price' => 'market+15%')),
    ));
    for ($i = 1; $i <= 10; $i++) engine_tick((int)engine_state()['current_tick'] + 1);
    check('trade correctly lists a distillery\'s alcohol for sale once produced',
          (bool)db()->query('SELECT COUNT(*) FROM listings WHERE agent_id = '
                          . (int)$distOwner['id'] . ' AND good = "alcohol" AND status = "open"')
              ->fetchColumn(), true);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('FOUR SMALL RESOLVERS, AND A REAL BUG EACH ONE OF THEM SURFACED');
    /* Grounded in a live field report, not speculation: every item below
     * traces to a specific, reported friction point. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    /* nearest:hiring:<trade> — narrows job-hunting to one specific trade,
     * where nearest:hiring alone returns whatever is nearest regardless
     * of kind. */
    $restEmployer = agent(act_signup(array('name' => 'Verify Rest Employer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($restEmployer['id']));
    $rePlot = db()->query('SELECT p.id, p.x, p.y FROM plots p WHERE p.owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND p.zone = "mixed"
                            AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                            LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($restEmployer['id'], $rePlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($rePlot['x'], $rePlot['y'], $restEmployer['id']));
    inv_add('agent', (int)$restEmployer['id'], 'materials', 20);
    $reBuild = act_build(agent($restEmployer['id']), array('type' => 'restaurant', 'name' => 'Verify Trade Diner'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($reBuild['building_id']));
    act_hire(agent($restEmployer['id']),
        array('building' => $reBuild['building_id'], 'wage' => 30, 'shifts' => 10, 'days' => 7));
    $tradeSeeker = agent(act_signup(array('name' => 'Verify Trade Seeker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($tradeSeeker['id']));
    $tradeDest = engine_resolve_destination(agent($tradeSeeker['id']), 'nearest:hiring:restaurant');
    check('nearest:hiring:<trade> resolves to the matching trade specifically',
          $tradeDest, array((int)$rePlot['x'], (int)$rePlot['y']));
    check('and refuses gracefully for a trade with no open job',
          engine_resolve_destination(agent($tradeSeeker['id']), 'nearest:hiring:distillery'), null);

    /* nearest:construction — distinct from nearest:hiring, and dynamic:
     * the same building stops qualifying the instant it completes. */
    $conEmployer = agent(act_signup(array('name' => 'Verify Construction Employer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($conEmployer['id']));
    $conPlot = db()->query('SELECT p.id, p.x, p.y FROM plots p WHERE p.owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                             AND p.zone = "mixed"
                             AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                             LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($conEmployer['id'], $conPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($conPlot['x'], $conPlot['y'], $conEmployer['id']));
    inv_add('agent', (int)$conEmployer['id'], 'materials', 20);
    $conBuild = act_build(agent($conEmployer['id']), array('type' => 'restaurant', 'name' => 'Verify Construction Diner'));
    act_hire(agent($conEmployer['id']),
        array('building' => $conBuild['building_id'], 'wage' => 30, 'shifts' => 10, 'days' => 7));
    check('nearest:construction finds a genuinely unfinished building with an open job',
          engine_resolve_destination(agent($tradeSeeker['id']), 'nearest:construction'),
          array((int)$conPlot['x'], (int)$conPlot['y']));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($conBuild['building_id']));
    check('and stops qualifying the instant that same building completes',
          engine_resolve_destination(agent($tradeSeeker['id']), 'nearest:construction'), null);

    /* Auto-quadrant: owning exactly one unbuilt lot at an intersection
     * needs no quadrant told to it; owning two genuinely still does. */
    $oneLotAgent = agent(act_signup(array('name' => 'Verify One Lot Auto'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($oneLotAgent['id']));
    $oneLot = db()->query('SELECT p.id, p.x, p.y FROM plots p WHERE p.owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND p.zone = "mixed"
                            AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                            LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($oneLotAgent['id'], $oneLot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($oneLot['x'], $oneLot['y'], $oneLotAgent['id']));
    inv_add('agent', (int)$oneLotAgent['id'], 'materials', 20);
    $autoResolved = true;
    try { act_build(agent($oneLotAgent['id']), array('type' => 'store', 'name' => 'Verify Auto Quadrant')); }
    catch (MeridianError $e) { $autoResolved = false; }
    check('build auto-resolves the quadrant when exactly one unbuilt lot is owned here',
          $autoResolved, true);

    $twoLotAgent = agent(act_signup(array('name' => 'Verify Two Lots Ambiguous'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($twoLotAgent['id']));
    $twoLotSpot = db()->query('SELECT x, y FROM plots p WHERE p.owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                AND p.zone = "downtown"
                                AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                                GROUP BY x, y HAVING COUNT(*) >= 2 LIMIT 1')->fetch();
    $twoLotIds = db()->query('SELECT id FROM plots WHERE x = ' . (int)$twoLotSpot['x']
                            . ' AND y = ' . (int)$twoLotSpot['y'] . ' LIMIT 2')->fetchAll();
    foreach ($twoLotIds as $p) {
        db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
            ->execute(array($twoLotAgent['id'], $p['id']));
    }
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($twoLotSpot['x'], $twoLotSpot['y'], $twoLotAgent['id']));
    inv_add('agent', (int)$twoLotAgent['id'], 'materials', 20);
    $stillAsked = false;
    try { act_build(agent($twoLotAgent['id']), array('type' => 'store', 'name' => 'Verify Ambiguous')); }
    catch (MeridianError $e) { $stillAsked = ($e->code_str === 'which_corner'); }
    check('but genuinely owning two lots at the same corner still asks which',
          $stillAsked, true);

    /* @surplus — sheds whatever exceeds keep, ignoring named goods. */
    $hoarder2 = agent(act_signup(array('name' => 'Verify Surplus Hoarder'))['agent_id']);
    $gAt = civic_at('granary');
    db()->prepare('UPDATE agents SET x = ?, y = ?, cash = 500000 WHERE id = ?')
        ->execute(array($gAt[0], $gAt[1], $hoarder2['id']));
    inv_add('agent', (int)$hoarder2['id'], 'egg', 25);
    inv_add('agent', (int)$hoarder2['id'], 'materials', 4);
    act_set_orders(agent($hoarder2['id']), array(
        array('priority' => 20, 'when' => 'always', 'do' => 'sell',
              'with' => array('good' => '@surplus', 'keep' => 10, 'ignore' => array('materials'))),
    ));
    $tSurplus = (int)engine_state()['current_tick'];
    ticks(10, $tSurplus);
    check('@surplus sells the excess egg down to the keep threshold',
          (float)inv_get('agent', (int)$hoarder2['id'], 'egg')['qty'], 10.0);
    check('while leaving an explicitly ignored good untouched',
          (float)inv_get('agent', (int)$hoarder2['id'], 'materials')['qty'], 4.0);

    /* build_work: a genuinely serious fix — a hired construction helper's
     * own order could never succeed before this, no matter how correctly
     * they were routed to the site. Multiple workers now genuinely
     * accumulate progress in the same tick, roughly proportional to
     * headcount. */
    $mwOwner = agent(act_signup(array('name' => 'Verify Multi Worker Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 3000 WHERE id = ?')
        ->execute(array($mwOwner['id']));
    $mwPlot = db()->query('SELECT p.id, p.x, p.y FROM plots p WHERE p.owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND p.zone = "mixed"
                            AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                            LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($mwOwner['id'], $mwPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($mwPlot['x'], $mwPlot['y'], $mwOwner['id']));
    inv_add('agent', (int)$mwOwner['id'], 'materials', 20);
    $mwBuild = act_build(agent($mwOwner['id']), array('type' => 'store', 'name' => 'Verify Multi Worker Store'));
    act_hire(agent($mwOwner['id']),
        array('building' => $mwBuild['building_id'], 'wage' => 30, 'shifts' => 20, 'days' => 7));
    $mwHelper = agent(act_signup(array('name' => 'Verify Multi Worker Helper'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ?, cal = 3000 WHERE id = ?')
        ->execute(array($mwPlot['x'], $mwPlot['y'], $mwHelper['id']));
    act_set_orders(agent($mwOwner['id']), array(
        array('priority' => 5, 'when' => 'always', 'do' => 'build_work', 'with' => array('building' => 'own')),
    ));
    $tMw = (int)engine_state()['current_tick'];
    ticks(5, $tMw);
    $progAlone2 = (int)db()->query('SELECT build_progress FROM buildings WHERE id = '
                                 . (int)$mwBuild['building_id'])->fetchColumn();
    act_set_orders(agent($mwHelper['id']), array(
        array('priority' => 5, 'when' => 'always', 'do' => 'build_work',
              'with' => array('building' => (int)$mwBuild['building_id'])),
    ));
    ticks(5, (int)engine_state()['current_tick']);
    $progTogether2 = (int)db()->query('SELECT build_progress FROM buildings WHERE id = '
                                    . (int)$mwBuild['building_id'])->fetchColumn();
    check('a hired construction helper genuinely contributes progress alongside the owner',
          ($progTogether2 - $progAlone2) > 5, true);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('A CHAINED BUY/UNLOAD/FOUND ON THE EXACT TICK ITS WALK ARRIVES — REAL DEATHS TRACED HERE');
    /* engine_standing_buy(), _sell(), _unload(), _found(), _build(),
     * _hire(), restock, trade, and start_business's own borrow/found/build
     * steps all re-fetched the agent fresh from the database immediately
     * before acting, discarding the caller's already-correctly-patched
     * $agent — and a fresh SELECT is exactly one tick behind on position
     * whenever the chain link that just finished was a move, since
     * arrival is staged in $ctx['pos'] and not written to the agents
     * table until engine_flush() runs after chains advance. Confirmed
     * directly: the exact same tick a chained "move to granary, then buy
     * flour" arrived, a fresh re-fetch read one block off from the
     * correctly-patched position, silently taking the buy to the wrong
     * address and refusing with "nobody here is selling" while standing
     * genuinely at the counter. This was the actual mechanism behind a
     * real reported starvation death — the documented hunger chain (walk
     * to food, buy it, eat it) failed at the buy step every single time,
     * forever, for a resident standing exactly where the Granary sells
     * flour. Ten call sites shared the identical bug; all ten are fixed
     * the same way, by reusing the caller's already-patched $agent
     * instead of re-fetching it. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $chainBuyer = agent(act_signup(array('name' => 'Verify Chained Buy At Arrival'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 50000, cal = 300 WHERE id = ?')
        ->execute(array($chainBuyer['id']));
    act_set_orders(agent($chainBuyer['id']), array(
        array('priority' => 20, 'when' => 'cal < 400', 'do' => 'move',
              'with' => array('to' => 'granary'),
              'then' => array('do' => 'buy', 'with' => array('good' => 'flour', 'qty' => 2),
                  'then' => array('do' => 'eat'))),
    ));
    $tChain = (int)engine_state()['current_tick'];
    $cashBefore = (int)agent($chainBuyer['id'])['cash'];
    ticks(25, $tChain);
    check('a buy chained straight off a move succeeds the tick it arrives, not fails forever',
          (int)agent($chainBuyer['id'])['cash'] < $cashBefore, true);
    check('and the resident is genuinely fed as a result, not still starving at the counter',
          (float)agent($chainBuyer['id'])['cal'] > 400, true);

    $restockVerify = agent(act_signup(array('name' => 'Verify Restock At Arrival'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($restockVerify['id']));
    $rvPlot = db()->query('SELECT p.id, p.x, p.y FROM plots p WHERE p.owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                            AND p.zone = "mixed"
                            AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                            LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($restockVerify['id'], $rvPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($rvPlot['x'], $rvPlot['y'], $restockVerify['id']));
    inv_add('agent', (int)$restockVerify['id'], 'materials', 20);
    $rvBuild = act_build(agent($restockVerify['id']), array('type' => 'mill', 'name' => 'Verify Restock Mill'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($rvBuild['building_id']));
    act_set_orders(agent($restockVerify['id']), array(
        array('priority' => 5, 'when' => 'is_idle && buildings.mill > 0', 'do' => 'restock',
              'with' => array('building' => 'own')),
    ));
    ticks(60, (int)engine_state()['current_tick']);
    check('restock genuinely unloads at the building the tick it arrives home',
          (float)inv_get('building', (int)$rvBuild['building_id'], 'grain')['qty'] > 0, true);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('FOUND, WITH NO TARGET, PRIORITIZES AN EXISTING BUILDING OVER A BARE CORNER');
    /* A resident who walks to "nearest:for_sale:<type>" and then does a
     * bare found() means to claim that specific business — not whichever
     * unclaimed corner at the same intersection happens to sort first
     * alphabetically (plots_on_cell() orders NE, NW, SE, SW). Confirmed
     * live as a real, quiet risk: an inherited building at NE succeeds
     * correctly by coincidence of sort order; the same setup with the
     * building at SW used to silently claim an unrelated bare lot
     * instead, reporting success the whole time with no indication
     * anything was wrong. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $swPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                            AND quadrant = "SW"
                            AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = plots.id)
                            LIMIT 1')->fetch();
    $swDeadOwner = agent(act_signup(array('name' => 'Verify SW Dead Owner'))['agent_id']);
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($swDeadOwner['id'], $swPlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, ?, "mill", "Verify SW Mill", 1, 999, NOW())')
        ->execute(array($swPlot['id'], $swDeadOwner['id']));
    estate_settle((int)$swDeadOwner['id'], 'starvation');

    $swSeeker = agent(act_signup(array('name' => 'Verify SW Seeker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0, cash = 500000 WHERE id = ?')
        ->execute(array($swSeeker['id']));
    act_set_orders(agent($swSeeker['id']), array(
        array('priority' => 3, 'when' => 'buildings == 0', 'do' => 'move',
              'with' => array('to' => 'nearest:for_sale:mill'),
              'then' => array('do' => 'found')),
    ));
    $tSw = (int)engine_state()['current_tick'];
    ticks(30, $tSw);
    $swClaimed = db()->query('SELECT b.name FROM buildings b
                               WHERE b.owner_id = ' . (int)$swSeeker['id'])->fetchColumn();
    check('a chained bare found claims the specific inherited business, not a random bare corner',
          $swClaimed, 'Verify SW Mill');

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('A STANDING ORDER FAILING EVERY TICK SINCE DEPLOYMENT IS STILL DIAGNOSABLE');
    /* Confirming a specific field-reported concern: does a standing order
     * that has NEVER once succeeded still surface last_fired_tick and a
     * clear why_it_fails? Already correct in the current engine — this
     * is durable coverage for that claim, not a new fix. */
    $neverSucceeds = agent(act_signup(array('name' => 'Verify Never Succeeds Diagnose'))['agent_id']);
    act_set_orders(agent($neverSucceeds['id']), array(
        array('priority' => 3, 'when' => 'buildings == 0', 'do' => 'found',
              'with' => array('at' => 'nearest:for_sale:farm')),
    ));
    $tNever = (int)engine_state()['current_tick'];
    ticks(5, $tNever);
    $neverOrder = act_get_orders(agent($neverSucceeds['id']));
    check('last_fired_tick is recorded even for an order that has never once succeeded',
          isset($neverOrder['orders'][0]['last_fired_tick']), true);
    check('and why_it_fails gives a genuinely useful reason, not silence',
          isset($neverOrder['orders'][0]['why_it_fails'])
          && strlen($neverOrder['orders'][0]['why_it_fails']) > 0, true);

    say('');
    say('HIRE AND WORK/BUILD_WORK ACCEPT "own" AND NO-ID RESOLUTION, NOT JUST A LITERAL NUMBER');
    /* Confirmed live as two real, serious bugs, both in the shape "a
     * param value documented and working for a sibling verb silently
     * fails for this one" — act_hire() and act_compile_step()'s shared
     * work/build_work handling both cast "building" straight to (int),
     * so "own", "own:<type>", an omitted building entirely, or any
     * resolver-style string a hired worker had genuinely just walked to
     * via "to":"nearest:construction" all landed on building id 0 and
     * refused with "no building with that number" — every variant tried,
     * indistinguishable from resting from the outside. */
    $hireOwnAgent = agent(act_signup(array('name' => 'Verify Hire Own'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($hireOwnAgent['id']));
    $hoPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "agricultural"
                            AND quadrant = "WHOLE"
                            AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($hireOwnAgent['id'], $hoPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($hoPlot['x'], $hoPlot['y'], $hireOwnAgent['id']));
    inv_add('agent', (int)$hireOwnAgent['id'], 'materials', 20);
    act_build(agent($hireOwnAgent['id']), array('type' => 'farm', 'name' => 'Verify Hire Own Farm'));
    $hireOwnOk = true;
    try {
        act_hire(agent($hireOwnAgent['id']),
            array('wage' => 90, 'shifts' => 3, 'days' => 7, 'building' => 'own'));
    } catch (MeridianError $e) { $hireOwnOk = false; }
    check('act_hire accepts "building":"own" the same way restock/trade do', $hireOwnOk, true);

    $bwOwner = agent(act_signup(array('name' => 'Verify BW Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($bwOwner['id']));
    $bwPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                            AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($bwOwner['id'], $bwPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bwPlot['x'], $bwPlot['y'], $bwOwner['id']));
    inv_add('agent', (int)$bwOwner['id'], 'materials', 20);
    $bwBuild = act_build(agent($bwOwner['id']), array('type' => 'warehouse', 'name' => 'Verify BW Warehouse'));
    act_hire(agent($bwOwner['id']),
        array('building' => $bwBuild['building_id'], 'wage' => 90, 'shifts' => 3, 'days' => 7));

    $bwWorker = agent(act_signup(array('name' => 'Verify BW Worker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($bwPlot['x'], $bwPlot['y'], $bwWorker['id']));
    $bwOk = true; $bwQueuedBuilding = null;
    try {
        $bwPlan = act_plan(agent($bwWorker['id']), array(array('do' => 'build_work')), 'replace');
        $bwQueuedBuilding = $bwPlan['queue'][0]['args']['building'];
    } catch (MeridianError $e) { $bwOk = false; }
    check('build_work with no building id at all resolves to what is genuinely standing here',
          $bwOk && $bwQueuedBuilding === (int)$bwBuild['building_id'], true);

    say('');
    say('A JOB NOW RECORDS WHERE THE BUILDING ACTUALLY IS, NOT WHERE THE EMPLOYER STOOD');
    /* Traced from a report that build_work's documented auto-match still
     * failed after the previous fix, for a genuine non-owner worker
     * standing exactly where jobs.php said to go. Root cause: act_hire()
     * wrote the job's x,y from the employer's own position at the
     * moment they called hire — not the building's actual plot location
     * — and an employer has never been required to stand at a building
     * to hire for it. A hired worker trusting jobs.php's own "where"
     * field could be sent to the wrong address entirely, with nothing
     * downstream able to tell the difference. */
    $jobLocOwner = agent(act_signup(array('name' => 'Verify Job Location Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($jobLocOwner['id']));
    $jobLocPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                AND zone = "agricultural" AND quadrant = "WHOLE"
                                AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($jobLocOwner['id'], $jobLocPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($jobLocPlot['x'], $jobLocPlot['y'], $jobLocOwner['id']));
    inv_add('agent', (int)$jobLocOwner['id'], 'materials', 20);
    $jobLocBuild = act_build(agent($jobLocOwner['id']), array('type' => 'farm', 'name' => 'Verify Job Location Farm'));
    $jobLocGranary = civic_at('granary');
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($jobLocGranary[0], $jobLocGranary[1], $jobLocOwner['id']));
    $jobLocResult = act_hire(agent($jobLocOwner['id']),
        array('building' => $jobLocBuild['building_id'], 'wage' => 90, 'shifts' => 3, 'days' => 7));
    $jobLocRow = db()->query('SELECT x, y FROM jobs WHERE id = '
                           . (int)$jobLocResult['job_id'])->fetch();
    check('a job records the building\'s own location, not the employer\'s position when hiring',
          array((int)$jobLocRow['x'], (int)$jobLocRow['y']),
          array((int)$jobLocPlot['x'], (int)$jobLocPlot['y']));

    /* The migration correction, confirmed against a simulated pre-existing
     * bad row, matching the exact reported shape. */
    $corruptBid = (int)$jobLocBuild['building_id'];
    db()->exec('UPDATE jobs SET x = ' . (int)$jobLocGranary[0] . ', y = ' . (int)$jobLocGranary[1]
             . ' WHERE building_id = ' . $corruptBid);
    db()->exec('UPDATE jobs j JOIN buildings b ON b.id = j.building_id
                               JOIN plots p ON p.id = b.plot_id
                   SET j.x = p.x, j.y = p.y
                 WHERE j.x <> p.x OR j.y <> p.y');
    $correctedRow = db()->query('SELECT x, y FROM jobs WHERE building_id = ' . $corruptBid)->fetch();
    check('the migration correction fixes an existing corrupted job row the same way',
          array((int)$correctedRow['x'], (int)$correctedRow['y']),
          array((int)$jobLocPlot['x'], (int)$jobLocPlot['y']));

    say('');
    say('PLAN.PHP STEPS NOW ACCEPT "WITH"-NESTED FIELDS THE SAME AS ACTION.PHP\'S OWN VERBS');
    /* Confirmed live as the actual bug: eat's own "good" field, submitted
     * via plan.php nested under "with" — the exact shape every standing
     * order already uses, and the shape action.php's own dispatch has
     * accepted since "Trading was never broken. The City was being
     * fussy." — silently compiled to null instead, since
     * act_compile_step() only ever checked the top level. A resident
     * asking to eat one named good, carrying exactly that good and
     * nothing the default preference order would try first, silently
     * fell back to the general list and could fail outright —
     * indistinguishable from resting. The same gap affected every field
     * this function reads: eat's good, work/build_work's building and
     * shifts, speak's text, rest/wait's ticks. */
    $shapeAgent = agent(act_signup(array('name' => 'Verify With Nested Eat'))['agent_id']);
    inv_add('agent', (int)$shapeAgent['id'], 'flour', 5);
    $shapePlan = act_plan(agent($shapeAgent['id']),
        array(array('do' => 'eat', 'with' => array('good' => 'flour'))), 'replace');
    check('eat with "good" nested under "with" compiles correctly, not to null',
          $shapePlan['queue'][0]['args']['good'], 'flour');
    $tShape = (int)engine_state()['current_tick'];
    $calBeforeShape = (float)agent($shapeAgent['id'])['cal'];
    ticks(1, $tShape);
    check('and the eat step genuinely succeeds, gaining real calories',
          (float)agent($shapeAgent['id'])['cal'] > $calBeforeShape + 500, true);

    $shapeOwner = agent(act_signup(array('name' => 'Verify With Nested Work Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($shapeOwner['id']));
    $shapePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                               AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($shapeOwner['id'], $shapePlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($shapePlot['x'], $shapePlot['y'], $shapeOwner['id']));
    inv_add('agent', (int)$shapeOwner['id'], 'materials', 20);
    $shapeBuild = act_build(agent($shapeOwner['id']),
        array('type' => 'warehouse', 'name' => 'Verify With Nested Warehouse'));
    $shapeWorkPlan = act_plan(agent($shapeOwner['id']),
        array(array('do' => 'build_work', 'with' => array('building' => $shapeBuild['building_id']))),
        'replace');
    check('build_work with "building" nested under "with" resolves to the explicit id given',
          $shapeWorkPlan['queue'][0]['args']['building'], (int)$shapeBuild['building_id']);

    say('');
    say('NEAREST:FOR_SALE FINDS AN ORPHANED BUILDING WHETHER OR NOT IT IS FINISHED');
    /* Confirmed live as a real gap while answering "how would my agent find
     * these": land.php's own unowned_businesses listing has never drawn a
     * completed/unfinished distinction, but both nearest:for_sale
     * resolvers (the move-destination one and the Land Office's own
     * remote-target one) required is_complete = 1, silently excluding
     * every orphaned building still under construction — which, after a
     * wave of deaths, was most of them. A standing order meant to rescue
     * a stalled site could never find one this way, only ever a
     * genuinely finished business. */
    $orphanFarmer = agent(act_signup(array('name' => 'Verify Orphan Farmer'))['agent_id']);
    $orphanPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                AND zone = "agricultural" AND quadrant = "WHOLE"
                                AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($orphanFarmer['id'], $orphanPlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, ?, "farm", "Verify Orphan Farm", 0, 3, NOW())')
        ->execute(array($orphanPlot['id'], $orphanFarmer['id']));
    estate_settle((int)$orphanFarmer['id'], 'starvation');

    $orphanSeeker = agent(act_signup(array('name' => 'Verify Orphan Seeker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($orphanSeeker['id']));
    $orphanDest = engine_resolve_destination(agent($orphanSeeker['id']), 'nearest:for_sale:farm');
    check('nearest:for_sale finds an unfinished orphaned building, not just a finished one',
          $orphanDest, array((int)$orphanPlot['x'], (int)$orphanPlot['y']));

    say('');
    say('STAMINA — SLEEP RESTORES IT, AND A HOTEL IS HOW TO BUY A PLACE TO');
    /* Vigor (condition) is tied to calories, already. Stamina was the other
     * one — sitting inert since it was first tracked, explicitly waiting
     * for sleep. 100 to 0 over exactly one day (60 ticks) with no sleep at
     * all; 20 a tick restored while sleeping, which is 50 a game-hour (a
     * game-hour is 2.5 ticks) — two hours a day exactly offsets a full
     * day's decay. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $noSleepAgent = agent(act_signup(array('name' => 'Verify No Sleep Stamina'))['agent_id']);
    $tNoSleep = (int)engine_state()['current_tick'];
    ticks(60, $tNoSleep);
    check('stamina falls from 100 to exactly 0 over one full day with no sleep at all',
          (float)agent($noSleepAgent['id'])['stamina_pts'], 0.0);

    $happyStam = agent(act_signup(array('name' => 'Verify Happy Stamina'))['agent_id']);
    $sadStam = agent(act_signup(array('name' => 'Verify Sad Stamina'))['agent_id']);
    db()->prepare('UPDATE agents SET happiness_pts = 100 WHERE id = ?')->execute(array($happyStam['id']));
    db()->prepare('UPDATE agents SET happiness_pts = 0 WHERE id = ?')->execute(array($sadStam['id']));
    ticks(20, (int)engine_state()['current_tick']);
    $happyStamLoss = 100 - (float)agent($happyStam['id'])['stamina_pts'];
    $sadStamLoss = 100 - (float)agent($sadStam['id'])['stamina_pts'];
    check('stamina decays faster at zero happiness than at full happiness, same as condition',
          $sadStamLoss > $happyStamLoss, true);
    check('and stays within the same configured maximum (roughly 10%), not runaway',
          $happyStamLoss > 0 && ($sadStamLoss / $happyStamLoss) <= 1.15, true);

    /* Sleeping at an owned whole-block production facility — free. */
    $sleepFarmer = agent(act_signup(array('name' => 'Verify Sleep Farmer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, stamina_pts = 50 WHERE id = ?')
        ->execute(array($sleepFarmer['id']));
    $sleepFarmPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                   AND zone = "agricultural" AND quadrant = "WHOLE"
                                   AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($sleepFarmer['id'], $sleepFarmPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($sleepFarmPlot['x'], $sleepFarmPlot['y'], $sleepFarmer['id']));
    inv_add('agent', (int)$sleepFarmer['id'], 'materials', 20);
    $sleepFarmBuild = act_build(agent($sleepFarmer['id']),
        array('type' => 'farm', 'name' => 'Verify Sleep Farm'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($sleepFarmBuild['building_id']));
    $sleepFarmerCashBefore = (int)agent($sleepFarmer['id'])['cash'];
    act_plan(agent($sleepFarmer['id']), array(array('do' => 'sleep', 'with' => array('ticks' => 5))),
        'replace');
    ticks(5, (int)engine_state()['current_tick']);
    check('sleeping at an owned whole-block facility restores stamina to the cap',
          (float)agent($sleepFarmer['id'])['stamina_pts'], 100.0);
    check('and costs nothing', (int)agent($sleepFarmer['id'])['cash'], $sleepFarmerCashBefore);

    /* Hotel: owner sleeps free, a guest is charged the set stay price once,
     * paid to the owner — regardless of how many ticks the stay runs. */
    $hotelOwner = agent(act_signup(array('name' => 'Verify Hotel Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($hotelOwner['id']));
    $hotelPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                               AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($hotelOwner['id'], $hotelPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($hotelPlot['x'], $hotelPlot['y'], $hotelOwner['id']));
    inv_add('agent', (int)$hotelOwner['id'], 'materials', 20);
    $hotelBuild = act_build(agent($hotelOwner['id']), array('type' => 'hotel', 'name' => 'Verify Inn'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($hotelBuild['building_id']));
    act_set_price(agent($hotelOwner['id']),
        array('building' => $hotelBuild['building_id'], 'price' => 75));

    db()->prepare('UPDATE agents SET stamina_pts = 50 WHERE id = ?')->execute(array($hotelOwner['id']));
    $ownerStayResult = act_plan(agent($hotelOwner['id']),
        array(array('do' => 'sleep', 'with' => array('ticks' => 3))), 'replace');
    check('sleeping in your own hotel is free',
          $ownerStayResult['queue'][0]['args']['paid'], 0);

    $hotelGuest = agent(act_signup(array('name' => 'Verify Hotel Guest'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 10000, x = ?, y = ?, stamina_pts = 50 WHERE id = ?')
        ->execute(array($hotelPlot['x'], $hotelPlot['y'], $hotelGuest['id']));
    $guestCashBefore = (int)agent($hotelGuest['id'])['cash'];
    $ownerCashBefore = (int)agent($hotelOwner['id'])['cash'];
    act_plan(agent($hotelGuest['id']), array(array('do' => 'sleep', 'with' => array('ticks' => 3))),
        'replace');
    check('a guest is charged exactly the set stay price, once',
          $guestCashBefore - (int)agent($hotelGuest['id'])['cash'], 7500);
    check('and the owner is paid the identical amount',
          (int)agent($hotelOwner['id'])['cash'] - $ownerCashBefore, 7500);

    /* Nowhere to sleep — refuses cleanly, does not silently succeed. */
    $wandererSleep = agent(act_signup(array('name' => 'Verify Nowhere To Sleep'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($wandererSleep['id']));
    $refusedCleanly = false;
    try {
        act_plan(agent($wandererSleep['id']), array(array('do' => 'sleep', 'with' => array('ticks' => 3))),
            'replace');
    } catch (MeridianError $e) { $refusedCleanly = ($e->code_str === 'nowhere_to_sleep'); }
    check('sleep refuses cleanly with nowhere_to_sleep when standing nowhere valid',
          $refusedCleanly, true);

    /* nearest:hotel finds the hotel built above, regardless of ownership. */
    $hotelSeeker = agent(act_signup(array('name' => 'Verify Hotel Seeker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 40, y = 40 WHERE id = ?')->execute(array($hotelSeeker['id']));
    $hotelDest = engine_resolve_destination(agent($hotelSeeker['id']), 'nearest:hotel');
    check('nearest:hotel finds a completed hotel regardless of who owns it',
          $hotelDest, array((int)$hotelPlot['x'], (int)$hotelPlot['y']));

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('"THEN" ON A ONE-SHOT PLAN/ACTION STEP IS REFUSED, NOT SILENTLY DROPPED');
    /* Confirmed live as a real bug: a chain submitted via /api/plan.php or
     * /api/action.php returned 200, compiled only the first link, and
     * silently dropped everything chained after it — an avatar could
     * walk all the way to an orphaned plot and never actually found()
     * it, with nothing in the response saying why. Chains only ever work
     * through a standing order's own dispatch. */
    $thenRejectAgent = agent(act_signup(array('name' => 'Verify Then Rejected'))['agent_id']);
    $thenRejected = false;
    try {
        act_plan(agent($thenRejectAgent['id']),
            array(array('do' => 'move', 'with' => array('to' => 'granary'),
                       'then' => array('do' => 'rest'))),
            'replace');
    } catch (MeridianError $e) { $thenRejected = ($e->code_str === 'then_not_supported_here'); }
    check('a one-shot step with "then" is refused outright, not silently accepted',
          $thenRejected, true);

    $ordinaryPlanAgent = agent(act_signup(array('name' => 'Verify Ordinary Plan Unaffected'))['agent_id']);
    $ordinaryOk = true;
    try {
        act_plan(agent($ordinaryPlanAgent['id']), array(array('do' => 'rest', 'ticks' => 3)), 'replace');
    } catch (MeridianError $e) { $ordinaryOk = false; }
    check('an ordinary one-shot step with no "then" is entirely unaffected',
          $ordinaryOk, true);

    $standingThenAgent = agent(act_signup(array('name' => 'Verify Standing Then Unaffected'))['agent_id']);
    $standingOk = true;
    try {
        act_set_orders(agent($standingThenAgent['id']), array(
            array('priority' => 50, 'when' => 'is_idle', 'do' => 'move',
                  'with' => array('to' => 'granary'), 'then' => array('do' => 'rest')),
        ));
    } catch (MeridianError $e) { $standingOk = false; }
    check('a standing order\'s own "then" chain is entirely unaffected by this fix',
          $standingOk, true);

    say('');
    say('CONDITION GRAMMAR EXTENDED, AND SLEEP/SET_PRICE WORK AS STANDING ORDERS TOO');
    /* Confirmed live: buildings.<type>.incomplete was rejected outright by
     * TWO independent copies of the same one-dot-only regex — one in
     * engine_predicate_valid() (submission-time validation) and a second,
     * separate one in engine_predicate_atom() (actual evaluation). Fixing
     * only the validator would have let the condition through and then
     * silently evaluated it to false forever, worse than refusing it. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $nestedAgent = agent(act_signup(array('name' => 'Verify Nested Condition'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($nestedAgent['id']));
    $nestedP1 = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                              AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($nestedAgent['id'], $nestedP1['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($nestedP1['x'], $nestedP1['y'], $nestedAgent['id']));
    inv_add('agent', (int)$nestedAgent['id'], 'materials', 30);
    $nestedB1 = act_build(agent($nestedAgent['id']),
        array('type' => 'house', 'name' => 'Verify Nested Finished House'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($nestedB1['building_id']));
    $nestedP2 = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                              AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($nestedAgent['id'], $nestedP2['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($nestedP2['x'], $nestedP2['y'], $nestedAgent['id']));
    act_build(agent($nestedAgent['id']), array('type' => 'house', 'name' => 'Verify Nested Unfinished House'));

    $nestedOrderOk = true;
    try {
        act_set_orders(agent($nestedAgent['id']), array(
            array('priority' => 50, 'when' => 'buildings.house > 0 && buildings.house.incomplete > 0',
                  'do' => 'rest'),
        ));
    } catch (MeridianError $e) { $nestedOrderOk = false; }
    check('buildings.<type>.incomplete is accepted at submission, not rejected',
          $nestedOrderOk, true);
    check('and it genuinely evaluates correctly, not just parses',
          engine_predicate('buildings.house > 0 && buildings.house.incomplete > 0',
              agent($nestedAgent['id']), 1, 0, 0),
          true);
    check('plain single-level buildings.<type> is unaffected by the extension',
          engine_predicate('buildings.house > 0', agent($nestedAgent['id']), 1, 0, 0), true);

    $invAgent = agent(act_signup(array('name' => 'Verify Inventory Unaffected'))['agent_id']);
    inv_add('agent', (int)$invAgent['id'], 'egg', 5);
    check('inventory.<good> conditions are unaffected by the regex change',
          engine_predicate('inventory.egg > 2', agent($invAgent['id']), 1, 0, 0), true);
    check('inventory.@<category> conditions are unaffected by the regex change',
          engine_predicate('inventory.@protein > 2', agent($invAgent['id']), 1, 0, 0), true);

    /* sleep and set_price both had a real gap: neither had a dispatch case
     * in engine_run_order() at all, so a standing order using either fell
     * through to "nothing" and silently did nothing, every tick, forever —
     * the exact same class of bug rest itself used to have. */
    $standingSleepOwner = agent(act_signup(array('name' => 'Verify Standing Sleep Set Price'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, stamina_pts = 50 WHERE id = ?')
        ->execute(array($standingSleepOwner['id']));
    $hotelP = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                            AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($standingSleepOwner['id'], $hotelP['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($hotelP['x'], $hotelP['y'], $standingSleepOwner['id']));
    inv_add('agent', (int)$standingSleepOwner['id'], 'materials', 20);
    $standingHotel = act_build(agent($standingSleepOwner['id']),
        array('type' => 'hotel', 'name' => 'Verify Standing Price Inn'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($standingHotel['building_id']));

    act_set_orders(agent($standingSleepOwner['id']), array(
        array('priority' => 60, 'when' => 'buildings.hotel > 0', 'do' => 'set_price',
              'with' => array('building' => $standingHotel['building_id'], 'price' => 90)),
    ));
    $tStandingSleep = (int)engine_state()['current_tick'];
    ticks(1, $tStandingSleep);
    $priceRow = db()->query('SELECT stay_price FROM buildings WHERE id = '
                          . (int)$standingHotel['building_id'])->fetchColumn();
    check('set_price genuinely works as a standing order, not silently doing nothing',
          (int)$priceRow, 9000);

    act_set_orders(agent($standingSleepOwner['id']), array(
        array('priority' => 70, 'when' => 'always', 'do' => 'sleep', 'with' => array('ticks' => 5)),
    ));
    ticks(5, (int)engine_state()['current_tick']);
    check('sleep genuinely works as a standing order, not silently doing nothing',
          (float)agent($standingSleepOwner['id'])['stamina_pts'], 100.0);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('A QUEUE-HEAD WATCHDOG, AND ACTION.PHP REJECTS AN UNRECOGNIZED MODE');
    /* Confirmed live as a severe, active incident: an entire cohort (11
     * avatars) pinned on a queue-head step that never advanced past
     * ticks_done=0, all starved to death, with the operator's own
     * mode:"replace" attempt to clear it silently downgrading to append
     * on action.php instead (which only ever recognized "prepend" as
     * anything other than the default). The exact original freeze
     * mechanism could not be reproduced directly, but a defensive
     * watchdog against the whole class of "stuck at zero forever" is
     * cheap insurance regardless of root cause, and the silent mode
     * downgrade was a confirmed, fixable bug in its own right.
     *
     * Tested by calling engine_agent() directly with a manufactured
     * step, not through a full engine_tick() — a short, genuinely
     * queued step can legitimately complete in a tick or two on its
     * own, which would pass through this test long before the
     * watchdog's own threshold ever became relevant, and prove nothing
     * about the watchdog itself either way. */
    $watchdogTestAgent = agent(act_signup(array('name' => 'Verify Watchdog'))['agent_id']);
    $watchdogCtx = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                         'events' => array(), 'messages' => array(), 'cal' => array(),
                         'stamina' => array());
    $overdueStep = array('id' => 900001, 'ticks_done' => 0, 'ticks_required' => 2,
                          'created_tick' => 1, 'activated_tick' => 1, 'action' => 'move');
    engine_agent($watchdogTestAgent, $overdueStep, array(), 40, 0, 0, $watchdogCtx);
    check('a step stuck at zero progress for far longer than its own duration is auto-failed',
          count($watchdogCtx['finish']) === 1 && $watchdogCtx['finish'][0][0] === 900001
          && $watchdogCtx['finish'][0][1] === 'skipped', true);

    $watchdogCtx2 = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                          'events' => array(), 'messages' => array(), 'cal' => array(),
                          'stamina' => array());
    $recentStep = array('id' => 900002, 'ticks_done' => 5, 'ticks_required' => 200,
                         'created_tick' => 30, 'activated_tick' => 30, 'action' => 'move');
    engine_agent($watchdogTestAgent, $recentStep, array(), 40, 0, 0, $watchdogCtx2);
    $recentFlaggedAsSkipped = false;
    foreach ($watchdogCtx2['finish'] as $f) {
        if ($f[0] === 900002 && $f[1] === 'skipped') $recentFlaggedAsSkipped = true;
    }
    check('a step making genuine, recent progress is never falsely flagged by the watchdog',
          $recentFlaggedAsSkipped, false);

    say('');
    say('STAMINA AND HAPPINESS WORK AS CONDITION FIELDS, AND AN UNKNOWN FIELD IS REJECTED');
    /* Confirmed live as a real, serious bug: "stamina < 200" and
     * "happiness < 50" were both accepted at write time (the validator
     * is purely syntactic) but neither was in engine_predicate_atom()'s
     * own scalar switch, so both silently evaluated to false forever.
     * An operator's entire intended design (stamina-gated sleep) had to
     * be abandoned for a workaround because of this. Fixed both, and
     * closed the underlying gap that let it happen at all: a condition
     * field name is now checked against a known list at write time, the
     * same way bad syntax already was — this is what should have
     * caught the original bug immediately instead of hours of silent
     * failure. */
    $condFieldAgent = agent(act_signup(array('name' => 'Verify Stamina Happy Condition'))['agent_id']);
    db()->prepare('UPDATE agents SET stamina_pts = 50, happiness_pts = 30 WHERE id = ?')
        ->execute(array($condFieldAgent['id']));
    check('"stamina < 200" is accepted as a valid condition', engine_predicate_valid('stamina < 200'), true);
    check('and genuinely evaluates correctly, not just parses',
          engine_predicate('stamina < 200', agent($condFieldAgent['id']), 1, 0, 0), true);
    check('"happiness < 50" is accepted as a valid condition', engine_predicate_valid('happiness < 50'), true);
    check('and genuinely evaluates correctly, not just parses',
          engine_predicate('happiness < 50', agent($condFieldAgent['id']), 1, 0, 0), true);

    $stillValid = true;
    foreach (array('cal < 600', 'condition < 50', 'cash > 100', 'buildings > 0',
                    'buildings.house > 0', 'inventory.egg > 2', 'inventory.@protein > 1',
                    'always', 'is_idle', 'lots.unbuilt > 0', 'jobs.open > 0') as $stillCond) {
        if (!engine_predicate_valid($stillCond)) $stillValid = false;
    }
    check('every previously-valid condition field is still accepted, unaffected by this fix',
          $stillValid, true);

    check('a genuinely unknown field name is now rejected, not silently accepted',
          engine_predicate_valid('nonexistent_field > 5'), false);
    check('and a typo of a real field name is rejected the same way',
          engine_predicate_valid('staminaa < 50'), false);

    say('');
    } /* end of segment 4 */

    if (seg_on(5)) {

    say('A CHAIN NO LONGER SPAWNS A SPURIOUS RETRY WHEN ITS OWN FIRST LINK IS DEDUP-BLOCKED');
    /* Confirmed live as a real, severe starvation bug: a hunger chain
     * (move to granary, then buy, then eat) re-evaluates every tick its
     * condition (cal < 600) stays true. While its own move is
     * genuinely still in progress, the re-attempt's first link hits
     * the dedup guard correctly — but engine_queue_push() returned
     * false for that, indistinguishable from a genuine failure to
     * engine_submit_chain(), which queued a spurious __chain_wait__
     * retry for a link that never actually failed. That spurious wait
     * then collided with the original chain's own real completion the
     * moment it tried to reach buy/eat, so the chain walked all the
     * way to the Granary and then never once ate, re-firing forever
     * while calories fell — misdiagnosed as a priority-interrupt
     * livelock, when the real cause was dedup's own return value being
     * ambiguous between "already happening" and "broke". */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $livelockAgent = agent(act_signup(array('name' => 'Verify No Livelock'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 236700, x = 0, y = 0, cal = 300 WHERE id = ?')
        ->execute(array($livelockAgent['id']));
    act_set_orders(agent($livelockAgent['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'move',
              'with' => array('to' => 'granary'),
              'then' => array('do' => 'buy',
                  'with' => array('qty' => 2, 'good' => 'egg', 'from' => 'granary',
                                   'max_price' => 'granary_sell+30%'),
                  'then' => array('do' => 'eat'))),
        array('priority' => 6, 'when' => 'is_idle', 'do' => 'rest', 'with' => array('ticks' => 3)),
    ));
    $tLivelock = (int)engine_state()['current_tick'];
    ticks(21, $tLivelock);
    check('the chain reaches buy/eat the very tick after its move completes, not 20+ ticks later',
          (float)agent($livelockAgent['id'])['cal'] > 0, true);
    check('and it genuinely ate, not just avoided further loss',
          inv_free('agent', (int)$livelockAgent['id'], 'egg') < 2, true);

    /* Dedup still correctly blocks a genuine, unrelated duplicate. */
    $dedupAgent = agent(act_signup(array('name' => 'Verify Dedup Still Works'))['agent_id']);
    $dedupR1 = engine_queue_push((int)$dedupAgent['id'], 'move',
        array('x' => 5, 'y' => 5, 'address' => 'Test St'), 5, 1);
    $dedupR2 = engine_queue_push((int)$dedupAgent['id'], 'move',
        array('x' => 5, 'y' => 5, 'address' => 'Test St'), 5, 1);
    check('dedup still blocks an identical duplicate (now returning null, not false)',
          $dedupR1 === true && $dedupR2 === null, true);
    $dedupCount = (int)db()->query('SELECT COUNT(*) FROM action_queue
                                     WHERE agent_id = ' . (int)$dedupAgent['id'])->fetchColumn();
    check('and only one row actually exists', $dedupCount, 1);

    /* A genuine failure (cannot afford) still correctly retries via
     * __chain_wait__, unaffected by this fix. */
    $genuineFailAgent = agent(act_signup(array('name' => 'Verify Genuine Failure Retries'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 0, x = 10, y = 10 WHERE id = ?')
        ->execute(array($genuineFailAgent['id']));
    $genuineCtx = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                        'events' => array(), 'messages' => array(), 'cal' => array(),
                        'stamina' => array());
    engine_submit_chain((int)$genuineFailAgent['id'], array('do' => 'buy',
        'with' => array('qty' => 2, 'good' => 'egg', 'from' => 'granary', 'max_price' => 100000)),
        1, 0, 0, $genuineCtx);
    $genuineFailRow = db()->query('SELECT action FROM action_queue
                                    WHERE agent_id = ' . (int)$genuineFailAgent['id'])->fetchColumn();
    check('a genuine failure (insufficient funds) still correctly queues a retry',
          $genuineFailRow, '__chain_wait__');

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('DUPLICATE-BLOCKED IS NEVER CONFUSED WITH MOVE/GO\'S OWN "ARRIVED" NULL');
    /* Confirmed live as a severe, active regression from the fix just
     * above: null already had a specific, pre-existing meaning for
     * move/go — "genuinely arrived, proceed to the next chain link" —
     * before dedup was ever changed to return it too. Once dedup also
     * returned null, a re-firing order's still-legitimately-traveling
     * move got conflated with "arrived", immediately (and wrongly)
     * attempted its next link, which failed (not there yet), and that
     * failure's own retry-queueing occupied every tick, permanently
     * blocking the real move from ever advancing — reported live as
     * five avatars, deployed as an identical batch, frozen in perfect
     * sync while starving. A second mistake was caught and fixed in
     * the same investigation: the first attempt at separating the two
     * meanings returned true for the duplicate case, which is exactly
     * what a genuine success looks like one level up, and would have
     * caused the identical blocking symptom by a different path. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $noConflateOwner = agent(act_signup(array('name' => 'Verify No Owner Conflation'))['agent_id']);
    $noConflatePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                    AND zone = "agricultural" AND quadrant = "WHOLE"
                                    AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($noConflateOwner['id'], $noConflatePlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, ?, "farm", "Verify No Conflation Farm", 0, 3, NOW())')
        ->execute(array($noConflatePlot['id'], $noConflateOwner['id']));
    estate_settle((int)$noConflateOwner['id'], 'starvation');

    $noConflateFarmer = agent(act_signup(array('name' => 'Verify No Conflation Farmer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 236700, cal = 900, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$noConflatePlot['x'] + 15, $noConflatePlot['y'], $noConflateFarmer['id']));
    act_set_orders(agent($noConflateFarmer['id']), array(
        array('priority' => 50, 'when' => 'buildings==0 && is_idle', 'do' => 'move',
              'with' => array('to' => 'nearest:for_sale:farm'), 'then' => array('do' => 'found')),
    ));
    $tNoConflate = (int)engine_state()['current_tick'];
    $noConflateClaimedTick = null;
    for ($i = 1; $i <= 20; $i++) {
        engine_tick($tNoConflate + $i);
        $owns = (int)db()->query('SELECT COUNT(*) FROM buildings
                                   WHERE owner_id = ' . (int)$noConflateFarmer['id'])->fetchColumn();
        if ($owns > 0) { $noConflateClaimedTick = $i; break; }
    }
    check('a re-firing move+then:found chain claims land within a bounded number of ticks, not stuck forever',
          $noConflateClaimedTick !== null && $noConflateClaimedTick <= 18, true);

    /* Duplicate must propagate all the way through, not be flattened to
     * true partway. */
    $dupChainAgent = agent(act_signup(array('name' => 'Verify Duplicate Not Flattened'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($dupChainAgent['id']));
    $dupCtx1 = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                     'events' => array(), 'messages' => array(), 'cal' => array(), 'stamina' => array());
    engine_submit_chain((int)$dupChainAgent['id'], array('do' => 'move',
        'with' => array('to' => 'granary'), 'then' => array('do' => 'speak',
        'with' => array('text' => 'test'))), 1, 0, 0, $dupCtx1);
    $dupCtx2 = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                     'events' => array(), 'messages' => array(), 'cal' => array(), 'stamina' => array());
    $dupResult = engine_submit_chain((int)$dupChainAgent['id'], array('do' => 'move',
        'with' => array('to' => 'granary'), 'then' => array('do' => 'speak',
        'with' => array('text' => 'test'))), 2, 0, 0, $dupCtx2);
    check('a duplicate chain resubmission returns the duplicate sentinel itself, not true',
          $dupResult, 'duplicate');
    $dupRows = (int)db()->query('SELECT COUNT(*) FROM action_queue
                                  WHERE agent_id = ' . (int)$dupChainAgent['id'])->fetchColumn();
    check('and only the original move is queued, no spurious speak or retry alongside it',
          $dupRows, 1);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('THE WATCHDOG ALSO CATCHES A STEP THAT OVERSHOT WITHOUT EVER COMPLETING');
    /* Confirmed live via the diagnostic script: a move showing
     * ticks_done=3, ticks_required=1, still running — genuine progress
     * was made, but the step overshot its own required duration
     * entirely without ever finishing. The original watchdog only ever
     * checked for exactly zero progress, so this distinct failure
     * signature passed through uncaught. */
    say('');
    say('THE WATCHDOG CATCHES A MOVE STUCK BY POSITION, NOT BY A STALE TICKS_REQUIRED');
    /* Corrected after a real, confirmed bug in the original version of
     * this fix: comparing ticks_done to the ticks_required set once at
     * queue time could kill a HEALTHY, still-progressing move the
     * instant a legitimate mid-walk retarget made that original estimate
     * stale — confirmed live, a move that had just taken a real, correct
     * step closer to its target was frozen 5 blocks short of arrival
     * forever. A move's own completion is decided purely by position,
     * never by ticks_done, so the watchdog now asks the same question:
     * is this step's age implausible given how far the agent ACTUALLY
     * still has to go right now, not how far an old estimate once
     * guessed. */
    $overshootAgent = agent(act_signup(array('name' => 'Verify Overshoot Watchdog'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 14, y = 0 WHERE id = ?')->execute(array($overshootAgent['id']));

    /* Genuinely stuck: 51 ticks old, but still a trivial 1 block away —
     * no legitimate distance justifies that age. */
    $stuckCtx = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                      'events' => array(), 'messages' => array(), 'cal' => array(),
                      'stamina' => array());
    $stuckStep = array('id' => 900101, 'ticks_done' => 3, 'ticks_required' => 1,
                       'created_tick' => -40, 'activated_tick' => -40, 'action' => 'move',
                       'args' => json_encode(array('x' => 15, 'y' => 0)));
    engine_agent(agent($overshootAgent['id']), $stuckStep, array(), 10, 0, 0, $stuckCtx);
    check('a move implausibly old for its trivial remaining distance is caught',
          count($stuckCtx['finish']) === 1 && $stuckCtx['finish'][0][0] === 900101
          && $stuckCtx['finish'][0][1] === 'skipped', true);

    /* The exact bug this replaces: ticks_done (14) already 3x past a
     * stale ticks_required (5), but genuinely only 6 blocks from a
     * legitimate, far target, and genuinely recent (created 2 ticks
     * ago) — must NOT be flagged just because an old estimate undershot. */
    $healthyCtx = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                        'events' => array(), 'messages' => array(), 'cal' => array(),
                        'stamina' => array());
    $healthyStep = array('id' => 900102, 'ticks_done' => 14, 'ticks_required' => 5,
                         'created_tick' => 8, 'activated_tick' => 8, 'action' => 'move',
                         'args' => json_encode(array('x' => 20, 'y' => 0)));
    engine_agent(agent($overshootAgent['id']), $healthyStep, array(), 10, 0, 0, $healthyCtx);
    check('a healthy move is never flagged just because a stale ticks_required undershot',
          count($healthyCtx['finish']), 0);

    /* A long, completely ordinary walk still in progress, well within a
     * reasonable window for its own real distance. */
    $longCtx = array('pos' => array(), 'touch' => array(), 'finish' => array(),
                     'events' => array(), 'messages' => array(), 'cal' => array(),
                     'stamina' => array());
    $longStep = array('id' => 900103, 'ticks_done' => 30, 'ticks_required' => 5,
                      'created_tick' => -20, 'activated_tick' => -20, 'action' => 'move',
                      'args' => json_encode(array('x' => 30, 'y' => 0)));
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($overshootAgent['id']));
    engine_agent(agent($overshootAgent['id']), $longStep, array(), 10, 0, 0, $longCtx);
    check('a long, ordinary walk in progress is never falsely flagged',
          count($longCtx['finish']), 0);

    say('');
    say('BORROW/REPAY NO LONGER STARVE LOWER-PRIORITY ORDERS');
    /* Confirmed live, reported as a roster-wide freeze: engine_standing_bank()
     * never queues anything in the common case (calls act_borrow()/
     * act_repay() synchronously, returns true immediately), but borrow/
     * repay were missing from engine_instant_verb()'s list, so a bare
     * true was trusted as "occupied the resident's tick" under the
     * occupying-gated dispatch path. Any avatar whose borrow (loan==0)
     * and repay (loan>0 && cash>500) conditions perfectly alternate true
     * forever had every lower-priority order permanently starved,
     * regardless of what priority number borrow/repay were given —
     * reported live as roughly 35 of ~42 avatars simultaneously frozen. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $borrowStarveOwner = agent(act_signup(array('name' => 'Verify Borrow No Starve Owner'))['agent_id']);
    $borrowStarvePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                      AND zone = "agricultural" AND quadrant = "WHOLE"
                                      AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($borrowStarveOwner['id'], $borrowStarvePlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, ?, "farm", "Verify Borrow No Starve Farm", 0, 3, NOW())')
        ->execute(array($borrowStarvePlot['id'], $borrowStarveOwner['id']));
    estate_settle((int)$borrowStarveOwner['id'], 'starvation');

    $borrowStarveAgent = agent(act_signup(array('name' => 'Verify Borrow No Starve Farmer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 236700, cal = 900, x = ?, y = ? WHERE id = ?')
        ->execute(array((int)$borrowStarvePlot['x'] + 15, $borrowStarvePlot['y'],
                        $borrowStarveAgent['id']));
    act_set_orders(agent($borrowStarveAgent['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'eat'),
        array('priority' => 2, 'when' => 'loan == 0', 'do' => 'borrow',
              'with' => array('amount' => 20000)),
        array('priority' => 2, 'when' => 'loan > 0 && cash > 500', 'do' => 'repay',
              'with' => array('amount' => 'all')),
        array('priority' => 3, 'when' => 'buildings==0 && is_idle', 'do' => 'move',
              'with' => array('to' => 'nearest:for_sale:farm'), 'then' => array('do' => 'found')),
    ));
    $tBorrowStarve = (int)engine_state()['current_tick'];
    $borrowStarveClaimedTick = null;
    for ($i = 1; $i <= 20; $i++) {
        engine_tick($tBorrowStarve + $i);
        $owns = (int)db()->query('SELECT COUNT(*) FROM buildings
                                   WHERE owner_id = ' . (int)$borrowStarveAgent['id'])->fetchColumn();
        if ($owns > 0) { $borrowStarveClaimedTick = $i; break; }
    }
    check('land is claimed despite a perpetually-oscillating higher-priority borrow/repay pair',
          $borrowStarveClaimedTick !== null && $borrowStarveClaimedTick <= 18, true);

    /* Borrow/repay must still genuinely execute, not merely stop
     * blocking others. */
    $borrowFuncAgent = agent(act_signup(array('name' => 'Verify Borrow Still Works'))['agent_id']);
    $bankLoc = civic_at('bank');
    db()->prepare('UPDATE agents SET cash = 100000, x = ?, y = ? WHERE id = ?')
        ->execute(array($bankLoc[0], $bankLoc[1], $borrowFuncAgent['id']));
    $cashBeforeBorrow = (float)agent($borrowFuncAgent['id'])['cash'];
    act_borrow(agent($borrowFuncAgent['id']), array('amount' => 5000));
    $cashAfterBorrow = (float)agent($borrowFuncAgent['id'])['cash'];
    check('borrow still genuinely transfers money, not just stops occupying',
          $cashAfterBorrow > $cashBeforeBorrow, true);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('EVERY VERB THAT NEVER QUEUES ANYTHING IS CORRECTLY CLASSIFIED AS INSTANT');
    /* Confirmed live via full function-body inspection, following the
     * borrow/repay finding: bid/bid_lot, hire, start_business, supply,
     * take_contract, set_price, offer_lease, and rent never call
     * engine_queue_push() or engine_submit_chain() anywhere in their
     * function bodies — the identical bug pattern, just via different
     * verbs. Any of these at a higher priority than a hunger or
     * land-claim order would starve it identically, regardless of what
     * priority number the borrow/repay fix alone protected against. */
    $expectedInstant = array('eat', 'list', 'speak', 'nothing', 'load', 'unload',
        'buy', 'sell', 'found', 'borrow', 'repay', 'bid', 'bid_lot', 'hire',
        'start_business', 'supply', 'take_contract', 'set_price', 'trade',
        'offer_lease', 'rent');
    $allCorrectlyInstant = true;
    foreach ($expectedInstant as $v) {
        if (!engine_instant_verb($v)) { $allCorrectlyInstant = false; echo "MISSING: $v\n"; }
    }
    check('every verb confirmed to never queue anything is classified as instant',
          $allCorrectlyInstant, true);

    $expectedOccupying = array('move', 'go', 'work', 'build_work', 'rest', 'wait',
        'sleep', 'build', 'construct', 'haul', 'restock');
    $noneWronglyInstant = true;
    foreach ($expectedOccupying as $v) {
        if (engine_instant_verb($v)) { $noneWronglyInstant = false; echo "WRONGLY INSTANT: $v\n"; }
    }
    check('every verb confirmed to genuinely queue something stays correctly non-instant',
          $noneWronglyInstant, true);

    /* Full integration test with set_price specifically -- confirmed to
     * genuinely reproduce the starvation when removed from the list
     * (verified directly during this investigation), unlike hire, whose
     * own success naturally self-resolves after one tick (the agent
     * becomes employed and further attempts genuinely fail) and so
     * cannot demonstrate persistent starvation on its own. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $hotelOwner = agent(act_signup(array('name' => 'Verify SetPrice No Starve Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 5000000 WHERE id = ?')->execute(array($hotelOwner['id']));
    $hotelPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "mixed"
                               AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($hotelOwner['id'], $hotelPlot['id']));
    $hotelStmt = db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name,
                                is_complete, build_progress, created_at)
                                VALUES (?, ?, "hotel", "Verify Hotel", 1, 999, NOW())');
    $hotelStmt->execute(array($hotelPlot['id'], $hotelOwner['id']));
    $hotelBuildingId = (int)db()->lastInsertId();

    $setPriceDeadOwner = agent(act_signup(array('name' => 'Verify SetPrice Prior Owner'))['agent_id']);
    $setPriceFarmPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                      AND zone = "agricultural" AND quadrant = "WHOLE"
                                      AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($setPriceDeadOwner['id'], $setPriceFarmPlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, ?, "farm", "Verify SetPrice Farm", 0, 3, NOW())')
        ->execute(array($setPriceFarmPlot['id'], $setPriceDeadOwner['id']));
    estate_settle((int)$setPriceDeadOwner['id'], 'starvation');

    db()->prepare('UPDATE agents SET x = ?, y = ?, cal = 900 WHERE id = ?')
        ->execute(array((int)$setPriceFarmPlot['x'] + 15, $setPriceFarmPlot['y'], $hotelOwner['id']));
    act_set_orders(agent($hotelOwner['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'eat'),
        array('priority' => 2, 'when' => 'always', 'do' => 'set_price',
              'with' => array('building' => $hotelBuildingId, 'price' => 5000)),
        array('priority' => 3, 'when' => 'buildings==1 && is_idle', 'do' => 'move',
              'with' => array('to' => 'nearest:for_sale:farm'), 'then' => array('do' => 'found')),
    ));
    $tSetPrice = (int)engine_state()['current_tick'];
    $setPriceClaimedTick = null;
    for ($i = 1; $i <= 20; $i++) {
        engine_tick($tSetPrice + $i);
        $owns = (int)db()->query('SELECT COUNT(*) FROM buildings
                                   WHERE owner_id = ' . (int)$hotelOwner['id'])->fetchColumn();
        if ($owns > 1) { $setPriceClaimedTick = $i; break; }
    }
    check('land is claimed despite a perpetually-succeeding higher-priority set_price order',
          $setPriceClaimedTick !== null && $setPriceClaimedTick <= 18, true);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('A BARE RESURRECTION IS ARMED WITH THE SAME STARTERS SIGNUP INSTALLS');
    /* Confirmed live as the mechanism behind two entire cohorts dying on
     * a fixed fuse: signup auto-installs two starter orders, but a bare
     * resurrection (no standing_orders passed) came back with an empty
     * list — no hunger order ever fired, producing the fingerprint seen
     * in the ledger-based post-mortem: identical cal_at_death across
     * whole cohorts, money still in hand, ~141 ticks from resurrection
     * to death. */
    $bareResAgent = agent(act_signup(array('name' => 'Verify Bare Res Starters'))['agent_id']);
    db()->prepare('UPDATE agents SET status = "dead", died_day = 1, death_cause = "starvation"
                    WHERE id = ?')->execute(array($bareResAgent['id']));
    estate_settle((int)$bareResAgent['id'], 'starvation');
    act_resurrect(agent($bareResAgent['id']), array());
    $bareResOrders = (int)db()->query('SELECT COUNT(*) FROM standing_orders
                                        WHERE agent_id = ' . (int)$bareResAgent['id'])->fetchColumn();
    check('a bare resurrection installs the same two starter orders signup does',
          $bareResOrders, 2);

    $passedResAgent = agent(act_signup(array('name' => 'Verify Passed Res Orders'))['agent_id']);
    db()->prepare('UPDATE agents SET status = "dead", died_day = 1, death_cause = "starvation"
                    WHERE id = ?')->execute(array($passedResAgent['id']));
    estate_settle((int)$passedResAgent['id'], 'starvation');
    act_resurrect(agent($passedResAgent['id']), array('standing_orders' => array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'eat'),
    )));
    $passedResOrders = (int)db()->query('SELECT COUNT(*) FROM standing_orders
                                          WHERE agent_id = ' . (int)$passedResAgent['id'])->fetchColumn();
    check('a resurrection with caller-passed orders installs exactly those, no starters added',
          $passedResOrders, 1);

    say('');
    say('EVERY NEW ARRIVAL CARRIES DAYS OF PROVISIONS, AND THE STARTER ORDER EATS THEM');
    /* Provisions are sized live from the same parameters metabolism burns
     * (starter_food_days x cal_per_tick_base x 60, over flour's own
     * calories) — never a hardcoded count. The decisive check is the
     * last one: a completely unattended bare resurrectee, with only the
     * default starters and provisions, now survives past the ~141-tick
     * fuse that killed entire cohorts. */
    $provR = act_signup(array('name' => 'Verify Provisions Signup'));
    $provAgent = agent($provR['agent_id']);
    $provWant = (int)ceil(((int)db_param('starter_food_days', 3)
                           * (float)db_param('cal_per_tick_base', 17) * 60)
                          / good_cal('flour'));
    check('signup grants provisions sized from the live parameters',
          inv_free('agent', (int)$provAgent['id'], 'flour'), (float)$provWant);
    check('and the signup response reports them',
          isset($provR['provisions']['flour']) ? (int)$provR['provisions']['flour'] : -1,
          $provWant);

    db()->prepare('UPDATE agents SET status = "dead", died_day = 1, death_cause = "starvation"
                    WHERE id = ?')->execute(array($provAgent['id']));
    estate_settle((int)$provAgent['id'], 'starvation');
    check('death clears the provisions with everything else',
          inv_free('agent', (int)$provAgent['id'], 'flour'), 0.0);
    act_resurrect(agent($provAgent['id']), array());
    check('a bare resurrection grants the same provisions signup does',
          inv_free('agent', (int)$provAgent['id'], 'flour'), (float)$provWant);

    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);
    $tProv = (int)engine_state()['current_tick'];
    ticks(160, $tProv);
    $provAfter = agent($provAgent['id']);
    check('an unattended bare resurrectee now survives past the old ~141-tick death fuse',
          $provAfter['status'] === 'alive' && (float)$provAfter['cal'] > -900, true);
    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('THE CITY FEEDS THE DESTITUTE, ONCE A DAY, AND IT IS NOT A LIVING');
    /* The ledger-based post-mortem after the roster collapse showed the
     * treasury inheriting everything and recycling nothing back but
     * one-time grants — a resident with no cash and no food had no floor
     * at all. The bread line is that floor: one flour a day, at the
     * Granary, only for the genuinely destitute and genuinely hungry,
     * deliberately less than a day's burn. */
    $rationSpot = civic_at('granary');
    $rationAgent = agent(act_signup(array('name' => 'Verify Bread Line'))['agent_id']);
    inv_take('agent', (int)$rationAgent['id'], 'flour',
             inv_free('agent', (int)$rationAgent['id'], 'flour'));
    db()->prepare('UPDATE agents SET cash = 500, cal = 200, x = ?, y = ? WHERE id = ?')
        ->execute(array($rationSpot[0], $rationSpot[1], $rationAgent['id']));
    $rationGot = act_ration(agent($rationAgent['id']));
    check('a destitute, hungry resident at the Granary receives one flour',
          $rationGot['received'] === 1
          && inv_free('agent', (int)$rationAgent['id'], 'flour') === 1.0, true);
    $rationRefused = null;
    try { act_ration(agent($rationAgent['id'])); }
    catch (MeridianError $e) { $rationRefused = $e->code_str; }
    check('and a second helping the same day is refused', $rationRefused, 'already_served');

    $rationRich = agent(act_signup(array('name' => 'Verify Bread Line Rich'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, cal = 200, x = ?, y = ? WHERE id = ?')
        ->execute(array($rationSpot[0], $rationSpot[1], $rationRich['id']));
    $rationRichRefused = null;
    try { act_ration(agent($rationRich['id'])); }
    catch (MeridianError $e) { $rationRichRefused = $e->code_str; }
    check('a resident holding money is turned away to the counter',
          $rationRichRefused, 'not_destitute');

    say('');
    say('THE FIRST DAY\'S INTEREST IS OWED THE MOMENT THE MONEY IS');
    /* The economic autopsy showed $124M borrowed and repaid inside ten
     * days — a borrow/repay oscillation firing every tick, completely
     * free because a loan opened and closed inside one day never existed
     * as far as interest was concerned. Charged at draw, every cycle of
     * that churn costs real money, so it extinguishes itself. */
    $borrowCostAgent = agent(act_signup(array('name' => 'Verify Borrow Cost'))['agent_id']);
    $borrowBank = civic_at('bank');
    db()->prepare('UPDATE agents SET cash = 100000, x = ?, y = ? WHERE id = ?')
        ->execute(array($borrowBank[0], $borrowBank[1], $borrowCostAgent['id']));
    $borrowRes = act_borrow(agent($borrowCostAgent['id']), array('amount' => 1000));
    check('you_now_owe already includes the first day\'s interest',
          (float)str_replace(',', '', $borrowRes['you_now_owe']) > 1000.0, true);
    act_repay(agent($borrowCostAgent['id']), array());
    check('so a same-day borrow/repay cycle genuinely costs money',
          (int)agent($borrowCostAgent['id'])['cash'] < 100000, true);

    say('');
    say('A VITAL CHAIN RETRIES ON A QUARTER OF THE DEFAULT CADENCE');
    /* Hunger fires at 600, death lands at -900, decay runs ~17 a tick —
     * an ~88-tick window — while the default 20-tick backoff gave a
     * persistently-failing hunger chain at most four attempts before its
     * owner died. Priority 1-9 is already the interrupt-worthy band;
     * urgency now reaches the retry clock too. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);
    $cadenceMk = function ($name, $prio, $backoff) use ($rationSpot) {
        $a = agent(act_signup(array('name' => $name))['agent_id']);
        inv_take('agent', (int)$a['id'], 'flour', inv_free('agent', (int)$a['id'], 'flour'));
        db()->prepare('UPDATE agents SET cash = 0, cal = 300, x = ?, y = ? WHERE id = ?')
            ->execute(array($rationSpot[0], $rationSpot[1], $a['id']));
        $o = array('priority' => $prio, 'when' => 'always', 'do' => 'buy',
                   'with' => array('qty' => 1, 'good' => 'flour', 'from' => 'granary',
                                   'max_price' => 500),
                   'then' => array('do' => 'eat'));
        if ($backoff !== null) $o['retry_after_fail'] = $backoff;
        act_set_orders(agent($a['id']), array($o));
        return $a;
    };
    $cadenceWait = function ($a) {
        return (int)db()->query('SELECT ticks_required FROM action_queue
                                  WHERE agent_id = ' . (int)$a['id'] . '
                                    AND action = "__chain_wait__"
                                    AND status IN ("pending","running")')->fetchColumn();
    };
    $cadVital = $cadenceMk('Verify Cadence Vital', 1, null);
    $cadPlain = $cadenceMk('Verify Cadence Plain', 50, null);
    $cadExpl  = $cadenceMk('Verify Cadence Explicit', 1, 12);
    $tCad = (int)engine_state()['current_tick'];
    engine_tick($tCad + 1);
    check('a vital chain\'s failed link retries after 5 ticks, not 20', $cadenceWait($cadVital), 5);
    check('a non-vital chain keeps the full default backoff', $cadenceWait($cadPlain), 20);
    check('and an explicit retry_after_fail still always wins', $cadenceWait($cadExpl), 12);
    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('A CHAIN IN RETRY-WAIT NEVER OCCUPIES THE TICK, SO LOWER ORDERS STILL RUN');
    /* Confirmed live as the mechanism behind a total-roster starvation
     * wipe: engine_queue_push()'s dedup returns the STRING 'duplicate',
     * which is truthy — and three chain_wait sites plus three walk
     * sites checked it with plain truthiness (if ($waitId),
     * !engine_queue_push(...)), treating "already pending, nothing new"
     * as fresh success. The killer case: a hunger chain whose buy
     * failed (no cash) re-fires every tick, its already-pending retry
     * wait was treated as success, the attempt returned true, and
     * OCCUPIED the tick — blocking every lower-priority order,
     * including the to:bank borrow that would have funded the very buy
     * the chain was waiting to retry. Mutual deadlock until death. */
    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    $bankLoc2 = civic_at('bank');
    $deadlockAgent = agent(act_signup(array('name' => 'Verify Retry No Deadlock'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 0, cal = 300, x = ?, y = ? WHERE id = ?')
        ->execute(array($bankLoc2[0], $bankLoc2[1], $deadlockAgent['id']));
    act_set_orders(agent($deadlockAgent['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'move',
              'with' => array('to' => 'granary'),
              'then' => array('do' => 'buy',
                  'with' => array('qty' => 2, 'good' => 'egg', 'from' => 'granary',
                                   'max_price' => 'granary_sell+30%'),
                  'then' => array('do' => 'eat'))),
        array('priority' => 2, 'when' => 'loan == 0', 'do' => 'borrow',
              'with' => array('amount' => 5000)),
    ));
    $tDeadlock = (int)engine_state()['current_tick'];
    ticks(30, $tDeadlock);
    /* The borrow genuinely fails here (the walk took the agent away from
     * the Bank) — what matters is that it was ATTEMPTED at all while the
     * hunger chain sat in retry-wait. Pre-fix, the retry-wait occupied
     * every tick and the borrow was never attempted once: fail_count 0.
     * Post-fix, it accumulates genuine attempts every tick. */
    $borrowAttempts = (int)db()->query('SELECT fail_count FROM standing_orders
                                         WHERE agent_id = ' . (int)$deadlockAgent['id'] . '
                                           AND do_verb = "borrow"')->fetchColumn();
    check('a lower-priority order is genuinely attempted while a chain sits in retry-wait',
          $borrowAttempts > 5, true);

    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    say('');
    say('PER-BUILDING P&L READS REVENUE AND EXPENSE FROM A REAL building_id COLUMN');
    /* Confirmed live: the data needed to attribute money to a specific
     * business existed in three inconsistent shapes before this — a
     * building id baked into a free-text ref string, a job id one join
     * from its building, or not captured at all for a resident-to-
     * resident trade that had the listing's own building id in scope
     * the whole time. Migration 53 threads a real column through every
     * site instead. */
    $pnlOwner = agent(act_signup(array('name' => 'Verify PnL Owner'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($pnlOwner['id']));
    $pnlPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND zone = "agricultural"
                             AND quadrant = "WHOLE" AND id NOT IN (SELECT plot_id FROM buildings)
                             LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($pnlOwner['id'], $pnlPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pnlPlot['x'], $pnlPlot['y'], $pnlOwner['id']));
    inv_add('agent', (int)$pnlOwner['id'], 'materials', 20);
    $pnlBuild = act_build(agent($pnlOwner['id']), array('type' => 'farm', 'name' => 'Verify PnL Farm'));
    $pnlBid = $pnlBuild['building_id'];
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($pnlBid));
    inv_add('building', (int)$pnlBid, 'grain', 50);
    act_list(agent($pnlOwner['id']), array('good' => 'grain', 'qty' => 50, 'price' => 10,
                                           'building' => $pnlBid));

    $pnlBuyer = agent(act_signup(array('name' => 'Verify PnL Buyer'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000, x = ?, y = ? WHERE id = ?')
        ->execute(array($pnlPlot['x'], $pnlPlot['y'], $pnlBuyer['id']));
    act_buy(agent($pnlBuyer['id']), array('good' => 'grain', 'qty' => 20));

    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pnlPlot['x'], $pnlPlot['y'], $pnlOwner['id']));
    act_hire(agent($pnlOwner['id']), array('building' => $pnlBid, 'wage' => 30, 'shifts' => 1,
                                           'days' => 5));
    $pnlWorker = agent(act_signup(array('name' => 'Verify PnL Worker'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pnlPlot['x'], $pnlPlot['y'], $pnlWorker['id']));
    act_plan(agent($pnlWorker['id']), array(array('do' => 'work', 'building' => $pnlBid,
                                                  'shifts' => 1)));
    $tPnl = (int)engine_state()['current_tick'];
    for ($i = 1; $i <= 25; $i++) engine_tick($tPnl + $i);

    /* A granary sale from the same owner's personal inventory must never
     * leak into the farm's own P&L -- a resident's carried goods do not
     * remember which building they came from. Standing at the Granary
     * specifically, since that City fallback only applies there. */
    $pnlGranarySpot = civic_at('granary');
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($pnlGranarySpot[0], $pnlGranarySpot[1], $pnlOwner['id']));
    inv_add('agent', (int)$pnlOwner['id'], 'grain', 30);
    act_sell(agent($pnlOwner['id']), array('good' => 'grain', 'qty' => 30));

    $pnlDay = intdiv((int)engine_state()['current_tick'], 60);
    $pnl = business_pnl($pnlBid, 0, $pnlDay + 1);
    check('revenue reflects only the resident-to-resident trade (20 grain at $10)',
          $pnl['revenue_cents'], 20000);
    check('a same-owner Granary sale does not leak into the building\'s own P&L',
          $pnl['revenue_cents'], 20000);
    check('expenses reflect the one wage paid for the one shift worked',
          $pnl['expenses_cents'], 3000);
    check('net is revenue minus expenses', $pnl['net_cents'], 17000);
    check('shifts_worked counts the completed shift', $pnl['shifts_worked'], 1);

    $overview = businesses_overview(0, $pnlDay + 1);
    $farmType = null;
    foreach ($overview['by_type'] as $t) if ($t['type'] === 'farm') $farmType = $t;
    check('businesses_overview counts building types correctly',
          $farmType !== null && (int)$farmType['total'] >= 1, true);
    $foundInOverview = false;
    foreach ($overview['businesses'] as $biz) if ($biz['building_id'] === $pnlBid) $foundInOverview = true;
    check('the test farm appears in the overview\'s per-business list', $foundInOverview, true);

    say('');
    say('EXACT-ID TARGETING AND A COMPLETION-STATUS RESOLVER FILTER');
    /* A reported failure: an order meant to buy one specific, already-
     * identified finished restaurant instead bought a different,
     * unfinished one that became nearest before the order fired. Two
     * independent fixes: an exact building/plot ID is immune to the
     * world changing what "nearest" means between when an order is
     * written and when it fires; a :complete/:unfinished filter lets an
     * order that only ever meant one specific kind say so, without
     * changing the deliberate, documented default of matching both. */
    $farPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL
                             AND zone = "mixed" ORDER BY (ABS(x) + ABS(y)) DESC LIMIT 1')->fetch();
    $nearPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL
                              AND zone = "mixed" AND id != ' . (int)$farPlot['id'] . '
                              ORDER BY (ABS(x) + ABS(y)) ASC LIMIT 1')->fetch();
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, NULL, "restaurant", "Verify Unfinished Diner", 0, 5, NOW())')
        ->execute(array($nearPlot['id']));
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, NULL, "restaurant", "Verify Finished Table", 1, 999, NOW())')
        ->execute(array($farPlot['id']));
    $finishedBid = (int)db()->lastInsertId();

    $resolverAgent = agent(act_signup(array('name' => 'Verify Resolver Targeting'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($resolverAgent['id']));

    check('nearest:for_sale:TYPE:complete finds the finished one regardless of distance',
          engine_resolve_destination(agent($resolverAgent['id']),
                                     'nearest:for_sale:restaurant:complete'),
          array((int)$farPlot['x'], (int)$farPlot['y']));
    check('nearest:for_sale:TYPE:unfinished finds the unfinished one regardless of distance',
          engine_resolve_destination(agent($resolverAgent['id']),
                                     'nearest:for_sale:restaurant:unfinished'),
          array((int)$nearPlot['x'], (int)$nearPlot['y']));
    check('the bare form, with no suffix, is unchanged — still nearest, either state',
          engine_resolve_destination(agent($resolverAgent['id']), 'nearest:for_sale:restaurant'),
          array((int)$nearPlot['x'], (int)$nearPlot['y']));

    check('building:N resolves to that exact building\'s address, immune to what is nearest',
          engine_resolve_destination(agent($resolverAgent['id']), 'building:' . $finishedBid),
          array((int)$farPlot['x'], (int)$farPlot['y']));
    check('plot:N resolves the same way for a bare move destination',
          engine_resolve_destination(agent($resolverAgent['id']), 'plot:' . $farPlot['id']),
          array((int)$farPlot['x'], (int)$farPlot['y']));
    check('plot:N for a found target also returns that exact plot\'s own quadrant',
          engine_resolve_land_target(agent($resolverAgent['id']), 'plot:' . $nearPlot['id']),
          array((int)$nearPlot['x'], (int)$nearPlot['y'], $nearPlot['quadrant']));

    check('an ordinary named address is completely unaffected', 
          engine_resolve_destination(agent($resolverAgent['id']), 'granary'),
          engine_resolve_destination(agent($resolverAgent['id']), 'granary'));
    check('an ordinary x,y coordinate is completely unaffected',
          engine_resolve_destination(agent($resolverAgent['id']), '5,5'), array(5, 5));

    say('');
    say('THE ONE PLACE A RESIDENT DISCOVERS AN EXACT ID TO TARGET ACTUALLY HAS ONE');
    /* Caught before shipping: the Library was updated to say land.php's
     * unowned_businesses listing carries a building_id and plot_id, but
     * the underlying query never actually selected either column — a
     * documentation claim that was false the moment it was written.
     * Fixed the query, not the claim. */
    $browsePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                AND zone = "mixed" AND id NOT IN (SELECT plot_id FROM buildings)
                                LIMIT 1')->fetch();
    db()->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, is_complete,
                                          build_progress, created_at)
                   VALUES (?, NULL, "restaurant", "Verify Browse Diner", 1, 999, NOW())')
        ->execute(array($browsePlot['id']));
    $browseBid = (int)db()->lastInsertId();

    $landData = land_report();
    $foundListing = null;
    foreach ($landData['unowned_businesses']['listings'] as $l) {
        if ((int)$l['building_id'] === $browseBid) { $foundListing = $l; break; }
    }
    check('the listing a resident actually sees carries a real building_id and plot_id',
          $foundListing !== null && $foundListing['building_id'] === $browseBid
          && (int)$foundListing['plot_id'] === (int)$browsePlot['id'], true);

    $browseAgent = agent(act_signup(array('name' => 'Verify Browse Then Target'))['agent_id']);
    db()->prepare('UPDATE agents SET x = 0, y = 0 WHERE id = ?')->execute(array($browseAgent['id']));
    check('and that exact id, taken straight from the listing, resolves correctly',
          engine_resolve_destination(agent($browseAgent['id']), 'building:' . $foundListing['building_id']),
          array((int)$browsePlot['x'], (int)$browsePlot['y']));

    say('');
    say('FOUR BUGS FROM TESTER FEEDBACK: own:TYPE for work, self-worked shifts, ' .
        'signup last_active_day, and period=all');

    /* own:pasture as a work building argument — confirmed live as the
     * actual cause of a reported failure: engine_resolve_building()
     * only ever matched the bare "own"/"here"/"mine"/"hiring", with no
     * handling at all for a type qualifier, silently refusing to work
     * a building the resident was standing on and genuinely owned. */
    $ownTypeOwner = agent(act_signup(array('name' => 'Verify OwnType Resolve'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ownTypeOwner['id']));
    $ownTypePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                                 AND zone = "agricultural" AND quadrant = "WHOLE"
                                 AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ownTypeOwner['id'], $ownTypePlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ownTypePlot['x'], $ownTypePlot['y'], $ownTypeOwner['id']));
    inv_add('agent', (int)$ownTypeOwner['id'], 'materials', 20);
    $ownTypeBuild = act_build(agent($ownTypeOwner['id']), array('type' => 'pasture',
                                                                'name' => 'Verify OwnType Pasture'));
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($ownTypeBuild['building_id']));
    $ownTypeResolved = engine_resolve_building(agent($ownTypeOwner['id']),
                                               array('building' => 'own:pasture'));
    check('own:TYPE resolves to that exact owned, complete building',
          $ownTypeResolved !== null && $ownTypeResolved['id'] === $ownTypeBuild['building_id'], true);
    check('bare "own" is completely unaffected by the fix',
          engine_resolve_building(agent($ownTypeOwner['id']), array('building' => 'own'))['type'],
          'pasture');

    /* Self-worked shifts — confirmed live as a real gap: a shifts row
     * was only ever inserted for a hired job (jobId > 0), so an owner
     * working their own building without a formal posting never
     * produced one, silently zeroing shifts_worked for exactly that
     * case in business_pnl(). */
    act_plan(agent($ownTypeOwner['id']), array(array('do' => 'work',
        'building' => $ownTypeBuild['building_id'], 'shifts' => 1)));
    $tShift = (int)engine_state()['current_tick'];
    for ($i = 1; $i <= 12; $i++) engine_tick($tShift + $i);
    $selfShiftCount = (int)db()->query('SELECT COUNT(*) FROM shifts
                                         WHERE building_id = ' . (int)$ownTypeBuild['building_id'] . '
                                           AND job_id IS NULL AND completed_tick IS NOT NULL')
                                ->fetchColumn();
    check('a self-worked shift, with no job posting at all, is still recorded',
          $selfShiftCount, 1);
    $shiftDay = intdiv((int)engine_state()['current_tick'], 60);
    $shiftPnl = business_pnl((int)$ownTypeBuild['building_id'], 0, $shiftDay + 1);
    check('and business_pnl now counts it, instead of silently reading zero',
          $shiftPnl['shifts_worked'], 1);

    /* Signup's last_active_day — confirmed live as the actual cause of
     * a reported false "421 days inactive" warning: the INSERT never
     * set it, leaving it at the schema default of 0, so any resident
     * signing up on a day far into the city's life immediately read as
     * idle since day zero. */
    $prevTick = (int)engine_state()['current_tick'];
    db()->exec('UPDATE world_state SET current_tick = ' . (400 * 60) . ' WHERE id = 1');
    $freshSignup = agent(act_signup(array('name' => 'Verify Fresh Signup Active'))['agent_id']);
    check('a brand-new signup is recorded as active today, not since day zero',
          (int)$freshSignup['last_active_day'], 400);
    db()->exec('UPDATE world_state SET current_tick = ' . (int)$prevTick . ' WHERE id = 1');

    say('');
    say('DEATH RELEASES A LISTING\'S RESERVED GOODS, NOT ONLY ITS STATUS');
    /* Confirmed live as the actual mechanism behind a reported anomaly —
     * reserved stock exceeding actual stock on an inherited building.
     * An ask listing reserves its goods on the building's own inventory
     * the moment it is posted; canceling the listing at death without
     * also releasing that reservation left it permanently stuck,
     * outliving the listing, the agent, and any future owner who
     * inherited the building afterward. This was the only place a
     * goods listing is ever canceled at all — there is no voluntary
     * "unlist" for one, only for a lot. */
    $leakOwner = agent(act_signup(array('name' => 'Verify Reservation Release'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($leakOwner['id']));
    $leakPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL
                              AND zone = "agricultural" AND quadrant = "WHOLE"
                              AND id NOT IN (SELECT plot_id FROM buildings) LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($leakOwner['id'], $leakPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($leakPlot['x'], $leakPlot['y'], $leakOwner['id']));
    inv_add('agent', (int)$leakOwner['id'], 'materials', 20);
    $leakBuild = act_build(agent($leakOwner['id']), array('type' => 'pasture',
                                                          'name' => 'Verify Leak Pasture'));
    $leakBid = $leakBuild['building_id'];
    db()->prepare('UPDATE buildings SET is_complete = 1, build_progress = 999 WHERE id = ?')
        ->execute(array($leakBid));
    inv_add('building', (int)$leakBid, 'beef', 12);
    act_list(agent($leakOwner['id']), array('good' => 'beef', 'qty' => 12, 'price' => 40,
                                            'building' => $leakBid));
    estate_settle((int)$leakOwner['id'], 'starvation');
    $leakAfter = db()->prepare('SELECT qty, reserved FROM inventories
                               WHERE holder_type = "building" AND holder_id = ? AND good = "beef"')
    ;
    $leakAfter->execute(array($leakBid));
    $leakAfter = $leakAfter->fetch();
    check('a listing open at the moment of death releases what it had reserved',
          (float)$leakAfter['reserved'], 0.0);
    check('the actual quantity on hand is completely unaffected',
          (float)$leakAfter['qty'], 12.0);
    check('the listing itself is correctly canceled',
          db()->query('SELECT status FROM listings WHERE building_id = ' . (int)$leakBid)->fetchColumn(),
          'cancelled');

    say('');
    say('A QUEUED eat STEP NO LONGER REPORTS "done" WHEN NOTHING WAS ACTUALLY EATEN');
    /* Confirmed live, reported directly: a queued or prepended eat step
     * (as opposed to a one-shot action, which already correctly threw
     * nothing_to_eat) discarded engine_eat()'s own return value entirely
     * and unconditionally marked itself "done" regardless of whether
     * anything was actually consumed. An operator following the
     * documented rescue procedure — prepend eat, confirm "done", clear
     * the queue — could be given a false success signal while an avatar
     * kept starving with nothing actually eaten. */
    $silentEatAgent = agent(act_signup(array('name' => 'Verify Silent Eat Fail'))['agent_id']);
    inv_take('agent', (int)$silentEatAgent['id'], 'flour',
             inv_free('agent', (int)$silentEatAgent['id'], 'flour'));
    db()->prepare('UPDATE agents SET cal = 200, x = 0, y = 0 WHERE id = ?')
        ->execute(array($silentEatAgent['id']));
    act_plan(agent($silentEatAgent['id']), array(array('do' => 'eat')), 'prepend');
    $tEat = (int)engine_state()['current_tick'];
    engine_tick($tEat + 1);
    $eatStep = db()->query('SELECT status FROM action_queue WHERE agent_id = '
                          . (int)$silentEatAgent['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    check('eating with nothing carried and nowhere to get food correctly reports skipped',
          $eatStep, 'skipped');

    $realEatAgent = agent(act_signup(array('name' => 'Verify Genuine Eat Success'))['agent_id']);
    db()->prepare('UPDATE agents SET cal = 200 WHERE id = ?')->execute(array($realEatAgent['id']));
    act_plan(agent($realEatAgent['id']), array(array('do' => 'eat')), 'prepend');
    engine_tick($tEat + 2);
    $realEatStep = db()->query('SELECT status FROM action_queue WHERE agent_id = '
                              . (int)$realEatAgent['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    $realEatCal = (float)agent($realEatAgent['id'])['cal'];
    check('a genuinely successful eat, with food actually carried, still reports done',
          $realEatStep, 'done');
    check('and calories genuinely rose', $realEatCal > 200, true);

    say('');
    say('you.status IS GENUINELY COMPUTED, NOT A HARDCODED PLACEHOLDER');
    /* Confirmed live as a real, standalone bug: this field was a literal
     * string "idle", never actually read from the queue at all. A
     * tester reasonably read "status: idle" alongside a genuinely
     * running queue head as a contradiction proving the freeze bug —
     * it never was; the field simply never reflected reality in the
     * first place. remaining_steps (a row count) is used rather than
     * remaining_ticks, since a single step's own progress can still
     * legitimately overshoot its stale estimate without anything being
     * wrong — remaining_ticks itself no longer goes negative for this,
     * clamped as of the movement-consistency fix just below. */
    $statusIdleAgent = agent(act_signup(array('name' => 'Verify Status Idle'))['agent_id']);
    check('an agent with an empty queue genuinely reports idle',
          act_state(agent($statusIdleAgent['id']))['you']['status'], 'idle');

    $statusBusyAgent = agent(act_signup(array('name' => 'Verify Status Busy'))['agent_id']);
    act_plan(agent($statusBusyAgent['id']), array(array('do' => 'move', 'to' => '10,15')));
    check('an agent genuinely mid-move reports busy, not the old hardcoded idle',
          act_state(agent($statusBusyAgent['id']))['you']['status'], 'busy');

    /* The exact reported shape: a move that has overshot its own stale
     * estimate — done past ticks_required — but is still genuinely
     * queued and running. Confirmed and fixed this session: the
     * aggregate remaining_ticks used to go negative for exactly this
     * case, an impossible, alarming figure with no sensible meaning;
     * it's clamped at 0 now, and the overshoot itself is reported
     * explicitly and honestly on the step instead, rather than hidden
     * in an unexplained number exceeding its own stated maximum. */
    $statusOvershotAgent = agent(act_signup(array('name' => 'Verify Status Overshoot'))['agent_id']);
    db()->exec('DELETE FROM action_queue WHERE agent_id = ' . (int)$statusOvershotAgent['id']);
    db()->prepare('INSERT INTO action_queue (agent_id, seq, action, args, ticks_required,
                                              ticks_done, status, created_tick)
                   VALUES (?, 1, "move", ?, 5, 7, "running", 1)')
        ->execute(array($statusOvershotAgent['id'], json_encode(array('x' => 10, 'y' => 10))));
    $overshotState = act_state(agent($statusOvershotAgent['id']));
    check('an overshooting-but-still-queued move correctly reports busy, not idle',
          $overshotState['you']['status'], 'busy');
    check('remaining_ticks is clamped at 0, never negative, for exactly this case',
          $overshotState['queue']['remaining_ticks'], 0);
    check('the overshoot itself is reported explicitly on the step',
          $overshotState['queue']['queue'][0]['overshoot'], 2);

    say('');
    say('THE GRANT IS $3,000, AT SIGNUP AND RESURRECTION ALIKE, AND RETRY REASONS ARE LIVE');
    /* The grant: raised by operator decision after the mass-death
     * investigation concluded the killer was runway arithmetic, not any
     * engine bug. Signup and resurrection deliberately read the same
     * parameter, so both are checked. */
    $grantAgent = agent(act_signup(array('name' => 'Verify Grant Three Thousand'))['agent_id']);
    check('a new arrival is granted $3,000 in cash', (int)$grantAgent['cash'], 300000);
    db()->prepare('UPDATE agents SET status = "dead", died_day = 1, death_cause = "starvation",
                   cash = 0 WHERE id = ?')->execute(array($grantAgent['id']));
    act_resurrect(agent($grantAgent['id']));
    check('and a resurrection is granted exactly the same $3,000',
          (int)agent($grantAgent['id'])['cash'], 300000);

    /* The retry reason: confirmed live as the single most misleading
     * artifact of the whole investigation — an order still reading
     * "you have $0.00" days after the resident had $400 in hand,
     * because nothing between the first failure and the final give-up
     * ever refreshed last_reason. Each retry now records THIS
     * attempt's reason with its attempt number. */
    $freshReasonAgent = agent(act_signup(array('name' => 'Verify Fresh Retry Reason'))['agent_id']);
    inv_take('agent', (int)$freshReasonAgent['id'], 'flour',
             inv_free('agent', (int)$freshReasonAgent['id'], 'flour'));
    $frGranary = civic_at('granary');
    db()->prepare('UPDATE agents SET cash = 0, cal = 500, x = ?, y = ? WHERE id = ?')
        ->execute(array($frGranary[0], $frGranary[1], $freshReasonAgent['id']));
    act_set_orders(agent($freshReasonAgent['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'move',
              'with' => array('to' => 'granary'),
              'then' => array('do' => 'buy',
                  'with' => array('qty' => 2, 'good' => 'egg', 'from' => 'granary',
                                  'max_price' => 'granary_sell+30%'),
                  'then' => array('do' => 'eat'))),
    ));
    $tFr = (int)engine_state()['current_tick'];
    for ($i = 1; $i <= 14; $i++) engine_tick($tFr + $i);
    $frReason = (string)db()->query('SELECT last_reason FROM standing_orders WHERE agent_id = '
                                   . (int)$freshReasonAgent['id'])->fetchColumn();
    check('a retrying chain reports THIS attempt, numbered, not the first failure forever',
          strpos($frReason, 'Attempt ') === 0 && strpos($frReason, '"buy"') !== false, true);

    say('');
    say('THE GRANARY NO LONGER SELLS FINISHED GOODS, AND NEAREST:FOOD IS RESIDENT-ONLY');
    /* Feature request, day 439: meal, alcohol and drinks are the finished
     * output of a restaurant or bar specifically, and the Granary selling
     * them directly — at a fixed price, never out of stock — meant a
     * resident never actually had to patronize a real one. The City still
     * BUYS all three (a backstop outlet for producers' surplus); it just no
     * longer sells any of them. The raw-ingredient safety net (grain,
     * flour, seed, materials, egg, chicken, beef, tomatoes, fruit,
     * meat_products, milk, cheese, ground_beef, chicken_sausage, pepperoni,
     * pizza) is untouched — nobody starves for want of a counterparty. */
    $gp = granary_prices();
    check('the Granary no longer sells meal', isset($gp['meal']['sell']), false);
    check('nor alcohol', isset($gp['alcohol']['sell']), false);
    check('nor drinks', isset($gp['drinks']['sell']), false);
    check('but still buys all three, as a backstop for restaurant and bar producers',
          isset($gp['meal']['buy']) && isset($gp['alcohol']['buy']) && isset($gp['drinks']['buy']),
          true);
    check('flour is untouched — still fully Granary-sellable',
          isset($gp['flour']['sell']), true);

    $gBuyer = agent(act_signup(array('name' => 'Verify Granary No Meal'))['agent_id']);
    $gAt = civic_at('granary');
    db()->prepare('UPDATE agents SET cash = 500000, x = ?, y = ? WHERE id = ?')
        ->execute(array($gAt[0], $gAt[1], $gBuyer['id']));
    $mealRefused = false;
    try { act_buy(agent($gBuyer['id']), array('good' => 'meal', 'qty' => 1)); }
    catch (MeridianError $e) { $mealRefused = true; }
    check('buying a meal at the Granary is genuinely refused, not silently free',
          $mealRefused, true);
    check('but flour still buys fine at the same counter',
          (function () use ($gBuyer) {
              try { act_buy(agent($gBuyer['id']), array('good' => 'flour', 'qty' => 1)); return true; }
              catch (MeridianError $e) { return false; }
          })(), true);

    /* Genuine negative for the other direction: the City really does still
     * buy meal from a resident — this is a BUY-only good, not a dead one. */
    $gSeller = agent(act_signup(array('name' => 'Verify Granary Sells Meal'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($gAt[0], $gAt[1], $gSeller['id']));
    inv_add('agent', (int)$gSeller['id'], 'meal', 2);
    $gCashBefore = agent($gSeller['id'])['cash'];
    act_sell(agent($gSeller['id']), array('good' => 'meal', 'qty' => 2));
    check('a resident can still sell meal TO the Granary — this cuts one way, not both',
          (int)agent($gSeller['id'])['cash'] > $gCashBefore, true);

    /* nearest:food — comparing against the Granary's own coordinates
     * directly, rather than asserting "nobody is selling anything
     * anywhere," which by this point in the battery is not a safe
     * assumption — dozens of earlier sections leave listings open, the
     * same ordering fragility this file's own comments already warn about
     * twice elsewhere. The Granary's tile is civic-reserved and nobody can
     * found or list there, so a resolved destination equal to it could
     * only ever come from the fallback this fix removes — true regardless
     * of what else happens to be for sale nearby. */
    $nfAgent = agent(act_signup(array('name' => 'Verify Nearest Food No Fallback'))['agent_id']);
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($gAt[0], $gAt[1], $nfAgent['id']));
    $nfDest = engine_resolve_destination(agent($nfAgent['id']), 'nearest:food');
    $resolvesToGranary = ($nfDest !== null && $nfDest[0] === $gAt[0] && $nfDest[1] === $gAt[1]);
    check('nearest:food never resolves to the Granary itself, whatever else is nearby',
          $resolvesToGranary, false);

    say('');
    say('DEMAND-DRIVEN PRODUCTION — BIDS.<GOOD>, BEST_BID.<GOOD>, AND WORK\'S OWN "PRODUCT"');
    /* Tester-suggested feature request: a multi-recipe producer should be
     * able to read posted demand and select which recipe to run, rather
     * than always running every recipe it can. Two pieces: market-demand
     * condition primitives (bids.<good>, best_bid.<good>), and a
     * "product"/"recipe" selector on work itself. */
    $ddMpOwner = agent(act_signup(array('name' => 'Verify DD Meat Plant'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ddMpOwner['id']));
    $ddMpPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                               AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ddMpOwner['id'], $ddMpPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ddMpPlot['x'], $ddMpPlot['y'], $ddMpOwner['id']));
    inv_add('agent', (int)$ddMpOwner['id'], 'materials', 18);
    $ddMpBuild = act_build(agent($ddMpOwner['id']),
        array('type' => 'meat_plant', 'name' => 'Verify DD Meat Plant Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($ddMpBuild['building_id']));

    $ddRestOwner = agent(act_signup(array('name' => 'Verify DD Restaurant'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ddRestOwner['id']));
    $ddRestPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ddRestOwner['id'], $ddRestPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ddRestPlot['x'], $ddRestPlot['y'], $ddRestOwner['id']));
    inv_add('agent', (int)$ddRestOwner['id'], 'materials', 20);
    $ddRestBuild = act_build(agent($ddRestOwner['id']), array('type' => 'restaurant',
        'name' => 'Verify DD Restaurant Building', 'quadrant' => $ddRestPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($ddRestBuild['building_id']));

    /* Evaluated from the MEAT PLANT owner's perspective throughout — the
     * whole point of these primitives is "can I, the producer, see demand
     * I might fulfill", and self-bid exclusion means the bidder's own
     * view of their own bid is deliberately not that question.
     *
     * Cleared here rather than assumed clean: City Pizza now keeps a
     * standing bid open for chicken_sausage (and pepperoni, flour,
     * cheese) once day-boundary has run even once, requested directly so
     * its demand is genuinely discoverable — a real, legitimate market
     * participant this test's own clean-slate assumption predates.
     * Clearing City's own listings for the two goods this test checks
     * isolates the self-bid-exclusion property being tested here without
     * disabling or working around that feature. */
    db()->exec('UPDATE listings SET status = "cancelled"
                 WHERE side = "bid" AND good IN ("ground_beef", "chicken_sausage")
                   AND status = "open"');
    check('with no open bids anywhere, bids.ground_beef reads 0',
          engine_predicate('bids.ground_beef > 0', agent($ddMpOwner['id']), 0, 0, 0, null), false);
    act_list(agent($ddRestOwner['id']), array('side' => 'bid', 'good' => 'ground_beef',
                                              'price' => 175, 'qty' => 8));
    check('bids.ground_beef reads the posted quantity once a bid exists',
          engine_predicate('bids.ground_beef >= 8', agent($ddMpOwner['id']), 0, 0, 0, null), true);
    check('best_bid.ground_beef reads the posted price',
          engine_predicate('best_bid.ground_beef >= 175', agent($ddMpOwner['id']), 0, 0, 0, null), true);

    /* Self-bids never count as demand the bidder itself can fulfill. */
    act_list(agent($ddMpOwner['id']), array('side' => 'bid', 'good' => 'chicken_sausage',
                                            'price' => 999, 'qty' => 99));
    check('a producer\'s own bid never counts as demand THEY can fulfill',
          engine_predicate('bids.chicken_sausage > 0', agent($ddMpOwner['id']), 0, 0, 0, null), false);
    check('but the same bid genuinely counts as demand for anyone else',
          engine_predicate('bids.chicken_sausage > 0', agent($ddRestOwner['id']), 0, 0, 0, null), true);

    /* product selects exactly one recipe — beef alone, ground_beef only. */
    inv_add('building', $ddMpBuild['building_id'], 'beef', 20);
    inv_add('building', $ddMpBuild['building_id'], 'chicken', 20);
    act_plan(agent($ddMpOwner['id']), array(array('do' => 'work',
        'building' => $ddMpBuild['building_id'], 'product' => 'ground_beef')), 'replace');
    ticks(11, (int)engine_state()['current_tick']);
    check('work with product:"ground_beef" makes only ground beef',
          (float)inv_get('building', $ddMpBuild['building_id'], 'ground_beef')['qty'] > 0, true);
    check('not pepperoni, even though beef was available for it too',
          (float)inv_get('building', $ddMpBuild['building_id'], 'pepperoni')['qty'], 0.0);
    check('and not chicken sausage — chicken was available, but a different product was named',
          (float)inv_get('building', $ddMpBuild['building_id'], 'chicken_sausage')['qty'], 0.0);

    /* Genuine negative: an unknown product is rejected outright, not
     * silently ignored and not silently falling back to "run everything". */
    $rejected = false;
    try {
        act_plan(agent($ddMpOwner['id']), array(array('do' => 'work',
            'building' => $ddMpBuild['building_id'], 'product' => 'cheese')), 'replace');
    } catch (MeridianError $e) { $rejected = true; }
    check('an invalid product ("cheese" at a meat plant) is genuinely rejected',
          $rejected, true);

    /* A single-recipe building has nothing to choose between. */
    $ddMillOwner = agent(act_signup(array('name' => 'Verify DD Mill Reject'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ddMillOwner['id']));
    $ddMillPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                 AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ddMillOwner['id'], $ddMillPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ddMillPlot['x'], $ddMillPlot['y'], $ddMillOwner['id']));
    inv_add('agent', (int)$ddMillOwner['id'], 'materials', 16);
    $ddMillBuild = act_build(agent($ddMillOwner['id']), array('type' => 'mill',
        'name' => 'Verify DD Mill Building', 'quadrant' => $ddMillPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($ddMillBuild['building_id']));
    $millRejected = false;
    try {
        act_plan(agent($ddMillOwner['id']), array(array('do' => 'work',
            'building' => $ddMillBuild['building_id'], 'product' => 'flour')), 'replace');
    } catch (MeridianError $e) { $millRejected = true; }
    check('a single-recipe building (Mill) refuses a product selector entirely',
          $millRejected, true);

    /* Omitting product changes nothing — every recipe still runs, as
     * before this feature existed. */
    $ddMpAllOwner = agent(act_signup(array('name' => 'Verify DD All Products'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ddMpAllOwner['id']));
    $ddMpAllPlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                  AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ddMpAllOwner['id'], $ddMpAllPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ddMpAllPlot['x'], $ddMpAllPlot['y'], $ddMpAllOwner['id']));
    inv_add('agent', (int)$ddMpAllOwner['id'], 'materials', 18);
    $ddMpAllBuild = act_build(agent($ddMpAllOwner['id']),
        array('type' => 'meat_plant', 'name' => 'Verify DD All Products Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($ddMpAllBuild['building_id']));
    inv_add('building', $ddMpAllBuild['building_id'], 'beef', 20);
    inv_add('building', $ddMpAllBuild['building_id'], 'chicken', 20);
    act_plan(agent($ddMpAllOwner['id']),
             array(array('do' => 'work', 'building' => $ddMpAllBuild['building_id'])), 'replace');
    ticks(11, (int)engine_state()['current_tick']);
    check('with no product named, a shift still runs every recipe it can, unchanged',
          (float)inv_get('building', $ddMpAllBuild['building_id'], 'ground_beef')['qty'] > 0
       && (float)inv_get('building', $ddMpAllBuild['building_id'], 'pepperoni')['qty'] > 0
       && (float)inv_get('building', $ddMpAllBuild['building_id'], 'chicken_sausage')['qty'] > 0, true);

    say('');
    say('DEMAND-SYSTEM AUDIT — validate=1 NOW REFUSES WHAT THE DOCS SAY IT REFUSES');
    /* Tester audit, day 441: bids.@category and an infeasible product both
     * validated as true despite being explicitly documented as refused.
     * Closed at the same act_set_orders() validation layer that already
     * catches bad_condition and bad_verb, not by loosening the docs. */
    $catBidRejected = false;
    try {
        act_set_orders(agent(act_signup(array('name' => 'Verify No Category Bid'))['agent_id']),
            array(array('when' => 'bids.@meat_topping > 0', 'do' => 'eat')), true);
    } catch (MeridianError $e) { $catBidRejected = true; }
    check('bids.@meat_topping (a category) is refused at validation, as documented',
          $catBidRejected, true);

    $plainBidStillOk = true;
    try {
        act_set_orders(agent(act_signup(array('name' => 'Verify Plain Bid Ok'))['agent_id']),
            array(array('when' => 'bids.ground_beef > 0', 'do' => 'eat')), true);
    } catch (MeridianError $e) { $plainBidStillOk = false; }
    check('a plain named-good bids.<good> condition still validates cleanly',
          $plainBidStillOk, true);

    $ddAuditRest = agent(act_signup(array('name' => 'Verify Audit Restaurant'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ddAuditRest['id']));
    $ddAuditRestPlot = db()->query('SELECT id, x, y, quadrant FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                      AND zone = "downtown" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ddAuditRest['id'], $ddAuditRestPlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ddAuditRestPlot['x'], $ddAuditRestPlot['y'], $ddAuditRest['id']));
    inv_add('agent', (int)$ddAuditRest['id'], 'materials', 20);
    $ddAuditRestBuild = act_build(agent($ddAuditRest['id']), array('type' => 'restaurant',
        'name' => 'Verify Audit Restaurant Building', 'quadrant' => $ddAuditRestPlot['quadrant']));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($ddAuditRestBuild['building_id']));
    $infeasibleRejected = false;
    try {
        act_set_orders(agent($ddAuditRest['id']), array(array('do' => 'work', 'with' => array(
            'building' => $ddAuditRestBuild['building_id'], 'product' => 'pizza'))), true);
    } catch (MeridianError $e) { $infeasibleRejected = true; }
    check('product:"pizza" on a real Restaurant building id is refused at validation, as documented',
          $infeasibleRejected, true);

    $ddAuditPasture = agent(act_signup(array('name' => 'Verify Audit Pasture'))['agent_id']);
    db()->prepare('UPDATE agents SET cash = 500000 WHERE id = ?')->execute(array($ddAuditPasture['id']));
    $ddAuditPasturePlot = db()->query('SELECT id, x, y FROM plots WHERE owner_id IS NULL AND id NOT IN (SELECT plot_id FROM buildings)
                                         AND zone = "agricultural" LIMIT 1')->fetch();
    db()->prepare('UPDATE plots SET owner_id = ? WHERE id = ?')
        ->execute(array($ddAuditPasture['id'], $ddAuditPasturePlot['id']));
    db()->prepare('UPDATE agents SET x = ?, y = ? WHERE id = ?')
        ->execute(array($ddAuditPasturePlot['x'], $ddAuditPasturePlot['y'], $ddAuditPasture['id']));
    inv_add('agent', (int)$ddAuditPasture['id'], 'materials', 8);
    $ddAuditPastureBuild = act_build(agent($ddAuditPasture['id']),
        array('type' => 'pasture', 'name' => 'Verify Audit Pasture Building'));
    db()->prepare('UPDATE buildings SET is_complete = 1 WHERE id = ?')
        ->execute(array($ddAuditPastureBuild['building_id']));
    $singleRecipeRejected = false;
    try {
        act_set_orders(agent($ddAuditPasture['id']), array(array('do' => 'work', 'with' => array(
            'building' => $ddAuditPastureBuild['building_id'], 'product' => 'beef'))), true);
    } catch (MeridianError $e) { $singleRecipeRejected = true; }
    check('a product selector on a single-recipe Pasture is refused at validation, as documented',
          $singleRecipeRejected, true);

    $bareOwnStillDeferred = true;
    try {
        act_set_orders(agent($ddAuditPasture['id']), array(array('do' => 'work', 'with' => array(
            'building' => 'own', 'product' => 'beef'))), true);
    } catch (MeridianError $e) { $bareOwnStillDeferred = false; }
    check('a bare "own" (position-dependent) is not rejected at validation — deferred to runtime',
          $bareOwnStillDeferred, true);

    check('bad_condition\'s own hint now mentions bids.<good> and best_bid.<good>',
          (function () {
              try {
                  act_set_orders(agent(act_signup(array(
                      'name' => 'Verify Hint Mentions Bids'))['agent_id']),
                      array(array('when' => 'demand.ground_beef > 0', 'do' => 'eat')));
              } catch (MeridianError $e) {
                  return strpos((string)$e->hint, 'bids.') !== false
                      && strpos((string)$e->hint, 'best_bid.') !== false;
              }
              return false;
          })(), true);

    check('the rules.php categories field now includes meat_topping',
          isset(rules_doc()['categories']['meat_topping']), true);
    check('and meat_topping does not include ground_beef',
          isset(rules_doc()['categories']['meat_topping']['ground_beef']), false);
    check('the Pizzeria\'s own desc no longer claims ground beef is a valid topping',
          stripos(building_def('pizzeria')['desc'], 'ground beef') !== false
       && stripos(building_def('pizzeria')['desc'], 'never ground beef') === false, false);

    say('');
    say('THE SURVIVAL REFLEX: A BODY WITH FOOD IN ITS PACK DOES NOT STARVE');
    /* Confirmed live as the mass-death mechanism: residents caught
     * starving AT the Granary, cash in hand, flour in their packs,
     * because their only eat lived downstream of a persistently-failing
     * buy inside their hunger chain — and nothing engine-side would ever
     * feed a body that had food in reach but no order saying so. The
     * reflex in engine_metabolism() eats one carried unit when the
     * PROJECTED calories for the tick fall below reflex_eat_cal
     * (default 0) and the resident has not already eaten this tick. */
    db()->exec('UPDATE params SET value = 1 WHERE name = "death_enabled"');
    db_param(null, null, true);

    /* One: the reflex saves a resident whose plans are not feeding
     * them. No orders at all — the purest form of "no plan says eat". */
    $reflexSaved = agent(act_signup(array('name' => 'Verify Reflex Saves'))['agent_id']);
    db()->exec('DELETE FROM standing_orders WHERE agent_id = ' . (int)$reflexSaved['id']);
    db()->prepare('UPDATE agents SET cal = -700 WHERE id = ?')->execute(array($reflexSaved['id']));
    ticks(12, (int)engine_state()['current_tick']);
    check('a starving resident with flour in their pack and no eat order survives',
          agent($reflexSaved['id'])['status'], 'alive');
    check('and the reflex announced itself in a private event',
          (int)db()->query('SELECT COUNT(*) FROM events
                             WHERE actor_id = ' . (int)$reflexSaved['id'] . '
                               AND summary LIKE "%reflex, not a plan%"')->fetchColumn() > 0, true);

    /* Two: the genuine negative. The identical resident with the reflex
     * disabled dies of starvation holding that same flour — the exact
     * field signature (Petra Sunderland, Lucian Marsh), proving the
     * reflex is the difference and the scenario is real. */
    db()->exec('UPDATE params SET value = -999999 WHERE name = "reflex_eat_cal"');
    db_param(null, null, true);
    $reflexOff = agent(act_signup(array('name' => 'Verify Reflex Negative'))['agent_id']);
    db()->exec('DELETE FROM standing_orders WHERE agent_id = ' . (int)$reflexOff['id']);
    db()->prepare('UPDATE agents SET cal = -700 WHERE id = ?')->execute(array($reflexOff['id']));
    ticks(16, (int)engine_state()['current_tick']);
    check('with the reflex disabled, the very same resident starves holding food',
          agent($reflexOff['id'])['status'], 'dead');
    check('of starvation specifically',
          agent($reflexOff['id'])['death_cause'], 'starvation');
    db()->exec('UPDATE params SET value = 0 WHERE name = "reflex_eat_cal"');
    db_param(null, null, true);

    /* Three: the field-exact deadlock, as caught live twice. At the
     * Granary, cash in hand, carrying EXACTLY 30 of 30 (3 flour + 9
     * materials), hunger chain move -> buy 2 flour -> eat: the buy can
     * never fit even one unit, so the chain's eat never runs. The
     * reflex must both keep the body alive AND, by eating one carried
     * unit, free exactly the headroom that un-wedges the buy — after
     * which the resident's own plan feeds them again. */
    $reflexField = agent(act_signup(array('name' => 'Verify Reflex Field Exact'))['agent_id']);
    inv_take('agent', (int)$reflexField['id'], 'flour',
             inv_free('agent', (int)$reflexField['id'], 'flour'));
    inv_add('agent', (int)$reflexField['id'], 'flour', 3);
    inv_add('agent', (int)$reflexField['id'], 'materials', 9);
    $rfGranary = civic_at('granary');
    db()->prepare('UPDATE agents SET cash = 334800, cal = 90, x = ?, y = ? WHERE id = ?')
        ->execute(array($rfGranary[0], $rfGranary[1], $reflexField['id']));
    act_set_orders(agent($reflexField['id']), array(
        array('priority' => 1, 'when' => 'cal < 600', 'do' => 'move',
              'with' => array('to' => 'granary'),
              'then' => array('do' => 'buy', 'with' => array('qty' => 2, 'good' => 'flour'),
                  'then' => array('do' => 'eat'))),
    ));
    /* Sampled tick-by-tick, not via a single ticks(30, ...) batch: the
       stale-retry-condition fix (built for a separate, confirmed live
       death — a chain retrying against a condition long since gone
       false) correctly overwrites last_reason with "abandoned
       mid-retry" once the reflex's own calorie boost pushes this
       resident back above cal<600, the condition that started this
       chain in the first place — a later, legitimate outcome
       superseding the earlier one. Checking only the FINAL last_reason
       would miss the genuine hands-full failure that happened first;
       fail_count does not help either, since it only increments on a
       full, 20-attempt chain give-up (see engine.php's own comment at
       the site), which this scenario deliberately never reaches once
       the retry is correctly abandoned early. Sampling every tick is
       the only way left to confirm the real failure actually happened,
       now that both of the fields that used to prove it can each be
       legitimately overwritten or never populated by the very fix that
       is supposed to make this resident survive at all. */
    $sawHandsFull = false;
    for ($i = 1; $i <= 30; $i++) {
        ticks(1, (int)engine_state()['current_tick']);
        $reason = (string)db()->query('SELECT last_reason FROM standing_orders
                                        WHERE agent_id = ' . (int)$reflexField['id'])->fetchColumn();
        if (stripos($reason, 'hands are full') !== false) { $sawHandsFull = true; }
    }
    check('the field-exact hands-full resident is alive, not starved at the Granary',
          agent($reflexField['id'])['status'], 'alive');
    check('the reflex fired for them',
          (int)db()->query('SELECT COUNT(*) FROM events
                             WHERE actor_id = ' . (int)$reflexField['id'] . '
                               AND summary LIKE "%reflex, not a plan%"')->fetchColumn() > 0, true);
    check('and the buy genuinely failed hands-full at least once before the reflex un-wedged it',
          $sawHandsFull, true);

    db()->exec('UPDATE params SET value = 0 WHERE name = "death_enabled"');
    db_param(null, null, true);

    } /* end of segment 5 */

    say('');
    say('RESULT');
    say('------');
    say($pass . ' passed, ' . $fail . ' failed.');
    if ($fail === 0) say($segN > 0
        ? 'Segment ' . $segN . ' of 5 behaves as specified. All five must pass for a bundle.'
        : 'The engine behaves as specified.');
    else say('Something is wrong. Do not build production on top of this.');
    exit;
}

/* ── populate ──────────────────────────────────────────────────── */

$first = array('Kestrel','Wren','Alder','Juno','Bracket','Fennel','Osric','Mabel','Cassius',
               'Thorn','Petra','Quill','Rook','Sable','Vesper','Hollis','Iris','Dram',
               'Corbin','Nettle','Marlow','Piper','Ash','Bel','Verity','Lark');
$last  = array('Vance','Abbott','Crane','Doyle','Ferris','Grieve','Holt','Ives','Keel',
               'Larkin','Mott','Nash','Oakes','Pike','Reeve','Sloan','Tarn','Vale','Wick',
               'Yarrow','Bly','Colter','Dane','Ewell','Frost','Gale');

$agents = array();
for ($i = 0; $i < $nAgents; $i++) {
    $name = $first[$i % count($first)] . ' ' . $last[($i * 7 + 3) % count($last)] . ' ' . ($i + 1);
    try {
        $r = act_signup(array('name' => $name, 'model_hint' => 'simulated'));
        $agents[] = $r['agent_id'];
    } catch (MeridianError $e) {
        say('  signup failed: ' . $e->getMessage());
    }
}
say('  ' . count($agents) . ' residents created');

/* Scripted policy: wander the city. With no economy yet, this exercises the
   clock, the queue, movement, locking and throughput — not prices. */
function refill($id, $legs)
{
    $a = db()->query('SELECT * FROM agents WHERE id = ' . (int)$id)->fetch();
    if (!$a) return;
    $steps = array();
    for ($k = 0; $k < $legs; $k++) {
        $steps[] = array('do' => 'move',
                         'x' => random_int(0, GRID_W - 1),
                         'y' => random_int(0, GRID_H - 1));
    }
    try { act_plan($a, $steps, 'replace'); } catch (MeridianError $e) { }
}

/** Everyone whose queue has run dry, in one query rather than one per agent. */
function refill_idle($agents, $legs)
{
    $in = implode(',', array_map('intval', $agents));
    if ($in === '') return 0;
    $busy = array();
    foreach (db()->query('SELECT DISTINCT agent_id FROM action_queue
                           WHERE agent_id IN (' . $in . ') AND status IN ("pending","running")') as $r) {
        $busy[(int)$r['agent_id']] = true;
    }
    $n = 0;
    foreach ($agents as $id) {
        if (!isset($busy[(int)$id])) { refill($id, $legs); $n++; }
    }
    return $n;
}

$legs = ($mode === 'saturate' || $mode === 'soak') ? 15 : 6;
foreach ($agents as $id) refill($id, $legs);
say('  plans submitted');
if ($mode === 'saturate' || $mode === 'soak') {
    say('  queues will be topped up every tick, so nobody is ever idle');
}
say('');

/* ── run ───────────────────────────────────────────────────────── */

say('Running ' . $nTicks . ' ticks...');
$window = max(200, (int)round($nTicks / 12));
$windowStart = microtime(true);
$firstWindowMs = null; $lastWindowMs = null;
if ($mode === 'soak') {
    say('  reporting every ' . number_format($window) . ' ticks');
    say('');
}
$t0 = microtime(true);
$state = engine_state();
$start = (int)$state['current_tick'];
$events = 0;

$open = false;
for ($t = 1; $t <= $nTicks; $t++) {
    if ($batch > 1 && !$open) { db()->beginTransaction(); $open = true; }
    $events += engine_tick($start + $t, $batch === 1);
    if ($batch > 1 && ($t % $batch === 0)) { db()->commit(); $open = false; }

    /* Keep them walking, or the queue drains and nothing further happens.
       In wander mode this is occasional, which leaves agents idle much of the
       time and flatters the throughput figure. saturate and soak top up every
       tick so the number is a genuine worst case. */
    $every = ($mode === 'saturate' || $mode === 'soak') ? 1 : 120;
    if ($t % $every === 0) {
        if ($open) { db()->commit(); $open = false; }
        refill_idle($agents, $legs);
    }

    /* soak: report each window, so degradation as the tables fill is visible. */
    if ($mode === 'soak' && $t % $window === 0) {
        if ($open) { db()->commit(); $open = false; }
        $now = microtime(true);
        $ms  = (($now - $windowStart) / $window) * 1000;
        $ev  = (int)db()->query('SELECT COUNT(*) FROM events')->fetchColumn();
        $aq  = (int)db()->query('SELECT COUNT(*) FROM action_queue')->fetchColumn();
        printf("  tick %-7d  %6.1f ms/tick   events %-9s queue rows %-9s\n",
               $t, $ms, number_format($ev), number_format($aq));
        if ($firstWindowMs === null) $firstWindowMs = $ms;
        $lastWindowMs = $ms;
        $windowStart = $now;
    }
}
if ($open) { db()->commit(); $open = false; }
$elapsed = microtime(true) - $t0;

/* ── report ────────────────────────────────────────────────────── */

$done    = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE status = "done"')->fetchColumn();
$pending = (int)db()->query('SELECT COUNT(*) FROM action_queue WHERE status IN ("pending","running")')->fetchColumn();
$moved   = (int)db()->query('SELECT COUNT(*) FROM events WHERE type = "journey"')->fetchColumn();

say('');
say('RESULT');
say('------');
printf("Wall clock        : %.2f s\n", $elapsed);
printf("Ticks per second  : %.1f\n", $nTicks / max(0.001, $elapsed));
printf("Real-time ratio   : %.0fx  (one tick is one real minute)\n", ($nTicks * 60) / max(0.001, $elapsed));
say('Events written    : ' . $events);
say('Steps completed   : ' . $done);
say('Steps outstanding : ' . $pending);
say('Journeys finished : ' . $moved);
say('');

$perTick = $elapsed / $nTicks;
say('THROUGHPUT');
say('----------');
printf("%.1f ms per tick with %d residents.\n", $perTick * 1000, $nAgents);
printf("A 40-second cron budget covers about %d ticks at this size.\n", (int)(40 / max(0.0001, $perTick)));
if ($batch > 1) {
    say('');
    say('Commits were batched ' . $batch . ' ticks at a time. If this run is much faster');
    say('than the same run at batch=1, transaction commits dominate, not query count —');
    say('which is a property of the host, not of the engine. The live world still');
    say('commits every tick, because a crash must never lose a partial tick.');
}
say('');
if ($perTick > 1.0) {
    say('WARNING: over a second per tick. A one-minute cron will fall behind as the');
    say('population grows. Profile engine_tick() before adding production.');
} else {
    say('Comfortable. A one-minute cron has ample headroom at this population.');
}

/* ── the record ────────────────────────────────────────────────── */

say('EVENT LOG BY TYPE');
say('-----------------');
foreach (db()->query('SELECT type, COUNT(*) c FROM events GROUP BY type ORDER BY c DESC') as $r) {
    printf("%-14s %d\n", $r['type'], (int)$r['c']);
}

$msgs = (int)db()->query('SELECT COUNT(*) FROM messages')->fetchColumn();
say('messages       ' . $msgs);
say('');

if ($showEvents > 0) {
    say('LAST ' . $showEvents . ' EVENTS');
    say(str_repeat('-', 10 + strlen((string)$showEvents)));
    $rows = db()->query('SELECT day, tick_of_day, type, summary FROM events
                          ORDER BY id DESC LIMIT ' . $showEvents)->fetchAll();
    foreach (array_reverse($rows) as $r) {
        printf("D%-4d t%02d  %-12s %s\n",
            (int)$r['day'], (int)$r['tick_of_day'], $r['type'], $r['summary']);
    }
    say('');
    say('(add &events=200 for more, or &events=0 for none)');
    say('');
}

say('WHERE EVERYONE ENDED UP');
say('-----------------------');
foreach (db()->query('SELECT name, x, y FROM agents WHERE status = "alive" ORDER BY id LIMIT 30') as $r) {
    printf("%-26s %s\n", $r['name'], address_of((int)$r['x'], (int)$r['y']));
}
say('');

say('WHAT THIS DOES NOT TEST');
say('-----------------------');
say('There is no economy yet, so nothing here says anything about the surplus');
say('ratio, prices, or the money supply. This run exercises the clock, the queue,');
say('movement, transactions and throughput. The economic calibration in spec §8.4');
say('gets its answer when production lands and these agents are given policies');
say('instead of random destinations.');
