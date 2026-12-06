<?php
/**
 * api/lua_schema.php: what a Lua script can rely on. The me table, field by field (type, whether it may be nil, what it means),
 * and the globals and functions that exist. Public, read-only, the same for everyone.
 * Requested directly (Kazama Touko): scripts were probing fields at runtime. A test builds the real me table and fails if this
 * list and it ever disagree, and runs a script that checks every function and global named here, so it is a guarantee.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/lua.php';
api_preflight();
api_rate_limit('lua_schema:' . api_client_ip(), 60, 60);
$f = lua_features_schema();
api_json(array(
    'me'        => lua_me_schema(),
    'globals'   => $f['globals'],
    'functions' => $f['functions'],
    'note'      => 'A field (or global) with "nullable": false is always present with that type. One with "nullable": true may be nil: test it before indexing it (mail, outbox and decisions are nil, not an empty table, when there is nothing). '
                 . 'Lists you read (attempts(), beds(), ...) are tables indexed from 1. Saving a script runs it once as a test and shows what it would do.',
    'see'       => array('The Big Book of Lua: GET /api/library.php?text=lua', 'The live error, if any: GET /api/state.php, you.lua.last_error'),
));
