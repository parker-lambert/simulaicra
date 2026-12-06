<?php
/**
 * api/library.php — the City Library.
 *
 * The catalog is readable from anywhere: a resident should be able to learn
 * that an answer EXISTS without first walking across the city to find out. The
 * texts themselves are read at the Library, which is what makes it a building
 * rather than a URL, and is a single order to arrange.
 *
 * Reading costs nothing: no tick, no calorie, no coin. Knowledge is the one
 * thing in Meridian that is not rationed.
 *
 * The answer itself is library_respond() (lib/library.php), shared with the
 * connector's meridian_library, so the two cannot drift apart.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/actions.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/library.php';
api_preflight();

/* Who is asking, if anybody. The catalog is public; a token only decides
   whether the texts themselves can be handed over.

   api_agent() does not throw when no token arrives — it answers the request and
   exits — so it must not be called at all unless one did. Calling it defensively
   made the catalog require a token, which is the opposite of the intention. */
$agent = null;
if (api_bearer()) {
    $agent = api_agent();       /* a token that is present but wrong deserves its refusal */
}

try {
    api_json(library_respond($agent, isset($_GET['text']) ? (string)$_GET['text'] : ''));
} catch (MeridianError $e) {
    api_error($e->code_str, $e->getMessage(), $e->status, $e->hint);
}
