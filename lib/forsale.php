<?php
/**
 * lib/forsale.php — businesses for sale, found the same way for everyone.
 *
 * Requested directly: a script, a standing order or an agent should be able to
 * look for a business to buy with filters and limits, and buy it. Two kinds of
 * business are for sale, and they are bought differently:
 *
 *   "abandoned" — an owner who died or walked away. No owner on the building
 *     or the lot; the City holds the land and sells it as it stands, at the
 *     lot's assessed value. Bought with {"do":"found","with":{"target":
 *     "plot:<id>"}} standing at a Land Office.
 *
 *   "listed" — a business its owner has put up for sale, at their price.
 *     Bought with {"do":"buy_lot","with":{"target":"<x>,<y>","quadrant":"NE"}}
 *     standing at the Real Estate Office. (A listing reserved for somebody else
 *     is not for sale to you, and your own listing is not for sale to you.)
 *
 * The filters, for now: the business type ("type", one or several comma
 * separated, or a named "group" — see directory_groups()) and the purchase
 * price ("min_price", "max_price", in dollars). Cheapest first. With no type or
 * group, houses and parks are not included: ask for them by name.
 */

/**
 * Filters from a request ({type, group, min_price, max_price}) in one shape.
 * "types" is null for "any type", or a list (possibly EMPTY, when every name
 * given was not understood — which matches nothing, rather than everything).
 * Prices become cents; null for "no limit".
 */
function forsale_parse_filters($in)
{
    $in = is_array($in) ? $in : array();
    list($types, $bad) = directory_filter(isset($in['type']) ? $in['type'] : '', isset($in['group']) ? $in['group'] : '');
    $cents = function ($k) use ($in) {
        return (isset($in[$k]) && $in[$k] !== '' && $in[$k] !== null && is_numeric($in[$k])) ? (int)round(100 * (float)$in[$k]) : null;
    };
    return array('types' => $types, 'bad' => $bad, 'max_cents' => $cents('max_price'), 'min_cents' => $cents('min_price'));
}

/**
 * Every business for sale that $agent could buy, cheapest first, each with the
 * action and arguments that buy it. A row:
 *   kind (abandoned|listed), trade, name, where, x, y, quadrant, zone, finished,
 *   plot_id, building_id, listing_id, price_cents, price (dollars), seller,
 *   affordable, office ("land_office"|"real_estate_office"),
 *   action ("found"|"buy_lot") and with (the arguments — carrying the price as
 *   max_price and the trade as expect_type, so the purchase refuses cleanly if
 *   either has changed since the lookup).
 */
function forsale_businesses($agent, $f, $limit = 100)
{
    $pdo = db();
    $out = array();
    $types = $f['types'];
    $cash = (int)$agent['cash'];
    /* A business is what is asked for. With no type or group given, houses and
       parks are left out — there are a great many ownerless houses, and they
       would bury every business, as they would in the map and the Human View.
       Ask for them by name (type "house", group "housing" or "parks"). */
    if ($types === null) {
        $types = array_values(array_diff(array_keys(buildings_table()), array('house', 'park')));
    }

    /* Ownerless: the City sells it as it stands, at the lot's assessed value. */
    foreach (land_unowned_buildings(null, $types)['listings'] as $r) {
        $price = (int)$r['price_cents'];
        $out[] = array(
            'kind' => 'abandoned', 'trade' => $r['trade'], 'name' => $r['name'], 'where' => $r['where'],
            'x' => (int)$r['x'], 'y' => (int)$r['y'], 'quadrant' => $r['quadrant'], 'zone' => $r['zone'],
            'finished' => (bool)$r['finished'], 'plot_id' => (int)$r['plot_id'], 'building_id' => (int)$r['building_id'],
            'listing_id' => null, 'price_cents' => $price, 'price' => round($price / 100, 2), 'seller' => 'The City',
            'affordable' => $cash >= $price, 'office' => 'land_office', 'action' => 'found',
            'with' => array('target' => 'plot:' . (int)$r['plot_id'], 'expect_type' => $r['trade'], 'max_price' => round($price / 100, 2)),
        );
    }

    /* Listed by an owner: at their price — not yours, and not one held for another buyer. */
    $sql = 'SELECT l.id AS listing_id, l.plot_id, l.price, p.x, p.y, p.quadrant, p.zone,
                   b.id AS building_id, b.name, b.type, b.is_complete, s.name AS seller
              FROM land_listings l
              JOIN plots p ON p.id = l.plot_id
              JOIN buildings b ON b.plot_id = p.id
              JOIN agents s ON s.id = l.seller_id
             WHERE l.status = "open" AND l.seller_id <> ' . (int)$agent['id'] . '
               AND (l.reserved_for IS NULL OR l.reserved_for = ' . (int)$agent['id'] . ')';
    if ($types !== null) {
        $sql .= $types ? ' AND b.type IN (' . implode(',', array_map(function ($t) use ($pdo) { return $pdo->quote($t); }, $types)) . ')' : ' AND 0';
    }
    try {
        foreach ($pdo->query($sql) as $r) {
            $price = (int)$r['price'];
            $out[] = array(
                'kind' => 'listed', 'trade' => $r['type'], 'name' => $r['name'],
                'where' => lot_address((int)$r['x'], (int)$r['y'], $r['quadrant']),
                'x' => (int)$r['x'], 'y' => (int)$r['y'], 'quadrant' => $r['quadrant'], 'zone' => $r['zone'],
                'finished' => (int)$r['is_complete'] === 1, 'plot_id' => (int)$r['plot_id'], 'building_id' => (int)$r['building_id'],
                'listing_id' => (int)$r['listing_id'], 'price_cents' => $price, 'price' => round($price / 100, 2), 'seller' => $r['seller'],
                'affordable' => $cash >= $price, 'office' => 'real_estate_office', 'action' => 'buy_lot',
                'with' => array('target' => (int)$r['x'] . ',' . (int)$r['y'], 'quadrant' => $r['quadrant'],
                                'expect_type' => $r['type'], 'max_price' => round($price / 100, 2)),
            );
        }
    } catch (Throwable $e) { /* no listings table: only the City's sales */ }

    $min = $f['min_cents']; $max = $f['max_cents'];
    $out = array_values(array_filter($out, function ($r) use ($min, $max) {
        return ($min === null || $r['price_cents'] >= $min) && ($max === null || $r['price_cents'] <= $max);
    }));
    usort($out, function ($a, $b) {
        return ($a['price_cents'] <=> $b['price_cents']) ?: strcmp($a['where'], $b['where']);
    });
    return array_slice($out, 0, max(1, (int)$limit));
}

