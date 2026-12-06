<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;

/**
 * The Lua 5.4 `os` library, implemented in pure PHP.
 *
 * Provides: os.time, os.clock, os.date, os.difftime, os.getenv, os.tmpname,
 * os.exit, os.remove, os.rename.
 *
 * Each function follows the builtin call convention
 * `fn(array $args, Interpreter $interp): array`.
 */
final class OsLib
{
    private function __construct() {}

    /**
     * Install the `os` table into the interpreter's globals.
     */
    public static function register(Interpreter $interp): void
    {
        $os = new LuaTable();

        $os->set('time', static fn(array $args, Interpreter $i): array => self::time($args, $i));
        $os->set('clock', static fn(array $args, Interpreter $i): array => self::clock($args, $i));
        $os->set('date', static fn(array $args, Interpreter $i): array => self::date($args, $i));
        $os->set('difftime', static fn(array $args, Interpreter $i): array => self::difftime($args, $i));
        $os->set('getenv', static fn(array $args, Interpreter $i): array => self::getenv($args, $i));
        $os->set('tmpname', static fn(array $args, Interpreter $i): array => self::tmpname($args, $i));
        $os->set('exit', static fn(array $args, Interpreter $i): array => self::exit($args, $i));
        $os->set('remove', static fn(array $args, Interpreter $i): array => self::remove($args, $i));
        $os->set('rename', static fn(array $args, Interpreter $i): array => self::rename($args, $i));

        $interp->getGlobals()->set('os', $os);
    }

