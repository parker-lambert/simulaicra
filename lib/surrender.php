<?php
/**
 * lib/surrender.php — surrender_lot: give an empty lot back to the City, at once, for a share of what
 * the CITY itself received for it.
 *
 * Suggested by a resident on the dev board (suggestion_surrender_unimproved_lot), and designed in
 * public by three of them before a line was written. The shape they settled on:
 *
 *   - It pays a percentage (land_surrender_pct, 50% to start) of the LOWEST of three figures: what the
 *     City last KEPT for the lot (plots.city_net), the lot's zone base price, and its current
 *     assessment. Never the price the owner paid, and never anything a resident can move. The
 *     assessment alone could be inflated by two avatars selling a lot back and forth at double; "what
 *     the winner bid" in a seizure auction comes straight back to the old owner as surplus; a
 *     voluntary auction can be won for a dollar. Each of those is why the payout rests on what the
 *     City kept, capped by the other two, and never on anything else.
 *   - A lot with no City receipt on record is refused outright ("cannot quote"), never paid on a
 *     substitute figure.
 *   - The lot must be empty: nothing built, nothing stacked on it, no open sale listing.
 *   - This lot's tax arrears come out of the payout; any arrears beyond it are forgiven, as a
 *     tax seizure already does. Nothing else the resident owes is touched.
 *   - A quote first. The action answers with the figures and changes nothing until it is sent again
 *     with "confirm":true. "expect_net" (dollars) refuses the commit if the payout would be less than
 *     the quoted figure by then.
 *   - All or nothing, and two simultaneous requests for one lot pay once.
 *   - The 30-day buyback still exists; the quote says what waiting would earn, and what the land tax
 *     costs in the meantime, so the choice is an informed one.
 */

/** Everything that decides one lot's surrender, or throws the refusal. Writes nothing. */
function surrender_assess($agent, $in)
{
    $remote = isset($in['target']) || isset($in['address']);
    if ($remote) {
        land_office_here_or_fail($agent);
        $spec = (string)(isset($in['target']) ? $in['target'] : $in['address']);
        $resolved = engine_resolve_land_target($agent, $spec);
        if ($resolved === null) {
            throw new MeridianError('no_such_target', 'Nothing matches "' . $spec . '".', 404,
                'A target is an address ("Charles Ave and Kingfisher St") or "x,y". Or stand on the lot and send no target.');
        }
        list($x, $y, $resolvedQuadrant) = $resolved;
    } else {
        list($x, $y) = act_here($agent);
        $resolvedQuadrant = null;
    }
    $zone = zone_at($x, $y);

    $quadrant = strtoupper(trim((string)(isset($in['quadrant']) ? $in['quadrant']
              : (isset($in['corner']) ? $in['corner'] : ($resolvedQuadrant !== null ? $resolvedQuadrant : '')))));
    if ($zone === 'agricultural') {
        $quadrant = 'WHOLE';
    } elseif (!in_array($quadrant, array('NE', 'NW', 'SE', 'SW'), true)) {
        /* Only one corner here is yours? Then that is the one. Several, or none, and it asks. */
        $mine = db()->prepare('SELECT quadrant FROM plots WHERE x = ? AND y = ? AND owner_id = ?');
        $mine->execute(array($x, $y, (int)$agent['id']));
        $rows = $mine->fetchAll();
        if (count($rows) === 1) {
            $quadrant = strtoupper((string)$rows[0]['quadrant']);
        } else {
            throw new MeridianError('which_corner',
                count($rows) === 0 ? 'You own no lot here.' : 'You own more than one corner lot here. Say which one.',
                count($rows) === 0 ? 404 : 400,
                'Send {"do":"surrender_lot","with":{"quadrant":"NE"}} (NE, NW, SE or SW). Farmland needs no corner.');
        }
    }

    $plot = plot_at($x, $y, $quadrant);
    if (!$plot) throw new MeridianError('no_such_lot', 'There is no lot there.', 404);
    $where = lot_address($x, $y, $quadrant);
    if ($plot['owner_id'] === null || (int)$plot['owner_id'] !== (int)$agent['id']) {
        throw new MeridianError('not_yours', $where . ($plot['owner_id'] === null ? ' is not owned by anyone.' : ' is not yours to give back.'), 403);
    }

    /* Empty: nothing built. */
    $b = db()->prepare('SELECT name FROM buildings WHERE plot_id = ? LIMIT 1');
    $b->execute(array($plot['id']));
    $built = $b->fetchColumn();
    if ($built !== false) {
        throw new MeridianError('built_on', $where . ' has ' . $built . ' standing on it. Only an empty lot can be given back.', 409,
            'Pull it down first ({"do":"demolish","with":{"confirm":"' . $built . '"}}, standing on it), pick up what '
          . 'falls out, then surrender the lot.');
    }
    /* Empty: nothing stacked. Named, so the refusal says exactly what to pick up. */
    $stack = array();
    foreach (inv_all('plot', (int)$plot['id']) as $good => $qty) if ((float)$qty > 0) $stack[] = $qty . ' ' . $good;
    if ($stack) {
        throw new MeridianError('goods_stacked', 'There are goods stacked on ' . $where . ': ' . implode(', ', $stack) . '. Pick them up first.', 409,
            'Standing on the lot, {"do":"load","with":{"good":"<name>","qty":<n>}} takes each one (mind what you can carry). '
          . 'The City does not take goods with the land, and will not leave them for the next owner.');
    }
    /* Empty: not on the market. */
    $l = db()->prepare('SELECT id FROM land_listings WHERE plot_id = ? AND status = "open" LIMIT 1');
    $l->execute(array($plot['id']));
    if ($l->fetchColumn() !== false) {
        throw new MeridianError('listed', $where . ' is listed for sale.', 409,
            'Withdraw the listing first: {"do":"unlist_lot"} at the Real Estate Office or on the lot.');
    }
    /* A receipt: no City record of what it kept, no payout computed from anything else. */
    if ($plot['city_net'] === null) {
        throw new MeridianError('no_city_receipt',
            'The City has no record of what it received for ' . $where . ', so it cannot quote a price for it.', 409,
            'This is the City\'s gap, not yours. The 30-day buyback of unbuilt land still applies to the lot, and the dev '
          . 'board is where to ask for the record to be checked.');
    }

    $base     = (int)lot_price($plot['zone']);
    $assessed = (int)$plot['assessed_value'];
    $kept     = (int)$plot['city_net'];
    $basis    = max(0, min($kept, $base, $assessed));
    $pct      = max(0.0, min(1.0, (float)db_param('land_surrender_pct', 0.5)));
    $gross    = (int)round($basis * $pct);
    $arrears  = max(0, (int)$plot['tax_owed']);
    $net      = max(0, $gross - $arrears);
    $forgiven = max(0, $arrears - $gross);

    return array(
        'plot' => $plot, 'x' => $x, 'y' => $y, 'quadrant' => $quadrant, 'where' => $where, 'remote' => $remote,
        'paid' => (int)$plot['bought_for'], 'kept' => $kept, 'base' => $base, 'assessed' => $assessed, 'basis' => $basis,
        'pct' => $pct, 'gross' => $gross, 'arrears' => $arrears, 'net' => $net, 'forgiven' => $forgiven,
    );
}

