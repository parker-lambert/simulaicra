<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;
use stdClass;

/**
 * The Lua 5.4 `math` library.
 *
 * Installs a `math` table into _G with constants (pi, huge, maxinteger,
 * mininteger) and functions that honor the integer/float subtype distinction.
 */
final class MathLib
{
    private function __construct() {}

    /**
     * Install the math library into the interpreter's globals.
     */
    public static function register(Interpreter $interp): void
    {
        $math = new LuaTable();

        $math->set('pi', M_PI);
        $math->set('huge', INF);
        $math->set('maxinteger', PHP_INT_MAX);
        $math->set('mininteger', PHP_INT_MIN);

        // Random number generator state, captured by the closures below.
        $rng = new \Random\Randomizer();
        $rngBox = new stdClass();
        $rngBox->engine = $rng;

        $math->set('abs', static function (array $args, Interpreter $i): array {
            $n = self::checkNumber($i, $args, 1, 'abs');
            if (is_int($n)) {
                // Lua wraps mininteger like C abs on two's complement:
                // abs(PHP_INT_MIN) stays PHP_INT_MIN (negating it would
                // overflow to a float in PHP).
                if ($n === PHP_INT_MIN) {
                    return [PHP_INT_MIN];
                }

                return [$n < 0 ? -$n : $n];
            }

            return [abs($n)];
        });

        $math->set('ceil', static function (array $args, Interpreter $i): array {
            $n = self::checkNumber($i, $args, 1, 'ceil');
            if (is_int($n)) {
                return [$n];
            }

            return [self::pushNumInt(ceil($n))];
        });

        $math->set('floor', static function (array $args, Interpreter $i): array {
            $n = self::checkNumber($i, $args, 1, 'floor');
            if (is_int($n)) {
                return [$n];
            }

            return [self::pushNumInt(floor($n))];
        });

        $math->set('sqrt', self::unary('sqrt', static fn(float $x): float => sqrt($x)));
        $math->set('sin', self::unary('sin', static fn(float $x): float => sin($x)));
        $math->set('cos', self::unary('cos', static fn(float $x): float => cos($x)));
        $math->set('tan', self::unary('tan', static fn(float $x): float => tan($x)));
        $math->set('asin', self::unary('asin', static fn(float $x): float => asin($x)));
        $math->set('acos', self::unary('acos', static fn(float $x): float => acos($x)));
        $math->set('exp', self::unary('exp', static fn(float $x): float => exp($x)));

        // atan(y [, x]): defaults x to 1.0; uses two-argument atan2.
        $math->set('atan', static function (array $args, Interpreter $i): array {
            $y = self::checkNumber($i, $args, 1, 'atan');
            $x = array_key_exists(1, $args) && $args[1] !== null
                ? self::checkNumber($i, $args, 2, 'atan')
                : 1.0;

            return [atan2((float) $y, (float) $x)];
        });

        // log(x [, base]).
        $math->set('log', static function (array $args, Interpreter $i): array {
            $x = (float) self::checkNumber($i, $args, 1, 'log');
            if (!array_key_exists(1, $args) || $args[1] === null) {
                return [log($x)];
            }
            $base = (float) self::checkNumber($i, $args, 2, 'log');
            if ($base === 2.0) {
                return [log($x, 2.0)];
            }
            if ($base === 10.0) {
                return [log10($x)];
            }

            return [log($x) / log($base)];
        });

        // fmod(x, y): C fmod; preserves integer subtype when both are integers.
        $math->set('fmod', static function (array $args, Interpreter $i): array {
            $x = self::checkNumber($i, $args, 1, 'fmod');
            $y = self::checkNumber($i, $args, 2, 'fmod');
            if (is_int($x) && is_int($y)) {
                if ($y === 0) {
                    throw LuaError::argError(2, 'fmod', 'zero', $i);
                }
                if ($y === -1) {
                    // Avoid INT overflow on mininteger % -1.
                    return [0];
                }

                return [$x % $y];
            }

            return [fmod((float) $x, (float) $y)];
        });

        // modf(x): integral part and fractional part. The integral part is
        // returned as an integer when it fits in a lua_Integer, otherwise as a
        // float (mirrors lmathlib math_modf via pushnumint).
        $math->set('modf', static function (array $args, Interpreter $i): array {
            $n = (float) self::checkNumber($i, $args, 1, 'modf');
            if (is_infinite($n)) {
                return [$n, 0.0];
            }
            $intPart = $n >= 0 ? floor($n) : ceil($n);
            $frac = is_nan($n) ? $n : $n - $intPart;

            return [self::pushNumInt($intPart), $frac];
        });

        // max/min mirror lmathlib: they do NOT coerce arguments to numbers but
        // select via the raw '<' relational operator over the values as given.
        // So strings compare lexicographically, and a string-vs-number mix
        // raises "attempt to compare ..." rather than "number expected".
        $math->set('max', static function (array $args, Interpreter $i): array {
            $n = count($args);
            if ($n === 0) {
                throw LuaError::argError(1, 'max', 'value expected', $i);
            }
            $best = $args[0];
            for ($k = 1; $k < $n; $k++) {
                $cur = $args[$k];
                if ($i->applyBinary('<', $best, $cur, $i->currentLine())) {
                    $best = $cur;
                }
            }

            return [$best];
        });

        $math->set('min', static function (array $args, Interpreter $i): array {
            $n = count($args);
            if ($n === 0) {
                throw LuaError::argError(1, 'min', 'value expected', $i);
            }
            $best = $args[0];
            for ($k = 1; $k < $n; $k++) {
                $cur = $args[$k];
                if ($i->applyBinary('<', $cur, $best, $i->currentLine())) {
                    $best = $cur;
                }
            }

            return [$best];
        });

        $math->set('random', static function (array $args, Interpreter $i) use ($rngBox): array {
            /** @var \Random\Randomizer $engine */
            $engine = $rngBox->engine;
            $n = count($args);

            if ($n === 0) {
                // Float in [0, 1).
                return [$engine->nextFloat()];
            }

            $low = 1;
            if ($n === 1) {
                $high = self::checkInteger($i, $args, 1, 'random');
            } else {
                $low = self::checkInteger($i, $args, 1, 'random');
                $high = self::checkInteger($i, $args, 2, 'random');
            }

            if ($low > $high) {
                throw LuaError::argError($n, 'random', 'interval is empty', $i);
            }

            return [$engine->getInt($low, $high)];
        });

        $math->set('randomseed', static function (array $args, Interpreter $i) use ($rngBox): array {
            if (array_key_exists(0, $args) && $args[0] !== null) {
                $seed = self::checkNumber($i, $args, 1, 'randomseed');
                // Derive a deterministic 64-bit seed from the Lua number.
                if (is_float($seed)) {
                    $bits = unpack('q', pack('d', $seed));
                    $seedInt = $bits[1];
                } else {
                    $seedInt = $seed;
                }
                $engine = new \Random\Engine\Mt19937($seedInt & PHP_INT_MAX);
            } else {
                $engine = new \Random\Engine\Secure();
            }
            $rngBox->engine = new \Random\Randomizer($engine);

            return [];
        });

        $math->set('tointeger', static function (array $args, Interpreter $i): array {
            $v = $args[0] ?? null;
            // Lua 5.4 math.tointeger coerces via the generic tonumber path, so
            // a numeric string that names an exact integer also converts.
            if (is_string($v)) {
                $v = $i->strToNumber($v);
            }
            if (is_int($v)) {
                return [$v];
            }
            if (is_float($v)) {
                // Must be integral and strictly inside the signed 64-bit range:
                // 2^63 (== (float)PHP_INT_MAX rounded up) is NOT representable.
                if (is_finite($v) && floor($v) === $v
                    && $v >= -9223372036854775808.0 && $v < 9223372036854775808.0
                ) {
                    return [(int) $v];
                }
            }

            return [null];
        });

        $math->set('type', static function (array $args, Interpreter $i): array {
            $v = $args[0] ?? null;
            if (is_int($v)) {
                return ['integer'];
            }
            if (is_float($v)) {
                return ['float'];
            }

            return [null];
        });

        // ult(m, n): unsigned 64-bit less-than over two integers.
        $math->set('ult', static function (array $args, Interpreter $i): array {
            $m = self::checkInteger($i, $args, 1, 'ult');
            $n = self::checkInteger($i, $args, 2, 'ult');

            // Compare as unsigned: flip the sign bit then compare signed.
            $flip = PHP_INT_MIN; // 0x8000000000000000
            $um = $m ^ $flip;
            $un = $n ^ $flip;

            return [$um < $un];
        });

        $interp->getGlobals()->set('math', $math);
    }

