<?php

declare(strict_types=1);

namespace PhpLua\Runtime;

/**
 * Static helpers for inspecting and comparing raw Lua values.
 *
 * Lua values are represented in PHP as:
 *   nil      => null
 *   boolean  => bool
 *   integer  => int
 *   float    => float
 *   string   => string
 *   table    => LuaTable
 *   function => LuaFunction (Lua closure) or callable (builtin)
 */
final class LuaType
{
    private function __construct() {}

    /**
     * Return the Lua type name of a value: one of
     * "nil", "boolean", "number", "string", "table", "function".
     */
    public static function typeName(mixed $v): string
    {
        return match (true) {
            $v === null => 'nil',
            is_bool($v) => 'boolean',
            is_int($v), is_float($v) => 'number',
            is_string($v) => 'string',
            $v instanceof LuaTable => 'table',
            $v instanceof LuaFunction, is_callable($v) => 'function',
            default => 'userdata',
        };
    }

    /** nil and false are falsy; everything else (incl 0 and "") is truthy. */
    public static function isTruthy(mixed $v): bool
    {
        return $v !== null && $v !== false;
    }

    /**
     * Raw equality (no __eq metamethod). Numbers compare by mathematical
     * value across the int/float subtypes (1 == 1.0). Tables and functions
     * compare by identity.
     */
    public static function rawEquals(mixed $a, mixed $b): bool
    {
        $aNum = is_int($a) || is_float($a);
        $bNum = is_int($b) || is_float($b);
        if ($aNum && $bNum) {
            // NaN is never equal to anything, including itself.
            if (is_float($a) && is_nan($a)) {
                return false;
            }
            if (is_float($b) && is_nan($b)) {
                return false;
            }

            return $a == $b;
        }

        // Different fundamental types are never raw-equal.
        if (is_bool($a) || is_bool($b)) {
            return $a === $b;
        }
        if (is_string($a) || is_string($b)) {
            return $a === $b;
        }

        // nil, tables, functions: identity / null.
        return $a === $b;
    }
}
