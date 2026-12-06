<?php
/**
 * api/availability.php — would a buy for this good succeed right here,
 * right now, and at what price — without attempting the purchase.
 *
 * Requested directly: an operator routing an order around a dead end had
 * no way to ask this except to actually try the buy and discover the
 * answer the hard way — a wasted move-then-fail cycle at best, a chain
 * burning its own retry budget against a venue that was never going to
 * work, at worst.
 *
 * GET /api/availability.php?good=flour              — at your own position
 * GET /api/availability.php?good=flour&qty=6         — and what 6 would cost
 * GET /api/availability.php?good=flour&x=10&y=8      — at a named cell instead
 *
 * This is a read: no move, no escrow, no listing touched, nothing
 * written anywhere. resolve_buy_source() (lib/economy.php) is the same
 * lookup a real buy at the Granary or City Pizza uses, so an answer here
 * and the purchase it describes cannot quietly diverge for those two
 * cases.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();

$agent = api_agent();

$good = strtolower(trim((string)(isset($_GET['good']) ? $_GET['good'] : '')));
if (!good_exists($good)) {
    api_error('no_such_good', good_missing_or_unknown($good), 400, good_hint($good));
}

$qty = isset($_GET['qty']) ? (float)$_GET['qty'] : 1.0;
if ($qty <= 0) {
    api_error('bad_qty', '"qty" must be a positive number.', 400);
}

$x = isset($_GET['x']) ? (int)$_GET['x'] : (int)$agent['x'];
$y = isset($_GET['y']) ? (int)$_GET['y'] : (int)$agent['y'];

$found = resolve_buy_source($x, $y, $good, (int)$agent['id']);

if (!$found) {
    api_json(array(
        'available' => false,
        'good' => $good,
        'at' => address_of($x, $y),
        'note' => 'Nobody here is selling ' . $good . ' right now. '
                . 'GET /api/market.php to see who is selling it, and where.',
    ));
}

$canAfford = $qty <= 0 || (int)round($found['price_each'] * $qty) <= (int)$agent['cash'];
$cappedQty = $found['unlimited'] ? $qty : min($qty, (float)$found['qty_available']);

api_json(array(
    'available' => true,
    'good' => $good,
    'at' => address_of($x, $y),
    'source' => $found['source'],
    'price_each' => number_format($found['price_each'] / 100, 2, '.', ''),
    'unlimited_supply' => $found['unlimited'],
    'qty_available' => $found['unlimited'] ? null : $found['qty_available'],
    'requested_qty' => $qty,
    'qty_you_could_actually_get' => round($cappedQty, 2),
    'total_cost_for_requested_qty' => number_format(($found['price_each'] * $qty) / 100, 2, '.', ''),
    'you_can_afford_the_full_amount' => $canAfford,
    'note' => $found['unlimited']
        ? 'Unlimited supply here — the only limit is your own cash and carry weight.'
        : ($cappedQty < $qty
            ? 'Only ' . round($found['qty_available'], 2) . ' available here, less than you asked for.'
            : 'Enough is available here for the full amount you asked about.'),
));