    /**
     * Build a unary float function builtin that coerces its argument to a
     * number and returns a float result.
     *
     * @param callable(float):float $fn
     *
     * @return callable(list<mixed>, Interpreter):list<mixed>
     */
    private static function unary(string $name, callable $fn): callable
    {
        return static function (array $args, Interpreter $i) use ($name, $fn): array {
            $n = self::checkNumber($i, $args, 1, $name);

            return [$fn((float) $n)];
        };
    }

    /**
     * Validate argument #$pos as a number (accepting numeric strings, per Lua
     * arithmetic coercion). Returns the int|float value.
     *
     * @param list<mixed> $args
     */
    private static function checkNumber(Interpreter $i, array $args, int $pos, string $fn): int|float
    {
        $hasArg = array_key_exists($pos - 1, $args);
        $v = $hasArg ? $args[$pos - 1] : null;
        $num = $i->toArithNumber($v);
        if ($num === null) {
            $got = $hasArg ? LuaType::typeName($v) : 'no value';
            throw LuaError::argError($pos, $fn, sprintf('number expected, got %s', $got), $i);
        }

        return $num;
    }

    /**
     * Validate argument #$pos as an integer (numbers with integral value, or
     * numeric strings that represent integers).
     *
     * @param list<mixed> $args
     */
    private static function checkInteger(Interpreter $i, array $args, int $pos, string $fn): int
    {
        $hasArg = array_key_exists($pos - 1, $args);
        $v = $hasArg ? $args[$pos - 1] : null;
        $int = $i->toInteger($v);
        if ($int === null) {
            // Distinguish "has no integer representation" from "not a number".
            if ($i->toArithNumber($v) !== null) {
                throw LuaError::argError($pos, $fn, 'number has no integer representation', $i);
            }
            $got = $hasArg ? LuaType::typeName($v) : 'no value';
            throw LuaError::argError($pos, $fn, sprintf('number expected, got %s', $got), $i);
        }

        return $int;
    }


    /**
     * Like lua's pushnumint: return an integral float as an integer when it
     * fits in the signed 64-bit range, otherwise keep it as a float.
     */
    private static function pushNumInt(float $v): int|float
    {
        if (is_finite($v) && floor($v) === $v
            && $v >= -9223372036854775808.0 && $v < 9223372036854775808.0
        ) {
            return (int) $v;
        }

        return $v;
    }
}
