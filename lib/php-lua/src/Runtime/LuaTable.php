<?php

declare(strict_types=1);

namespace PhpLua\Runtime;

/**
 * The Lua table type: an associative map with Lua key-normalization rules and
 * a border-based length (#) operator.
 *
 * Implementation: a single PHP array (insertion-ordered) holds all entries,
 * keyed by an internal normalized key. Because PHP arrays already coerce int
 * and string keys, normalization maps Lua keys to PHP keys as follows:
 *   - integer keys             => PHP int key
 *   - float keys with integral value (and not +/-0.0 edge issues) => int key
 *   - other float keys         => "f:" . repr   (string-tagged)
 *   - string keys              => "s:" . string  (string-tagged, avoids
 *                                 collision with numeric-looking strings that
 *                                 PHP would otherwise coerce to int)
 *   - boolean keys             => "b:0" / "b:1"
 *   - table/function keys      => "o:" . spl_object_id (identity)
 *
 * The original Lua key is preserved alongside each value so next()/pairs can
 * return it faithfully.
 */
final class LuaTable
{
    /**
     * Internal storage: normalizedKey => [originalKey, value].
     *
     * @var array<int|string, array{0: mixed, 1: mixed}>
     */
    private array $entries = [];

    /** Maps tagged-object normalized keys back for identity lookups. */
    private ?LuaTable $metatable = null;

    /** mixed get(mixed $key): raw lookup; missing keys yield nil (null). */
    public function get(mixed $key): mixed
    {
        // Fold an integral float key (e.g. 2.0) to its int slot BEFORE
        // normalizing, exactly as set()/next() do, so reads and writes agree:
        // t[2.0] must address the same slot as t[2]. Without this, a float key
        // read mapped to the "f:2" string slot and silently missed.
        $nk = self::normalizeKey(self::canonicalizeKey($key), false);
        if ($nk === null) {
            return null;
        }

        return $this->entries[$nk][1] ?? null;
    }

    /**
     * void set(mixed $key, mixed $value): raw assignment with Lua key rules.
     * Setting a value to nil removes the entry. A nil or NaN key is an error.
     *
     * @throws LuaError on nil key or NaN key
     */
    public function set(mixed $key, mixed $value): void
    {
        if ($key === null) {
            throw new LuaError('table index is nil');
        }
        if (is_float($key) && is_nan($key)) {
            throw new LuaError('table index is NaN');
        }

        $key = self::canonicalizeKey($key);
        $nk = self::normalizeKey($key, true);

        if ($value === null) {
            unset($this->entries[$nk]);

            return;
        }

        $this->entries[$nk] = [$key, $value];
    }

    /**
     * int length(): a border n where t[n] ~= nil and t[n+1] == nil.
     * Computes a border over the integer-keyed part starting at 1.
     */
    public function length(): int
    {
        // Fast path: empty array part.
        if (!isset($this->entries[1])) {
            return 0;
        }

        // Find an upper bound j with t[j] == nil via doubling, then binary
        // search for a border in (i, j].
        $i = 1;
        $j = 2;
        while (isset($this->entries[$j])) {
            $i = $j;
            if ($j > (PHP_INT_MAX / 2)) {
                // Overflow guard: linear scan from 1.
                $n = 1;
                while (isset($this->entries[$n])) {
                    $n++;
                }

                return $n - 1;
            }
            $j *= 2;
        }

        while ($j - $i > 1) {
            $m = intdiv($i + $j, 2);
            if (isset($this->entries[$m])) {
                $i = $m;
            } else {
                $j = $m;
            }
        }

        return $i;
    }

    /**
     * Iterative teardown to defend the host against untrusted Lua building a
     * very deeply nested table chain (e.g. `c.next = {}` 40k times). PHP frees
     * an object graph by recursive refcount drops in C; a chain thousands of
     * levels deep overflows the native stack and SEGFAULTs the process — an
     * uncatchable crash, not a LuaError. We break that recursion by draining
     * descendant tables breadth-first into a worklist and clearing each one's
     * entries here, so by the time PHP frees them their `entries` are already
     * empty and the recursive free bottoms out immediately.
     *
     * We only descend into tables we are the sole referrer of (refcount drops
     * to a leaf once we detach), which keeps shared/live tables untouched.
     */
    public function __destruct()
    {
        if ($this->entries === []) {
            return;
        }

        /*
         * Only a DEEP table needs taking apart by hand: that is what protects
         * PHP from overflowing its own stack freeing a deeply nested one. An
         * ordinary shallow table is left for PHP to free normally. Emptying the
         * children unconditionally was a real bug: a nested table is routinely
         * ALSO held somewhere else — returned from the script, saved in mem —
         * and this emptied it out from under that other holder the moment the
         * table it was taken from went out of scope. `return plan.step`, with
         * plan a local, returned an empty table.
         */
        if (!$this->isDeeperThan(self::DEEP_NESTING)) {
            return;
        }

        $stack = [$this->entries];
        $this->entries = [];

        while ($stack !== []) {
            $entries = array_pop($stack);
            foreach ($entries as $entry) {
                $value = $entry[1];
                if ($value instanceof LuaTable && $value->entries !== []) {
                    $stack[] = $value->entries;
                    $value->entries = [];
                }
            }
        }
    }

