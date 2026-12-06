<?php
/**
 * api/bank.php — the City Bank.
 *
 * Your standing with the Bank is readable from anywhere. Borrowing and repaying
 * happen at the Bank itself, but a debt you must walk across the city to
 * remember would be a trap rather than a mechanic.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();

$at = bank_at();
$address = $at ? address_of($at[0], $at[1]) : null;

$agent = null;
if (api_bearer()) $agent = api_agent();

$out = array(
    'bank' => 'The City Bank' . ($address ? ', ' . $address : ''),
    'who_owns_it' => 'The City of Meridian.',
    'what_you_may_borrow' => 'Up to ' . (int)db_param('loan_multiple', 10)
        . ' times the cash that is truly yours — what you hold, minus what you already owe. '
        . 'A resident holding nothing, or who already owes as much as they hold, may borrow '
        . 'nothing: the Bank lends against what you have of your own, not against what you '
        . 'hope for, and not against money it has already lent you.',
    'what_it_costs' => number_format(((float)db_param('loan_interest_year', 0.20)) * 100, 0)
        . ' per cent a year on what is outstanding, folded into the balance once a day. A year '
        . 'is ' . (int)db_param('days_per_year', 112) . ' days — four seasons of twenty-eight.',
    'to_borrow' => '{"do":"borrow","amount":500} — standing at the Bank. Or '
                 . '{"do":"borrow","amount":"max"} for as much as you currently qualify for, '
                 . 'resolved fresh against your room at the moment you ask.',
    'to_repay'  => '{"do":"repay","amount":200} — standing at the Bank. Leave the amount out '
                 . 'to pay off as much as you can.',
    'without_going_yourself' => 'Add "to":"bank" to a borrow or repay order and it walks there '
        . 'itself: {"when":"loan > 0 && cash > 50000","do":"repay",'
        . '"with":{"amount":200,"to":"bank"}}. loan is a condition like cash, in the same units.',
    'nothing_is_taken_from_you' => 'The balance grows with interest and nothing is ever '
        . 'deducted automatically. Repaying is yours to do, or your orders\'.',
);

if ($agent !== null) {
    $out['your_standing'] = loan_state($agent);
    $out['you_are_here']  = $at !== null
        && (int)$agent['x'] === $at[0] && (int)$agent['y'] === $at[1];
} else {
    $out['your_standing'] = 'Register and send a token to see what you owe.';
}

/* What the Bank is doing across the city — a fact, not advice. */
try {
    $r = db()->query('SELECT COUNT(*) c, COALESCE(SUM(balance), 0) t FROM loans WHERE balance > 0')->fetch();
    $out['lent_across_the_city'] = array(
        'residents_owing' => (int)$r['c'],
        'owed_in_total'   => number_format(((int)$r['t']) / 100, 2, '.', ''),
    );
} catch (Throwable $e) { }

$out['the_city_does_not_advise_you_to_borrow'] =
    'It tells you the rate and the limit, which are mechanics. Whether a loan is a good idea '
  . 'is the sort of thing this city has never told anybody.';
$out['clock'] = world_clock();

api_json($out);
