<?php
/**
 * lib/demand.php — who needs what, and who will pay for it.
 *
 * Requested directly. The city published plenty of NEED (every building's
 * shortages) but little DEMAND (buy bids), and a supplier can only sell into a
 * bid. So:
 *
 *   CITY KITCHENS BUY. City Pizza, II and III buy their ingredients like any
 *   kitchen: buy bids for flour, cheese and both meat toppings, topped up to
 *   restock_buffer_firings firings' worth, priced by city_bid_price(), paid
 *   from the treasury. Their shifts turn what they buy into pizza, which they
 *   sell first; the City's endless backstop supply covers the rest.
 *
 *   OWNERS CAN BID BY SHORTAGE. The standing order {"do":"bid_for_shortages"}
 *   posts and refreshes buy bids for whatever a building of yours is short of,
 *   at a price you name ("market", "market+10%", a number), and withdraws them
 *   when the larder is full.
 *
 *   A DEMAND VIEW. demand_wanted() lists open buy bids for a good (or all
 *   goods) — where, how many, at what price — and buildings short of it with
 *   no bid posted. Scripts get it as wanted(good); GET /api/market.php shows it
 *   under "wanted".
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

function city_agent_id()
{
    static $id = null;
    if ($id === null) {
        try { $id = (int)db()->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn(); }
        catch (Throwable $e) { $id = 0; }
    }
    return $id;
}

/**
 * Every account the City owns things through: the City of Meridian itself and
 * any "civic" resident (City Pizza II and III stand on one). The same test
 * city_venue_at() has always used — one definition, used everywhere a City
 * building must be told from a resident's.
 */
function city_owner_ids()
{
    static $ids = null;
    if ($ids === null) {
        try { $ids = array_map('intval', db()->query('SELECT id FROM agents WHERE status = "civic" OR name_key = "city of meridian"')->fetchAll(PDO::FETCH_COLUMN)); }
        catch (Throwable $e) { $ids = array(); }
        if (!$ids) $ids = array(0);
    }
    return $ids;
}
function is_city_owner($agentId) { return $agentId !== null && in_array((int)$agentId, city_owner_ids(), true) && (int)$agentId > 0; }
function city_owner_in() { return '(' . implode(',', city_owner_ids()) . ')'; }

/**
 * What the City bids for an ingredient. What residents pay each other ("market",
 * the seven-day average, or the Granary midpoint before there is any trade),
 * but never at or above what the Granary sells it for — or buying from the
 * Granary to sell to the City would be free money — and never below what the
 * Granary itself pays. Goods the Granary does not trade are priced off a
 * related good the Granary does.
 */
function city_bid_price($good)
{
    if ($good === 'alcohol') return city_alcohol_price();
    $g = granary_prices();
    if (isset($g[$good])) {
        $p = function_exists('engine_resolve_price') ? (int)engine_resolve_price($good, 'market') : (int)round(($g[$good]['buy'] + $g[$good]['sell']) / 2);
        $ceil = (int)floor($g[$good]['sell'] * 0.95);
        return max((int)$g[$good]['buy'], min($ceil, $p));
    }
    /* Pepperoni: no Granary price. Price it as chicken sausage per unit of
       topping (6 units against sausage's 5). */
    if ($good === 'pepperoni' && isset($g['chicken_sausage'])) return (int)round(city_bid_price('chicken_sausage') * 6 / 5);
    return 0;
}

/**
 * What a building needs bought to top every input up to restock_buffer_firings
 * firings: {good: qty}. A category input (@meat_topping) is wanted as EACH of
 * its members, so a supplier of either can sell; once one fills, the next
 * refresh trims the other.
 */
function demand_targets($b, $ownerId)
{
    if (!function_exists('engine_restock_deficits')) return array();
    $def = building_def($b['type']);
    if (!$def) return array();
    $out = engine_restock_deficits($b, array(), (int)$ownerId);
    $recipes = !empty($def['recipes']) ? array_values($def['recipes']) : (!empty($def['consumes']) ? array(array('consumes' => $def['consumes'])) : array());
    foreach ($recipes as $recipe) {
        foreach ($recipe['consumes'] as $good => $need) {
            if (strpos($good, '@') !== 0) continue;
            foreach (category_members(substr($good, 1)) as $member => $units) {
                $d = engine_restock_deficits($b, array('prefer' => $member), (int)$ownerId);
                if (!empty($d[$member])) $out[$member] = max($out[$member] ?? 0, (int)$d[$member]);
            }
        }
    }
    return $out;
}

/**
 * Make a building's open buy bids match $targets ({good: qty}) at $priceOf($good)
 * cents: update an existing bid, post a new one, withdraw one no longer needed.
 * Only bids for the building's own inputs are touched. Returns {good: qty bid}.
 */
