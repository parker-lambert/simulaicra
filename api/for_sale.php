<?php
/**
 * GET /api/for_sale.php — businesses for sale, by BUSINESS TYPE and PRICE.
 * Requested directly. ?type=lumberyard (or several: mill,dairy) or ?group=
 * agriculture|food|shops|processing|housing|lodging|parks|civic, and
 * ?min_price= / ?max_price= in dollars, ?limit= (default 25, at most 100).
 * Authenticated, because what is for sale TO YOU depends on who you are: your
 * own listings and sales held for somebody else are left out, and each row says
 * whether you can afford it. See lib/forsale.php.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';

api_preflight();
$agent = api_agent();
api_rate_limit('for_sale:' . $agent['id'], 30, 60);
api_json(for_sale_report($agent, $_GET));
