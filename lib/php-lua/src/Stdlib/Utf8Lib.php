<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;

/**
 * The Lua 5.4 `utf8` library.
 *
 * Pure-string, allocation-bounded helpers that are safe for untrusted code: it
 * touches no filesystem, process or host state. Implements the full public
 * surface of reference Lua 5.4: `char`, `codepoint`, `len`, `offset`, `codes`
 * and the `charpattern` constant, using Lua's extended UTF-8 decoding (accepts
 * sequences up to 0x7FFFFFFF / 6 bytes, matching the reference decoder).
 */
final class Utf8Lib
{
    /** Reference Lua's utf8.charpattern: one lead byte + its continuation bytes. */
    private const CHARPATTERN = "[\x00-\x7F\xC2-\xFD][\x80-\xBF]*";

    private function __construct() {}

    /**
     * Install the utf8 library into the interpreter's globals.
     */
    public static function register(Interpreter $interp): void
    {
        $utf8 = new LuaTable();

        $utf8->set('charpattern', self::CHARPATTERN);
        $utf8->set('char', self::char(...));
        $utf8->set('codepoint', self::codepoint(...));
        $utf8->set('len', self::len(...));
        $utf8->set('offset', self::offset(...));
        $utf8->set('codes', self::codes(...));

        $interp->getGlobals()->set('utf8', $utf8);
    }