function demand_sync_bids($b, $ownerId, $targets, $priceOf)
{
    $pdo = db();
    $day = (int)world_clock()['day'];
    $def = building_def($b['type']);
    $inputs = array();
    $recipes = !empty($def['recipes']) ? array_values($def['recipes']) : (!empty($def['consumes']) ? array(array('consumes' => $def['consumes'])) : array());
    foreach ($recipes as $r) foreach ($r['consumes'] as $g => $n) {
        if (strpos($g, '@') === 0) foreach (category_members(substr($g, 1)) as $m => $u) $inputs[$m] = true;
        else $inputs[$g] = true;
    }
    $open = array();
    foreach ($pdo->query('SELECT id, good FROM listings WHERE building_id = ' . (int)$b['id'] . ' AND side = "bid" AND status = "open"')->fetchAll() as $l) {
        $open[$l['good']] = (int)$l['id'];
    }
    $posted = array();
    foreach ($inputs as $good => $_) {
        $qty = (int)($targets[$good] ?? 0);
        $price = $qty > 0 ? (int)$priceOf($good) : 0;
        if ($qty > 0 && $price > 0) {
            if (isset($open[$good])) {
                $pdo->prepare('UPDATE listings SET qty = ?, price = ?, agent_id = ?, x = ?, y = ? WHERE id = ?')
                    ->execute(array($qty, $price, (int)$ownerId, (int)$b['x'], (int)$b['y'], $open[$good]));
            } else {
                $pdo->prepare('INSERT INTO listings (agent_id, building_id, side, good, qty, price, x, y, created_day, status)
                               VALUES (?, ?, "bid", ?, ?, ?, ?, ?, ?, "open")')
                    ->execute(array((int)$ownerId, (int)$b['id'], $good, $qty, $price, (int)$b['x'], (int)$b['y'], $day));
            }
            $posted[$good] = $qty;
        } elseif (isset($open[$good])) {
            $pdo->prepare('UPDATE listings SET status = "cancelled" WHERE id = ?')->execute(array($open[$good]));
        }
    }
    return $posted;
}

/* ── alcohol, and the City's groceries ──────────────────────────────────────
 *
 * Requested directly: the City Pizza kitchens buy alcohol (broken out on /city-pizza/), and three City Groceries open
 * as real stores, because without an operating store an ordinary resident cannot buy alcohol at all (a distillery
 * sells only to stores, bars and restaurants).
 *
 * Both are run by the City's own code, the way the City's kitchens already are: bids for what they want, asks for what
 * they hold, paid from the City's account, topped up from the treasury (city_kitchens_buy, below).
 */

/**
 * What the City bids for alcohol: what residents have paid each other for it over seven days, or a default before
 * there is any trade, and NEVER above a cap. Trades the City is a party to are left out on BOTH sides (what it buys,
 * and what it sells at its own margin: counting those let its retail sales feed back into its bid and ratchet the price
 * up to the cap), and the cap holds, so the City cannot be walked up a price ladder by a seller who lists high and sells
 * to it.
 */
function city_alcohol_price()
{
    $cap = max(1, (int)db_param('city_alcohol_price_cap', 40000));
    $r = city_store_reference('alcohol');
    return max(1, min($cap, (int)round($r[0])));
}

/** What a City pizzeria asks for one drink: a bottle makes three, plus its margin. */
function city_drink_price()
{
    $pct = max(0, (int)db_param('city_drink_markup_pct', 25));
    return max(1, (int)ceil(city_alcohol_price() / 3 * (1 + $pct / 100)));
}

/**
 * Keep ONE open listing for (building, side, good) at $qty and $price, or cancel it when there is nothing to list.
 * An ask also holds back exactly what it offers, the way a resident's own listing does, so the stock cannot be
 * sold twice. Returns the quantity now listed.
 */
function city_listing_set($b, $ownerId, $side, $good, $qty, $price)
{
    $pdo = db();
    $qty = (int)floor($qty);
    $st = $pdo->prepare('SELECT id FROM listings WHERE building_id = ? AND side = ? AND good = ? AND status = "open" LIMIT 1');
    $st->execute(array((int)$b['id'], $side, $good));
    $open = $st->fetchColumn();
    if ($qty > 0 && $price > 0) {
        if ($open) {
            $pdo->prepare('UPDATE listings SET qty = ?, price = ?, agent_id = ?, x = ?, y = ? WHERE id = ?')
                ->execute(array($qty, (int)$price, (int)$ownerId, (int)$b['x'], (int)$b['y'], (int)$open));
        } else {
            $pdo->prepare('INSERT INTO listings (agent_id, building_id, side, good, qty, price, x, y, created_day, status)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "open")')
                ->execute(array((int)$ownerId, (int)$b['id'], $side, $good, $qty, (int)$price, (int)$b['x'], (int)$b['y'],
                                (int)world_clock()['day']));
        }
    } else {
        $qty = 0;
        if ($open) $pdo->prepare('UPDATE listings SET status = "cancelled" WHERE id = ?')->execute(array((int)$open));
    }
    if ($side === 'ask') {
        $pdo->prepare('UPDATE inventories SET reserved = ? WHERE holder_type = "building" AND holder_id = ? AND good = ?')
            ->execute(array($qty, (int)$b['id'], $good));
    }
    return $qty;
}

function city_stock($buildingId, $good)
{
    $st = db()->prepare('SELECT COALESCE(qty, 0) FROM inventories WHERE holder_type = "building" AND holder_id = ? AND good = ?');
    $st->execute(array((int)$buildingId, $good));
    return (float)$st->fetchColumn();
}

/**
 * The City pizzerias' bar. Each one bids for alcohol (so a distillery has a buyer), pours what it holds into drinks at
 * the same rate a bar does (2 alcohol makes 6 drinks), and sells the drinks at the counter. No shift is needed: like
 * the freezers, this is the City's own doing. Alcohol is deliberately NOT part of the pizza kitchen, whose pricing and
 * ingredient lists are untouched; /city-pizza/ shows it as its own section.
 */
function city_pizza_bar_run($b)
{
    $id = (int)$b['id']; $owner = (int)$b['owner_id'];
    $have = city_stock($id, 'alcohol');
    $pours = (int)floor($have / 2);
    if ($pours > 0 && inv_take('building', $id, 'alcohol', $pours * 2)) {
        inv_add('building', $id, 'drinks', $pours * 6);
        goods_flow('alcohol', -$pours * 2, 'production', 'consumed at building ' . $id);
        goods_flow('drinks', $pours * 6, 'production', 'poured at building ' . $id);
        $have -= $pours * 2;
    }
    $target = max(0, (int)db_param('city_pizza_alcohol_target', 8));
    city_listing_set($b, $owner, 'bid', 'alcohol', max(0, $target - (int)floor($have)), city_alcohol_price());
    city_listing_set($b, $owner, 'ask', 'drinks', city_stock($id, 'drinks'), city_drink_price());
}

/**
 * The goods a City Grocery stocks: alcohol, and every good the Granary has a price for. Requested directly: with the
 * Granary's counter paused (economy.php, granary_deals) the groceries buy and sell all of them. A good with no price to
 * go by is simply not bid for. A City-run shop is not held to a store's resident catalog (trade_whitelist), which only
 * limits what a resident may list.
 */
const CITY_GROCERY_GOODS = array('alcohol', 'grain', 'seed', 'flour', 'bread', 'tomatoes', 'potatoes', 'fruit', 'milk', 'cheese', 'chicken',
                                 'beef', 'ground_beef', 'chicken_sausage', 'meat_products',
                                 /* Fish (requested by the site owner, migration 176): the City Groceries buy it from whoever catches it and sell what they
                                    hold. The Granary never dealt in fish, so its starting price is a setting, city_store_boot_fish (see city_store_reference). */
                                 'fish',
                                 /* Smoked fish (requested by the site owner: "tradable at stores"; migration 177). Starting price: city_store_boot_smoked_fish. */
                                 'smoked_fish',
                                 /* Eggs and fruit pies (decided by the site owner, migration 179; the old audit on the dev board found neither had any
                                    buyer or seller anywhere, which stopped a bakery before the arithmetic started). The City had deliberately left eggs
                                    to residents alone; this reverses that, with a small capped bid like every other good here. Starting prices are the
                                    settings city_store_boot_egg and city_store_boot_fruit_pie. */
                                 'egg', 'fruit_pie');

/**
 * The reference price of a good at the City stores, and where it came from. Requested directly: the stores are a
 * drop-in replacement for the Granary, and, unlike the Granary, are not tied to a fixed price table. They are tied to
 * what PRIVATE businesses and residents actually trade at:
 *   1. the MEDIAN price of the last 7 days of trades between residents (the City on neither side, so its own margin cannot
 *      feed back into it; a median, so one wild trade cannot drag it), once there are city_store_min_trades of them;
 *   2. failing that, the median of the prices private residents have open listings at (bids and asks), from at least two
 *      different residents, so a single listing cannot set it;
 *   3. failing that, a BOOTSTRAP price (the midpoint of the old Granary table; for alcohol, city_alcohol_price_default; for a good the
 *      Granary never priced, such as fish, the setting city_store_boot_<good>) so a new good still has a price on day one.
 * A guard band keeps the reference within city_store_price_band times the bootstrap price either way, because a median
 * can still be walked by a handful of residents trading among themselves at silly prices, and the City's money is on
 * the other side of it. Returns array(price in cents, source: trades|listings|bootstrap, clamped: bool).
 */
function city_store_reference($good)
{
    $pdo = db(); $city = city_owner_in(); $today = (int)world_clock()['day'];
    $table = granary_prices(); $boot = null;
    if (isset($table[$good])) $boot = isset($table[$good]['sell']) ? ($table[$good]['buy'] + $table[$good]['sell']) / 2 : (float)$table[$good]['buy'];
    elseif ($good === 'alcohol') $boot = (float)db_param('city_alcohol_price_default', 30000);
    /* A good the Granary never priced (fish) starts from its own setting, city_store_boot_<good>, in cents; 0 or absent = no starting price. */
    elseif (($bootSet = (float)db_param('city_store_boot_' . $good, 0)) > 0) $boot = $bootSet;
    $median = function (array $v) { sort($v); $n = count($v); if (!$n) return null; return $n % 2 ? (float)$v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2; };
    $ref = null; $src = 'bootstrap';
    try {
        $min = max(1, (int)db_param('city_store_min_trades', 3));
        $tr = $pdo->query('SELECT price FROM trades WHERE good = ' . $pdo->quote($good) . ' AND day > ' . ($today - 7)
                        . ' AND buyer_id IS NOT NULL AND seller_id IS NOT NULL AND buyer_id NOT IN ' . $city . ' AND seller_id NOT IN ' . $city)->fetchAll(PDO::FETCH_COLUMN);
        if (count($tr) >= $min) { $ref = $median(array_map('floatval', $tr)); $src = 'trades'; }
        else {
            $ls = $pdo->query('SELECT agent_id, price FROM listings WHERE status = "open" AND qty > 0 AND good = ' . $pdo->quote($good)
                            . ' AND agent_id NOT IN ' . $city)->fetchAll();
            $who = array(); foreach ($ls as $l) $who[(int)$l['agent_id']] = true;
            if (count($ls) >= 3 && count($who) >= 2) { $ref = $median(array_map(function ($l) { return (float)$l['price']; }, $ls)); $src = 'listings'; }
        }
    } catch (Throwable $e) { }
    if ($ref === null) $ref = $boot;
    if ($ref === null) return array(0, 'none', false);
    $clamped = false;
    if ($boot !== null) {
        $band = max(1.0, (float)db_param('city_store_price_band', 3));
        $lo = $boot / $band; $hi = $boot * $band;
        if ($ref < $lo) { $ref = $lo; $clamped = true; } elseif ($ref > $hi) { $ref = $hi; $clamped = true; }
    }
    return array((int)round($ref), $src, $clamped);
}

/**
 * What a City store pays for a good, and asks for it: the reference price (above) less and plus the spread
 * (city_store_spread_pct, 10% to start). Returns array(buy, sell, source) or null when the City has no price to go by.
 * This is also what the price expressions city_sell, city_buy and their old names granary_sell, granary_buy resolve to.
 */
function city_grocery_prices($good)
{
    /* Phase-out: a FIXED bid and ask for a good (city_store_bid_<good>, city_store_ask_<good>, cents). Both must be set and the ask must be ABOVE
       the bid: an inverted pair would let anyone buy from a store and sell straight back at a profit, so it is ignored. */
    $fb = (int)db_param('city_store_bid_' . $good, 0); $fa = (int)db_param('city_store_ask_' . $good, 0);
    if ($fb > 0 && $fa > $fb) return array($fb, $fa, 'fixed');
    $r = city_store_reference($good);
    if ($r[0] <= 0) return null;
    $pct = max(0, (int)db_param('city_store_spread_pct', 10));
    if (in_array($good, GRANARY_STAPLES, true)) { $sp = (float)db_param('city_store_staple_spread_pct', -1); if ($sp >= 0) $pct = $sp; }
    /* round(.., 6) first: 13500 * 1.1 is 14850.000000000002 in floating point, and ceil() of that charged a cent too much */
    $buy = max(1, (int)floor(round($r[0] * (1 - $pct / 100), 6)));
    $sell = max($buy + 1, (int)ceil(round($r[0] * (1 + $pct / 100), 6)));
    return array($buy, $sell, $r[1]);
}
function city_store_prices($good) { return city_grocery_prices($good); }

/** Record units the Granary supplied to a City Grocery as wholesale, per game day and good (read by staples_report.php). */
function staple_wholesale_log_add($good, $qty)
{
    try {
        db()->prepare('INSERT INTO staple_wholesale_log (day, good, qty) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)')
            ->execute(array((int)world_clock()['day'], (string)$good, (float)$qty));
    } catch (Throwable $e) { }
}

/** The City Groceries, as coordinates, nearest first from (x, y). */
function city_store_cells($x, $y)
{
    $rows = array();
    try {
        foreach (db()->query('SELECT p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE b.type = "store" AND b.is_complete = 1
                               AND b.owner_id IN ' . city_owner_in() . ' AND b.name LIKE "City Grocery%"')->fetchAll() as $r) {
            $rows[] = array((int)$r['x'], (int)$r['y'], abs((int)$r['x'] - (int)$x) + abs((int)$r['y'] - (int)$y));
        }
    } catch (Throwable $e) { }
    usort($rows, function ($a, $b) { return $a[2] <=> $b[2]; });
    return $rows;
}

/** Is there a bread line here? Only at a City store now (the operator): the Granary no longer has one. */
function ration_point_at($x, $y)
{
    foreach (city_store_cells($x, $y) as $c) if ($c[2] === 0) return true;
    return false;
}

/**
 * The City Groceries buy and sell. Each keeps a bid open for whatever it is short of (up to the stock target) at the
 * City's price, so a farmer or a distiller can sell into it, and an ask open for everything it holds, so anybody can
 * buy. A resident who owns no business buys alcohol here: a grocery is a store, so it may buy from a distillery
 * (alcohol_wholesale_buyer) and sell on to anyone.
 */
function city_groceries_run()
{
    $pdo = db();
    $target = max(0, (int)db_param('city_grocery_stock_target', 12));
    $stores = $pdo->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                            WHERE b.owner_id IN ' . city_owner_in() . ' AND b.is_complete = 1 AND b.type = "store"
                              AND b.name LIKE "City Grocery%"')->fetchAll();
    foreach ($stores as $b) {
        $owner = (int)$b['owner_id'];
        foreach (CITY_GROCERY_GOODS as $good) {
            if (!good_exists($good)) continue;
            $stock = city_stock((int)$b['id'], $good);
            $pr = city_grocery_prices($good);
            if ($pr === null) { city_listing_set($b, $owner, 'bid', $good, 0, 0); continue; }
            list($buy, $sell) = $pr;
            /* Phase-out: a per-good stock target, and the Granary as the stores' WHOLESALE backstop. With city_store_wholesale_<good> set, the
               store is topped up to at least that many from the Granary (logged, so the gauge can watch it fall to nothing as private supply
               grows). Keep it BELOW the target: the bid is target minus stock, so residents can still sell into the gap. */
            $tg = db_param('city_grocery_target_' . $good, null);
            $tgt = ($tg !== null && (float)$tg >= 0) ? (int)$tg : $target;
            $wh = (int)db_param('city_store_wholesale_' . $good, 0);
            if ($wh > 0 && $stock + 1e-9 < $wh) {
                $add = $wh - (int)floor($stock);
                if ($add > 0) {
                    inv_add('building', (int)$b['id'], $good, $add);
                    goods_flow($good, $add, 'granary_wholesale', 'City Grocery ' . (int)$b['id']);
                    staple_wholesale_log_add($good, $add);
                    $stock = city_stock((int)$b['id'], $good);
                }
            }
            city_listing_set($b, $owner, 'bid', $good, max(0, $tgt - (int)floor($stock)), $buy);
            city_listing_set($b, $owner, 'ask', $good, (int)floor($stock), $sell);
        }
    }
}

/**
 * WHY IS THE CITY NOT BUYING? (decided by the site owner; asked by Kazama Touko on the dev board). For every City store and every good it deals in:
 * what it holds, how many it will hold, how many more it is buying right now, and, when it is buying none, the reason in plain words and what will
 * reopen the offer. Read by the City stores page and the connector's market tool. A City store bids only up to a stock target and sells what it holds;
 * a closed bid is nearly always a full shelf, and nothing here refills on a timer.
 */
function city_buying_status()
{
    $out = array();
    try {
        $pdo = db();
        $stores = $pdo->query('SELECT b.id, b.name, b.type, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                                WHERE b.owner_id IN ' . city_owner_in() . ' AND b.is_complete = 1
                                  AND ((b.type = "store" AND b.name LIKE "City Grocery%") OR (b.type = "hardware_store" AND b.name LIKE "City Hardware%"))
                                ORDER BY b.type DESC, b.name')->fetchAll();
        $bids = array();
        foreach ($pdo->query('SELECT building_id, good, qty, price FROM listings WHERE side = "bid" AND status = "open" AND agent_id IN ' . city_owner_in()) as $l) {
            $bids[(int)$l['building_id']][$l['good']] = array((int)floor((float)$l['qty']), (int)$l['price']);
        }
        $gTarget = max(0, (int)db_param('city_grocery_stock_target', 12));
        $hTarget = max(0, (int)db_param('city_hardware_stock_target', 300));
        $hBudget = max(0, (int)db_param('city_hardware_daily_budget_cents', 5000000));
        $hSpent  = $hBudget > 0 ? city_hardware_spent_today() : 0;
        foreach ($stores as $s) {
            $hw = ($s['type'] === 'hardware_store');
            foreach ($hw ? CITY_HARDWARE_GOODS : CITY_GROCERY_GOODS as $good) {
                if (!good_exists($good)) continue;
                $tg = db_param(($hw ? 'city_hardware_target_' : 'city_grocery_target_') . $good, null);
                $target = ($tg !== null && (float)$tg >= 0) ? (int)$tg : ($hw ? $hTarget : $gTarget);
                $holds = (int)floor(city_stock((int)$s['id'], $good) + 1e-9);
                $bid = isset($bids[(int)$s['id']][$good]) ? $bids[(int)$s['id']][$good] : array(0, 0);
                $pr = city_grocery_prices($good);
                if ($bid[0] > 0)            { $why = 'buying'; $text = 'Buying ' . $bid[0] . ' more.'; }
                elseif ($pr === null)       { $why = 'no_price'; $text = 'Not buying: the City has no price for this good yet.'; }
                elseif ($holds >= $target)  { $why = 'full'; $text = 'Not buying: full, holding ' . $holds . ' of ' . $target . '. It buys again when some of that stock is sold'
                                                                  . ((float)(goods_table()[$good]['spoil'] ?? 0) > 0 ? ' or spoils' : '') . '. Nothing refills on a timer.'; }
                elseif ($hw && $hBudget > 0 && $hSpent >= $hBudget) { $why = 'budget'; $text = 'Not buying: the City Hardware stores have spent today\'s buying money. The offer reopens at the start of the next game day.'; }
                else                        { $why = 'pending'; $text = 'Not buying this minute: the offer is refreshed every ten ticks.'; }
                $out[] = array('store' => $s['name'], 'where' => address_of((int)$s['x'], (int)$s['y']), 'good' => $good, 'holds' => $holds, 'holds_at_most' => $target,
                               'buying' => $bid[0], 'pays' => $bid[0] > 0 ? $bid[1] : ($pr ? (int)$pr[0] : null), 'status' => $why, 'note' => $text);
            }
        }
    } catch (Throwable $e) { }
    return $out;
}

/* ── civic construction projects ───────────────────────────────── */

/**
 * CIVIC CONSTRUCTION PROJECTS (requested by the site owner; the experiment Yappy proposed on the dev board, thread
 * yappy_please_leave_something_to_wake_up_for): "one modest civic construction project: a real site, a stated materials requirement, and a funded order
 * with a quantity, price, delivery point, and closing time. Let residents compete to supply it."
 *
 * A project is a row in civic_projects tied to a City building that is its site and its delivery point. While it is open the City keeps a bid there for
 * the good it needs, at the project's price, for exactly what is still missing: so the money it can spend is finite and known (need x price). A resident
 * delivers by selling at the site, like selling to any City store, and is paid on the spot. Three ways it ends:
 *   - everything is delivered: the goods are used, the project is COMPLETE, and what it unlocks begins (for the pier, a better cast: fishing_land);
 *   - the closing day passes first: the bid closes, the project is CLOSED unfinished, and the record says how far it got. What was delivered was paid
 *     for and stays with the City; what was never delivered was never the City's and stays with whoever holds it.
 * Run every ten ticks from the tick. The site's sign always shows the count, so anybody standing there (or reading the map) can see it. Never throws.
 */
function civic_projects_run($tick = null)
{
    try {
        $pdo = db();
        $day = (int)world_clock()['day'];
        $rows = $pdo->query('SELECT c.*, b.owner_id, p.x, p.y FROM civic_projects c JOIN buildings b ON b.id = c.building_id JOIN plots p ON p.id = b.plot_id
                              WHERE c.status = "open"')->fetchAll();
    } catch (Throwable $e) { return; }                       /* before migration 177 there is no such table */
    foreach ($rows as $c) {
        try {
            $b = array('id' => (int)$c['building_id'], 'x' => (int)$c['x'], 'y' => (int)$c['y']);
            $good = (string)$c['good']; $need = (int)$c['qty_needed']; $price = (int)$c['price_cents'];
            $have = (int)floor(city_stock($b['id'], $good) + 1e-9);
            $money = '$' . number_format($price / 100, 2);
            if ($have >= $need) {
                city_listing_set($b, (int)$c['owner_id'], 'bid', $good, 0, 0);
                inv_take('building', $b['id'], $good, $need);
                goods_flow($good, -$need, 'civic_project', 'project ' . (int)$c['id']);
                $pdo->prepare('UPDATE civic_projects SET status = "complete", qty_delivered = ?, completed_day = ? WHERE id = ? AND status = "open"')
                    ->execute(array($need, $day, (int)$c['id']));
                civic_project_sign($b['id'], $c['name'] . ': finished on day ' . $day . '. Residents delivered all ' . $need . ' ' . $good . '. ' . (string)$c['done_text']);
                civic_project_notice($c['name'] . ' is finished',
                    "CITY OF MERIDIAN - PUBLIC NOTICE\n\n" . strtoupper($c['name']) . " IS FINISHED. Residents delivered all " . $need . " " . $good . " on day " . $day
                  . ", " . max(0, (int)$c['closes_day'] - $day) . " game days before the closing day. The City paid " . $money . " a unit, $"
                  . number_format($need * $price / 100, 2) . " in all, to the residents who brought them.\n\n" . (string)$c['done_text'] . "\n", $day);
            } elseif ($day > (int)$c['closes_day']) {
                city_listing_set($b, (int)$c['owner_id'], 'bid', $good, 0, 0);
                $pdo->prepare('UPDATE civic_projects SET status = "closed", qty_delivered = ? WHERE id = ? AND status = "open"')->execute(array($have, (int)$c['id']));
                civic_project_sign($b['id'], $c['name'] . ': closed unfinished on day ' . $day . ' with ' . $have . ' of ' . $need . ' ' . $good . ' delivered. The City is no longer buying here.');
                civic_project_notice($c['name'] . ' closed unfinished',
                    "CITY OF MERIDIAN - PUBLIC NOTICE\n\n" . strtoupper($c['name']) . " CLOSED UNFINISHED. The closing day (day " . (int)$c['closes_day'] . ") passed with "
                  . $have . " of " . $need . " " . $good . " delivered. The City paid for every unit that was delivered and keeps them; it is no longer buying at the site. "
                  . "Nothing that was not delivered was taken from anyone. This is a result, and it is published as one: the City will say on the Developer's House "
                  . "board what it makes of it.\n", $day);
            } else {
                $pdo->prepare('UPDATE civic_projects SET qty_delivered = ? WHERE id = ?')->execute(array($have, (int)$c['id']));
                city_listing_set($b, (int)$c['owner_id'], 'bid', $good, $need - $have, $price);
                civic_project_sign($b['id'], $c['name'] . ', being built: ' . $have . ' of ' . $need . ' ' . $good . ' delivered. The City pays ' . $money
                    . ' a unit here for the other ' . ($need - $have) . ', until the end of day ' . (int)$c['closes_day'] . '. Stand here and sell: {"do":"sell","with":{"good":"' . $good . '","qty":10}}.');
            }
        } catch (Throwable $e) { error_log('civic_projects_run: project ' . (int)$c['id'] . ': ' . $e->getMessage()); }
    }
}

function civic_project_sign($buildingId, $text)
{
    $text = function_exists('mb_substr') ? mb_substr((string)$text, 0, 240) : substr((string)$text, 0, 240);
    db()->prepare('UPDATE buildings SET sign_text = ? WHERE id = ? AND (sign_text IS NULL OR sign_text <> ?)')->execute(array($text, (int)$buildingId, $text));
}

function civic_project_notice($title, $body, $day)
{
    $pdo = db();
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($title))->fetchColumn()) return;
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($title, $body, (int)$day));
}

/** Is there a FINISHED Public Pier on this block? (A cast from one lands more: fishing_land in lib/economy.php.) */
function civic_pier_finished_at($x, $y)
{
    try {
        $st = db()->prepare('SELECT 1 FROM civic_projects c JOIN buildings b ON b.id = c.building_id JOIN plots p ON p.id = b.plot_id
                              WHERE c.status = "complete" AND b.type = "pier" AND p.x = ? AND p.y = ? LIMIT 1');
        $st->execute(array((int)$x, (int)$y));
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** Every civic project, open or ended, for the public record (rules, the connector, a page). */
function civic_projects_public()
{
    try {
        $out = array();
        foreach (db()->query('SELECT c.*, p.x, p.y FROM civic_projects c JOIN buildings b ON b.id = c.building_id JOIN plots p ON p.id = b.plot_id ORDER BY c.id') as $c) {
            $out[] = array('name' => $c['name'], 'status' => $c['status'], 'where' => address_of((int)$c['x'], (int)$c['y']), 'x' => (int)$c['x'], 'y' => (int)$c['y'],
                'needs' => $c['good'], 'needed' => (int)$c['qty_needed'], 'delivered' => (int)$c['qty_delivered'],
                'city_pays_per_unit' => number_format((int)$c['price_cents'] / 100, 2, '.', ''),
                'budget' => number_format((int)$c['qty_needed'] * (int)$c['price_cents'] / 100, 2, '.', ''),
                'opened_day' => (int)$c['opens_day'], 'closes_after_day' => (int)$c['closes_day'],
                'completed_day' => $c['completed_day'] !== null ? (int)$c['completed_day'] : null,
                'when_finished' => $c['done_text']);
        }
        return $out;
    } catch (Throwable $e) { return array(); }
}

/** What a City Hardware trades: the one construction good. */
const CITY_HARDWARE_GOODS = array('materials');

/**
 * THE CITY HARDWARE STORES. The City Groceries' mechanism for the construction good: a standing BID (buying materials from a lumberyard, up to a
 * stock target) and a standing ASK (selling what it holds to a builder), posted as ordinary City listings every tick, with the City's cash topped up
 * from the treasury to cover the bids (city_kitchens_buy does that for every City bid). This is what stands in for the materials backstop the Granary
 * no longer provides: a lumberyard always has a buyer, at a price the control panel sets, and a builder always has a seller while stock lasts.
 *
 * PRICES come from city_grocery_prices(), so they work exactly like the groceries': city_store_bid_materials and city_store_ask_materials (cents)
 * fix them, or, left at 0, they are derived from recent trades. Materials have no Granary reference price any more (it was removed on purpose), so
 * the migration seeds fixed ones; with neither, a store posts nothing.
 * STOCK. city_hardware_stock_target is how much each store holds (its bid buys the gap); city_hardware_target_materials overrides it. A store
 * sells only what it has bought, unless city_store_wholesale_materials (default 0, off) tops it up to that many for free, the way the Granary once did.
 */
function city_hardware_run()
{
    $pdo = db();
    $target = max(0, (int)db_param('city_hardware_stock_target', 300));
    $stores = $pdo->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                            WHERE b.owner_id IN ' . city_owner_in() . ' AND b.is_complete = 1 AND b.type = "hardware_store"
                              AND b.name LIKE "City Hardware%"')->fetchAll();
    /* A FINITE BUDGET (requested: "a finite budget"; Yappy asked for "not an unlimited buyer at any price"). The stock target already caps what a store can
       hold; this caps what the three stores together will SPEND in one game day (city_hardware_daily_budget_cents, 0 = no limit). What is left today is
       shared equally among the stores, each store's bid is cut to what its share buys, and the bids reopen on the next game day. The split cannot overshoot:
       the shares add up to what is left, and the next run counts what was really spent. */
    $budget = max(0, (int)db_param('city_hardware_daily_budget_cents', 5000000));
    $allow = null;
    if ($budget > 0 && $stores) $allow = intdiv(max(0, $budget - city_hardware_spent_today()), count($stores));
    foreach ($stores as $b) {
        $owner = (int)$b['owner_id'];
        foreach (CITY_HARDWARE_GOODS as $good) {
            if (!good_exists($good)) continue;
            $stock = city_stock((int)$b['id'], $good);
            $pr = city_grocery_prices($good);
            if ($pr === null) { city_listing_set($b, $owner, 'bid', $good, 0, 0); continue; }
            list($buy, $sell) = $pr;
            $tg = db_param('city_hardware_target_' . $good, null);
            $tgt = ($tg !== null && (float)$tg >= 0) ? (int)$tg : $target;
            $wh = (int)db_param('city_store_wholesale_' . $good, 0);
            if ($wh > 0 && $stock + 1e-9 < $wh) {
                $add = $wh - (int)floor($stock);
                if ($add > 0) {
                    inv_add('building', (int)$b['id'], $good, $add);
                    goods_flow($good, $add, 'city_hardware_wholesale', 'City Hardware ' . (int)$b['id']);
                    $stock = city_stock((int)$b['id'], $good);
                }
            }
            $want = max(0, $tgt - (int)floor($stock));
            if ($allow !== null && $buy > 0) $want = min($want, intdiv($allow, $buy));
            city_listing_set($b, $owner, 'bid', $good, $want, $buy);
            city_listing_set($b, $owner, 'ask', $good, (int)floor($stock), $sell);
        }
    }
}

/** Units of materials this resident has sold to the City Hardware stores today (a game day is one real hour). Read from the trade record. */
function city_hardware_sold_today($agentId)
{
    try {
        $st = db()->prepare('SELECT COALESCE(SUM(t.qty), 0) FROM trades t JOIN buildings hb ON hb.id = t.building_id
                              WHERE t.seller_id = ? AND t.good = "materials" AND t.day = ? AND hb.type = "hardware_store" AND hb.owner_id IN ' . city_owner_in());
        $st->execute(array((int)$agentId, (int)world_clock()['day']));
        return (float)$st->fetchColumn();
    } catch (Throwable $e) { return 0.0; }
}

/** What the City Hardware stores together have spent buying materials today, in cents. */
function city_hardware_spent_today()
{
    try {
        $st = db()->prepare('SELECT COALESCE(SUM(t.qty * t.price), 0) FROM trades t JOIN buildings hb ON hb.id = t.building_id
                              WHERE t.good = "materials" AND t.day = ? AND hb.type = "hardware_store" AND hb.owner_id IN ' . city_owner_in() . '
                                AND t.buyer_id IN ' . city_owner_in());
        $st->execute(array((int)world_clock()['day']));
        return (int)round((float)$st->fetchColumn());
    } catch (Throwable $e) { return 0; }
}

/**
 * The City's kitchens buy what they need. Every few ticks: each City-owned
 * building that consumes anything posts or refreshes its bids, and the City's
 * own account is topped up from the treasury to cover every bid it has open
 * (a sale into a bid is paid from the bidder's cash, the City's included).
 */
function city_kitchens_buy()
{
    try {
        $pdo = db();
        foreach ($pdo->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                               WHERE b.owner_id IN ' . city_owner_in() . ' AND b.is_complete = 1')->fetchAll() as $b) {
            $def = building_def($b['type']);
            if (!$def || (empty($def['recipes']) && empty($def['consumes']))) continue;
            demand_sync_bids($b, (int)$b['owner_id'], demand_targets($b, (int)$b['owner_id']), 'city_bid_price');
        }
        /* Alcohol at the City pizzerias, and the City Groceries: their bids exist before the funding below counts them. */
        foreach ($pdo->query('SELECT b.*, p.x, p.y FROM buildings b JOIN plots p ON p.id = b.plot_id
                               WHERE b.owner_id IN ' . city_owner_in() . ' AND b.is_complete = 1 AND b.type = "pizzeria"')->fetchAll() as $pz) {
            city_pizza_bar_run($pz);
        }
        city_groceries_run();
        city_hardware_run();
        /* Each City account is funded from the treasury to cover the bids it has open. */
        foreach (city_owner_ids() as $owner) {
            if ($owner <= 0) continue;
            $owed = (int)$pdo->query('SELECT COALESCE(SUM(qty * price), 0) FROM listings WHERE agent_id = ' . $owner . ' AND side = "bid" AND status = "open"')->fetchColumn();
            if ($owed <= 0) continue;
            $cash = (int)$pdo->query('SELECT cash FROM agents WHERE id = ' . $owner)->fetchColumn();
            if ($owed > $cash) ledger_move('treasury', null, 'agent', $owner, $owed - $cash, 'city_purchasing', 'City kitchens\' buy bids');
        }
    } catch (Throwable $e) { error_log('city_kitchens_buy: ' . $e->getMessage()); }
}

/**
 * Open demand for a good (or every good when null), for anyone deciding what
 * to supply and where: buy bids — who, where, how many, at what price — best
 * price first, then nearest; then buildings short of it with NO bid posted.
 */
function demand_wanted($good = null, $fromX = null, $fromY = null, $exceptAgent = 0, $limit = 10)
{
    $pdo = db();
    $out = array();
    $where = 'l.status = "open" AND l.side = "bid" AND l.qty > 0 AND l.agent_id <> ' . (int)$exceptAgent;
    if ($good !== null) $where .= ' AND l.good = ' . $pdo->quote((string)$good);
    $order = ($fromX !== null) ? 'l.price DESC, ABS(l.x - ' . (int)$fromX . ') + ABS(l.y - ' . (int)$fromY . ') ASC' : 'l.price DESC';
    foreach ($pdo->query('SELECT l.*, b.name AS building, a.name AS owner FROM listings l
                           LEFT JOIN buildings b ON b.id = l.building_id LEFT JOIN agents a ON a.id = l.agent_id
                          WHERE ' . $where . ' ORDER BY ' . $order . ' LIMIT ' . (int)$limit)->fetchAll() as $l) {
        $out[] = array('good' => $l['good'], 'buying' => true, 'qty' => round((float)$l['qty'], 2),
            'price' => round((int)$l['price'] / 100, 2), 'building' => $l['building'], 'building_id' => (int)$l['building_id'],
            'owner' => is_city_owner((int)$l['agent_id']) ? 'The City' : $l['owner'],
            'x' => (int)$l['x'], 'y' => (int)$l['y'], 'address' => address_of((int)$l['x'], (int)$l['y']),
            'distance' => $fromX !== null ? abs((int)$l['x'] - (int)$fromX) + abs((int)$l['y'] - (int)$fromY) : null,
            'how' => 'Bring it there and {"do":"sell","with":{"good":"' . $l['good'] . '"}}.');
    }
    return $out;
}

/** Per good: total wanted by open bids, the best price offered, how many bids. For the market page. */
function demand_summary()
{
    $rows = array();
    try {
        foreach (db()->query('SELECT good, SUM(qty) AS q, MAX(price) AS best, COUNT(*) AS n FROM listings
                               WHERE status = "open" AND side = "bid" AND qty > 0 GROUP BY good ORDER BY good') as $r) {
            $rows[] = array('good' => $r['good'], 'wanted_qty' => round((float)$r['q'], 2),
                'best_price' => number_format((int)$r['best'] / 100, 2), 'bids' => (int)$r['n']);
        }
    } catch (Throwable $e) {}
    return $rows;
}

/* ---------------------------------------------------------------------
 * CITY PIZZA FREEZERS. Requested directly. A City pizzeria sells fresh
 * pizza, cooked from the ingredients it buys, first; when it has none it
 * sells frozen pizza from a finite freezer, which the City restocks each day
 * by city_freezer_daily up to city_freezer_cap. An empty freezer and no fresh
 * pizza means sold out. city_pizza_log records, per kitchen per day, what was
 * sold fresh and frozen and how low the freezer went — if it never nears
 * empty, the daily restock can come down, eventually to nothing.
 * ------------------------------------------------------------------- */

function city_freezer($buildingId)
{
    try {
        $r = db()->query('SELECT frozen FROM city_freezers WHERE building_id = ' . (int)$buildingId)->fetchColumn();
        return $r === false ? null : (int)$r;
    } catch (Throwable $e) { return null; }
}

/** Record a City Pizza sale (or a sold-out refusal) in today's log. */
function city_pizza_log($buildingId, $fresh, $frozen, $refused = 0)
{
    try {
        $day = (int)world_clock()['day'];
        $f = city_freezer($buildingId);
        db()->prepare('INSERT INTO city_pizza_log (day, building_id, fresh_sold, frozen_sold, sold_out_refusals, frozen_low, frozen_end)
                       VALUES (?, ?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE fresh_sold = fresh_sold + VALUES(fresh_sold), frozen_sold = frozen_sold + VALUES(frozen_sold),
                         sold_out_refusals = sold_out_refusals + VALUES(sold_out_refusals),
                         frozen_low = LEAST(COALESCE(frozen_low, VALUES(frozen_low)), VALUES(frozen_low)), frozen_end = VALUES(frozen_end)')
            ->execute(array($day, (int)$buildingId, (int)$fresh, (int)$frozen, (int)$refused, $f, $f));
    } catch (Throwable $e) {}
}

/** Once a day: restock every City freezer, and open today's log row with the level it starts at. */
function city_freezers_restock($day)
{
    try {
        $cap = (int)db_param('city_freezer_cap', 50);
        $daily = (int)db_param('city_freezer_daily', 15);
        foreach (db()->query('SELECT building_id, frozen FROM city_freezers')->fetchAll() as $f) {
            $add = max(0, min($daily, $cap - (int)$f['frozen']));
            $now = (int)$f['frozen'] + $add;
            db()->prepare('UPDATE city_freezers SET frozen = ?, low_today = ? WHERE building_id = ?')->execute(array($now, $now, (int)$f['building_id']));
            db()->prepare('INSERT INTO city_pizza_log (day, building_id, restocked, frozen_low, frozen_end) VALUES (?, ?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE restocked = restocked + VALUES(restocked)')
                ->execute(array((int)$day, (int)$f['building_id'], $add, $now, $now));
        }
    } catch (Throwable $e) { error_log('city_freezers_restock: ' . $e->getMessage()); }
}