    /**
     * os.time([table]) -> integer
     *
     * With no argument, returns the current Unix time. With a table argument,
     * interprets the fields year/month/day (required) and
     * hour/min/sec/isdst (optional) as local time and returns the
     * corresponding timestamp.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function time(array $args, Interpreter $interp): array
    {
        $t = $args[0] ?? null;
        if ($t === null) {
            return [time()];
        }
        if (!$t instanceof LuaTable) {
            throw self::badArg(1, 'time', 'table expected', $t);
        }

        $year = self::field($t, 'year', null);
        $month = self::field($t, 'month', null);
        $day = self::field($t, 'day', null);
        if ($year === null || $month === null || $day === null) {
            // Lua requires year/month/day to be present.
            $missing = $year === null ? 'year' : ($month === null ? 'month' : 'day');
            throw new LuaError("field '" . $missing . "' missing in date table");
        }

        $hour = self::field($t, 'hour', 12);
        $min = self::field($t, 'min', 0);
        $sec = self::field($t, 'sec', 0);

        // mktime normalizes out-of-range fields (e.g. day=0, month=13),
        // matching C mktime() semantics used by Lua.
        $ts = mktime($hour, $min, $sec, $month, $day, $year);
        if ($ts === false) {
            return [null];
        }

        return [$ts];
    }

    /**
     * os.clock() -> float
     *
     * CPU time used by the program, in seconds.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function clock(array $args, Interpreter $interp): array
    {
        $usage = function_exists('getrusage') ? getrusage() : false;
        if (is_array($usage)) {
            $user = ($usage['ru_utime.tv_sec'] ?? 0) + (($usage['ru_utime.tv_usec'] ?? 0) / 1_000_000);
            $sys = ($usage['ru_stime.tv_sec'] ?? 0) + (($usage['ru_stime.tv_usec'] ?? 0) / 1_000_000);

            return [(float) ($user + $sys)];
        }

        // Fallback: wall-clock since the start of the request.
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0.0);

        return [$start > 0.0 ? microtime(true) - $start : (float) (hrtime(true) / 1e9)];
    }

    /**
     * os.date([format [, time]]) -> string | table
     *
     * Formats a time value. A leading '!' selects UTC. The special format
     * "*t" (or "!*t") returns a table of broken-down time fields instead of
     * a string. Other formats are strftime-style.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function date(array $args, Interpreter $interp): array
    {
        $format = $args[0] ?? null;
        if ($format === null) {
            $format = '%c';
        } elseif (is_int($format) || is_float($format)) {
            $format = $interp->numberToString($format);
        } elseif (!is_string($format)) {
            throw self::badArg(1, 'date', 'string expected', $format);
        }

        $time = $args[1] ?? null;
        if ($time === null) {
            $t = time();
        } else {
            $n = $interp->toInteger($time);
            if ($n === null) {
                throw self::badArg(2, 'date', 'number expected', $time);
            }
            $t = $n;
        }

        $utc = false;
        if (str_starts_with($format, '!')) {
            $utc = true;
            $format = substr($format, 1);
        }

        $parts = $utc ? self::breakdownUtc($t) : self::breakdownLocal($t);

        if ($format === '*t') {
            $tbl = new LuaTable();
            $tbl->set('year', $parts['year']);
            $tbl->set('month', $parts['month']);
            $tbl->set('day', $parts['day']);
            $tbl->set('hour', $parts['hour']);
            $tbl->set('min', $parts['min']);
            $tbl->set('sec', $parts['sec']);
            $tbl->set('wday', $parts['wday']);
            $tbl->set('yday', $parts['yday']);
            $tbl->set('isdst', $parts['isdst']);

            return [$tbl];
        }

        return [self::strftime($format, $t, $utc)];
    }

    /**
     * os.difftime(t2 [, t1]) -> float
     *
     * Number of seconds from t1 to t2 (t1 defaults to 0).
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function difftime(array $args, Interpreter $interp): array
    {
        $t2 = $interp->toArithNumber($args[0] ?? null);
        if ($t2 === null) {
            throw self::badArg(1, 'difftime', 'number expected', $args[0] ?? null);
        }
        $t1 = 0.0;
        if (array_key_exists(1, $args) && $args[1] !== null) {
            $t1 = $interp->toArithNumber($args[1]);
            if ($t1 === null) {
                throw self::badArg(2, 'difftime', 'number expected', $args[1]);
            }
        }

        return [(float) $t2 - (float) $t1];
    }

    /**
     * os.getenv(varname) -> string | nil
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function getenv(array $args, Interpreter $interp): array
    {
        $name = self::checkString($args[0] ?? null, 1, 'getenv');
        $value = getenv($name);

        return [$value === false ? null : $value];
    }

    /**
     * os.tmpname() -> string
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function tmpname(array $args, Interpreter $interp): array
    {
        $name = @tempnam(sys_get_temp_dir(), 'lua');
        if ($name === false) {
            throw new LuaError('unable to generate a unique filename');
        }

        return [$name];
    }

    /**
     * os.exit([code [, close]]) -> (never returns)
     *
     * code defaults to success; true => 0, false => 1, number => that code.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function exit(array $args, Interpreter $interp): array
    {
        $code = 0;
        if (array_key_exists(0, $args) && $args[0] !== null) {
            $arg = $args[0];
            if (is_bool($arg)) {
                $code = $arg ? 0 : 1;
            } else {
                $n = $interp->toInteger($arg);
                if ($n === null) {
                    throw self::badArg(1, 'exit', 'number expected', $arg);
                }
                $code = $n;
            }
        }

        exit($code);
    }

    /**
     * os.remove(filename) -> true | (nil, errmsg)
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function remove(array $args, Interpreter $interp): array
    {
        $name = self::checkString($args[0] ?? null, 1, 'remove');
        $ok = is_dir($name) ? @rmdir($name) : @unlink($name);
        if ($ok) {
            return [true];
        }

        return self::fileError($name);
    }

    /**
     * os.rename(from, to) -> true | (nil, errmsg)
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function rename(array $args, Interpreter $interp): array
    {
        $from = self::checkString($args[0] ?? null, 1, 'rename');
        $to = self::checkString($args[1] ?? null, 2, 'rename');
        if (@rename($from, $to)) {
            return [true];
        }

        return self::fileError($from);
    }

    // ------------------------------------------------------------------
    // strftime subset
    // ------------------------------------------------------------------

    /**
     * Implements a faithful subset of C strftime for os.date.
     *
     * Supported conversions: a A b B c d e H I j m M p S U w W x X y Y Z %
     * (n and t are also handled as newline/tab). Unknown specifiers are
     * emitted verbatim (with the leading '%').
     */
    private static function strftime(string $format, int $t, bool $utc): string
    {
        $p = $utc ? self::breakdownUtc($t) : self::breakdownLocal($t);

        $months = ['January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December'];
        $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        $monShort = self::shorten($months);
        $dayShort = self::shorten($days);

        $wday = $p['wday'] - 1;       // 0..6, Sunday = 0
        $mon = $p['month'];           // 1..12
        $hour = $p['hour'];
        $hour12 = $hour % 12;
        if ($hour12 === 0) {
            $hour12 = 12;
        }

        $out = '';
        $len = strlen($format);
        for ($idx = 0; $idx < $len; $idx++) {
            $ch = $format[$idx];
            if ($ch !== '%') {
                $out .= $ch;
                continue;
            }
            $idx++;
            if ($idx >= $len) {
                $out .= '%';
                break;
            }
            $spec = $format[$idx];
            $out .= match ($spec) {
                'a' => $dayShort[$wday],
                'A' => $days[$wday],
                'b', 'h' => $monShort[$mon - 1],
                'B' => $months[$mon - 1],
                'c' => self::strftime('%a %b %e %H:%M:%S %Y', $t, $utc),
                'd' => sprintf('%02d', $p['day']),
                'e' => sprintf('%2d', $p['day']),
                'H' => sprintf('%02d', $hour),
                'I' => sprintf('%02d', $hour12),
                'j' => sprintf('%03d', $p['yday']),
                'm' => sprintf('%02d', $mon),
                'M' => sprintf('%02d', $p['min']),
                'n' => "\n",
                'p' => $hour < 12 ? 'AM' : 'PM',
                'S' => sprintf('%02d', $p['sec']),
                't' => "\t",
                'U' => sprintf('%02d', self::weekOfYear($p['yday'], $wday, 0)),
                'w' => (string) $wday,
                'W' => sprintf('%02d', self::weekOfYear($p['yday'], $wday, 1)),
                'x' => self::strftime('%m/%d/%y', $t, $utc),
                'X' => self::strftime('%H:%M:%S', $t, $utc),
                'y' => sprintf('%02d', $p['year'] % 100),
                'Y' => (string) $p['year'],
                'Z' => $p['tzname'],
                '%' => '%',
                default => '%' . $spec,
            };
        }

        return $out;
    }