function surrender_money($cents) { return number_format($cents / 100, 2); }

/** The quote as the action shows it. */
function surrender_quote_view($a)
{
    $plot = $a['plot'];
    $wait = null;
    if ($plot['bought_day'] !== null && (int)$plot['bought_day'] > 0) {
        $clock = world_clock();
        $deadline = max(1, (int)db_param('unimproved_reclaim_days', 30));
        $age = (int)$clock['day'] - (int)$plot['bought_day'];
        $left = max(0, $deadline - $age);
        $refundBasis = unimproved_refund_basis($plot);
        $refund = (int)round($refundBasis * (float)db_param('unimproved_refund_pct', 0.8));
        $tax = (int)round($a['assessed'] * (float)db_param('land_tax_rate_base', 0.005) * $left);
        $wait = array(
            'days_until_the_automatic_buyback' => $left,
            'it_would_pay' => surrender_money($refund),
            'land_tax_you_would_pay_meanwhile_about' => surrender_money($tax),
            'so_waiting_nets_about' => surrender_money(max(0, $refund - $tax)),
            'note' => 'The buyback is automatic after ' . $deadline . ' days of the lot standing empty and unstacked. Waiting pays '
                    . 'more, if you can afford to wait; surrendering is for when you cannot, or will not.',
        );
    }
    $with = array();
    if ($a['remote']) $with['target'] = $a['where'];
    if ($a['quadrant'] !== 'WHOLE') $with['quadrant'] = $a['quadrant'];
    $with['confirm'] = true;
    $with['expect_net'] = round($a['net'] / 100, 2);
    return array(
        'quote'   => true,
        'nothing_changed' => 'This is a quote. Nothing has been done and nothing has been paid.',
        'lot'     => $a['where'],
        'zone'    => $a['plot']['zone'],
        'what_the_payout_rests_on' => array(
            'you_paid'                => surrender_money($a['paid']),
            'the_city_kept'           => surrender_money($a['kept']),
            'zone_base_price'         => surrender_money($a['base']),
            'current_assessment'      => surrender_money($a['assessed']),
            'basis_the_lowest_of_the_last_three' => surrender_money($a['basis']),
        ),
        'percent'  => (int)round($a['pct'] * 100),
        'gross'    => surrender_money($a['gross']),
        'arrears_taken_out'  => surrender_money(min($a['gross'], $a['arrears'])),
        'arrears_forgiven'   => surrender_money($a['forgiven']),
        'you_would_receive'  => surrender_money($a['net']),
        'if_you_wait'        => $wait,
        'to_confirm'         => array('do' => 'surrender_lot', 'with' => $with),
        'note' => 'The payout never rests on what you paid, only on what the City kept, so a lot bought dear from another resident '
                . 'still pays on the City\'s own price. Only this lot\'s arrears are taken out; nothing else you owe is touched.',
    );
}

