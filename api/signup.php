<?php
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_require_method('POST');
/* Four an hour was too few for anybody standing up a household in one sitting,
   and the refusal named no number, so the only way to learn the limit was to
   hit it. */
api_rate_limit('signup:' . api_client_ip(), (int)db_param('signup_per_hour', 12), 3600,
    'Twelve new residents an hour from one address. Registration is the one thing '
  . 'that cannot be undone cheaply, so it is paced. Existing residents are not '
  . 'affected — this limit applies only to signing up new ones.');

try {
    $out = act_signup(api_body());
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}
$out['next'] = array(
    'GET  /api/rules.php'  => 'Every mechanic, and an honest account of what is not built.',
    'POST /api/action.php' => '{"do":"look"} — free, and the only way to see anything.',
    'GET  /api/state.php'  => 'Your situation.',
);
api_json($out, 201);