    /** Nesting depth beyond which a table is dismantled iteratively rather than left to PHP. */
    private const DEEP_NESTING = 100;

    /**
     * Is anything below this table nested more than $limit tables deep? Walked a
     * level at a time with each table visited once, so a shared table or a cycle
     * cannot make it run long.
     */
    private function isDeeperThan(int $limit): bool
    {
        $seen = [spl_object_id($this) => true];
        $level = [$this];
        $depth = 0;
        while ($level !== []) {
            $next = [];
            foreach ($level as $table) {
                foreach ($table->entries as $entry) {
                    $value = $entry[1];
                    if ($value instanceof LuaTable && $value->entries !== []) {
                        $id = spl_object_id($value);
                        if (!isset($seen[$id])) {
                            $seen[$id] = true;
                            $next[] = $value;
                        }
                    }
                }
            }
            if ($next === []) {
                return false;
            }
            if (++$depth >= $limit) {
                return true;
            }
            $level = $next;
        }
        return false;
    }

    /** ?LuaTable getMetatable(): the metatable, or null if none. */
    public function getMetatable(): ?LuaTable
    {
        return $this->metatable;
    }

    /** void setMetatable(?LuaTable $mt): set or clear the metatable. */
    public function setMetatable(?LuaTable $metatable): void
    {
        $this->metatable = $metatable;
    }

    /**
     * Iteration primitive for next()/pairs. Given a key (null = start),
     * return [nextKey, nextValue] in stable insertion order, or null at end.
     *
     * @return array{0: mixed, 1: mixed}|null
     *
     * @throws LuaError if $key is not present in the table
     */
    public function next(mixed $key): ?array
    {
        if ($key === null) {
            $entry = reset($this->entries);

            return $entry === false ? null : [$entry[0], $entry[1]];
        }

        $nk = self::normalizeKey(self::canonicalizeKey($key), false);
        if ($nk === null || !array_key_exists($nk, $this->entries)) {
            throw new LuaError("invalid key to 'next'");
        }

        // Advance to the entry after $nk in insertion order.
        $keys = array_keys($this->entries);
        $pos = array_search($nk, $keys, true);
        if ($pos === false || !isset($keys[$pos + 1])) {
            return null;
        }
        $next = $this->entries[$keys[$pos + 1]];

        return [$next[0], $next[1]];
    }

    /**
     * Normalize a float key whose value is integral to an int key, so that
     * t[2] and t[2.0] address the same slot. Other values pass through.
     */
    private static function canonicalizeKey(mixed $key): mixed
    {
        if (is_float($key) && is_finite($key) && floor($key) === $key) {
            // Only fold to int when representable without loss.
            if ($key >= (float) PHP_INT_MIN && $key <= (float) PHP_INT_MAX) {
                return (int) $key;
            }
        }

        return $key;
    }

    /**
     * Map a (canonicalized) Lua key to the internal PHP array key.
     * Returns null only in read-mode when the key type can never exist as a
     * stored key (e.g. nil); in write-mode callers guard nil/NaN beforehand.
     */
    private static function normalizeKey(mixed $key, bool $forWrite): int|string|null
    {
        return match (true) {
            $key === null => $forWrite
                ? throw new LuaError('table index is nil')
                : null,
            is_int($key) => $key,
            is_bool($key) => $key ? 'b:1' : 'b:0',
            is_string($key) => 's:' . $key,
            is_float($key) => 'f:' . self::floatRepr($key),
            $key instanceof LuaTable,
            $key instanceof LuaFunction => 'o:' . spl_object_id($key),
            is_object($key) => 'o:' . spl_object_id($key),
            default => 'x:' . gettype($key),
        };
    }

    /** Stable string representation of a non-integral float key. */
    private static function floatRepr(float $key): string
    {
        if (is_nan($key)) {
            // Guarded earlier on write; reads can never match.
            return 'nan';
        }

        return sprintf('%.17g', $key);
    }
}
