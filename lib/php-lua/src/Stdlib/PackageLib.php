<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;

/**
 * The module system: `require` and the `package` table.
 *
 * This library is registered ONLY when a module loader is configured on the
 * interpreter (see {@see \PhpLua\Lua::setModuleLoader()}). With no loader there
 * is no `require` at all — the safe default for a sandbox.
 *
 * `require` resolves module source through the interpreter's
 * {@see \PhpLua\Module\ModuleLoader} (never the real filesystem unless the host
 * wired a filesystem loader), runs it ONCE under the caller's sandbox budget
 * (so modules cannot be used to re-arm the resource limits), caches the result
 * in `package.loaded`, and returns it. Repeated requires return the cached
 * value, exactly like reference Lua.
 */
final class PackageLib
{
    public static function register(Interpreter $interp): void
    {
        $g = $interp->getGlobals();

        // package.loaded holds every already-required module keyed by name; it
        // doubles as the require cache. package.preload lets a host register a
        // table of modules that are "already loaded" without a loader hit.
        $package = new LuaTable();
        $loaded = new LuaTable();
        $package->set('loaded', $loaded);
        $package->set('preload', new LuaTable());

        $g->set('package', $package);
        $g->set('require', static fn(array $args, Interpreter $i): array => self::fnRequire($args, $i, $package));
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnRequire(array $args, Interpreter $interp, LuaTable $package): array
    {
        if ($args === [] || !is_string($args[0])) {
            throw LuaError::argError(1, 'require', 'string expected, got ' . LuaType::typeName($args[0] ?? null), $interp);
        }
        $name = $args[0];

        /** @var LuaTable $loaded */
        $loaded = $package->get('loaded');

        // Already loaded (or currently loading — set before running to break
        // require cycles, matching reference Lua's sentinel behavior).
        $cached = $loaded->get($name);
        if ($cached !== null) {
            return [$cached];
        }

        $source = self::resolveSource($name, $interp, $package);
        if ($source === null) {
            throw LuaError::libError("module '" . $name . "' not found", $interp);
        }

        // Compile and run the module body under the CURRENT sandbox budget. The
        // module name is passed as its sole vararg, as reference Lua does
        // (so `local name = ...` works inside a module).
        $chunk = $interp->loadChunk($source, '=' . $name);
        $result = $interp->runModule($chunk, [$name]);

        // A module's return value is its export; a module that returns nothing
        // (or nil) is recorded as `true`, matching reference Lua, so a second
        // require still short-circuits via the cache. `?? true` covers both the
        // "no return value" and the "returned nil" cases.
        $module = $result[0] ?? true;
        $loaded->set($name, $module);

        return [$module];
    }

    /**
     * Resolve a module's source: package.preload first (a host-registered
     * loader function or raw source), then the interpreter's module loader.
     */
    private static function resolveSource(string $name, Interpreter $interp, LuaTable $package): ?string
    {
        /** @var LuaTable $preload */
        $preload = $package->get('preload');
        $pre = $preload->get($name);
        if (is_string($pre)) {
            return $pre;
        }

        $loader = $interp->getModuleLoader();

        return $loader?->resolve($name);
    }
}