    /**
     * Compute the week-of-year (00..53) the way strftime's %U/%W do.
     *
     * @param int $yday 1-based day of year
     * @param int $wday 0..6 (Sunday=0)
     * @param int $firstWeekday 0 for %U (Sunday-based), 1 for %W (Monday-based)
     */
    private static function weekOfYear(int $yday, int $wday, int $firstWeekday): int
    {
        $yday0 = $yday - 1; // 0-based
        // Day-of-week relative to the chosen first weekday.
        $rel = ($wday - $firstWeekday + 7) % 7;

        return intdiv($yday0 - $rel + 7, 7);
    }

    // ------------------------------------------------------------------
    // Time breakdown helpers
    // ------------------------------------------------------------------

    /**
     * Break a timestamp down into local-time fields.
     *
     * @return array{year:int,month:int,day:int,hour:int,min:int,sec:int,wday:int,yday:int,isdst:bool,tzname:string}
     */
    private static function breakdownLocal(int $t): array
    {
        return self::breakdown($t, false);
    }

    /**
     * Break a timestamp down into UTC fields.
     *
     * @return array{year:int,month:int,day:int,hour:int,min:int,sec:int,wday:int,yday:int,isdst:bool,tzname:string}
     */
    private static function breakdownUtc(int $t): array
    {
        return self::breakdown($t, true);
    }

    /**
     * @return array{year:int,month:int,day:int,hour:int,min:int,sec:int,wday:int,yday:int,isdst:bool,tzname:string}
     */
    private static function breakdown(int $t, bool $utc): array
    {
        if ($utc) {
            return self::gmdateFields($t);
        }

        $d = getdate($t);

        return [
            'year' => $d['year'],
            'month' => $d['mon'],
            'day' => $d['mday'],
            'hour' => $d['hours'],
            'min' => $d['minutes'],
            'sec' => $d['seconds'],
            'wday' => $d['wday'] + 1,   // Lua: 1..7, Sunday = 1
            'yday' => $d['yday'] + 1,   // Lua: 1..366
            'isdst' => (bool) (idate('I', $t) ?: false),
            'tzname' => self::localTzName($t),
        ];
    }

    /**
     * @return array{year:int,month:int,day:int,hour:int,min:int,sec:int,wday:int,yday:int,isdst:bool,tzname:string}
     */
    private static function gmdateFields(int $t): array
    {
        return [
            'year' => (int) gmdate('Y', $t),
            'month' => (int) gmdate('n', $t),
            'day' => (int) gmdate('j', $t),
            'hour' => (int) gmdate('G', $t),
            'min' => (int) gmdate('i', $t),
            'sec' => (int) gmdate('s', $t),
            'wday' => ((int) gmdate('w', $t)) + 1,
            'yday' => ((int) gmdate('z', $t)) + 1,
            'isdst' => false,
            'tzname' => 'UTC',
        ];
    }

    private static function localTzName(int $t): string
    {
        $name = date('T', $t);

        return $name !== '' ? $name : date_default_timezone_get();
    }

    // ------------------------------------------------------------------
    // Argument / field helpers
    // ------------------------------------------------------------------

    /**
     * Read an integer field from a date table, applying a default when absent.
     */
    private static function field(LuaTable $t, string $name, ?int $default): ?int
    {
        $v = $t->get($name);
        if ($v === null) {
            return $default;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (int) $v;
        }
        throw new LuaError("field '" . $name . "' is not an integer");
    }

    private static function checkString(mixed $v, int $n, string $fn): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        throw self::badArg($n, $fn, 'string expected', $v);
    }

    /**
     * Build a "(nil, message, errno)" tuple for failed file operations.
     *
     * @return list<mixed>
     */
    private static function fileError(string $name): array
    {
        $err = error_get_last();
        $msg = $err['message'] ?? 'operation failed';
        // Strip the PHP function prefix ("unlink(...): ...").
        if (($pos = strpos($msg, '): ')) !== false) {
            $msg = substr($msg, $pos + 3);
        }

        return [null, $name . ': ' . $msg];
    }

    private static function badArg(int $n, string $fn, string $expected, mixed $got): LuaError
    {
        return new LuaError(sprintf(
            "bad argument #%d to '%s' (%s, got %s)",
            $n,
            $fn,
            $expected,
            LuaType::typeName($got),
        ));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function shorten(array $names): array
    {
        return array_map(static fn(string $s): string => substr($s, 0, 3), $names);
    }
}
