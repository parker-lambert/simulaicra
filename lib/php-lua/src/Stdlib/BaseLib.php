<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;
use Throwable;

/**
 * The Lua 5.4 base library: the globals installed directly into _G.
 *
 * Every function follows the builtin call convention used by the interpreter:
 *   fn(array $args, Interpreter $interp): array
 * where $args is the positional argument list and the return is the Lua result
 * list (an empty array means "no results").
 */
final class BaseLib
{
    private function __construct() {}

    /**
     * Install all base-library functions and constants into the interpreter's
     * globals table (_G). The globals table itself is exposed as `_G`.
     */
    public static function register(Interpreter $interp): void
    {
        $g = $interp->getGlobals();

        $g->set('_VERSION', 'Lua 5.4');
        // _G self-reference is already installed by the interpreter constructor,
        // but set it again defensively so the base library is self-contained.
        $g->set('_G', $g);

        $g->set('print', self::fnPrint(...));
        $g->set('type', self::fnType(...));
        $g->set('tostring', self::fnTostring(...));
        $g->set('tonumber', self::fnTonumber(...));
        $g->set('pairs', self::fnPairs(...));
        $g->set('ipairs', self::fnIpairs(...));
        $g->set('next', self::fnNext(...));
        $g->set('select', self::fnSelect(...));
        $g->set('error', self::fnError(...));
        $g->set('assert', self::fnAssert(...));
        $g->set('pcall', self::fnPcall(...));
        $g->set('xpcall', self::fnXpcall(...));
        $g->set('rawget', self::fnRawget(...));
        $g->set('rawset', self::fnRawset(...));
        $g->set('rawequal', self::fnRawequal(...));
        $g->set('rawlen', self::fnRawlen(...));
        $g->set('setmetatable', self::fnSetmetatable(...));
        $g->set('getmetatable', self::fnGetmetatable(...));
        $g->set('unpack', self::fnUnpack(...));

        // table.unpack alias: install into the `table` library if present,
        // otherwise create a minimal `table` holder so the alias exists.
        $tableLib = $g->get('table');
        if (!$tableLib instanceof LuaTable) {
            $tableLib = new LuaTable();
            $g->set('table', $tableLib);
        }
        if ($tableLib->get('unpack') === null) {
            $tableLib->set('unpack', self::fnUnpack(...));
        }
    }