    // -----------------------------------------------------------------
    // utf8.char(...) — code points -> string
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function char(array $args, Interpreter $interp): array
    {
        $interp->checkBuiltinIterations(count($args));
        $out = '';
        foreach ($args as $idx => $arg) {
            if (($idx & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $cp = $interp->toInteger($arg);
            if ($cp === null) {
                throw LuaError::argError($idx + 1, 'char', 'number expected, got ' . LuaType::typeName($arg), $interp);
            }
            if ($cp < 0 || $cp > 0x7FFFFFFF) {
                throw LuaError::argError($idx + 1, 'char', 'value out of range', $interp);
            }
            $out .= self::encode($cp);
            $interp->checkAllocation(strlen($out), 'string');
        }

        return [$out];
    }

    // -----------------------------------------------------------------
    // utf8.codepoint(s [, i [, j]]) — string range -> code points
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function codepoint(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 0, 'codepoint', $interp);
        $len = strlen($s);

        $i = self::relativePos(isset($args[1]) ? ($interp->toInteger($args[1]) ?? 1) : 1, $len);
        $j = self::relativePos(isset($args[2]) ? ($interp->toInteger($args[2]) ?? $i) : $i, $len);

        if ($i < 1) {
            throw LuaError::argError(2, 'codepoint', 'out of bounds', $interp);
        }
        if ($j > $len) {
            throw LuaError::argError(3, 'codepoint', 'out of bounds', $interp);
        }

        $result = [];
        $interp->checkResultCount(max(0, $j - $i + 1));
        $interp->checkBuiltinIterations(max(0, $j - $i + 1));
        $pos = $i - 1;
        while ($pos < $j) {
            if (($pos & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            [$cp, $next] = self::decode($s, $pos);
            if ($cp === null) {
                throw LuaError::libError('invalid UTF-8 code', $interp);
            }
            $result[] = $cp;
            $pos = $next;
        }

        return $result;
    }

    // -----------------------------------------------------------------
    // utf8.len(s [, i [, j]]) — count code points
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function len(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 0, 'len', $interp);
        $len = strlen($s);

        $i = self::relativePos(isset($args[1]) ? ($interp->toInteger($args[1]) ?? 1) : 1, $len);
        $j = self::relativePos(isset($args[2]) ? ($interp->toInteger($args[2]) ?? -1) : -1, $len);

        if ($i < 1 || $i > $len + 1) {
            throw LuaError::argError(2, 'len', 'initial position out of bounds', $interp);
        }
        if ($j > $len) {
            throw LuaError::argError(3, 'len', 'final position out of bounds', $interp);
        }

        $count = 0;
        $pos = $i - 1;
        while ($pos < $j) {
            if (($pos & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            [$cp, $next] = self::decode($s, $pos);
            if ($cp === null) {
                // On error, reference Lua returns (nil, position-of-bad-byte).
                return [null, $pos + 1];
            }
            $pos = $next;
            $count++;
        }

        return [$count];
    }

    // -----------------------------------------------------------------
    // utf8.offset(s, n [, i]) — byte offset of the n-th code point
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function offset(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 0, 'offset', $interp);
        $len = strlen($s);

        $n = $interp->toInteger($args[1] ?? null);
        if ($n === null) {
            throw LuaError::argError(2, 'offset', 'number expected, got ' . LuaType::typeName($args[1] ?? null), $interp);
        }

        // Default start: 1 if n >= 0, else len+1 (just past the end).
        $iDefault = $n >= 0 ? 1 : $len + 1;
        $i = self::relativePos(isset($args[2]) ? ($interp->toInteger($args[2]) ?? $iDefault) : $iDefault, $len);

        if ($i < 1 || $i > $len + 1) {
            throw LuaError::argError(3, 'offset', 'position out of bounds', $interp);
        }

        $pos = $i - 1; // 0-based byte index

        if ($n === 0) {
            // Find the start of the character containing byte $pos.
            while ($pos > 0 && self::isContinuation($s[$pos])) {
                if (($pos & 1023) === 0) {
                    $interp->tickInBuiltin();
                }
                $pos--;
            }

            return [$pos + 1];
        }

        if (self::isContinuation($s[$pos] ?? '')) {
            throw LuaError::libError('initial position is a continuation byte', $interp);
        }

        if ($n > 0) {
            $n--; // already at the 1st character start
            while ($n > 0 && $pos < $len) {
                if (($pos & 1023) === 0) {
                    $interp->tickInBuiltin();
                }
                $pos++;
                while ($pos < $len && self::isContinuation($s[$pos])) {
                    $pos++;
                }
                $n--;
            }
            if ($n > 0) {
                return [null];
            }

            return [$pos + 1];
        }

        // n < 0: walk backward.
        while ($n < 0 && $pos > 0) {
            if (($pos & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $pos--;
            while ($pos > 0 && self::isContinuation($s[$pos])) {
                $pos--;
            }
            $n++;
        }
        if ($n < 0) {
            return [null];
        }

        return [$pos + 1];
    }

    // -----------------------------------------------------------------
    // utf8.codes(s) — stateless iterator over (position, code point)
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function codes(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 0, 'codes', $interp);

        $iter = static function (array $a, Interpreter $i): array {
            $str = $a[0];
            $prev = $i->toInteger($a[1] ?? 0) ?? 0;
            $len = strlen($str);

            if ($prev > 0) {
                // Advance past the character that started at $prev.
                [, $next] = self::decode($str, $prev - 1);
                $pos = $next;
            } else {
                $pos = 0;
            }

            if ($pos >= $len) {
                return [null];
            }

            if (($pos & 1023) === 0) {
                $i->tickInBuiltin();
            }

            [$cp, ] = self::decode($str, $pos);
            if ($cp === null) {
                throw LuaError::libError('invalid UTF-8 code', $i);
            }

            return [$pos + 1, $cp];
        };

        return [$iter, $s, 0];
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     */
    private static function checkString(array $args, int $idx, string $fn, Interpreter $interp): string
    {
        $v = $args[$idx] ?? null;
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $interp->tostring($v);
        }

        throw LuaError::argError($idx + 1, $fn, 'string expected, got ' . LuaType::typeName($v), $interp);
    }

    /**
     * Resolve a 1-based index that may be negative (counted from the end), as
     * the C library's `posrelat` does. Returns a 1-based position (may be 0 or
     * out of range; callers validate).
     */
    private static function relativePos(int $pos, int $len): int
    {
        if ($pos >= 0) {
            return $pos;
        }
        if (-$pos > $len) {
            return 0;
        }

        return $len + $pos + 1;
    }

    private static function isContinuation(string $byte): bool
    {
        if ($byte === '') {
            return false;
        }

        return (ord($byte) & 0xC0) === 0x80;
    }

    /**
     * Decode one code point starting at byte offset $pos (0-based).
     *
     * @return array{0: int|null, 1: int} [code point or null on invalid, next byte offset]
     */
    private static function decode(string $s, int $pos): array
    {
        $len = strlen($s);
        if ($pos >= $len) {
            return [null, $pos];
        }

        $c = ord($s[$pos]);
        if ($c < 0x80) {
            return [$c, $pos + 1];
        }
        if ($c < 0xC0) {
            // Continuation byte cannot start a sequence.
            return [null, $pos + 1];
        }

        // Determine the number of bytes from the lead byte (Lua's extended form
        // allows up to 6 bytes / 0x7FFFFFFF).
        $count = 0;
        $cp = $c;
        for ($mask = 0x40; ($cp & $mask) !== 0; $mask >>= 1) {
            $count++;
            if ($count > 5) {
                return [null, $pos + 1];
            }
        }
        $cp &= $mask - 1;

        for ($k = 1; $k <= $count; $k++) {
            $cont = $s[$pos + $k] ?? '';
            if (!self::isContinuation($cont)) {
                return [null, $pos + 1];
            }
            $cp = ($cp << 6) | (ord($cont) & 0x3F);
        }

        if ($cp > 0x7FFFFFFF) {
            return [null, $pos + 1];
        }

        return [$cp, $pos + $count + 1];
    }

    /**
     * Encode a code point using Lua's extended UTF-8 (up to 6 bytes / 0x7FFFFFFF).
     */
    private static function encode(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }

        $bytes = '';
        $mfb = 0x3F; // maximum that fits in the first byte
        do {
            $bytes = chr(0x80 | ($cp & 0x3F)) . $bytes;
            $cp >>= 6;
            $mfb >>= 1;
        } while ($cp > $mfb);

        return chr((~$mfb << 1) & 0xFF | $cp) . $bytes;
    }
}
