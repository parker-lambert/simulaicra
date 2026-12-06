<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaFunction;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;

/**
 * The Lua 5.4 `string` library, implemented in pure PHP.
 *
 * All functions follow the builtin call convention:
 *   fn(array $args, Interpreter $interp): array
 *
 * The library table is installed as the global `string`, and a shared string
 * metatable (`__string_metatable` in globals, with `__index` -> the string
 * table) is registered so that method syntax on string values works, e.g.
 * `("x"):upper()`.
 *
 * The Lua pattern engine (find/match/gmatch/gsub) is a faithful port of the
 * matcher in Lua's lstrlib.c — NOT PCRE. It supports:
 *   - character classes %a %d %s %w %l %u %p %c %x and uppercase complements
 *   - `.` (any), sets `[...]` (with ranges, `%`-classes, and leading `^`)
 *   - anchors `^` (start) and `$` (end)
 *   - quantifiers `*` `+` `-` (lazy) `?`
 *   - captures `(...)` and position captures `()`
 *   - `%b xy` balanced match, `%f[set]` frontier pattern
 *   - back-references `%1`-`%9`
 */
final class StringLib
{
    /**
     * Register the string library into the interpreter's globals and wire up
     * the shared string metatable used for method calls on string values.
     */
    public static function register(Interpreter $interp): void
    {
        $globals = $interp->getGlobals();
        $string = new LuaTable();

        $string->set('len', static fn(array $a, Interpreter $i): array => self::len($a, $i));
        $string->set('sub', static fn(array $a, Interpreter $i): array => self::sub($a, $i));
        $string->set('upper', static fn(array $a, Interpreter $i): array => self::upper($a, $i));
        $string->set('lower', static fn(array $a, Interpreter $i): array => self::lower($a, $i));
        $string->set('rep', static fn(array $a, Interpreter $i): array => self::rep($a, $i));
        $string->set('reverse', static fn(array $a, Interpreter $i): array => self::reverse($a, $i));
        $string->set('byte', static fn(array $a, Interpreter $i): array => self::byte($a, $i));
        $string->set('char', static fn(array $a, Interpreter $i): array => self::char($a, $i));
        $string->set('format', static fn(array $a, Interpreter $i): array => self::format($a, $i));
        $string->set('find', static fn(array $a, Interpreter $i): array => self::find($a, $i));
        $string->set('match', static fn(array $a, Interpreter $i): array => self::match($a, $i));
        $string->set('gmatch', static fn(array $a, Interpreter $i): array => self::gmatch($a, $i));
        $string->set('gsub', static fn(array $a, Interpreter $i): array => self::gsub($a, $i));

        $globals->set('string', $string);

        // Shared string metatable: __index points at the string library so that
        // ("x"):upper() resolves through Interpreter::index().
        $mt = new LuaTable();
        $mt->set('__index', $string);
        $globals->set('__string_metatable', $mt);
    }

    // -----------------------------------------------------------------
    // Argument helpers
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     */
    private static function checkString(array $args, int $n, string $fn, Interpreter $interp): string
    {
        $v = $args[$n - 1] ?? null;
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $interp->numberToString($v);
        }

