<?php

declare(strict_types=1);

namespace PhpLua\Sandbox;

use ArgumentCountError;
use Closure;
use InvalidArgumentException;
use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaFunction;
use PhpLua\Runtime\LuaTable;
use SplObjectStorage;
use Throwable;
use TypeError;

/**
 * Converts values between the PHP world and the Lua world so host code can pass
 * data and callbacks across the embedding boundary.
 *
 * Scalars (null/bool/int/float/string) pass through unchanged in both
 * directions. Composite values are converted as documented on {@see toLua()}
 * and {@see toPhp()}.
 *
 * SECURITY: marshalling only converts values; it never bypasses the
 * interpreter's sandbox. A PHP callable wrapped by {@see toLua()} runs with the
 * HOST's authority (full PHP) — the host is responsible for what its registered
 * functions do (e.g. a function that reads files re-introduces filesystem
 * access to otherwise-sandboxed Lua). The Lua-side work that the callback
 * triggers (e.g. invoking a Lua callback passed back) still flows through the
 * interpreter and remains subject to its limits.
 */
final class Marshal
{
    /**
     * Convenience constructor for the multi-return wrapper, so a registered PHP
     * function can `return Marshal::multi([1, 2, 3])` to yield three Lua values.
     *
     * @param list<mixed> $values
     */
    public static function multi(array $values): MultiReturn
    {
        return new MultiReturn(array_values($values));
    }

    /**
     * Convert a PHP value to its Lua representation.
     *
     * - null/bool/int/float/string  -> passed through unchanged.
     * - array                       -> a {@see LuaTable}. A list array (keys
     *   0..n-1) becomes a 1-based Lua sequence; any other array becomes a keyed
     *   table. Values (and keys) are converted recursively.
     * - Closure / callable          -> a builtin wrapper with the
     *   `fn(array $args, Interpreter): array` convention. The wrapper marshals
     *   each Lua argument to PHP, calls the PHP function with NATURAL PHP args
     *   (variadic), then marshals the result back: a plain return becomes one
     *   Lua value; a {@see MultiReturn} expands into several Lua values.
     * - LuaTable / LuaFunction / builtin callable -> returned as-is (already
     *   Lua values).
     *
     * @throws InvalidArgumentException for values with no Lua representation
     */
    public static function toLua(mixed $value, Interpreter $interp): mixed
    {
        return self::toLuaInner($value, $interp, 0);
    }

