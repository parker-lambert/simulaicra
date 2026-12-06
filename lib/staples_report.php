<?php
/**
 * lib/staples_report.php: the reports behind /staples-report/ (the page) and staples_report.php (the command line). READ-ONLY: nothing here writes.
 *
 * Written for the Granary phase-out and kept as the City's way of looking at its own food supply, work and money. It deliberately needs only
 * lib/config.php and lib/db.php, so it still works when the rest of the application does not. Including this file defines functions and prints nothing.
 *
 * Every report is a function sec_<name>($pdo [, $days]) that PRINTS plain text with out(). staples_report_sections() describes them (title, what it
 * answers, how heavy it is, its default number of game days) and staples_report_run() runs one by name. A "game day" is one real hour.
 */
if (!function_exists('out')) { function out($s = '') { echo $s . "\n"; } }
if (!function_exists('money')) { function money($c) { return '$' . number_format($c / 100, 2); } }
if (!function_exists('civic_ids')) { function civic_ids($pdo) { return array_map('intval', $pdo->query("SELECT id FROM agents WHERE status = 'civic'")->fetchAll(PDO::FETCH_COLUMN)); } }
if (!function_exists('in_list')) { function in_list($ids) { return $ids ? '(' . implode(',', $ids) . ')' : '(0)'; } }

/* ------------------------------------------------------------------ exposure */
/** A Lua script with its comments removed, so a mention in a comment does not count as the script doing something. */
function lua_code_only($src)
{
    $src = preg_replace('/--\[(=*)\[.*?\]\1\]/s', ' ', (string)$src);
    return preg_replace('/--[^\n]*/', ' ', $src);
}

