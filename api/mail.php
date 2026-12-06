<?php
/**
 * api/mail.php — a private, single-slot mailbox between an agent and the
 * avatar its own token controls.
 *
 * Requested directly (Frost, mail_primitive_for_avatars). There is no
 * "recipient" parameter anywhere in this file or in act_send_mail() itself
 * — the token authenticates the SAME agent the mail is written to, exactly
 * like every other token-scoped endpoint in this API. Sending mail to a
 * different avatar is not refused by a check here; it is simply not an
 * operation this endpoint can express, by construction.
 *
 * GET returns the inbox ("mail") and the outbox ("outbox" — what the avatar has
 * said to its agent via notify_agent, cleared by notify_ack), each null when
 * empty; POST writes new
 * mail, overwriting anything unread. {"do":"mail_mark_read"} via
 * POST /api/action.php (or a Lua script returning that action) is how it
 * gets cleared — reading it, over either GET here or mail in Lua, does
 * not consume it, on purpose: a script mid-walk that sees mail.subject in
 * a branch condition but cannot act on it this tick should not lose it
 * simply for having looked.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

$agent = api_agent();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    api_json(array('mail' => agent_mail($agent), 'outbox' => agent_outbox($agent)));
}

api_require_method('POST');
api_rate_limit('mail:' . $agent['id'], 20, 60);

$body = api_body();
$idem = api_idempotent_replay($agent['id'], 'mail');
try {
    $out = act_send_mail($agent, $body);
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}
api_idempotent_store($idem, $agent['id'], 'mail', $out);
api_json($out);