    private static function toLuaInner(mixed $value, Interpreter $interp, int $depth): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)
            || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof LuaTable || $value instanceof LuaFunction) {
            return $value;
        }

        // A Closure is also callable; treat any closure/callable as a function.
        if ($value instanceof Closure || (is_object($value) && is_callable($value))) {
            return self::wrapPhpCallable($value, $interp);
        }

        if (is_array($value)) {
            self::guardDepth($interp, $depth);

            return self::arrayToTable($value, $interp, $depth + 1);
        }

        // A string callable name or [obj, method] array would have matched the
        // array branch already; anything left here has no Lua representation.
        throw new InvalidArgumentException(
            'cannot marshal PHP value of type ' . get_debug_type($value) . ' to Lua',
        );
    }

    /**
     * Convert a Lua value to its PHP representation (inverse of {@see toLua()}).
     *
     * - scalars     -> passed through unchanged.
     * - LuaTable    -> a PHP array: a 1-based dense sequence becomes a 0-based
     *   list; otherwise a keyed (associative) array. Converted recursively;
     *   cyclic tables terminate (a table already seen marshals to the same PHP
     *   array instance).
     * - LuaFunction / builtin callable -> a PHP {@see Closure} that, when
     *   called, marshals its PHP args to Lua, invokes the function through the
     *   interpreter, and returns the (first) result marshalled back to PHP. The
     *   full Lua return list is available via the second variant below is not
     *   exposed here; callbacks return their first value, matching `call()`.
     */
    public static function toPhp(mixed $value, Interpreter $interp): mixed
    {
        /** @var SplObjectStorage<LuaTable, array<mixed>> $seen */
        $seen = new SplObjectStorage();

        return self::toPhpInner($value, $interp, $seen, 0);
    }

    /**
     * Bound the marshaller's recursion depth against the configured
     * {@see \PhpLua\Sandbox\Limits::$maxMarshalDepth} so a maliciously deep
     * table/array cannot overflow the native PHP call stack and segfault the
     * host. Raises a catchable exception instead.
     */
    private static function guardDepth(Interpreter $interp, int $depth): void
    {
        $limit = $interp->getLimits()->maxMarshalDepth;
        if ($limit !== 0 && $depth >= $limit) {
            throw new \PhpLua\Runtime\LuaError('nesting too deep to marshal across the host boundary');
        }
    }

    /**
     * @param SplObjectStorage<LuaTable, array<mixed>> $seen
     */
    private static function toPhpInner(mixed $value, Interpreter $interp, SplObjectStorage $seen, int $depth): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)
            || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof LuaTable) {
            self::guardDepth($interp, $depth);

            return self::tableToArray($value, $interp, $seen, $depth + 1);
        }

        if ($value instanceof LuaFunction || is_callable($value)) {
            return self::wrapLuaCallable($value, $interp);
        }

        // Unknown value type: hand it back untouched.
        return $value;
    }

    /**
     * Build a builtin wrapper around a PHP callable.
     */
    private static function wrapPhpCallable(callable $fn, Interpreter $interp): Closure
    {
        return function (array $args, Interpreter $callInterp) use ($fn): array {
            $phpArgs = [];
            foreach ($args as $arg) {
                $phpArgs[] = self::toPhp($arg, $callInterp);
            }

            try {
                $result = $fn(...$phpArgs);
            } catch (\PhpLua\Runtime\LuaError $e) {
                // A LuaError raised by the host function is already a Lua value;
                // surface it unchanged so pcall sees the intended error object.
                throw $e;
            } catch (TypeError | ArgumentCountError $e) {
                // A wrong-arity / wrong-type call surfaces an internal PHP Error
                // whose message embeds absolute host paths and source locations
                // (e.g. ".../Marshal.php on line N", "{closure:/tmp/x.php:6}").
                // Sanitize it to a generic, path-free Lua error so untrusted Lua
                // cannot enumerate the host filesystem by mis-calling a function.
                throw new \PhpLua\Runtime\LuaError(
                    'bad argument to host function (' . self::sanitizeHostError($e->getMessage()) . ')',
                );
            } catch (Throwable) {
                // Do not expose arbitrary host exception messages to untrusted Lua:
                // they often contain paths, SQL, credentials, URLs, or other
                // diagnostics intended only for the embedding application.
                throw new \PhpLua\Runtime\LuaError('host function failed');
            }

            if ($result instanceof MultiReturn) {
                $out = [];
                foreach ($result->values as $v) {
                    $out[] = self::toLua($v, $callInterp);
                }

                return $out;
            }

            if ($result === null) {
                return [];
            }

            return [self::toLua($result, $callInterp)];
        };
    }

    /**
     * Reduce a PHP TypeError/ArgumentCountError message to a path-free summary
     * so a registered function's mis-call cannot leak absolute install paths /
     * source filenames to untrusted Lua. We keep only the leading, path-free
     * clause and drop everything from the first ", called in" / " in /…" /
     * "passed in /…" location marker onward, then scrub any residual paths.
     */
    private static function sanitizeHostError(string $message): string
    {
        // Cut at the first location marker PHP appends.
        $message = preg_replace('/,? (?:called |passed )?in [\/\\\\].*/s', '', $message) ?? $message;
        // Replace any absolute/relative path token with a placeholder, and any
        // {closure:/path:line} descriptor with a bare {closure}.
        $message = preg_replace('/\{closure:[^}]*\}/', '{closure}', $message) ?? $message;
        $message = preg_replace('#(?:/|[A-Za-z]:\\\\)\S+#', '<path>', $message) ?? $message;

        return trim($message);
    }

    /**
     * Build a PHP closure that calls a Lua function back through the
     * interpreter, marshalling args in and the first return value out.
     */
    private static function wrapLuaCallable(mixed $luaFn, Interpreter $interp): Closure
    {
        return function (mixed ...$args) use ($luaFn, $interp): mixed {
            $luaArgs = [];
            foreach ($args as $arg) {
                $luaArgs[] = self::toLua($arg, $interp);
            }
            $results = $interp->call($luaFn, $luaArgs);

            return self::toPhp($results[0] ?? null, $interp);
        };
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private static function arrayToTable(array $value, Interpreter $interp, int $depth): LuaTable
    {
        $interp->checkBuiltinIterations(count($value));
        $table = new LuaTable();
        if (array_is_list($value)) {
            $i = 1;
            foreach ($value as $item) {
                if (($i & 1023) === 1) {
                    $interp->tickInBuiltin();
                }
                $table->set($i, self::toLuaInner($item, $interp, $depth));
                $i++;
            }

            return $table;
        }

        $i = 0;
        foreach ($value as $key => $item) {
            if (($i & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            // PHP int and string keys map directly onto Lua int/string keys.
            $table->set($key, self::toLuaInner($item, $interp, $depth));
            $i++;
        }

        return $table;
    }

    /**
     * @param SplObjectStorage<LuaTable, array<mixed>> $seen
     *
     * @return array<mixed>
     */
    private static function tableToArray(LuaTable $table, Interpreter $interp, SplObjectStorage $seen, int $depth): array
    {
        if ($seen->offsetExists($table)) {
            /** @var array<mixed> */
            return $seen[$table];
        }

        $result = [];
        // Register the (mutable) result before recursing so cycles resolve to
        // this same array instance instead of looping forever.
        $seen->offsetSet($table, $result);

        $len = $table->length();
        $isSequence = $len > 0;
        // Confirm the table is a pure 1..len sequence with no extra keys.
        $count = 0;
        $key = null;
        $entries = [];
        while (($pair = $table->next($key)) !== null) {
            [$k, $v] = $pair;
            $entries[] = [$k, $v];
            $count++;
            if (($count & 1023) === 1) {
                $interp->tickInBuiltin();
            }
            $interp->checkBuiltinIterations($count);
            $key = $k;
        }
        if ($count !== $len) {
            $isSequence = false;
        }

        foreach ($entries as [$k, $v]) {
            $phpValue = self::toPhpInner($v, $interp, $seen, $depth);
            if ($isSequence) {
                // 1-based Lua sequence -> 0-based PHP list.
                $result[(int) $k - 1] = $phpValue;
            } else {
                $result[$k] = $phpValue;
            }
        }

        $seen[$table] = $result;

        return $result;
    }
}