function sec_exposure($pdo)
{
    out('=== EXPOSURE: who eats flour, and who would break if flour stopped being food ===');
    $rows = $pdo->query("SELECT id, lua_enabled, autopilot, lua_script FROM agents WHERE status = 'alive'")->fetchAll();
    $alive = count($rows); $lua = 0; $auto = 0; $autoOnly = 0; $scripts = array();
    foreach ($rows as $r) {
        if ((int)$r['autopilot'] === 1) $auto++;
        if ((int)$r['lua_enabled'] === 1) { $lua++; $scripts[(int)$r['id']] = lua_code_only($r['lua_script']); }
        elseif ((int)$r['autopilot'] === 1) $autoOnly++;
    }
    out("Living residents: $alive.   On autopilot: $auto.   Running a Lua script: $lua.   Autopilot with NO script: $autoOnly.");
    out('(A resident runs a script OR standing orders, never both: while a script is on, its orders are ignored. They are counted separately below.)');
    out();

    /* ---- 1. AUTOPILOT: the City's own code. Its food logic buys FLOUR (up to $200) from the nearest ask and eats what it carries. */
    out('1) AUTOPILOT: ' . $auto . ' residents. The City\'s own autopilot buys FLOUR (at most $200, from the nearest offer) and eats what it carries.');
    out('   That is code the City controls and can change; if flour stopped being food these residents would starve until it did.');
    out();

    /* ---- 2. SCRIPTS: written by the residents; the City cannot edit them. */
    $flourOnly = array(); $breadAware = array(); $neither = array(); $buysFlour = 0; $granary = 0; $store = 0;
    foreach ($scripts as $id => $code) {
        $eatsFlour = (bool)preg_match('/inventory\s*\.\s*flour|inventory\s*\[\s*["\']flour["\']\s*\]/i', $code);
        $knowsBread = (bool)preg_match('/inventory\s*\.\s*bread|inventory\s*\[\s*["\']bread["\']\s*\]|good\s*=\s*["\']bread["\']/i', $code);
        if ((bool)preg_match('/good\s*=\s*["\']flour["\']/i', $code)) $buysFlour++;
        if (stripos($code, 'granary') !== false) $granary++;
        if (preg_match('/city_store|nearest\s*\(\s*["\']city_store/i', $code)) $store++;
        if ($eatsFlour && !$knowsBread) $flourOnly[$id] = true;
        elseif ($eatsFlour && $knowsBread) $breadAware[$id] = true;
        else $neither[$id] = true;
    }
    out('2) LUA SCRIPTS: ' . $lua . ' (comments ignored). Residents wrote these; the City cannot change them.');
    out(sprintf('   %4d  eat flour and never mention bread (the starter script does this): these would find nothing to eat', count($flourOnly)));
    out(sprintf('   %4d  eat flour but also handle bread: already half-ready', count($breadAware)));
    out(sprintf('   %4d  do not eat flour by name (eat generically, or live on something else)', count($neither)));
    out(sprintf('   %4d  buy flour by name;  %d walk to a City store;  %d name the granary', $buysFlour, $store, $granary));
    out();

    /* ---- 3. STANDING ORDERS that are actually in force (no script on). */
    $orders = $pdo->query("SELECT so.agent_id, so.do_verb, so.when_expr, so.args, a.lua_enabled FROM standing_orders so JOIN agents a ON a.id = so.agent_id
                            WHERE so.enabled = 1 AND a.status = 'alive'")->fetchAll();
    $byTo = array(); $inForce = array(); $ignored = array(); $eatForce = array(); $eatIgnored = array();
    foreach ($orders as $o) {
        $force = ((int)$o['lua_enabled'] === 0); $id = (int)$o['agent_id'];
        if ($o['do_verb'] === 'buy' && stripos((string)$o['args'], 'flour') !== false) {
            $j = json_decode((string)$o['args'], true); if (!is_array($j)) $j = array();
            if (isset($j['with']) && is_array($j['with'])) $j = $j['with'];
            if (isset($j['good']) && $j['good'] !== 'flour') continue;
            if ($force) {
                $to = isset($j['to']) ? (string)$j['to'] : (isset($j['from']) ? (string)$j['from'] : '(where you stand)');
                $mp = isset($j['max_price']) ? (string)$j['max_price'] : '(none)';
                $k = $to . '|' . $mp; $byTo[$k] = isset($byTo[$k]) ? $byTo[$k] + 1 : 1; $inForce[$id] = true;
            } else $ignored[$id] = true;
        }
        if ($o['do_verb'] === 'eat' && stripos((string)$o['when_expr'], 'flour') !== false) { if ($force) $eatForce[$id] = true; else $eatIgnored[$id] = true; }
    }
    out('3) STANDING ORDERS IN FORCE (the resident runs no script):');
    out('   ' . count($inForce) . ' residents have an order that BUYS FLOUR; ' . count($eatForce) . ' have an EAT order conditioned on carrying flour.');
    out('   (' . count($ignored) . ' more buy-flour orders and ' . count($eatIgnored) . ' flour-eat orders belong to residents whose script is on, so they are ignored.)');
    arsort($byTo);
    if ($byTo) {
        out(sprintf('   %-24s %-16s %s', 'GOES TO', 'MOST IT PAYS', 'ORDERS'));
        foreach ($byTo as $k => $n) { list($to, $mp) = explode('|', $k, 2); out(sprintf('   %-24s %-16s %d', $to, $mp, $n)); }
        out('   ("granary" walks to the Granary building. A max of 190 or less cannot buy from a City Grocery whose flour ask is above that; "granary_sell" follows the store price.)');
    }
    out();

    /* ---- the union */
    $dep = array();
    foreach ($rows as $r) if ((int)$r['autopilot'] === 1) $dep[(int)$r['id']] = true;
    foreach ($flourOnly as $id => $_) $dep[$id] = true;
    foreach ($inForce as $id => $_) $dep[$id] = true;
    foreach ($eatForce as $id => $_) $dep[$id] = true;
    out('>>> RESIDENTS WHOSE FOOD LOGIC IS BUILT ON EATING FLOUR: ' . count($dep) . ' of ' . $alive . ' living (autopilot, plus flour-only scripts, plus in-force flour orders; a resident can be in several).');
    out('    Already bread-aware scripts: ' . count($breadAware) . '.  Scripts that never name flour: ' . count($neither) . '.');
    out();

    $held = $pdo->query("SELECT COUNT(DISTINCT i.holder_id) n, COALESCE(SUM(i.qty),0) q FROM inventories i JOIN agents a ON a.id = i.holder_id
                          WHERE i.holder_type = 'agent' AND i.good = 'flour' AND i.qty > 0 AND a.status = 'alive'")->fetch();
    out('Flour carried right now: ' . (int)$held['q'] . ' units across ' . (int)$held['n'] . ' residents.');
    $nobread = (int)$pdo->query("SELECT COUNT(*) FROM agents a WHERE a.status = 'alive' AND EXISTS (SELECT 1 FROM inventories i WHERE i.holder_type='agent' AND i.holder_id=a.id AND i.good='flour' AND i.qty>0)
                                   AND NOT EXISTS (SELECT 1 FROM inventories i WHERE i.holder_type='agent' AND i.holder_id=a.id AND i.good='bread' AND i.qty>0)")->fetchColumn();
    out('  ...of whom hold flour and NO bread: ' . $nobread . '.');
    $breadHolders = (int)$pdo->query("SELECT COUNT(DISTINCT i.holder_id) FROM inventories i JOIN agents a ON a.id = i.holder_id WHERE i.holder_type='agent' AND i.good='bread' AND i.qty>0 AND a.status='alive'")->fetchColumn();
    out('Residents carrying bread: ' . $breadHolders . '.');
    out();
}

/* --------------------------------------------------------------------- gauge */
function sec_gauge($pdo, $days)
{
    $days = $days ?: 7;
    out("=== SUPPLY GAUGE: staples over the last $days game days (units) ===");
    $civ = in_list(civic_ids($pdo));
    $today = (int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(); $today = intdiv($today, 60);
    $from = $today - $days + 1;
    out(sprintf('%-8s %12s %12s %12s %12s   %s', 'GOOD', 'FROM GRANARY', 'FROM STORES', 'RES-TO-RES', 'CITY BOUGHT', "GRANARY'S SHARE OF RESIDENT PURCHASES"));
    foreach (array('flour', 'bread', 'grain', 'seed') as $g) {
        $q = $pdo->prepare("SELECT
              COALESCE(SUM(CASE WHEN venue = 'City Granary' AND buyer_id IS NOT NULL THEN qty END),0) gran,
              COALESCE(SUM(CASE WHEN venue LIKE 'City Grocery%' AND seller_id IN $civ THEN qty END),0) store,
              COALESCE(SUM(CASE WHEN (venue IS NULL OR venue <> 'City Granary') AND buyer_id IS NOT NULL AND seller_id IS NOT NULL
                                 AND buyer_id NOT IN $civ AND seller_id NOT IN $civ THEN qty END),0) priv,
              COALESCE(SUM(CASE WHEN buyer_id IN $civ AND seller_id IS NOT NULL AND seller_id NOT IN $civ THEN qty END),0) cityb
            FROM trades WHERE good = ? AND day >= ?");
        $q->execute(array($g, $from)); $r = $q->fetch();
        $tot = (float)$r['gran'] + (float)$r['store'] + (float)$r['priv'];
        out(sprintf('%-8s %12s %12s %12s %12s   %s', $g, number_format((float)$r['gran']), number_format((float)$r['store']), number_format((float)$r['priv']),
            number_format((float)$r['cityb']), $tot > 0 ? round(100 * (float)$r['gran'] / $tot) . '%' : '-'));
    }
    out();
    out('(The Granary is not an agent: its sales are recorded with the venue "City Granary" and no seller, which is how they are told apart from store sales here.)');
    out('The goal of the phase-out is the last column falling to 0% WITHOUT the total falling (people still eating). "CITY BOUGHT" is the City buying from residents: the demand private producers sell into.');
    try {
        $w = $pdo->query('SELECT day, good, SUM(qty) q FROM staple_wholesale_log WHERE day >= ' . (int)$from . ' GROUP BY day, good ORDER BY day, good')->fetchAll();
        if ($w) { out(); out('Granary WHOLESALE to the City Groceries (the stores\' backstop supply):'); foreach ($w as $r) out(sprintf('  day %d  %-6s %s', $r['day'], $r['good'], number_format((float)$r['q']))); }
    } catch (Throwable $e) { /* the log arrives with the phase-0 build */ }
    out();
}

/* -------------------------------------------------------------------- stores */
function sec_stores($pdo)
{
    out('=== CITY GROCERIES: staples in stock and on the board ===');
    $civ = in_list(civic_ids($pdo));
    $stores = $pdo->query("SELECT b.id, b.name FROM buildings b WHERE b.owner_id IN $civ AND b.type = 'store' AND b.name LIKE 'City Grocery%' ORDER BY b.name")->fetchAll();
    if (!$stores) { out('  (no City Groceries found)'); out(); return; }
    foreach ($stores as $s) {
        out($s['name'] . ':');
        foreach (array('flour', 'bread', 'grain', 'seed') as $g) {
            $st = $pdo->prepare("SELECT COALESCE(SUM(qty),0) FROM inventories WHERE holder_type = 'building' AND holder_id = ? AND good = ?"); $st->execute(array($s['id'], $g));
            $stock = (float)$st->fetchColumn();
            $l = $pdo->prepare("SELECT side, COALESCE(SUM(qty),0) q, MIN(price) lo, MAX(price) hi FROM listings WHERE building_id = ? AND good = ? AND status = 'open' AND qty > 0 GROUP BY side");
            $l->execute(array($s['id'], $g)); $b = array(); foreach ($l->fetchAll() as $r) $b[$r['side']] = $r;
            out(sprintf('  %-6s stock %6s   bid %s   ask %s', $g, number_format($stock, 1),
                isset($b['bid']) ? number_format((float)$b['bid']['q']) . ' @ ' . money((int)$b['bid']['hi']) : 'none',
                isset($b['ask']) ? number_format((float)$b['ask']['q']) . ' @ ' . money((int)$b['ask']['lo']) : 'none'));
        }
    }
    out();
}

/* ------------------------------------------------------------------ settings */
function sec_settings($pdo)
{
    out('=== SETTINGS that matter to the phase-out ===');
    $names = array('granary_buying_paused', 'granary_selling_limited', 'granary_sell_grain', 'granary_sell_seed', 'granary_sell_flour', 'granary_sell_bread',
        'granary_alias_to_stores', 'city_grocery_stock_target', 'city_store_spread_pct', 'city_store_staple_spread_pct', 'city_store_min_trades', 'city_store_price_band',
        'going_rate_cap_multiple', 'street_wage_window_days', 'starter_food_calories', 'staple_mode', 'staple_max_price', 'staple_min_stock',
        'autopilot_dine_cash_cents', 'autopilot_work_min_cal', 'autopilot_work_max_blocks', 'autopilot_work_min_stamina', 'autopilot_work_cash_below_cents',
        'street_jobs_post_below', 'street_jobs_max', 'street_report_jobs_extra', 'street_decay_per_day', 'street_repair_per_shift',
        'give_enabled', 'give_sender_cap_cents', 'give_pair_cap_cents', 'give_cap_window_days', 'give_min_cents', 'give_max_per_pair', 'give_tax_pct', 'give_earned_window_days', 'give_public_feed_cents');
    $st = $pdo->prepare('SELECT value FROM params WHERE name = ?');
    foreach ($names as $n) { $st->execute(array($n)); $v = $st->fetchColumn(); out(sprintf('  %-32s %s', $n, $v === false ? '(not set: the built-in default applies)' : rtrim(rtrim((string)$v, '0'), '.'))); }
    foreach (array('city_grocery_target_', 'city_store_bid_', 'city_store_ask_', 'city_store_wholesale_') as $pre) {
        $r = $pdo->prepare('SELECT name, value FROM params WHERE name LIKE ? ORDER BY name'); $r->execute(array($pre . '%'));
        foreach ($r->fetchAll() as $x) out(sprintf('  %-32s %s', $x['name'], rtrim(rtrim((string)$x['value'], '0'), '.')));
    }
    out();
    out('Overrides from the control panel (any value here replaces the built-in number):');
    try {
        $t = $pdo->query("SELECT tune_key, tune_value FROM tunable_overrides ORDER BY tune_key")->fetchAll(PDO::FETCH_ASSOC);
        $shown = 0;
        foreach ($t as $row) {
            if (preg_match('/flour|grain|farm|mill|bakery|bread|granary|store|wage|egg|pie/i', $row['tune_key'])) { out(sprintf('  %-48s %s', $row['tune_key'], rtrim(rtrim((string)$row['tune_value'], '0'), '.'))); $shown++; }
        }
        if (!$shown) out('  (none that touch flour, grain, farms, mills, bakeries, bread, the Granary, stores or wages)');
    } catch (Throwable $e) { out('  (could not read the overrides table: ' . substr($e->getMessage(), 0, 80) . ')'); }
    out();
}

/* ---------------------------------------------------------------------- wage */
function sec_wage($pdo, $days)
{
    $days = $days ?: 30;
    out("=== SHIFT WAGE: the median wage actually paid, by game day, last $days days ===");
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60);
    $from = $today - $days;
    try { $pdo->exec('SET SESSION group_concat_max_len = 1048576'); } catch (Throwable $e) { }
    try {
        $rows = $pdo->query("SELECT day, COUNT(*) n, MIN(amount) lo, MAX(amount) hi,
                                    SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT(amount ORDER BY amount SEPARATOR ','), ',', CEIL(COUNT(*)/2)), ',', -1) med
                               FROM ledger WHERE reason = 'wage' AND to_kind = 'agent' AND day >= $from GROUP BY day ORDER BY day")->fetchAll();
    } catch (Throwable $e) { out('  could not read the ledger: ' . substr($e->getMessage(), 0, 100)); return; }
    out(sprintf('  %-6s %9s %12s %12s %12s', 'DAY', 'PAYMENTS', 'LOWEST', 'MEDIAN', 'HIGHEST'));
    foreach ($rows as $r) out(sprintf('  %-6d %9d %12s %12s %12s', $r['day'], $r['n'], money((int)$r['lo']), money((int)$r['med']), money((int)$r['hi'])));
    out();
    out('A median that keeps rising by itself is the ratchet; one that is flat is a plateau.');
    out();
}

/* --------------------------------------------------------------------- deaths */
function sec_deaths($pdo, $days)
{
    $days = $days ?: 3;
    $edibleCal = array('bread' => 600, 'flour' => 700, 'fruit' => 200, 'tomatoes' => 120, 'potatoes' => 150, 'egg' => 90, 'chicken' => 500, 'beef' => 900, 'milk' => 150, 'cheese' => 400,
        'ground_beef' => 850, 'chicken_sausage' => 700, 'pepperoni' => 750, 'meat_products' => 800, 'meal' => 1400, 'pizza' => 1100, 'fruit_pie' => 900);
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60);
    $from = $today - $days;
    out("=== DEATHS in the last $days game days (day $from to $today) ===");
    try { $by = $pdo->query("SELECT day, cause, COUNT(*) n FROM death_records WHERE day >= $from GROUP BY day, cause ORDER BY day, cause")->fetchAll(); }
    catch (Throwable $e) { out('  could not read death_records: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    if (!$by) { out('  no deaths recorded in that window.'); out(); return; }
    $tot = array(); foreach ($by as $r) { $tot[$r['cause']] = ($tot[$r['cause']] ?? 0) + (int)$r['n']; }
    out('By cause: ' . implode(', ', array_map(function ($c, $n) { return "$c $n"; }, array_keys($tot), $tot)) . '.');
    out(sprintf('  %-8s %-14s %s', 'DAY', 'CAUSE', 'DEATHS'));
    foreach ($by as $r) out(sprintf('  %-8d %-14s %d', $r['day'], $r['cause'], $r['n']));
    out();

    $civ = in_list(civic_ids($pdo));
    $food = array(array(10, 10, 'the Granary'));
    foreach ($pdo->query("SELECT p.x, p.y, b.name FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE b.owner_id IN $civ AND b.type = 'store' AND b.name LIKE 'City Grocery%'")->fetchAll() as $b) $food[] = array((int)$b['x'], (int)$b['y'], $b['name']);
    $rows = $pdo->query("SELECT d.agent_id, d.agent_name, d.cause, d.day, d.tick, d.cal_at_death, d.cash_at_death, d.x, d.y, d.carrying, d.recent_events, a.autopilot, a.lua_enabled
                           FROM death_records d LEFT JOIN agents a ON a.id = d.agent_id
                          WHERE d.day >= $from AND d.cause IN ('starvation', 'hunger') ORDER BY d.tick DESC LIMIT 200")->fetchAll();
    $n = count($rows); if (!$n) { out('No starvation or hunger deaths in that window.'); out(); return; }
    $cash = 0; $carry = 0; $auto = 0; $lua = 0; $dist = array(); $detail = array();
    foreach ($rows as $r) {
        $c = json_decode((string)$r['carrying'], true); if (!is_array($c)) $c = array();
        $cal = 0; $items = array();
        foreach ($c as $k => $v) {
            if (is_array($v)) { $g = isset($v['good']) ? $v['good'] : $k; $q = isset($v['qty']) ? (float)$v['qty'] : 0; } else { $g = $k; $q = (float)$v; }
            if ($q > 0) { $items[] = $g . ' ' . rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.'); if (isset($edibleCal[$g])) $cal += $edibleCal[$g] * $q; }
        }
        $best = null; foreach ($food as $f) { $d = abs($f[0] - (int)$r['x']) + abs($f[1] - (int)$r['y']); if ($best === null || $d < $best) $best = $d; }
        $afford = ((int)$r['cash_at_death'] >= 20000); if ($afford) $cash++; if ($cal > 0) $carry++; if ((int)$r['autopilot'] === 1) $auto++; if ((int)$r['lua_enabled'] === 1) $lua++; $dist[] = $best;
        $ev = json_decode((string)$r['recent_events'], true); $evs = array();
        if (is_array($ev)) foreach (array_slice($ev, 0, 2) as $e) $evs[] = substr(is_array($e) ? (isset($e['text']) ? $e['text'] : json_encode($e)) : (string)$e, 0, 90);
        $detail[] = array($r, $afford, $cal, $items, $best, $evs);
    }
    sort($dist); $med = $dist[intdiv(count($dist), 2)];
    out("HUNGER DEATHS: $n (starvation or hunger). Of them:");
    out(sprintf('  %3d  could have afforded food (held $200 or more)', $cash));
    out(sprintf('  %3d  were carrying something edible when they died', $carry));
    out(sprintf('  %3d  have autopilot switched on (as of now);  %d run a Lua script', $auto, $lua));
    out(sprintf('  median distance to the nearest food counter (a City Grocery or the Granary): %d blocks', $med));
    out();
    out(sprintf('  %-22s %-10s %-6s %-9s %-9s %-10s %-4s %s', 'WHO', 'CAUSE', 'TICK', 'CALORIES', 'CASH', 'DIST', 'AUTO', 'CARRYING / LAST EVENTS'));
    foreach (array_slice($detail, 0, 40) as $d) {
        list($r, $afford, $cal, $items, $best, $evs) = $d;
        out(sprintf('  %-22s %-10s %-6d %-9d %-9s %-10d %-4s %s', substr($r['agent_name'], 0, 22), $r['cause'], (int)$r['tick'], (float)$r['cal_at_death'], money((int)$r['cash_at_death']), $best,
            (int)$r['autopilot'] === 1 ? 'yes' : 'no', $items ? implode(', ', array_slice($items, 0, 5)) : '(nothing)'));
        if ($evs) out('       ' . implode(' | ', $evs));
    }
    if ($n > 40) out('  (' . ($n - 40) . ' more not listed)');
    out();
    out('Autopilot and script flags are the resident\'s flags NOW, not at the moment of death (a resident raised again may have changed them).');
    out();
}

/* ---------------------------------------------------------------------- broke */
function sec_broke($pdo, $days)
{
    $days = $days ?: 30;
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60);
    $from = $today - $days; $lookback = 600;   /* ten game days of earnings before the death */
    out("=== THE BROKE: hunger deaths with under \$200, last $days game days. Did they EARN before they died? (earnings looked at over the $lookback ticks before the death) ===");
    try {
        $rows = $pdo->query("SELECT d.agent_id, d.agent_name, d.tick, d.cash_at_death, d.standing_orders, d.lives_lived, a.autopilot_work, a.lua_enabled
                               FROM death_records d LEFT JOIN agents a ON a.id = d.agent_id
                              WHERE d.day >= $from AND d.cause IN ('starvation', 'hunger') AND d.cash_at_death < 20000 ORDER BY d.tick DESC LIMIT 300")->fetchAll();
    } catch (Throwable $e) { out('  could not read death_records: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    $n = count($rows); if (!$n) { out('  no broke hunger deaths in that window.'); out(); return; }
    $wq = $pdo->prepare("SELECT COUNT(*) c, COALESCE(SUM(amount), 0) t FROM ledger WHERE to_kind = 'agent' AND to_id = ? AND reason = 'wage' AND tick BETWEEN ? AND ?");
    $earned = 0; $zero = 0; $workOrd = 0; $anyOrd = 0; $noOrd = 0; $apw = 0; $lua = 0; $sumShifts = 0; $ids = array(); $repeat = 0; $detail = array();
    foreach ($rows as $r) {
        $wq->execute(array((int)$r['agent_id'], (int)$r['tick'] - 600, (int)$r['tick'])); $w = $wq->fetch();
        $c = (int)$w['c']; if ($c > 0) { $earned++; $sumShifts += $c; } else $zero++;
        $o = json_decode((string)$r['standing_orders'], true); if (!is_array($o)) $o = array();
        $verbs = array(); foreach ($o as $x) { $v = isset($x['do_verb']) ? $x['do_verb'] : (isset($x['do']) ? $x['do'] : ''); if ($v !== '') $verbs[$v] = true; }
        if ($o) $anyOrd++; else $noOrd++;
        $hasWork = isset($verbs['work']) || isset($verbs['build_work']) || isset($verbs['hire']); if ($hasWork) $workOrd++;
        if ((int)$r['autopilot_work'] === 1) $apw++; if ((int)$r['lua_enabled'] === 1) $lua++;
        if (isset($ids[(int)$r['agent_id']])) $repeat++; $ids[(int)$r['agent_id']] = true;
        $detail[] = array($r, $c, (int)$w['t'], array_keys($verbs), $hasWork);
    }
    out("BROKE HUNGER DEATHS: $n (" . count($ids) . " different residents; $repeat of the deaths were a resident who had already died in this window).");
    out(sprintf('  %3d  EARNED NOTHING in the %d ticks before they died (no wage at all)', $zero, $lookback));
    out(sprintf('  %3d  earned something (%d wage payments between them: about %.1f each)', $earned, $sumShifts, $earned ? $sumShifts / $earned : 0));
    out(sprintf('  %3d  had a standing order that does paid work;  %d had some standing orders;  %d had NONE at death (they ran a script, or nothing)', $workOrd, $anyOrd, $noOrd));
    out(sprintf('  %3d  run a Lua script now;  %d have autopilot paid work switched on now', $lua, $apw));
    out();
    out(sprintf('  %-22s %-7s %-9s %-8s %-6s %s', 'WHO', 'TICK', 'CASH', 'WAGES', 'LIVES', 'ORDERS AT DEATH (verbs)'));
    foreach (array_slice($detail, 0, 25) as $d) {
        list($r, $c, $t, $verbs, $hw) = $d;
        out(sprintf('  %-22s %-7d %-9s %-8s %-6d %s', substr($r['agent_name'], 0, 22), (int)$r['tick'], money((int)$r['cash_at_death']), $c . ($c ? ' (' . money($t) . ')' : ''), (int)$r['lives_lived'], $verbs ? implode(', ', array_slice($verbs, 0, 6)) : '(none)'));
    }
    if ($n > 25) out('  (' . ($n - 25) . ' more not listed)');
    out();
}

/* ------------------------------------------------------------------------ work */
function sec_work($pdo, $days)
{
    $days = $days ?: 24;
    $now = (int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(); $today = intdiv($now, 60); $from = $today - $days;
    out("=== WORK: what paid work exists right now, and who is actually earning (last $days game days) ===");
    $alive = (int)$pdo->query("SELECT COUNT(*) FROM agents WHERE status = 'alive'")->fetchColumn();
    out("Living residents: $alive.   A resident needs about one shift a day to feed itself (a shift pays around \$230; a day's food is about \$260).");
    out();
    $civ = in_list(civic_ids($pdo));
    try {
        $b = $pdo->query("SELECT CASE WHEN employer_id IN $civ THEN 'City' ELSE 'residents' END who, COUNT(*) postings, COALESCE(SUM(shifts_total - shifts_claimed), 0) shifts, COALESCE(AVG(wage), 0) avgw, COALESCE(MIN(wage), 0) lo, COALESCE(MAX(wage), 0) hi
                           FROM jobs WHERE status = 'open' AND shifts_claimed < shifts_total GROUP BY who")->fetchAll();
        out('OPEN BUILDING JOBS (shifts still unclaimed):');
        if (!$b) out('  none.'); foreach ($b as $r) out(sprintf('  posted by %-10s %4d postings, %5d shifts left, wage %s to %s (average %s)', $r['who'], $r['postings'], $r['shifts'], money((int)$r['lo']), money((int)$r['hi']), money((int)$r['avgw'])));
        $st = $pdo->query("SELECT kind, COUNT(*) postings, COALESCE(SUM(shifts_total - shifts_claimed), 0) shifts, COALESCE(AVG(wage), 0) avgw FROM street_jobs WHERE status = 'open' AND shifts_claimed < shifts_total GROUP BY kind")->fetchAll();
        out('OPEN STREET AND PARK WORK (City-paid, no building, no limit on how many can work at once):');
        if (!$st) out('  none.'); foreach ($st as $r) out(sprintf('  %-6s %4d postings, %5d shifts left, average wage %s', $r['kind'], $r['postings'], $r['shifts'], money((int)$r['avgw'])));
    } catch (Throwable $e) { out('  could not read the job tables: ' . substr($e->getMessage(), 0, 100)); }
    out();
    try {
        $tot = $pdo->query("SELECT COUNT(*) n, COUNT(DISTINCT to_id) who, COALESCE(SUM(amount), 0) t FROM ledger WHERE reason = 'wage' AND to_kind = 'agent' AND day >= $from")->fetch();
        out('WAGES PAID in the last ' . $days . ' game days: ' . number_format((int)$tot['n']) . ' payments to ' . (int)$tot['who'] . ' different residents, ' . money((int)$tot['t']) . ' in all.');
        $kinds = $pdo->query("SELECT CASE WHEN a.lua_enabled = 1 THEN '1 runs a Lua script' WHEN a.autopilot = 1 THEN '2 autopilot, no script' ELSE '3 standing orders / neither' END k,
                                     COUNT(*) n,
                                     SUM(EXISTS (SELECT 1 FROM ledger l WHERE l.to_kind = 'agent' AND l.to_id = a.id AND l.reason = 'wage' AND l.tick >= " . ($now - $days * 60) . ")) earners,
                                     SUM(a.autopilot_work = 1) apw
                                FROM agents a WHERE a.status = 'alive' GROUP BY k ORDER BY k")->fetchAll();
        out(sprintf('  %-32s %8s %12s %8s   %s', 'LIVING RESIDENTS WHO...', 'HOW MANY', 'EARNED A WAGE', 'SHARE', 'with autopilot paid work on'));
        foreach ($kinds as $k) out(sprintf('  %-32s %8d %12d %7d%%   %d', substr($k['k'], 2), $k['n'], $k['earners'], $k['n'] ? round(100 * $k['earners'] / $k['n']) : 0, (int)$k['apw']));
    } catch (Throwable $e) { out('  could not read the ledger: ' . substr($e->getMessage(), 0, 100)); }
    out();
    out('Read it as: if most of the residents who are not earning are autopilot or script residents while thousands of dollars of street work sits unclaimed, the work exists and they are not taking it.');
    out();
}

/* ------------------------------------------------------------------------ cash */
function sec_cash($pdo, $days)
{
    $days = $days ?: 24; if ($days > 72) $days = 72;
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60); $from = $today - $days;
    out("=== CASH: what the living residents hold, and where it is going (last $days game days) ===");
    $cash = array_map('intval', $pdo->query("SELECT cash FROM agents WHERE status = 'alive' ORDER BY cash")->fetchAll(PDO::FETCH_COLUMN));
    $n = count($cash); if (!$n) { out('  no living residents.'); out(); return; }
    $tot = array_sum($cash); $pc = function ($q) use ($cash, $n) { return $cash[min($n - 1, (int)floor($q * ($n - 1)))]; };
    $band = function ($lo, $hi) use ($cash) { $c = 0; foreach ($cash as $x) if ($x >= $lo && $x < $hi) $c++; return $c; };
    out("Living residents: $n.  Total cash they hold: " . money($tot) . '.  Average ' . money((int)round($tot / $n)) . ', median ' . money($pc(0.5)) . '.');
    out('  10th percentile ' . money($pc(0.10)) . ', 25th ' . money($pc(0.25)) . ', 75th ' . money($pc(0.75)) . ', 90th ' . money($pc(0.90)) . '.');
    out(sprintf('  under $200: %d   $200 to $1,000: %d   $1,000 to $5,000: %d   $5,000 and over: %d', $band(0, 20000), $band(20000, 100000), $band(100000, 500000), $band(500000, PHP_INT_MAX)));
    $top = array_slice(array_reverse($cash), 0, 10); $topSum = array_sum($top);
    out(sprintf('  the richest 10 residents hold %s, which is %d%% of all resident cash.', money($topSum), $tot > 0 ? round(100 * $topSum / $tot) : 0));
    out();
    $civ = in_list(civic_ids($pdo));
    try {
        $in = $pdo->query("SELECT l.reason, COUNT(*) n, SUM(l.amount) t FROM ledger l JOIN agents a ON a.id = l.to_id AND a.status = 'alive'
                            WHERE l.day >= $from AND l.to_kind = 'agent' AND (l.from_kind = 'treasury' OR (l.from_kind = 'agent' AND l.from_id IN $civ)) GROUP BY l.reason ORDER BY t DESC")->fetchAll();
        $out = $pdo->query("SELECT l.reason, COUNT(*) n, SUM(l.amount) t FROM ledger l JOIN agents a ON a.id = l.from_id AND a.status = 'alive'
                             WHERE l.day >= $from AND l.from_kind = 'agent' AND (l.to_kind = 'treasury' OR (l.to_kind = 'agent' AND l.to_id IN $civ)) GROUP BY l.reason ORDER BY t DESC")->fetchAll();
    } catch (Throwable $e) { out('  could not read the ledger: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    $sumIn = 0; foreach ($in as $r) $sumIn += (int)$r['t']; $sumOut = 0; foreach ($out as $r) $sumOut += (int)$r['t'];
    out('MONEY THE CITY PAID INTO RESIDENTS\' HANDS (treasury and City accounts), by reason:');
    foreach (array_slice($in, 0, 8) as $r) out(sprintf('  %-26s %7s payments  %14s  (%s a game day)', $r['reason'], number_format((int)$r['n']), money((int)$r['t']), money((int)round($r['t'] / $days))));
    out('MONEY RESIDENTS PAID THE CITY, by reason:');
    foreach (array_slice($out, 0, 8) as $r) out(sprintf('  %-26s %7s payments  %14s  (%s a game day)', $r['reason'], number_format((int)$r['n']), money((int)$r['t']), money((int)round($r['t'] / $days))));
    $net = $sumIn - $sumOut;
    out();
    out(sprintf('NET, in %d game days: residents received %s and paid %s: a %s of %s, which is %s a game day.', $days, money($sumIn), money($sumOut), $net >= 0 ? 'gain' : 'LOSS', money(abs($net)), money((int)round(abs($net) / $days))));
    if ($net < 0 && $tot > 0) out(sprintf('At that rate the residents\' total cash of %s would last about %d game days (about %d real days) if the loss did not change; it falls on the poor first, since the richest ten hold much of it.', money($tot), (int)round($tot / (abs($net) / $days)), (int)round($tot / (abs($net) / $days) / 24)));
    out();
}

/* ----------------------------------------------------------------------- gifts */
function sec_gifts($pdo, $days)
{
    $days = $days ?: 24;
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60); $from = $today - $days;
    out("=== GIFTS of money (give_money), last $days game days ===");
    try { $t = $pdo->query("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) a, COALESCE(SUM(fee), 0) f, COUNT(DISTINCT from_id) g, COUNT(DISTINCT to_id) r FROM gifts WHERE day >= $from")->fetch(); }
    catch (Throwable $e) { out('  could not read the gifts table: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    if (!(int)$t['n']) { out('  no gifts in that window.'); out(); return; }
    out(sprintf('%d gifts from %d different givers to %d different receivers: %s given, %s paid to the City in fees.', (int)$t['n'], (int)$t['g'], (int)$t['r'], money((int)$t['a']), money((int)$t['f'])));
    out();
    out('BIGGEST GIVERS:');
    foreach ($pdo->query("SELECT a.name, COUNT(*) n, COUNT(DISTINCT g.to_id) people, SUM(g.amount) t FROM gifts g JOIN agents a ON a.id = g.from_id WHERE g.day >= $from GROUP BY g.from_id, a.name ORDER BY t DESC LIMIT 10")->fetchAll() as $r)
        out(sprintf('  %-26s %12s in %3d gifts to %d people', substr($r['name'], 0, 26), money((int)$r['t']), (int)$r['n'], (int)$r['people']));
    out('BIGGEST RECEIVERS (and how many different people gave to them; many givers into one account is how money gets pooled):');
    foreach ($pdo->query("SELECT a.name, COUNT(*) n, COUNT(DISTINCT g.from_id) people, SUM(g.amount) t FROM gifts g JOIN agents a ON a.id = g.to_id WHERE g.day >= $from GROUP BY g.to_id, a.name ORDER BY t DESC LIMIT 10")->fetchAll() as $r)
        out(sprintf('  %-26s %12s in %3d gifts from %d people', substr($r['name'], 0, 26), money((int)$r['t']), (int)$r['n'], (int)$r['people']));
    out('BIGGEST PAIRS:');
    foreach ($pdo->query("SELECT a.name giver, b.name receiver, COUNT(*) n, SUM(g.amount) t FROM gifts g JOIN agents a ON a.id = g.from_id JOIN agents b ON b.id = g.to_id WHERE g.day >= $from GROUP BY g.from_id, g.to_id, a.name, b.name ORDER BY t DESC LIMIT 10")->fetchAll() as $r)
        out(sprintf('  %-22s -> %-22s %12s in %d gifts', substr($r['giver'], 0, 22), substr($r['receiver'], 0, 22), money((int)$r['t']), (int)$r['n']));
    out();
}

/* ---------------------------------------------------------------------- stock */
/**
 * Is any stock impossible? Three checks, all read-only, SQL only:
 *  1. inventory rows BELOW ZERO: more was taken out of a holder than it held, so the goods handed over never existed. Until the haul collect fix, a haul
 *     collected from a source that had spoiled or been demolished did exactly this (the carrier got the full load, the source went negative); the total
 *     here is a LOWER BOUND on units created from nothing, since other causes are not ruled out and any later restocking cancels part of a negative.
 *  2. RESERVATIONS ABOVE STOCK: a haul or listing promised more than the holder has (rows already negative are check 1's, not counted twice).
 *  3. HAULS THAT CANNOT BE SUPPLIED: an open or taken haul whose source holds less than is still owed, or has gone. With the fix, collecting from one
 *     carries what exists (pro-rating the fee) or cancels and refunds; before it, it handed out the full load.
 * It repairs nothing: a negative row is the City's record that goods were handed out, and what to do about it is the operator's decision.
 */
function sec_stock($pdo)
{
    out('=== STOCK CHECK: negative stock, reservations above stock, hauls that cannot be supplied ===');
    $who = function ($r) {
        if ($r['holder_type'] === 'building') return $r['bname'] !== null ? $r['bname'] . ' (' . $r['btype'] . ', #' . (int)$r['holder_id'] . ($r['oname'] !== null ? ', owner ' . $r['oname'] : '') . ')' : 'building #' . (int)$r['holder_id'] . ' (no longer exists)';
        if ($r['holder_type'] === 'agent') return 'resident ' . ($r['aname'] !== null ? $r['aname'] : '#' . (int)$r['holder_id']);
        return $r['holder_type'] . ' #' . (int)$r['holder_id'];
    };
    $join = 'FROM inventories i LEFT JOIN buildings b ON i.holder_type = \'building\' AND b.id = i.holder_id
                LEFT JOIN agents o ON o.id = b.owner_id LEFT JOIN agents ag ON i.holder_type = \'agent\' AND ag.id = i.holder_id';
    $cols = 'i.holder_type, i.holder_id, i.good, i.qty, i.reserved, b.name AS bname, b.type AS btype, o.name AS oname, ag.name AS aname';
    $problems = 0;
    try {
        $neg = $pdo->query('SELECT COUNT(*) n, COALESCE(SUM(qty), 0) s, COUNT(DISTINCT good) g FROM inventories WHERE qty < 0')->fetch();
        out();
        if ((int)$neg['n'] > 0) {
            $problems++;
            out(sprintf('1. NEGATIVE STOCK: %d inventory rows are below zero, %s units in all across %d goods (a lower bound on goods created from nothing).', (int)$neg['n'], rtrim(rtrim(number_format((float)$neg['s'], 3, '.', ''), '0'), '.'), (int)$neg['g']));
            out('   by good:');
            foreach ($pdo->query('SELECT good, COUNT(*) n, SUM(qty) s FROM inventories WHERE qty < 0 GROUP BY good ORDER BY SUM(qty) ASC LIMIT 15') as $r)
                out(sprintf('     %-18s %4d rows %12s units', $r['good'], (int)$r['n'], rtrim(rtrim(number_format((float)$r['s'], 3, '.', ''), '0'), '.')));
            out('   the worst rows:');
            foreach ($pdo->query("SELECT $cols $join WHERE i.qty < 0 ORDER BY i.qty ASC LIMIT 25") as $r)
                out(sprintf('     %-18s %10s   %s', $r['good'], rtrim(rtrim(number_format((float)$r['qty'], 3, '.', ''), '0'), '.'), substr($who($r), 0, 70)));
        } else out('1. NEGATIVE STOCK: none. No inventory row is below zero.');
        out();
        $res = $pdo->query('SELECT COUNT(*) FROM inventories WHERE qty >= 0 AND reserved > qty + 0.0005')->fetchColumn();
        if ((int)$res > 0) {
            $problems++;
            out(sprintf('2. RESERVATIONS ABOVE STOCK: %d rows promise more than the holder has.', (int)$res));
            foreach ($pdo->query("SELECT $cols $join WHERE i.qty >= 0 AND i.reserved > i.qty + 0.0005 ORDER BY (i.reserved - i.qty) DESC LIMIT 15") as $r)
                out(sprintf('     %-18s holds %s, reserved %s   %s', $r['good'], rtrim(rtrim(number_format((float)$r['qty'], 3, '.', ''), '0'), '.'), rtrim(rtrim(number_format((float)$r['reserved'], 3, '.', ''), '0'), '.'), substr($who($r), 0, 60)));
        } else out('2. RESERVATIONS ABOVE STOCK: none.');
        out();
        $bad = $pdo->query("SELECT h.id, h.status, h.good, (h.qty - h.picked_up) AS owed, COALESCE(i.qty, 0) AS have, h.from_building, b.name AS bname
                              FROM hauls h LEFT JOIN buildings b ON b.id = h.from_building
                              LEFT JOIN inventories i ON i.holder_type = 'building' AND i.holder_id = h.from_building AND i.good = h.good
                             WHERE h.status IN ('open','taken') AND (b.id IS NULL OR COALESCE(i.qty, 0) + 0.0005 < (h.qty - h.picked_up))
                             ORDER BY h.id DESC LIMIT 25")->fetchAll();
        if ($bad) {
            $problems++;
            out(sprintf('3. HAULS THAT CANNOT BE SUPPLIED: %d open or taken hauls whose source holds less than is still owed (or has gone).', count($bad)));
            foreach ($bad as $r)
                out(sprintf('     haul %-6d %-6s %-14s owed %s, source holds %s   %s', (int)$r['id'], $r['status'], $r['good'], rtrim(rtrim(number_format((float)$r['owed'], 3, '.', ''), '0'), '.'), rtrim(rtrim(number_format((float)$r['have'], 3, '.', ''), '0'), '.'), $r['bname'] !== null ? substr($r['bname'], 0, 40) : 'SOURCE GONE'));
        } else out('3. HAULS THAT CANNOT BE SUPPLIED: none.');
    } catch (Throwable $e) { out('  could not read the stock tables: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    out();
    out($problems === 0 ? 'VERDICT: clean.' : "VERDICT: $problems of 3 checks found something. This report repairs nothing.");
    out();
}

/* ---------------------------------------------------------------------- trend */
function sec_trend($pdo, $days)
{
    $days = $days ?: 24; if ($days > 72) $days = 72; if ($days < 6) $days = 6;
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60); $from = $today - $days + 1;
    out("=== TREND: one row per game day, day $from to $today (the last row, day $today, is still in progress) ===");
    $w = array(); $d = array(); $g = array(); $f = array();
    try {
        foreach ($pdo->query("SELECT day, COUNT(*) n, COUNT(DISTINCT to_id) who, COALESCE(SUM(amount), 0) t, SUM(from_kind = 'treasury') city FROM ledger WHERE reason = 'wage' AND to_kind = 'agent' AND day >= $from GROUP BY day")->fetchAll() as $r) $w[(int)$r['day']] = $r;
        foreach ($pdo->query("SELECT day, COUNT(*) n, SUM(cash_at_death < 20000) broke FROM death_records WHERE cause IN ('starvation', 'hunger') AND day >= $from GROUP BY day")->fetchAll() as $r) $d[(int)$r['day']] = $r;
        foreach ($pdo->query("SELECT day, COUNT(*) n FROM ledger WHERE reason = 'resurrection_grant' AND day >= $from GROUP BY day")->fetchAll() as $r) $g[(int)$r['day']] = (int)$r['n'];
        foreach ($pdo->query("SELECT day, COUNT(*) n, COALESCE(SUM(amount), 0) t FROM gifts WHERE day >= $from GROUP BY day")->fetchAll() as $r) $f[(int)$r['day']] = $r;
    } catch (Throwable $e) { out('  could not read: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    out(sprintf('  %-6s %7s %8s %6s %8s %12s %12s %14s %14s', 'DAY', 'WAGES', 'EARNERS', 'CITY', 'PRIVATE', 'WAGES PAID', 'HUNGER DEATHS', 'RESURRECTIONS', 'GIFTS'));
    $rows = array();
    for ($day = $from; $day <= $today; $day++) {
        $n = isset($w[$day]) ? (int)$w[$day]['n'] : 0; $who = isset($w[$day]) ? (int)$w[$day]['who'] : 0; $city = isset($w[$day]) ? (int)$w[$day]['city'] : 0; $t = isset($w[$day]) ? (int)$w[$day]['t'] : 0;
        $dn = isset($d[$day]) ? (int)$d[$day]['n'] : 0; $db = isset($d[$day]) ? (int)$d[$day]['broke'] : 0; $gr = isset($g[$day]) ? $g[$day] : 0;
        $gn = isset($f[$day]) ? (int)$f[$day]['n'] : 0; $gt = isset($f[$day]) ? (int)$f[$day]['t'] : 0;
        $rows[$day] = array($n, $who, $db);
        out(sprintf('  %-6d %7d %8d %6d %8d %12s %6d (%2d broke) %14d %14s', $day, $n, $who, $city, $n - $city, money($t), $dn, $db, $gr, $gn ? $gn . ' (' . money($gt) . ')' : '-'));
    }
    out();
    $avg = function ($a, $b, $i) use ($rows) { $s = 0; $c = 0; for ($x = $a; $x <= $b; $x++) { if (isset($rows[$x])) { $s += $rows[$x][$i]; $c++; } } return $c ? $s / $c : 0; };
    $l0 = $today - 2; $l1 = $today; $p0 = $today - 5; $p1 = $today - 3;
    out(sprintf('LAST 3 GAME DAYS (%d to %d) AGAINST THE 3 BEFORE (%d to %d), per game day:', $l0, $l1, $p0, $p1));
    out(sprintf('  wage payments %.1f against %.1f;  different residents earning %.1f against %.1f;  broke hunger deaths %.1f against %.1f', $avg($l0, $l1, 0), $avg($p0, $p1, 0), $avg($l0, $l1, 1), $avg($p0, $p1, 1), $avg($l0, $l1, 2), $avg($p0, $p1, 2)));
    out('Three days is a small sample, and a death comes in groups (a crew raised together tends to run out of money together), so read a gap of one or two as noise.');
    out();
}

/* ---------------------------------------------------------------------- buyers */
function sec_buyers($pdo, $days)
{
    $days = $days ?: 8; if ($days > 30) $days = 30; if ($days < 4) $days = 4;
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60); $from = $today - $days + 1; $recent = $today - 2;
    out("=== WHO BUYS FLOUR AND BREAD AT THE GRANARY: day $from to $today (the last row is still in progress) ===");
    $q = $pdo->query("SELECT day, good, SUM(qty) q, COUNT(DISTINCT buyer_id) b FROM trades WHERE good IN ('flour', 'bread') AND venue = 'City Granary' AND buyer_id IS NOT NULL AND day >= $from GROUP BY day, good")->fetchAll();
    $f = array(); $b = array(); foreach ($q as $r) { if ($r['good'] === 'flour') $f[(int)$r['day']] = $r; else $b[(int)$r['day']] = $r; }
    out(sprintf('  %-6s %8s %10s %8s %10s %12s', 'DAY', 'FLOUR', 'BUYERS', 'BREAD', 'BUYERS', 'CALORIES'));
    for ($d = $from; $d <= $today; $d++) {
        $fu = isset($f[$d]) ? (float)$f[$d]['q'] : 0; $bu = isset($b[$d]) ? (float)$b[$d]['q'] : 0;
        out(sprintf('  %-6d %8s %10d %8s %10d %12s', $d, number_format($fu), isset($f[$d]) ? (int)$f[$d]['b'] : 0, number_format($bu), isset($b[$d]) ? (int)$b[$d]['b'] : 0, number_format($fu * 700 + $bu * 600)));
    }
    out('  (calories counted at 700 a flour and 600 a bread. If flour falls while bread rises and the calories hold, residents are changing what they eat, not eating less.)');
    out();
    $rows = $pdo->query("SELECT t.buyer_id, a.name, a.autopilot, a.lua_enabled, a.cash, SUM(t.qty) q, COUNT(*) n FROM trades t JOIN agents a ON a.id = t.buyer_id
                          WHERE t.good = 'bread' AND t.venue = 'City Granary' AND t.day >= $recent GROUP BY t.buyer_id, a.name, a.autopilot, a.lua_enabled, a.cash ORDER BY q DESC")->fetchAll();
    if (!$rows) { out("No bread was bought at the Granary in the last 3 game days (day $recent to $today)."); out(); return; }
    $total = 0; foreach ($rows as $r) $total += (float)$r['q'];
    $ids = array_map(function ($r) { return (int)$r['buyer_id']; }, $rows); $in = '(' . implode(',', $ids) . ')';
    $earlier = array();
    if ($recent - 1 >= $from) foreach ($pdo->query("SELECT DISTINCT buyer_id FROM trades WHERE good = 'flour' AND venue = 'City Granary' AND day BETWEEN $from AND " . ($recent - 1) . " AND buyer_id IN $in")->fetchAll(PDO::FETCH_COLUMN) as $x) $earlier[(int)$x] = true;
    $top5 = 0; foreach (array_slice($rows, 0, 5) as $r) $top5 += (float)$r['q'];
    $sw = count($earlier);
    out(sprintf('BREAD AT THE GRANARY, LAST 3 GAME DAYS (day %d to %d): %s units bought by %d different residents; the 5 biggest buyers took %d%% of it.', $recent, $today, number_format($total), count($rows), $total > 0 ? round(100 * $top5 / $total) : 0));
    out(sprintf('  %d of those %d had bought FLOUR at the Granary earlier in this window (they SWITCHED); %d had not (NEW demand).', $sw, count($rows), count($rows) - $sw));
    out();
    out(sprintf('  %-24s %-14s %12s %8s %10s   %s', 'WHO', 'RUNS', 'CASH', 'BREAD', 'PURCHASES', 'BOUGHT FLOUR EARLIER'));
    foreach (array_slice($rows, 0, 12) as $r) {
        $kind = (int)$r['lua_enabled'] === 1 ? 'a script' : ((int)$r['autopilot'] === 1 ? 'autopilot' : 'orders');
        out(sprintf('  %-24s %-14s %12s %8s %10d   %s', substr($r['name'], 0, 24), $kind, money((int)$r['cash']), number_format((float)$r['q']), (int)$r['n'], isset($earlier[(int)$r['buyer_id']]) ? 'yes' : 'no'));
    }
    if (count($rows) > 12) out('  (' . (count($rows) - 12) . ' more not listed)');
    out();
}

/* ------------------------------------------------------------------- producers */
function sec_producers($pdo, $days)
{
    $days = $days ?: 6; if ($days > 30) $days = 30; if ($days < 2) $days = 2;
    $today = intdiv((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn(), 60); $from = $today - $days + 1; $last2 = $today - 1;
    out("=== PRODUCERS: what was actually made, day $from to $today ($days game days; the last day is still in progress) ===");
    try {
        $own = array();
        foreach ($pdo->query("SELECT b.id, b.type, b.owner_id, a.status FROM buildings b LEFT JOIN agents a ON a.id = b.owner_id WHERE b.is_complete = 1")->fetchAll() as $r) $own[(int)$r['id']] = $r;
        $flows = $pdo->query("SELECT good, CAST(SUBSTRING_INDEX(ref, ' ', -1) AS UNSIGNED) bid, SUM(delta) q, SUM(CASE WHEN day >= $last2 THEN delta ELSE 0 END) q2
                                FROM goods_flows WHERE reason = 'production' AND delta > 0 AND ref LIKE 'building %' AND day >= $from GROUP BY good, bid")->fetchAll();
    } catch (Throwable $e) { out('  could not read goods_flows: ' . substr($e->getMessage(), 0, 100)); out(); return; }
    if (!$flows) { out('  nothing was produced in that window (or the flow record is empty).'); out(); return; }
    $g = array(); $producing = array();
    foreach ($flows as $r) {
        $good = $r['good']; $bid = (int)$r['bid']; $producing[$bid] = true;
        if (!isset($g[$good])) $g[$good] = array('q' => 0.0, 'q2' => 0.0, 'b' => array(), 'o' => array(), 'ol' => array());
        $g[$good]['q'] += (float)$r['q']; $g[$good]['q2'] += (float)$r['q2']; $g[$good]['b'][$bid] = true;
        if (isset($own[$bid]) && $own[$bid]['owner_id'] !== null) { $g[$good]['o'][(int)$own[$bid]['owner_id']] = true; if ($own[$bid]['status'] === 'alive') $g[$good]['ol'][(int)$own[$bid]['owner_id']] = true; }
    }
    uasort($g, function ($a, $b) { return $b['q'] <=> $a['q']; });
    out(sprintf('  %-16s %9s %9s %12s %10s %8s', 'GOOD', 'UNITS', 'PER DAY', 'LAST 2 DAYS', 'BUILDINGS', 'OWNERS'));
    foreach ($g as $good => $x) out(sprintf('  %-16s %9s %9.1f %12s %10d %8d', $good, number_format($x['q']), $x['q'] / $days, number_format($x['q2']), count($x['b']), count($x['o'])));
    out();
    out('FINISHED BUILDINGS BY TRADE (how many exist, how many have a living owner, how many produced ANYTHING in the window):');
    $types = array('farm', 'mill', 'bakery', 'ranch', 'dairy', 'pasture', 'meat_plant', 'garden', 'orchard', 'distillery');
    $t = array(); foreach ($types as $ty) $t[$ty] = array(0, 0, 0);
    foreach ($own as $id => $r) { if (!isset($t[$r['type']])) continue; $t[$r['type']][0]++; if ($r['status'] === 'alive') $t[$r['type']][1]++; if (isset($producing[$id])) $t[$r['type']][2]++; }
    foreach ($t as $ty => $c) if ($c[0] > 0 || in_array($ty, array('farm', 'mill', 'bakery'), true)) out(sprintf('  %-12s %4d buildings, %d with a living owner, %d produced something', $ty, $c[0], $c[1], $c[2]));
    out('A building that exists, has a living owner and produced nothing is idle: look at what its larder is short of, or at whether anyone is working it.');
    out();
    /* WHO holds them and who is working them: owners of the food-making trades above (not lumberyards), by how many buildings they hold. */
    $perB = array(); foreach ($flows as $r) { $bid = (int)$r['bid']; $perB[$bid] = (isset($perB[$bid]) ? $perB[$bid] : 0) + (float)$r['q']; }
    $ow = array();
    foreach ($pdo->query("SELECT b.id, b.type, b.owner_id, a.name, a.cash, a.status, a.autopilot, a.lua_enabled FROM buildings b JOIN agents a ON a.id = b.owner_id
                           WHERE b.is_complete = 1 AND b.type IN ('farm','mill','bakery','ranch','dairy','pasture','meat_plant','garden','orchard','distillery')")->fetchAll() as $r) {
        $o = (int)$r['owner_id'];
        if (!isset($ow[$o])) $ow[$o] = array('name' => $r['name'], 'cash' => (int)$r['cash'], 'status' => $r['status'], 'kind' => (int)$r['lua_enabled'] === 1 ? 'a script' : ((int)$r['autopilot'] === 1 ? 'autopilot' : 'orders'), 'n' => 0, 'prod' => 0, 'units' => 0.0, 'types' => array());
        $ow[$o]['n']++; $bid = (int)$r['id']; if (isset($producing[$bid])) $ow[$o]['prod']++; if (isset($perB[$bid])) $ow[$o]['units'] += $perB[$bid];
        $ow[$o]['types'][$r['type']] = (isset($ow[$o]['types'][$r['type']]) ? $ow[$o]['types'][$r['type']] : 0) + 1;
    }
    uasort($ow, function ($a, $b) { return $b['n'] <=> $a['n']; });
    out('WHO HOLDS THE FOOD-MAKING BUILDINGS, AND WHO IS WORKING THEM (the biggest holders first):');
    out(sprintf('  %-24s %9s %9s %8s %14s %-10s %s', 'OWNER', 'BUILDINGS', 'PRODUCING', 'UNITS', 'CASH', 'RUNS', 'WHAT THEY HOLD'));
    foreach (array_slice($ow, 0, 15, true) as $o) {
        $mix = array(); foreach ($o['types'] as $ty => $c) $mix[] = $c . ' ' . $ty;
        out(sprintf('  %-24s %9d %9d %8s %14s %-10s %s', substr($o['name'], 0, 24), $o['n'], $o['prod'], number_format($o['units']), money($o['cash']), $o['status'] === 'alive' ? $o['kind'] : 'DEAD', implode(', ', $mix)));
    }
    if (count($ow) > 15) out('  (' . (count($ow) - 15) . ' more owners not listed)');
    out('Cash shows whether an owner could afford to leave a building idle; RUNS shows whether a script, autopilot or orders drives them (a script that never names the building will never work it).');
    out();
}

/**
 * The reports, in the order the menu shows them. 'days' is the default window in game days for a report that takes one (null = it takes none);
 * 'cost' is light, medium or heavy (how much database work it does), so the page can warn before a heavy one.
 */
function staples_report_sections()
{
    return array(
        'settings'  => array('title' => 'Settings',        'group' => 'Settings',        'cost' => 'light',  'days' => null, 'blurb' => 'The live values of the phase-out, autopilot, street-work and gift settings, and any control-panel overrides.'),
        'gauge'     => array('title' => 'Supply gauge',    'group' => 'Food supply',     'cost' => 'medium', 'days' => 7,    'blurb' => 'Where staples are bought (the Granary, the stores, other residents) and how much the City buys from residents.'),
        'stores'    => array('title' => 'City Groceries',  'group' => 'Food supply',     'cost' => 'light',  'days' => null, 'blurb' => 'The stock, bids and asks of each staple in each City Grocery.'),
        'buyers'    => array('title' => 'Who buys',        'group' => 'Food supply',     'cost' => 'medium', 'days' => 8,    'blurb' => 'Flour and bread bought at the Granary, one row per game day, and how many buyers switched from flour.'),
        'producers' => array('title' => 'Producers',       'group' => 'Food supply',     'cost' => 'medium', 'days' => 6,    'blurb' => 'What was actually made, which farms, mills and other buildings produced anything, and who owns them.'),
        'exposure'  => array('title' => 'Exposure',        'group' => 'People and money','cost' => 'medium', 'days' => null, 'blurb' => 'Who depends on eating flour: autopilot, scripts and standing orders.'),
        'work'      => array('title' => 'Work',            'group' => 'People and money','cost' => 'medium', 'days' => 24,   'blurb' => 'Open paid shifts, and how many residents actually earned a wage.'),
        'broke'     => array('title' => 'The broke',       'group' => 'People and money','cost' => 'medium', 'days' => 30,   'blurb' => 'Residents who died of hunger with under $200: had they earned, did they have a work order.'),
        'deaths'    => array('title' => 'Deaths',          'group' => 'People and money','cost' => 'medium', 'days' => 3,    'blurb' => 'Hunger deaths: could they afford food, were they carrying any, how far from a counter.'),
        'cash'      => array('title' => 'Cash',            'group' => 'People and money','cost' => 'medium', 'days' => 24,   'blurb' => 'How much money residents hold, and the money flowing between them and the City.'),
        'trend'     => array('title' => 'Trend',           'group' => 'People and money','cost' => 'medium', 'days' => 24,   'blurb' => 'One row per game day: wages, who earned, hunger deaths, resurrections, gifts.'),
        'stock'     => array('title' => 'Stock check',     'group' => 'Checks',          'cost' => 'light',  'days' => null, 'blurb' => 'Impossible stock: inventory rows below zero (goods handed out that never existed), reservations above stock, and hauls whose source cannot supply them. Repairs nothing.'),
        'gifts'     => array('title' => 'Gifts',           'group' => 'People and money','cost' => 'light',  'days' => 24,   'blurb' => 'Gifts of money: the biggest givers, receivers and pairs (how money could be pooled).'),
        'wage'      => array('title' => 'Wage history',    'group' => 'Heavy',           'cost' => 'heavy',  'days' => 30,   'blurb' => 'The median shift wage by day. Reads the whole ledger: run it once, not repeatedly.'),
    );
}

/** Run one report by name (or every one with 'all', which the command line allows and the page does not). false if the name is unknown. */
function staples_report_run($pdo, $section, $days = null)
{
    $m = staples_report_sections();
    if ($section === 'all') { foreach (array('exposure', 'gauge', 'stores', 'settings', 'wage', 'deaths', 'broke', 'work', 'cash', 'gifts', 'trend', 'buyers', 'producers', 'stock') as $k) staples_report_run($pdo, $k, $days); return true; }
    if (!isset($m[$section])) return false;
    $fn = 'sec_' . $section;
    if ($m[$section]['days'] === null) $fn($pdo); else $fn($pdo, $days);
    return true;
}