    // -----------------------------------------------------------------
    // print / type / tostring / tonumber
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnPrint(array $args, Interpreter $interp): array
    {
        $parts = [];
        foreach ($args as $arg) {
            $parts[] = $interp->tostring($arg);
        }
        $interp->writeOutput(implode("\t", $parts) . "\n");

        return [];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnType(array $args, Interpreter $interp): array
    {
        if ($args === []) {
            throw self::argError(1, 'type', 'value expected', $interp);
        }

        return [LuaType::typeName($args[0])];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnTostring(array $args, Interpreter $interp): array
    {
        return [$interp->tostring($args[0] ?? null)];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnTonumber(array $args, Interpreter $interp): array
    {
        $value = $args[0] ?? null;
        $base = $args[1] ?? null;

        if ($base === null) {
            if (is_int($value) || is_float($value)) {
                return [$value];
            }
            if (is_string($value)) {
                return [$interp->strToNumber($value)];
            }

            return [null];
        }

        // Base conversion: value must be a string, base an integer in [2, 36].
        $b = $interp->toInteger($base);
        if ($b === null) {
            throw self::argError(2, 'tonumber', 'number expected, got ' . LuaType::typeName($base), $interp);
        }
        if ($b < 2 || $b > 36) {
            throw self::argError(2, 'tonumber', 'base out of range', $interp);
        }
        if (!is_string($value)) {
            throw self::argError(1, 'tonumber', 'string expected, got ' . LuaType::typeName($value), $interp);
        }

        $s = strtolower(trim($value));
        if ($s === '') {
            return [null];
        }
        $neg = false;
        if ($s[0] === '+' || $s[0] === '-') {
            $neg = $s[0] === '-';
            $s = substr($s, 1);
        }
        if ($s === '') {
            return [null];
        }

        $result = 0;
        foreach (str_split($s) as $ch) {
            $digit = match (true) {
                $ch >= '0' && $ch <= '9' => ord($ch) - ord('0'),
                $ch >= 'a' && $ch <= 'z' => ord($ch) - ord('a') + 10,
                default => 99,
            };
            if ($digit >= $b) {
                return [null];
            }
            $result = $result * $b + $digit;
        }

        return [$neg ? -$result : $result];
    }

    // -----------------------------------------------------------------
    // iteration: pairs / ipairs / next
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnPairs(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;

        // __pairs metamethod (deprecated in 5.4 but still honored if present).
        $mm = $interp->getMetamethod($t, '__pairs');
        if ($mm !== null) {
            $r = $interp->call($mm, [$t]);

            return [$r[0] ?? null, $r[1] ?? null, $r[2] ?? null];
        }

        if (!$t instanceof LuaTable) {
            throw self::argError(1, 'pairs', 'table expected, got ' . LuaType::typeName($t), $interp);
        }

        return [self::fnNext(...), $t, null];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnIpairs(array $args, Interpreter $interp): array
    {
        // luaL_checkany: only a completely missing argument is an error; an
        // explicit nil is accepted, and the iterator will then fail when it
        // tries to index it (matching reference Lua, with no source position).
        if ($args === []) {
            throw self::argError(1, 'ipairs', 'table expected, got no value', $interp);
        }
        $t = $args[0];

        $iterator = static function (array $a, Interpreter $interp): array {
            $tbl = $a[0];
            $i = (int) $a[1] + 1;
            $v = $interp->index($tbl, $i);
            if ($v === null) {
                return [null];
            }

            return [$i, $v];
        };

        return [$iterator, $t, 0];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnNext(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;
        $key = $args[1] ?? null;
        if (!$t instanceof LuaTable) {
            throw self::argError(1, 'next', 'table expected, got ' . LuaType::typeName($t), $interp);
        }

        $pair = $t->next($key);
        if ($pair === null) {
            return [null];
        }

        return [$pair[0], $pair[1]];
    }

    // -----------------------------------------------------------------
    // select
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnSelect(array $args, Interpreter $interp): array
    {
        $n = $args[0] ?? null;
        $rest = array_slice($args, 1);

        if ($n === '#') {
            return [count($rest)];
        }

        $i = $interp->toInteger($n);
        if ($i === null) {
            throw self::argError(1, 'select', 'number expected, got ' . LuaType::typeName($n), $interp);
        }
        if ($i < 0) {
            $i = count($rest) + $i + 1;
        }
        if ($i < 1) {
            throw self::argError(1, 'select', 'index out of range', $interp);
        }

        return array_values(array_slice($rest, $i - 1));
    }

    // -----------------------------------------------------------------
    // error handling: error / assert / pcall / xpcall
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnError(array $args, Interpreter $interp): array
    {
        $value = $args[0] ?? null;
        $level = isset($args[1]) ? ($interp->toInteger($args[1]) ?? 1) : 1;

        if (is_string($value) && $level > 0) {
            // Lua prefixes the message with the position at the requested level
            // (level 1 = the line where error() was called). When the level
            // points past the active stack, no position is added.
            $prefix = $interp->errorPositionPrefix($level);
            if ($prefix !== null) {
                $value = $prefix . $value;
            }
        }

        throw new LuaError($value, $level);
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnAssert(array $args, Interpreter $interp): array
    {
        // luaL_checkany: no arguments at all is a bad-argument error (which
        // carries the level-1 position prefix).
        if ($args === []) {
            throw LuaError::argError(1, 'assert', 'value expected', $interp);
        }

        $v = $args[0] ?? null;
        if (!LuaType::isTruthy($v)) {
            // assert delegates to error() at level 1 with either the supplied
            // message or "assertion failed!". error() only position-prefixes a
            // string message; other values (tables, numbers) pass through.
            $msg = array_key_exists(1, $args) ? $args[1] : 'assertion failed!';
            if (is_string($msg)) {
                $prefix = $interp->errorPositionPrefix(1);
                if ($prefix !== null) {
                    $msg = $prefix . $msg;
                }
            }

            throw new LuaError($msg);
        }

        return array_values($args);
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnPcall(array $args, Interpreter $interp): array
    {
        if ($args === []) {
            throw self::argError(1, 'pcall', 'value expected', $interp);
        }
        $fn = $args[0];
        $callArgs = array_values(array_slice($args, 1));

        try {
            $results = $interp->call($fn, $callArgs);

            return array_merge([true], $results);
        } catch (LuaError $e) {
            return [false, $e->value];
        } catch (Throwable $e) {
            return [false, $e->getMessage()];
        }
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnXpcall(array $args, Interpreter $interp): array
    {
        if (count($args) < 2) {
            throw self::argError(2, 'xpcall', 'value expected', $interp);
        }
        $fn = $args[0];
        $handler = $args[1];
        $callArgs = array_values(array_slice($args, 2));

        try {
            $results = $interp->call($fn, $callArgs);

            return array_merge([true], $results);
        } catch (LuaError $e) {
            return [false, self::runMessageHandler($interp, $handler, $e->value)];
        } catch (Throwable $e) {
            return [false, self::runMessageHandler($interp, $handler, $e->getMessage())];
        }
    }

    /**
     * Run the xpcall message handler in a protected frame. On the failure path
     * only the handler's first result is kept; if the handler itself errors,
     * the result is the special "error in error handling" message (LUA_ERRERR).
     */
    private static function runMessageHandler(Interpreter $interp, mixed $handler, mixed $errValue): mixed
    {
        try {
            $handled = $interp->call($handler, [$errValue]);

            return $handled[0] ?? null;
        } catch (LuaError) {
            return 'error in error handling';
        } catch (Throwable) {
            return 'error in error handling';
        }
    }

    // -----------------------------------------------------------------
    // raw access: rawget / rawset / rawequal / rawlen
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnRawget(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;
        if (!$t instanceof LuaTable) {
            throw self::argError(1, 'rawget', 'table expected, got ' . LuaType::typeName($t), $interp);
        }

        return [$t->get($args[1] ?? null)];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnRawset(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;
        if (!$t instanceof LuaTable) {
            throw self::argError(1, 'rawset', 'table expected, got ' . LuaType::typeName($t), $interp);
        }
        $t->set($args[1] ?? null, $args[2] ?? null);

        return [$t];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnRawequal(array $args, Interpreter $interp): array
    {
        return [LuaType::rawEquals($args[0] ?? null, $args[1] ?? null)];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnRawlen(array $args, Interpreter $interp): array
    {
        $v = $args[0] ?? null;
        if (is_string($v)) {
            return [strlen($v)];
        }
        if ($v instanceof LuaTable) {
            return [$v->length()];
        }

        throw self::argError(1, 'rawlen', 'table or string expected', $interp);
    }

    // -----------------------------------------------------------------
    // metatables: setmetatable / getmetatable
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnSetmetatable(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;
        $mt = $args[1] ?? null;
        if (!$t instanceof LuaTable) {
            throw self::argError(1, 'setmetatable', 'table expected, got ' . LuaType::typeName($t), $interp);
        }
        if ($mt !== null && !$mt instanceof LuaTable) {
            throw self::argError(2, 'setmetatable', 'nil or table expected', $interp);
        }

        $existing = $t->getMetatable();
        if ($existing !== null && $existing->get('__metatable') !== null) {
            throw new LuaError('cannot change a protected metatable');
        }

        $t->setMetatable($mt);

        return [$t];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnGetmetatable(array $args, Interpreter $interp): array
    {
        $mt = $interp->getMetatable($args[0] ?? null);
        if ($mt === null) {
            return [null];
        }

        $protected = $mt->get('__metatable');
        if ($protected !== null) {
            return [$protected];
        }

        return [$mt];
    }

    // -----------------------------------------------------------------
    // unpack (also table.unpack)
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fnUnpack(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;
        if (!$t instanceof LuaTable) {
            throw self::argError(1, 'unpack', 'table expected, got ' . LuaType::typeName($t), $interp);
        }

        $i = isset($args[1]) ? ($interp->toInteger($args[1]) ?? 1) : 1;
        $j = isset($args[2])
            ? ($interp->toInteger($args[2]) ?? $t->length())
            : $t->length();

        if ($i > $j) {
            return [];
        }

        $count = (float) $j - (float) $i + 1.0;
        $interp->checkResultCount($count);
        $interp->checkBuiltinIterations($count);

        $result = [];
        for ($k = $i; $k <= $j; $k++) {
            if ((($k - $i) & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $result[] = $t->get($k);
        }

        return $result;
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    private static function argError(int $n, string $fn, string $extra, Interpreter $interp): LuaError
    {
        return LuaError::argError($n, $fn, $extra, $interp);
    }
}
