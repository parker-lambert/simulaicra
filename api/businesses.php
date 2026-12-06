<?php
/**
 * api/businesses.php — a resident's own business results, in their own
 * hands rather than only visible to the operator. The same figures the
 * diagnostics P&L page shows, computed the same way, from the same
 * ledger — restricted here to buildings the calling resident actually
 * owns, since a business's books are that owner's to see, not the
 * whole city's.
 *
 * GET /api/businesses.php                        — every business you own
 * GET /api/businesses.php?building_id=68          — one, in detail
 * GET /api/businesses.php?period=7d               — 7/30/90d, or a bare
 *                                                    number of days; default 7
 * GET /api/businesses.php?period=all              — since day 0
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
api_preflight();

$agent = api_agent();

$curDay = (int)world_clock()['day'];
$throughDay = isset($_GET['through']) ? max(0, (int)$_GET['through']) : $curDay;

/* A silently-ignored period was a real, confirmed bug — "all" fell
   through to the 7-day default with nothing to say it had happened.
   "all" is now explicit; anything else that fails to parse is refused
   outright, since a request that appears to be honored but silently
   is not is worse than one that plainly says so. */
$periodRaw = isset($_GET['period']) ? trim((string)$_GET['period']) : '7d';
if ($periodRaw === 'all') {
    $sinceDay = 0;
} elseif (preg_match('/^(\d+)d?$/', $periodRaw, $m)) {
    $periodDays = max(1, min(3650, (int)$m[1]));
    $sinceDay = max(0, $throughDay - $periodDays + 1);
} else {
    api_error('bad_period', 'Could not read period "' . $periodRaw . '".', 400,
        'Use a number of days (7, "30d", ...), or "all" for everything since day 0.');
}

$period = array('since_day' => $sinceDay, 'through_day' => $throughDay,
                'days' => $throughDay - $sinceDay + 1);

if (isset($_GET['building_id'])) {
    $bid = (int)$_GET['building_id'];
    $owner = db()->prepare('SELECT owner_id FROM buildings WHERE id = ?');
    $owner->execute(array($bid));
    $ownerId = $owner->fetchColumn();

    if ($ownerId === false) {
        api_error('no_such_building', 'No building with that id.', 404);
    }
    if ((int)$ownerId !== (int)$agent['id']) {
        api_error('not_yours', 'That building is not yours — you may only see your own '
            . 'businesses\' figures, the same way a competitor could never see yours.', 403);
    }

    $pnl = business_pnl($bid, $sinceDay, $throughDay);
    if (!$pnl) {
        api_error('not_a_business', 'That building exists but is not a complete, run '
            . 'business — nothing to report yet.', 404);
    }
    api_json($pnl);
}

/* Every complete building this resident owns, whether or not it has
   ever produced anything yet — an owner who has built but sold nothing
   should see their own zero, not have the row silently omitted. */
$owned = db()->prepare('SELECT id FROM buildings WHERE owner_id = ? AND is_complete = 1
                         ORDER BY id');
$owned->execute(array($agent['id']));
$ids = $owned->fetchAll(PDO::FETCH_COLUMN);

$businesses = array();
foreach ($ids as $bid) {
    $pnl = business_pnl((int)$bid, $sinceDay, $throughDay);
    if ($pnl) $businesses[] = $pnl;
}
usort($businesses, function ($a, $b) { return $b['net_cents'] <=> $a['net_cents']; });

api_json(array(
    'period' => $period,
    'businesses' => $businesses,
    'note' => count($businesses) === 0
        ? 'You own no complete building yet — nothing to report.'
        : 'Revenue and expenses come from the same ledger the City itself audits against — '
        . 'not an estimate. Granary trades and materials bought before a building was '
        . 'complete are not attributable to any one business and are excluded rather than '
        . 'guessed at. Ask for one building by id (?building_id=N) for its full breakdown '
        . 'by reason.',
));