        throw self::argError($n, $fn, 'string expected, got ' . self::typeOf($args, $n), $interp);
    }

    /**
     * @param list<mixed> $args
     */
    private static function checkInt(array $args, int $n, string $fn, Interpreter $interp): int
    {
        $v = $args[$n - 1] ?? null;
        $i = $interp->toInteger($v);
        if ($i !== null) {
            return $i;
        }
        if (is_int($v) || is_float($v) || (is_string($v) && $interp->strToNumber($v) !== null)) {
            throw self::argError($n, $fn, 'number has no integer representation', $interp);
        }

        throw self::argError($n, $fn, 'number expected, got ' . self::typeOf($args, $n), $interp);
    }

    /**
     * @param list<mixed> $args
     */
    private static function optInt(array $args, int $n, int $default, string $fn, Interpreter $interp): int
    {
        $v = $args[$n - 1] ?? null;
        if ($v === null) {
            return $default;
        }

        return self::checkInt($args, $n, $fn, $interp);
    }

    /**
     * @param list<mixed> $args
     */
    private static function typeOf(array $args, int $n): string
    {
        if (!array_key_exists($n - 1, $args)) {
            return 'no value';
        }

        return LuaType::typeName($args[$n - 1]);
    }

    private static function argError(int $n, string $fn, string $msg, Interpreter $interp): LuaError
    {
        return LuaError::argError($n, $fn, $msg, $interp);
    }

    /**
     * Translate a (possibly negative / out-of-range) 1-based string index into
     * an absolute 1-based index, per Lua's posrelat.
     */
    private static function posRelat(int $pos, int $len): int
    {
        if ($pos >= 0) {
            return $pos;
        }
        if (-$pos > $len) {
            return 0;
        }

        return $len + $pos + 1;
    }

    // -----------------------------------------------------------------
    // Simple functions
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function len(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'len', $interp);

        return [strlen($s)];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function sub(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'sub', $interp);
        $len = strlen($s);
        $i = self::posRelat(self::optInt($args, 2, 1, 'sub', $interp), $len);
        $j = self::posRelat(self::optInt($args, 3, -1, 'sub', $interp), $len);

        if ($i < 1) {
            $i = 1;
        }
        if ($j > $len) {
            $j = $len;
        }
        if ($i > $j) {
            return [''];
        }

        return [substr($s, $i - 1, $j - $i + 1)];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function upper(array $args, Interpreter $interp): array
    {
        return [strtoupper(self::checkString($args, 1, 'upper', $interp))];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function lower(array $args, Interpreter $interp): array
    {
        return [strtolower(self::checkString($args, 1, 'lower', $interp))];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function rep(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'rep', $interp);
        $n = self::checkInt($args, 2, 'rep', $interp);
        $sep = ($args[2] ?? null) !== null ? self::checkString($args, 3, 'rep', $interp) : '';

        if ($n <= 0) {
            return [''];
        }
        // Bound the result size BEFORE allocating (computed as a float so the
        // product itself cannot overflow), matching reference Lua which raises
        // a catchable "resulting string too large" instead of OOM-ing.
        $resultLen = (float) $n * strlen($s) + (float) ($n - 1) * strlen($sep);
        $interp->checkAllocation($resultLen, 'string');
        if ($sep === '') {
            return [str_repeat($s, $n)];
        }

        return [implode($sep, array_fill(0, $n, $s))];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function reverse(array $args, Interpreter $interp): array
    {
        return [strrev(self::checkString($args, 1, 'reverse', $interp))];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function byte(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'byte', $interp);
        $len = strlen($s);
        $i = self::posRelat(self::optInt($args, 2, 1, 'byte', $interp), $len);
        $j = self::posRelat(self::optInt($args, 3, $i, 'byte', $interp), $len);

        if ($i < 1) {
            $i = 1;
        }
        if ($j > $len) {
            $j = $len;
        }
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
            $out[] = ord($s[$k - 1]);
        }

        return $out;
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function char(array $args, Interpreter $interp): array
    {
        $out = '';
        $count = count($args);
        for ($n = 1; $n <= $count; $n++) {
            if (($n & 1023) === 1) {
                $interp->tickInBuiltin();
            }
            $c = self::checkInt($args, $n, 'char', $interp);
            if ($c < 0 || $c > 255) {
                throw self::argError($n, 'char', 'value out of range', $interp);
            }
            $out .= chr($c);
            $interp->checkAllocation(strlen($out), 'string');
        }

        $interp->checkAllocation(strlen($out), 'string');

        return [$out];
    }

    // -----------------------------------------------------------------
    // format
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function format(array $args, Interpreter $interp): array
    {
        $fmt = self::checkString($args, 1, 'format', $interp);
        $len = strlen($fmt);
        $out = '';
        $argIndex = 2; // next Lua argument (1-based) to consume
        $i = 0;

        while ($i < $len) {
            $ch = $fmt[$i];
            if ($ch !== '%') {
                $out .= $ch;
                $interp->checkAllocation(strlen($out), 'string');
                $i++;

                continue;
            }

            $i++; // skip '%'
            if ($i >= $len) {
                throw new LuaError("invalid conversion '%' to 'format'");
            }
            if ($fmt[$i] === '%') {
                $out .= '%';
                $interp->checkAllocation(strlen($out), 'string');
                $i++;

                continue;
            }

            // Parse the spec: flags, width, precision, conversion.
            $start = $i;
            $flags = '';
            while ($i < $len && str_contains('-+ #0', $fmt[$i])) {
                $flags .= $fmt[$i];
                $i++;
            }
            $width = '';
            while ($i < $len && ctype_digit($fmt[$i])) {
                $width .= $fmt[$i];
                $i++;
            }
            $precision = null; // null = no precision given
            if ($i < $len && $fmt[$i] === '.') {
                $i++;
                $precision = '';
                while ($i < $len && ctype_digit($fmt[$i])) {
                    $precision .= $fmt[$i];
                    $i++;
                }
            }
            if ($i >= $len) {
                throw new LuaError("invalid conversion '%" . substr($fmt, $start) . "' to 'format'");
            }
            // Reference Lua rejects an over-wide field (its scanformat limits a
            // width/precision to two digits, so anything wider is an invalid
            // conversion specification). This also prevents an attacker-chosen
            // width from forcing a giant str_repeat() that OOMs the host.
            if (strlen($width) > 2 || ($precision !== null && strlen($precision) > 2)) {
                throw new LuaError(
                    "invalid conversion specification: '%" . substr($fmt, $start, $i - $start + 1) . "'",
                );
            }
            $conv = $fmt[$i];
            $spec = '%' . substr($fmt, $start, $i - $start) . $conv;
            $i++;

            switch ($conv) {
                case 'd':
                case 'i':
                case 'u':
                case 'o':
                case 'x':
                case 'X':
                    $n = self::checkInt($args, $argIndex, 'format', $interp);
                    $argIndex++;
                    $out .= self::formatInt($conv, $flags, $width, $precision, $n);
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 'c':
                    $n = self::checkInt($args, $argIndex, 'format', $interp);
                    $argIndex++;
                    $out .= chr($n & 0xFF);
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 'f':
                case 'F':
                    $n = (float) self::checkNumber($args, $argIndex, 'format', $interp);
                    $argIndex++;
                    $special = self::formatSpecialFloat($n, $conv, $flags, $width);
                    $out .= $special ?? sprintf($spec, $n);
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 'e':
                case 'E':
                    $n = (float) self::checkNumber($args, $argIndex, 'format', $interp);
                    $argIndex++;
                    $special = self::formatSpecialFloat($n, $conv, $flags, $width);
                    // PHP pads the exponent to 1 digit; C/Lua pads to >= 2.
                    $out .= $special ?? Interpreter::padExponent(sprintf($spec, $n));
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 'g':
                case 'G':
                    $n = (float) self::checkNumber($args, $argIndex, 'format', $interp);
                    $argIndex++;
                    $special = self::formatSpecialFloat($n, $conv, $flags, $width);
                    // PHP keeps a ".0" mantissa and a 1-digit exponent; C/Lua %g
                    // strips trailing zeros and pads the exponent to >= 2 digits.
                    $out .= $special ?? Interpreter::padExponent(Interpreter::stripGMantissa(sprintf($spec, $n)));
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 'a':
                case 'A':
                    // Hex float: PHP has no direct printf for it; emulate.
                    $n = self::checkNumber($args, $argIndex, 'format', $interp);
                    $argIndex++;
                    $out .= self::hexFloat((float) $n, $conv === 'A');
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 's':
                    $v = $args[$argIndex - 1] ?? null;
                    $argIndex++;
                    $str = $interp->tostring($v);
                    $out .= sprintf($spec, $str);
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                case 'q':
                    $v = $args[$argIndex - 1] ?? null;
                    $argIndex++;
                    $out .= self::quote($v, $interp);
                    $interp->checkAllocation(strlen($out), 'string');
                    break;

                default:
                    throw new LuaError("invalid conversion '%" . $conv . "' to 'format'");
            }
        }

        return [$out];
    }

    /**
     * Format an integer conversion (d/i/u/o/x/X) with C printf semantics that
     * PHP's sprintf does not fully support: the '#' alternate-form flag, the
     * ' ' (space) flag, and precision (minimum number of digits, zero-padded).
     */
    private static function formatInt(string $conv, string $flags, string $width, ?string $precision, int $n): string
    {
        $left = str_contains($flags, '-');
        $zero = str_contains($flags, '0');
        $plus = str_contains($flags, '+');
        $space = str_contains($flags, ' ');
        $alt = str_contains($flags, '#');
        $w = $width === '' ? 0 : (int) $width;
        $prec = $precision === null ? null : ($precision === '' ? 0 : (int) $precision);

        $signed = $conv === 'd' || $conv === 'i';

        // Build the raw digit string and sign prefix.
        $sign = '';
        if ($signed) {
            $neg = $n < 0;
            // Magnitude as an unsigned decimal string (handles PHP_INT_MIN).
            if ($n === PHP_INT_MIN) {
                $digits = '9223372036854775808';
            } else {
                $digits = (string) ($neg ? -$n : $n);
            }
            if ($neg) {
                $sign = '-';
            } elseif ($plus) {
                $sign = '+';
            } elseif ($space) {
                $sign = ' ';
            }
        } else {
            // Unsigned conversions: reinterpret the bit pattern as unsigned.
            $digits = self::unsignedDigits($conv, $n);
        }

        // Alternate form prefix for o/x/X.
        $prefix = '';
        if ($alt && $n !== 0) {
            if ($conv === 'x') {
                $prefix = '0x';
            } elseif ($conv === 'X') {
                $prefix = '0X';
            }
        }

        // Special case: precision 0 with value 0 produces no digits...
        if ($prec !== null && $prec === 0 && $n === 0 && $conv !== 'o') {
            $digits = '';
        }

        // Precision: minimum number of digits, zero-padded on the left.
        if ($prec !== null && strlen($digits) < $prec) {
            $digits = str_repeat('0', $prec - strlen($digits)) . $digits;
        }

        // '#' for octal forces a leading zero.
        if ($alt && $conv === 'o' && ($digits === '' || $digits[0] !== '0')) {
            $digits = '0' . $digits;
        }

        $body = $sign . $prefix . $digits;

        // Width padding. The '0' flag is ignored when precision is given (for
        // integer conversions) or when left-justifying.
        if (strlen($body) < $w) {
            $pad = $w - strlen($body);
            if ($left) {
                $body .= str_repeat(' ', $pad);
            } elseif ($zero && $prec === null) {
                // Zero pad between the sign/prefix and the digits.
                $body = $sign . $prefix . str_repeat('0', $pad) . $digits;
            } else {
                $body = str_repeat(' ', $pad) . $body;
            }
        }

        return $body;
    }

    /**
     * Render an inf/nan float for a floating conversion, applying sign flags
     * and width. Returns null when the value is finite (use normal sprintf).
     * C/Lua use lowercase "inf"/"nan" for f/e/g and uppercase for F/E/G.
     */
    private static function formatSpecialFloat(float $n, string $conv, string $flags, string $width): ?string
    {
        if (!is_nan($n) && !is_infinite($n)) {
            return null;
        }
        $upper = ctype_upper($conv);
        if (is_nan($n)) {
            $word = $upper ? 'NAN' : 'nan';
            $sign = '';
        } else {
            $word = $upper ? 'INF' : 'inf';
            if ($n < 0) {
                $sign = '-';
            } elseif (str_contains($flags, '+')) {
                $sign = '+';
            } elseif (str_contains($flags, ' ')) {
                $sign = ' ';
            } else {
                $sign = '';
            }
        }
        $body = $sign . $word;
        $w = $width === '' ? 0 : (int) $width;
        if (strlen($body) < $w) {
            $pad = str_repeat(' ', $w - strlen($body));
            $body = str_contains($flags, '-') ? $body . $pad : $pad . $body;
        }

        return $body;
    }

    /** Unsigned decimal/octal/hex digit string for a 64-bit value. */
    private static function unsignedDigits(string $conv, int $n): string
    {
        $base = match ($conv) {
            'o' => 8,
            'x', 'X' => 16,
            default => 10,
        };
        if ($n >= 0) {
            $s = $conv === 'o'
                ? decoct($n)
                : ($base === 16 ? dechex($n) : (string) $n);
        } else {
            // Interpret the two's-complement bit pattern as unsigned 64-bit.
            $hi = ($n >> 32) & 0xFFFFFFFF;
            $lo = $n & 0xFFFFFFFF;
            if ($base === 16) {
                $s = ($hi === 0) ? dechex($lo) : (dechex($hi) . sprintf('%08x', $lo));
            } elseif ($base === 8) {
                // Build octal via gmp-free manual conversion using base-2 string.
                $s = self::unsignedToBase($hi, $lo, 8);
            } else {
                $s = self::unsignedToBase($hi, $lo, 10);
            }
        }
        if ($conv === 'X') {
            $s = strtoupper($s);
        }

        return $s;
    }

    /** Convert an unsigned 64-bit value (hi/lo 32-bit limbs) to a base string. */
    private static function unsignedToBase(int $hi, int $lo, int $base): string
    {
        // Long division of the 64-bit value by $base, limb by limb.
        $digitsOut = '';
        $limbs = [$hi, $lo];
        do {
            $rem = 0;
            for ($k = 0; $k < 2; $k++) {
                $acc = ($rem << 32) | $limbs[$k];
                $limbs[$k] = intdiv($acc, $base);
                $rem = $acc % $base;
            }
            $digitsOut = ($rem < 10 ? (string) $rem : chr(87 + $rem)) . $digitsOut;
        } while ($limbs[0] !== 0 || $limbs[1] !== 0);

        return $digitsOut;
    }

    /**
     * @param list<mixed> $args
     */
    private static function checkNumber(array $args, int $n, string $fn, Interpreter $interp): int|float
    {
        $v = $args[$n - 1] ?? null;
        $num = $interp->toArithNumber($v);
        if ($num !== null) {
            return $num;
        }

        throw self::argError($n, $fn, 'number expected, got ' . self::typeOf($args, $n), $interp);
    }

    /** Emulate %a / %A hex-float formatting (Lua/C99). */
    private static function hexFloat(float $v, bool $upper): string
    {
        if (is_nan($v)) {
            return $upper ? 'NAN' : 'nan';
        }
        if (is_infinite($v)) {
            $s = $v < 0 ? '-inf' : 'inf';

            return $upper ? strtoupper($s) : $s;
        }

        $sign = '';
        if ($v < 0 || ($v === 0.0 && fdiv(1, $v) === -INF)) {
            $sign = '-';
            $v = -$v;
        }
        if ($v === 0.0) {
            $s = $sign . '0x0p+0';

            return $upper ? strtoupper(str_replace('x', 'X', $s)) : $s;
        }

        $exp = 0;
        while ($v >= 2.0) {
            $v /= 2.0;
            $exp++;
        }
        while ($v < 1.0) {
            $v *= 2.0;
            $exp--;
        }
        // v in [1,2): leading 1.
        $frac = $v - 1.0;
        $hex = '';
        for ($k = 0; $k < 13 && $frac > 0.0; $k++) {
            $frac *= 16.0;
            $digit = (int) $frac;
            $hex .= dechex($digit);
            $frac -= $digit;
        }
        $hex = rtrim($hex, '0');
        $mantissa = $hex === '' ? '1' : '1.' . $hex;
        $s = sprintf('%s0x%sp%+d', $sign, $mantissa, $exp);

        return $upper ? strtoupper(str_replace('0x', '0X', $s)) : $s;
    }

    /** Implement %q quoting per Lua 5.4. */
    private static function quote(mixed $v, Interpreter $interp): string
    {
        if (is_string($v)) {
            $out = '"';
            $len = strlen($v);
            for ($k = 0; $k < $len; $k++) {
                if (($k & 1023) === 0) {
                    $interp->tickInBuiltin();
                }
                $c = $v[$k];
                $o = ord($c);
                if ($c === '"' || $c === '\\' || $c === "\n") {
                    // Reference Lua addquoted emits backslash followed by the
                    // literal byte for newline (\ + actual 0x0a), not "\n".
                    $out .= '\\' . $c;
                } elseif ($o === 0) {
                    // Followed by digit needs zero-padding.
                    $next = $k + 1 < $len ? $v[$k + 1] : '';
                    $out .= ctype_digit($next) ? '\\000' : '\\0';
                } elseif ($o < 32 || $o === 127) {
                    $next = $k + 1 < $len ? $v[$k + 1] : '';
                    $out .= ctype_digit($next) ? sprintf('\\%03d', $o) : '\\' . $o;
                } else {
                    $out .= $c;
                }
                $interp->checkAllocation(strlen($out), 'string');
            }

            return $out . '"';
        }
        if ($v === null) {
            return 'nil';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            // LUA_MININTEGER has no decimal literal that reads back as an
            // integer, so reference Lua emits it as a hexadecimal constant.
            if ($v === PHP_INT_MIN) {
                return '0x8000000000000000';
            }

            return (string) $v;
        }
        if (is_float($v)) {
            if (is_nan($v)) {
                return '(0/0)';
            }
            if (is_infinite($v)) {
                return $v < 0 ? '-1e9999' : '1e9999';
            }
            if (floor($v) === $v) {
                // Hex float form to preserve exact value (Lua uses %a).
                return self::hexFloat($v, false);
            }

            return self::hexFloat($v, false);
        }

        throw new LuaError('value has no literal form');
    }

    // =================================================================
    // Lua pattern matching engine (port of lstrlib.c)
    // =================================================================

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function find(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'find', $interp);
        $p = self::checkString($args, 2, 'find', $interp);
        $len = strlen($s);
        $init = self::posRelat(self::optInt($args, 3, 1, 'find', $interp), $len);
        if ($init < 1) {
            $init = 1;
        } elseif ($init > $len + 1) {
            return [null];
        }
        $plain = LuaType::isTruthy($args[3] ?? null);

        // Plain find, or pattern with no specials => use direct substring search.
        if ($plain || !self::hasSpecials($p)) {
            $pos = strpos($s, $p, $init - 1);
            if ($pos === false) {
                return [null];
            }

            return [$pos + 1, $pos + strlen($p)];
        }

        $ms = new MatchState($s, $p, $interp);
        $anchor = isset($p[0]) && $p[0] === '^';
        $pStart = $anchor ? 1 : 0;
        $sPos = $init - 1;

        do {
            if ((($sPos - ($init - 1)) & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $ms->reset();
            $e = $ms->match($sPos, $pStart);
            if ($e !== null) {
                $result = [$sPos + 1, $e];
                foreach ($ms->getCaptures($sPos, $e, false) as $cap) {
                    $result[] = $cap;
                }

                return $result;
            }
            $sPos++;
        } while ($sPos <= $len && !$anchor);

        return [null];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function match(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'match', $interp);
        $p = self::checkString($args, 2, 'match', $interp);
        $len = strlen($s);
        $init = self::posRelat(self::optInt($args, 3, 1, 'match', $interp), $len);
        if ($init < 1) {
            $init = 1;
        } elseif ($init > $len + 1) {
            return [null];
        }

        $ms = new MatchState($s, $p, $interp);
        $anchor = isset($p[0]) && $p[0] === '^';
        $pStart = $anchor ? 1 : 0;
        $sPos = $init - 1;

        do {
            if ((($sPos - ($init - 1)) & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $ms->reset();
            $e = $ms->match($sPos, $pStart);
            if ($e !== null) {
                return $ms->getCaptures($sPos, $e, true);
            }
            $sPos++;
        } while ($sPos <= $len && !$anchor);

        return [null];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function gmatch(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'gmatch', $interp);
        $p = self::checkString($args, 2, 'gmatch', $interp);
        $len = strlen($s);
        $init = self::posRelat(self::optInt($args, 3, 1, 'gmatch', $interp), $len);
        if ($init < 1) {
            $init = 1;
        }

        $ms = new MatchState($s, $p, $interp);
        $pos = $init - 1; // current search start (0-based)
        $lastEnd = -1;    // end of previous match (0-based exclusive)

        $iterator = static function (array $callArgs, Interpreter $i) use ($ms, $len, &$pos, &$lastEnd): array {
            while ($pos <= $len) {
                if (($pos & 1023) === 0) {
                    $i->tickInBuiltin();
                }
                $ms->reset();
                $e = $ms->match($pos, 0);
                if ($e !== null && $e !== $lastEnd) {
                    $caps = $ms->getCaptures($pos, $e, true);
                    $lastEnd = $e;
                    $pos = $e > $pos ? $e : $pos + 1;

                    return $caps;
                }
                $pos++;
            }

            return [null];
        };

        return [$iterator];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function gsub(array $args, Interpreter $interp): array
    {
        $s = self::checkString($args, 1, 'gsub', $interp);
        $p = self::checkString($args, 2, 'gsub', $interp);
        $repl = $args[2] ?? null;
        $len = strlen($s);
        $maxN = ($args[3] ?? null) !== null
            ? self::checkInt($args, 4, 'gsub', $interp)
            : PHP_INT_MAX;

        self::checkReplType($repl, $interp);

        $ms = new MatchState($s, $p, $interp);
        $anchor = isset($p[0]) && $p[0] === '^';
        $pStart = $anchor ? 1 : 0;

        $out = '';
        $outLen = 0;
        $count = 0;
        $sPos = 0;

        while ($count < $maxN) {
            if (($sPos & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $ms->reset();
            $e = $ms->match($sPos, $pStart);
            if ($e !== null) {
                $count++;
                self::appendChecked($out, $outLen, self::applyRepl($ms, $repl, $sPos, $e, $interp), $interp);
            }
            if ($e !== null && $e > $sPos) {
                $sPos = $e; // matched non-empty: advance past it
            } elseif ($sPos < $len) {
                // Empty match: keep one char and advance.
                self::appendChecked($out, $outLen, $s[$sPos], $interp);
                $sPos++;
            } else {
                break;
            }
            if ($anchor) {
                break;
            }
        }

        // Append the rest of the subject.
        self::appendChecked($out, $outLen, substr($s, $sPos), $interp);

        return [$out, $count];
    }

    private static function appendChecked(string &$out, int &$outLen, string $chunk, Interpreter $interp): void
    {
        if ($chunk === '') {
            return;
        }
        $outLen += strlen($chunk);
        $interp->checkAllocation($outLen, 'string');
        $out .= $chunk;
    }

    private static function checkReplType(mixed $repl, Interpreter $interp): void
    {
        if (is_string($repl) || is_int($repl) || is_float($repl)
            || $repl instanceof LuaTable || $repl instanceof LuaFunction || is_callable($repl)
        ) {
            return;
        }

        throw self::argError(3, 'gsub', 'string/function/table expected, got ' . LuaType::typeName($repl), $interp);
    }

    /**
     * Compute the replacement for one match (subject[$sPos..$e)).
     */
    private static function applyRepl(
        MatchState $ms,
        mixed $repl,
        int $sPos,
        int $e,
        Interpreter $interp,
    ): string {
        $whole = substr($ms->subject, $sPos, $e - $sPos);

        if (is_string($repl) || is_int($repl) || is_float($repl)) {
            $replStr = is_string($repl) ? $repl : $interp->numberToString($repl);

            return self::substRepl($ms, $replStr, $sPos, $e, $whole, $interp);
        }

        // Function / table replacement: use the first capture (or whole match).
        $caps = $ms->getCaptures($sPos, $e, true);
        $key = $caps[0] ?? $whole;

        if ($repl instanceof LuaTable) {
            $val = $interp->index($repl, $key);
        } else {
            // function / callable
            $val = $interp->call($repl, $caps)[0] ?? null;
        }

        if ($val === null || $val === false) {
            return $whole;
        }
        if (is_string($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return $interp->numberToString($val);
        }

        throw new LuaError('invalid replacement value (a ' . LuaType::typeName($val) . ')');
    }

    /** Expand a string replacement with %0..%9 capture references and %%. */
    private static function substRepl(
        MatchState $ms,
        string $repl,
        int $sPos,
        int $e,
        string $whole,
        Interpreter $interp,
    ): string {
        $out = '';
        $len = strlen($repl);
        for ($k = 0; $k < $len; $k++) {
            if (($k & 1023) === 0) {
                $interp->tickInBuiltin();
            }
            $c = $repl[$k];
            if ($c !== '%') {
                $out .= $c;

                continue;
            }
            $k++;
            if ($k >= $len) {
                throw new LuaError("invalid use of '%' in replacement string");
            }
            $d = $repl[$k];
            if ($d === '%') {
                $out .= '%';
            } elseif ($d === '0') {
                $out .= $whole;
            } elseif (ctype_digit($d)) {
                $idx = (int) $d;
                $caps = $ms->getCaptures($sPos, $e, true);
                if (!array_key_exists($idx - 1, $caps)) {
                    throw new LuaError('invalid capture index %%' . $d . ' in replacement string');
                }
                $cap = $caps[$idx - 1];
                $out .= is_int($cap) ? (string) $cap : (string) $cap;
            } else {
                throw new LuaError("invalid use of '%' in replacement string");
            }
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Helpers shared by find/gsub
    // -----------------------------------------------------------------

    private static function hasSpecials(string $p): bool
    {
        return strpbrk($p, '^$*+?.([%-') !== false;
    }
}