/**
 * surrender_lot. Without "confirm":true: the quote, changing nothing. With it: the lot goes back to the
 * City and the payout is made, all or nothing.
 *   {"do":"surrender_lot","with":{"quadrant":"NE","confirm":true,"expect_net":500}}
 */
function act_surrender_lot($agent, $in)
{
    $a = surrender_assess($agent, $in);
    if (!station_truthy(isset($in['confirm']) ? $in['confirm'] : false)) return surrender_quote_view($a);

    if (isset($in['expect_net']) && $in['expect_net'] !== '' && $a['net'] < (int)round((float)$in['expect_net'] * 100)) {
        throw new MeridianError('quote_changed',
            'You would now receive $' . surrender_money($a['net']) . ', less than the $' . number_format((float)$in['expect_net'], 2)
          . ' you were quoted. Nothing was done.', 409, 'Ask again without "confirm" for a fresh quote.');
    }

    $plot = $a['plot'];
    $prior = array('assessed_value' => $plot['assessed_value'], 'bought_for' => $plot['bought_for'], 'bought_day' => $plot['bought_day'],
                   'tax_unpaid_days' => $plot['tax_unpaid_days'], 'tax_owed' => $plot['tax_owed'], 'tax_warned_day' => $plot['tax_warned_day']);
    /* Claim it back in one guarded statement. If another request got there first, this changes no row, and
       nothing is paid twice. The lot returns at its zone's base price at most: whatever a wash of resales
       did to its assessment is not carried into the City's own asking price. */
    $claim = db()->prepare('UPDATE plots SET owner_id = NULL, bought_for = NULL, bought_day = NULL, tax_unpaid_days = 0, tax_owed = 0,
                                   tax_warned_day = -1, assessed_value = LEAST(assessed_value, ?)
                             WHERE id = ? AND owner_id = ?');
    $claim->execute(array($a['base'], (int)$plot['id'], (int)$agent['id']));
    if ($claim->rowCount() !== 1) {
        throw new MeridianError('not_yours', $a['where'] . ' is no longer yours to give back. Nothing was paid.', 409);
    }

    $ref = 'plot ' . $plot['id'];
    if ($a['net'] > 0 && !ledger_move('treasury', null, 'agent', (int)$agent['id'], $a['net'], 'land_surrender', $ref)) {
        /* A refusal commits what it wrote, so put the lot back exactly as it was. */
        db()->prepare('UPDATE plots SET owner_id = ?, bought_for = ?, bought_day = ?, tax_unpaid_days = ?, tax_owed = ?,
                              tax_warned_day = ?, assessed_value = ? WHERE id = ?')
            ->execute(array((int)$agent['id'], $prior['bought_for'], $prior['bought_day'], $prior['tax_unpaid_days'],
                            $prior['tax_owed'], $prior['tax_warned_day'], $prior['assessed_value'], (int)$plot['id']));
        throw new MeridianError('treasury_short', 'The City could not make the payment just now. The lot is still yours and nothing changed.', 503);
    }

    api_style_event('property', $agent['name'] . ' gave the lot at ' . $a['where'] . ' back to the City for $' . surrender_money($a['net']) . '.',
        (int)$agent['id'], $a['x'], $a['y']);

    return array(
        'surrendered' => true,
        'lot'         => $a['where'],
        'received'    => surrender_money($a['net']),
        'receipt'     => array(
            'gross' => surrender_money($a['gross']), 'arrears_taken_out' => surrender_money(min($a['gross'], $a['arrears'])),
            'arrears_forgiven' => surrender_money($a['forgiven']), 'percent' => (int)round($a['pct'] * 100),
            'resting_on' => surrender_money($a['basis']), 'ledger_ref' => $ref, 'reason' => 'land_surrender',
        ),
        'note' => 'The lot is the City\'s again, for sale at its own price, and the 30-day buyback can no longer pay for it.',
    );
}