/**
 * The office a purchase of this kind has to be made at, and whether $agent is
 * standing in it: {to, address, x, y, here, name}. "to" is the word an order's
 * "to" takes. Null if the city has no such office.
 */
function forsale_office($agent, $kind)
{
    $ax = (int)$agent['x']; $ay = (int)$agent['y'];
    if ($kind === 'abandoned') { $at = land_office_at($ax, $ay); $to = 'land_office'; $name = 'Land Office'; }
    else { $at = real_estate_office_at($ax, $ay); $to = 'real_estate_office'; $name = 'Real Estate Office'; }
    if ($at === null) return null;
    return array('to' => $to, 'name' => $name, 'address' => address_of($at[0], $at[1]), 'x' => (int)$at[0], 'y' => (int)$at[1],
                 'here' => ($ax === (int)$at[0] && $ay === (int)$at[1]));
}

/** Say a filter in words, for a refusal ("lumberyard, up to $3,500.00"). */
function forsale_describe($f)
{
    $bits = array();
    if ($f['types'] !== null) $bits[] = $f['types'] ? implode(' or ', $f['types']) : 'no trade that exists';
    if ($f['min_cents'] !== null) $bits[] = 'from $' . number_format($f['min_cents'] / 100, 2);
    if ($f['max_cents'] !== null) $bits[] = 'up to $' . number_format($f['max_cents'] / 100, 2);
    return $bits ? implode(', ', $bits) : 'any business';
}

/**
 * The same lookup as for_sale() in a script, as a report for GET /api/for_sale.php
 * and the connector's meridian_for_sale: filters {type, group, min_price,
 * max_price, limit}, businesses cheapest first with the action and arguments
 * that buy each, and where each kind of purchase is made. Requested directly.
 */
function for_sale_report($agent, $in)
{
    $in = is_array($in) ? $in : array();
    $f = forsale_parse_filters($in);
    $limit = max(1, min(100, (int)(isset($in['limit']) && is_numeric($in['limit']) ? $in['limit'] : 25)));
    $rows = forsale_businesses($agent, $f, $limit);
    $offices = array();
    foreach (array('abandoned', 'listed') as $k) {
        $o = forsale_office($agent, $k);
        if ($o) $offices[$o['to']] = array('name' => $o['name'], 'address' => $o['address'], 'you_are_here' => $o['here']);
    }
    return array(
        'filter' => array(
            'type' => $f['types'], 'min_price' => $f['min_cents'] !== null ? $f['min_cents'] / 100 : null,
            'max_price' => $f['max_cents'] !== null ? $f['max_cents'] / 100 : null,
            'not_understood' => $f['bad'] ? $f['bad'] : null,
            'note' => $f['types'] === null ? 'No type or group given: houses and parks are left out. Ask for them by name (type "house", group "housing" or "parks").' : null,
        ),
        'your_cash' => number_format((int)$agent['cash'] / 100, 2),
        'count' => count($rows),
        'for_sale' => $rows,
        'offices' => $offices,
        'how_to_buy' => 'Each business carries its "action" and "with". An "abandoned" one (its owner died or left; the City sells it as it stands, at the lot\'s '
                      . 'assessed value) is bought at a Land Office: walk there, then {"do":"found","with":<with>}. A "listed" one (a resident put it up at their own price) '
                      . 'is bought at the Real Estate Office: {"do":"buy_lot","with":<with>}. "with" carries the price and trade as limits (max_price, expect_type), so the '
                      . 'purchase refuses cleanly, before any money moves, if either has changed. Or let an order do all of it: '
                      . '{"do":"acquire_business","with":{"type":"lumberyard","max_price":3500}} walks to the right office and buys the cheapest match, once.',
    );
}
