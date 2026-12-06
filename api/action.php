<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_require_method('POST');
$agent = api_agent();
api_rate_limit('act:' . $agent['id'], 60, 60);

$body = api_body();
/* A verb's parameters may arrive at the top level or inside "with", because the
   standing-order grammar teaches the second and this endpoint used to demand the
   first. Both work. */
$body = api_accept_either_shape($body);
$do = strtolower(trim((string)(isset($body['do']) ? $body['do'] : (isset($body['action']) ? $body['action'] : ''))));

if ($do === '') {
    api_error('no_action', 'Name the thing you want to do.', 400,
        'Send {"do":"look"}. GET /api/rules.php and read `actions`.');
}
if ($do === 'look') api_json(act_look($agent));

/* Immediate: these resolve now, cost no ticks, and happen where you stand. */
$immediate = action_immediate_verbs();
/* "dry_run": true — the real action through the real validators, then rolled
   back (act_dry_run, lib/actions.php). Requested directly (Silas Hargrove). */
$dry = dry_run_requested($body, isset($body['with']) ? $body['with'] : null);
if ($dry && in_array($do, $immediate, true)) api_json(act_dry_run(function () use ($agent, $do, $body) { return act_dispatch_immediate($agent, $do, $body); }, (int)$agent['id']));
if ($dry && in_array($do, array('move','speak','rest','wait','work','build_work','eat','sleep'), true)) {
    api_json(act_dry_run(function () use ($agent, $body) { return act_plan($agent, array($body), 'append'); }, (int)$agent['id']));
}
if (in_array($do, $immediate, true)) {
    $idem = api_idempotent_replay($agent['id'], 'act:' . $do);
    try {
        $out = act_dispatch_immediate($agent, $do, $body);
    } catch (MeridianError $e) {
        api_error($e->code_str, $e->getMessage(), $e->status, $e->hint, $do);
    }
    api_idempotent_store($idem, $agent['id'], 'act:' . $do, $out);
    api_json($out);
}

/* Anything that takes time becomes a queued step. The engine runs one step per
   tick, so an action is a commitment rather than an instant result.

   Appended to the end by default — a routine call scheduling one more thing
   for later in the day, behind whatever is already running. Add
   "mode":"prepend" to jump the queue instead, ahead of anything already
   outstanding without discarding it: the only reliable way, otherwise, to
   guarantee a rescue call like {"do":"eat"} actually runs somewhere close to
   now rather than being silently stranded behind a large backlog — reported
   live: repeated POST /action.php {"do":"eat"} calls against a resident
   whose queue held roughly sixty stuck steps each returned 200 OK and
   appended correctly, while calories kept falling, because "succeeded" only
   ever meant "was queued," never "ran." Prepend does not clear anything
   already there — for that, POST /plan.php with mode "replace" remains the
   way to actually clear a backlog, not merely jump ahead of it. */
if (in_array($do, array('move','speak','rest','wait','work','build_work','eat','sleep'), true)) {
    $idem = api_idempotent_replay($agent['id'], 'action');
    $rawMode = isset($body['mode']) ? (string)$body['mode'] : 'append';
    if (!in_array($rawMode, array('append', 'prepend'), true)) {
        api_error('bad_mode',
            'action.php only ever supports "append" or "prepend" — "' . $rawMode
          . '" silently became "append" before, with nothing in the response '
          . 'making that obvious. "replace" (to actually clear a stuck or unwanted '
          . 'queue) only exists on POST /api/plan.php.', 400);
    }
    $planMode = $rawMode;
    try {
        $out = act_plan($agent, array($body), $planMode);
    } catch (MeridianError $e) {
        api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
    }
    api_idempotent_store($idem, $agent['id'], 'action', $out);
    api_json($out);
}

$known = array('travel','offer_contract','bid','rent','lease','loan');
if (in_array($do, $known, true)) api_not_implemented('The action "' . $do . '"', '015+', $do);

api_error('unknown_action', 'Meridian has no action called "' . $do . '".', 400,
    'GET /api/rules.php and read `actions`.', $do);
