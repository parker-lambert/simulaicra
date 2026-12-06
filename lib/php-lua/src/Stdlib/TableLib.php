<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;

/**
 * The Lua 5.4 `table` library: insert, remove, concat, sort, unpack, pack.
 *
 * All functions follow the builtin call convention
 *   fn(array $args, Interpreter $interp): array
 * and are installed into the `table` global table by register().
 */
final class TableLib
{
    /** Install the `table` library into the interpreter globals. */
    public static function register(Interpreter $interp): void
    {
        $globals = $interp->getGlobals();
        $table = new LuaTable();

        $table->set('insert', self::insert(...));
        $table->set('remove', self::remove(...));
        $table->set('concat', self::concat(...));
        $table->set('sort', self::sort(...));
        $table->set('unpack', self::unpack(...));
        $table->set('pack', self::pack(...));
        $table->set('move', self::move(...));

        $globals->set('table', $table);

        // `unpack` is also a global alias in some configurations; Lua 5.4 keeps
        // it only under table, so we do not pollute the globals here.
    }

    /**
     * table.insert(list, [pos,] value)
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function insert(array $args, Interpreter $interp): array
    {
        $t = self::checkTable($args, 1, 'insert', $interp);
        $n = $t->length();
        $argc = count($args);

        if ($argc === 2) {
            // table.insert(t, v) => append at #t + 1
            $t->set($n + 1, $args[1]);

            return [];
        }

        if ($argc === 3) {
            $pos = self::checkInt($args[1] ?? null, 2, 'insert', $interp);
            $value = $args[2];

            // Valid positions are 1..n+1.
            if ($pos < 1 || $pos > $n + 1) {
                throw self::argError(2, 'insert', 'position out of bounds', $interp);
            }

            $interp->checkBuiltinIterations($n - $pos + 1);

            // Shift elements [pos, n] up by one.
            for ($i = $n + 1; $i > $pos; $i--) {
                if ((($n + 1 - $i) & 1023) === 0) {
                    $interp->tickInBuiltin();
                }
                $t->set($i, $t->get($i - 1));
            }
            $t->set($pos, $value);

            return [];
        }

        throw LuaError::libError("wrong number of arguments to 'insert'", $interp);
    }

    /**
     * table.remove(list [, pos]) -> removed value
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function remove(array $args, Interpreter $interp): array
    {
        $t = self::checkTable($args, 1, 'remove', $interp);
        $n = $t->length();

        $pos = array_key_exists(1, $args) && $args[1] !== null
            ? self::checkInt($args[1], 2, 'remove', $interp)
            : $n;

        if ($n === 0) {
            // Lua allows pos == 0 or pos == n (== 0) on an empty list.
            if ($pos !== 0 && $pos !== $n + 1) {
                throw self::argError(2, 'remove', 'position out of bounds', $interp);
            }
            $removed = $t->get($pos);
            $t->set($pos, null);

            return [$removed];
        }

        // For a non-empty list, pos must be in 1..n+1.
        if ($pos < 1 || $pos > $n + 1) {
            throw self::argError(2, 'remove', 'position out of bounds', $interp);
        }

        $removed = $t->get($pos);
        $interp->checkBuiltinIterations($n - $pos);
        // Shift elements (pos, n] down by one.
        for ($i = $pos; $i < $n; $i++) {
            if ((($i - $pos) & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $t->set($i, $t->get($i + 1));
        }
        // Clear the now-vacated last slot (only when pos was within the border).
        if ($pos <= $n) {
            $t->set($n, null);
        }

        return [$removed];
    }

    /**
     * table.concat(list [, sep [, i [, j]]]) -> string
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function concat(array $args, Interpreter $interp): array
    {
        $t = self::checkTable($args, 1, 'concat', $interp);

        $sep = '';
        if (array_key_exists(1, $args) && $args[1] !== null) {
            $sep = self::checkString($args[1], 2, 'concat', $interp);
        }

        $i = array_key_exists(2, $args) && $args[2] !== null
            ? self::checkInt($args[2], 3, 'concat', $interp)
            : 1;
        $j = array_key_exists(3, $args) && $args[3] !== null
            ? self::checkInt($args[3], 4, 'concat', $interp)
            : $t->length();

        if ($i > $j) {
            return [''];
        }

        $count = (float) $j - (float) $i + 1.0;
        $interp->checkBuiltinIterations($count);

        $parts = [];
        $totalLen = 0.0;
        $sepLen = strlen($sep);
        for ($k = $i; $k <= $j; $k++) {
            if ((($k - $i) & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $v = $t->get($k);
            if (is_string($v)) {
                $s = $v;
            } elseif (is_int($v) || is_float($v)) {
                $s = $interp->numberToString($v);
            } else {
                throw new LuaError(
                    "invalid value (at index {$k}) in table for 'concat'",
                );
            }
            if ($parts !== []) {
                $totalLen += $sepLen;
            }
            $totalLen += strlen($s);
            $interp->checkAllocation($totalLen, 'string');
            $parts[] = $s;
        }

        return [implode($sep, $parts)];
    }

    /**
     * table.sort(list [, comp])
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function sort(array $args, Interpreter $interp): array
    {
        $t = self::checkTable($args, 1, 'sort', $interp);
        $comp = $args[1] ?? null;
        $n = $t->length();
        $interp->checkBuiltinIterations($n);

        // Extract the array part into a PHP list.
        $items = [];
        for ($k = 1; $k <= $n; $k++) {
            if (($k & 1023) === 1) {
                $interp->tickInBuiltin();
            }
            $items[] = $t->get($k);
        }

        // Comparator returning true when $a must come strictly before $b.
        if ($comp === null) {
            $less = static function (mixed $a, mixed $b) use ($interp): bool {
                $interp->tickInBuiltin();

                return LuaType::isTruthy($interp->applyBinary('<', $a, $b));
            };
        } else {
            $less = static function (mixed $a, mixed $b) use ($interp, $comp): bool {
                $interp->tickInBuiltin();
                $r = $interp->call($comp, [$a, $b]);

                return LuaType::isTruthy($r[0] ?? null);
            };
        }

        // usort with a 3-way comparator derived from the strict-less predicate.
        // A throwing comparator (invalid order function) propagates the LuaError.
        usort($items, static function (mixed $a, mixed $b) use ($less): int {
            if ($less($a, $b)) {
                return -1;
            }
            if ($less($b, $a)) {
                return 1;
            }

            return 0;
        });

        // Write the sorted values back into the table's array part.
        foreach ($items as $idx => $v) {
            if (($idx & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $t->set($idx + 1, $v);
        }

        return [];
    }

    /**
     * table.unpack(list [, i [, j]]) -> list[i], ..., list[j]
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function unpack(array $args, Interpreter $interp): array
    {
        $t = self::checkTable($args, 1, 'unpack', $interp);

        $i = array_key_exists(1, $args) && $args[1] !== null
            ? self::checkInt($args[1], 2, 'unpack', $interp)
            : 1;
        $j = array_key_exists(2, $args) && $args[2] !== null
            ? self::checkInt($args[2], 3, 'unpack', $interp)
            : $t->length();

        if ($i > $j) {
            return [];
        }

        $count = (float) $j - (float) $i + 1.0;
        $interp->checkResultCount($count);
        $interp->checkBuiltinIterations($count);

        $out = [];
        for ($k = $i; $k <= $j; $k++) {
            if ((($k - $i) & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $out[] = $t->get($k);
        }

        return $out;
    }

    /**
     * table.pack(...) -> table with n = number of arguments
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function pack(array $args, Interpreter $interp): array
    {
        $t = new LuaTable();
        $n = count($args);
        $interp->checkBuiltinIterations($n);
        for ($i = 0; $i < $n; $i++) {
            if (($i & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $t->set($i + 1, $args[$i]);
        }
        $t->set('n', $n);

        return [$t];
    }

    // -----------------------------------------------------------------
    // Argument checking helpers (Lua-style messages).
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     */
    /**
     * table.move(a1, f, e, t [, a2])
     *
     * Moves elements a1[f..e] into a2[t..], returning a2 (defaulting a2=a1).
     * Handles overlapping in-place moves by copying in the correct direction.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function move(array $args, Interpreter $interp): array
    {
        $a1 = self::checkTable($args, 1, 'move', $interp);
        $f = self::checkInt($args[1] ?? null, 2, 'move', $interp);
        $e = self::checkInt($args[2] ?? null, 3, 'move', $interp);
        $t = self::checkInt($args[3] ?? null, 4, 'move', $interp);
        $a2 = isset($args[4])
            ? self::checkTable($args, 5, 'move', $interp)
            : $a1;

        if ($e >= $f) {
            $count = (float) $e - (float) $f + 1.0;
            $interp->checkBuiltinIterations($count);
            // Copy direction matters only for overlapping in-place moves.
            if ($t > $f && $t <= $e && $a1 === $a2) {
                // Destination overlaps the tail of the source: copy backward.
                for ($i = $e - $f; $i >= 0; $i--) {
                    if ((($e - $f - $i) & 1023) === 0) {
                        $interp->tickInBuiltin();
                    }
                    $interp->setIndex($a2, $t + $i, $interp->index($a1, $f + $i));
                }
            } else {
                for ($i = 0; $i <= $e - $f; $i++) {
                    if (($i & 1023) === 0) {
                        $interp->tickInBuiltin();
                    }
                    $interp->setIndex($a2, $t + $i, $interp->index($a1, $f + $i));
                }
            }
        }

        return [$a2];
    }

    /**
     * @param list<mixed> $args
     */
    private static function checkTable(array $args, int $n, string $fn, Interpreter $interp): LuaTable
    {
        $v = $args[$n - 1] ?? null;
        if (!$v instanceof LuaTable) {
            throw self::argError($n, $fn, 'table expected, got ' . LuaType::typeName($v), $interp);
        }

        return $v;
    }

