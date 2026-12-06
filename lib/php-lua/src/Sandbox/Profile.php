<?php

declare(strict_types=1);

namespace PhpLua\Sandbox;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Stdlib\BaseLib;
use PhpLua\Stdlib\IoLib;
use PhpLua\Stdlib\MathLib;
use PhpLua\Stdlib\OsLib;
use PhpLua\Stdlib\StringLib;
use PhpLua\Stdlib\TableLib;
use PhpLua\Stdlib\Utf8Lib;

/**
 * A standard-library registration profile.
 *
 * The profile decides WHICH libraries an interpreter exposes, and is the single
 * security gate between untrusted Lua and the host. The default is {@see self::Sandboxed}
 * so that a plain `new Lua()` is safe to point at user-supplied code.
 *
 * What each profile installs:
 *
 *  - Sandboxed (default, for UNTRUSTED code): the base library, plus the
 *    string, table, math and utf8 libraries. It deliberately omits the `os`
 *    and `io` libraries entirely — there is no filesystem access, no process
 *    control (`os.exit`/`os.execute`), no environment leakage (`os.getenv`),
 *    and no clock/locale side channels. Every base-library function this
 *    interpreter ships is itself safe (it has no `load`/`loadstring`/
 *    `loadfile`/`dofile`/`require`/`collectgarbage`), so the base library is
 *    registered in full: `_G`, `_VERSION`, `print` (routed through the
 *    interpreter's output, so it honors any output cap), `type`, `tostring`,
 *    `tonumber`, `pairs`, `ipairs`, `next`, `select`, `error`, `assert`,
 *    `pcall`, `xpcall`, `rawget`, `rawset`, `rawequal`, `rawlen`,
 *    `setmetatable`, `getmetatable` and `unpack` are all present.
 *
 *  - Trusted (for the HOST's own scripts): everything Sandboxed installs PLUS
 *    the `os` and `io` libraries. This is today's full standard library and is
 *    NOT safe for untrusted input.
 */
enum Profile
{
    /** Safe-by-default: no os, no io. For untrusted, user-supplied Lua. */
    case Sandboxed;

    /** Full standard library, including os and io. For the host's own scripts. */
    case Trusted;

    /**
     * Register exactly the libraries this profile permits into the interpreter.
     *
     * TableLib is registered before BaseLib so BaseLib's `table.unpack` alias
     * attaches to the real `table` table (preserving the prior ordering).
     */
    public function apply(Interpreter $interp): void
    {
        // Libraries common to every profile (all individually safe).
        TableLib::register($interp);
        StringLib::register($interp);
        MathLib::register($interp);
        Utf8Lib::register($interp);

        // Dangerous libraries: only the Trusted profile exposes the host.
        if ($this === self::Trusted) {
            OsLib::register($interp);
            IoLib::register($interp);
        }

        BaseLib::register($interp);
    }
}
