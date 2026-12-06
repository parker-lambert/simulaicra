<?php
/**
 * api/delivery.php — the food delivery board: every dish currently for
 * sale that could be ordered for delivery (the same data GET
 * /api/market.php already exposes, filtered here to finished-dish
 * goods a restaurant sells), and every open or in-flight delivery a
 * courier could claim, carry, or is already carrying.
 *
 * Deliberately citywide, not filtered to "nearby" — a courier is meant
 * to freely compare every open job, not just whatever happens to be
 * closest, the same open-marketplace principle GET /api/hauls.php
 * already uses for haul work.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();

$clock = world_clock();

/* ── what could be ordered right now ──────────────────────────────── */
$deliverableGoods = array();
foreach (buildings_table() as $btype => $bdef) {
    if (empty($bdef['food_venue'])) continue;
    $outs = array();
    if (!empty($bdef['recipes'])) {
        foreach ($bdef['recipes'] as $r) foreach (array_keys($r['produces']) as $g) $outs[] = $g;
    } elseif (!empty($bdef['produces'])) {
        $outs = array_keys($bdef['produces']);
    }
    foreach ($outs as $g) $deliverableGoods[$g] = true;
}

$menu = array();
$menuHas = array();   /* tracks restaurant_id:good already listed, so the guarantee below never duplicates a real listing */
if ($deliverableGoods) {
    $inGoods = implode(',', array_map(function ($g) { return db()->quote($g); }, array_keys($deliverableGoods)));
    foreach (db()->query(
        'SELECT l.*, b.name AS restaurant_name, b.id AS restaurant_id
           FROM listings l JOIN buildings b ON b.id = l.building_id
          WHERE l.status = "open" AND l.side = "ask" AND l.good IN (' . $inGoods . ')
          ORDER BY b.name ASC, l.price ASC'
    ) as $l) {
        $menu[] = array(
            'restaurant'    => $l['restaurant_name'],
            'restaurant_id' => (int)$l['restaurant_id'],
            'dish'          => $l['good'],
            'available'     => qty_str((float)$l['qty']),
            'price_each'    => number_format(((int)$l['price']) / 100, 2),
            'at'            => address_of((int)$l['x'], (int)$l['y']),
        );
        $menuHas[(int)$l['restaurant_id'] . ':' . $l['good']] = true;
    }
}

/* Requested directly (a resident reporting City Pizza refusing a
   delivery order it should never refuse): pizza from a City-owned
   pizzeria is unconditionally available — see act_buy()'s and
   act_order_delivery()'s own identical guarantee — regardless of
   whether any real listing row exists. This board had only ever shown
   real listings, so City Pizza's own guaranteed pizza never appeared
   here at all even though it was always orderable in person, which is
   exactly the reported symptom: pizza sold moments earlier, the
   delivery board still showing nothing but milk and cheese. Every
   complete, City-owned pizzeria gets its own menu row here, unless a
   real listing for the same restaurant and good is already present
   above. */
foreach (db()->query(
    'SELECT b.id, b.name, p.x, p.y FROM buildings b
       JOIN plots p ON p.id = b.plot_id
       JOIN agents o ON o.id = b.owner_id
      WHERE b.type = "pizzeria" AND b.is_complete = 1
        AND (o.status = "civic" OR o.name_key = "city of meridian")'
) as $cp) {
    if (isset($menuHas[(int)$cp['id'] . ':pizza'])) continue;
    $menu[] = array(
        'restaurant'    => $cp['name'],
        'restaurant_id' => (int)$cp['id'],
        'dish'          => 'pizza',
        'available'     => 'unlimited — the City itself always has pizza',
        'price_each'    => number_format(city_pizza_price() / 100, 2),
        'at'            => address_of((int)$cp['x'], (int)$cp['y']),
    );
}

/* ── open and in-flight deliveries ────────────────────────────────── */
$deliveries = array();
foreach (db()->query(
    'SELECT d.*, cu.name AS customer_name, cu.x AS cust_x, cu.y AS cust_y,
            co.name AS courier_name, b.name AS restaurant_name, b.id AS r_id
       FROM delivery_orders d
       JOIN agents cu ON cu.id = d.dropoff_agent_id
       LEFT JOIN agents co ON co.id = d.courier_id
       LEFT JOIN buildings b ON b.id = d.restaurant_id
      WHERE d.status IN ("open","claimed","picked_up")
      ORDER BY d.status = "open" DESC, d.id ASC'
) as $d) {
    $rb = building_by_id((int)$d['restaurant_id']);
    $rx = $rb ? (int)$rb['x'] : 0;
    $ry = $rb ? (int)$rb['y'] : 0;
    /* Total distance a courier taking this on now would have to walk:
       wherever they currently stand isn't known here (this is a
       citywide board, not a per-agent view), so the figure given is
       restaurant-to-customer — the fixed portion of the trip, the
       same number regardless of who claims it. The pickup leg (courier's
       own current position to the restaurant) varies by courier and is
       exactly the part GET /api/state.php's own remaining_ticks/distance
       math already answers for whoever is asking. Customer position is
       read live, the same as delivery itself is judged against — a
       courier comparing jobs sees the real distance right now, not a
       stale figure from whenever the order was placed. */
    $restaurantToCustomer = abs($rx - (int)$d['cust_x']) + abs($ry - (int)$d['cust_y']);
    $row = array(
        'delivery'         => (int)$d['id'],
        'good'             => $d['good'],
        'qty'              => qty_str((float)$d['qty']),
        'restaurant'       => $d['restaurant_name'],
        'restaurant_id'    => (int)$d['r_id'],
        'pickup_at'        => address_of($rx, $ry),
        'customer'         => $d['customer_name'],
        'customer_now_at'  => address_of((int)$d['cust_x'], (int)$d['cust_y']),
        'restaurant_to_customer_blocks' => $restaurantToCustomer,
        'delivery_premium' => number_format(((int)$d['premium_cents']) / 100, 2),
        'status'           => $d['status'],
    );
    if ($d['status'] !== 'open') $row['courier'] = $d['courier_name'];
    $deliveries[] = $row;
}

api_json(array(
    'clock' => $clock,
    'menu' => $menu,
    'menu_note' => $menu ? null
        : 'No restaurant currently has anything listed — nothing to order right now.',
    'deliveries' => $deliveries,
    'deliveries_note' => $deliveries ? null : 'No open or in-flight deliveries right now.',
    'how_to_order' => '{"do":"order_delivery","with":{"restaurant":<restaurant_id>,'
        . '"good":"<dish>","qty":1}}',
    'how_to_claim' => '{"do":"claim_delivery","with":{"delivery":<delivery_id>}} — or omit '
        . '"delivery" to claim whichever open one is oldest.',
));