    private static function checkInt(mixed $v, int $n, string $fn, Interpreter $interp): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            if (is_finite($v) && floor($v) === $v) {
                return (int) $v;
            }

            throw self::argError($n, $fn, 'number has no integer representation', $interp);
        }
        if (is_string($v)) {
            // Numeric strings coerce, like other Lua integer arguments.
            $num = self::stringToInt($v);
            if ($num !== null) {
                return $num;
            }
        }

        throw self::argError($n, $fn, 'number expected, got ' . LuaType::typeName($v), $interp);
    }

    private static function stringToInt(string $s): ?int
    {
        $t = trim($s);
        if (preg_match('/^[+-]?[0-9]+$/', $t)) {
            return (int) $t;
        }
        if (preg_match('/^[+-]?[0-9]*\.?[0-9]+(?:[eE][+-]?[0-9]+)?$/', $t)) {
            $f = (float) $t;
            if (is_finite($f) && floor($f) === $f) {
                return (int) $f;
            }
        }

        return null;
    }

    private static function checkString(mixed $v, int $n, string $fn, Interpreter $interp): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $interp->numberToString($v);
        }

        throw self::argError($n, $fn, 'string expected, got ' . LuaType::typeName($v), $interp);
    }

    private static function argError(int $n, string $fn, string $extra, Interpreter $interp): LuaError
    {
        return LuaError::argError($n, $fn, $extra, $interp);
    }
}
