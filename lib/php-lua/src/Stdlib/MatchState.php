<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;

/**
 * A single Lua-pattern matching attempt over a subject string.
 *
 * This is a faithful port of the recursive matcher in Lua 5.4's lstrlib.c.
 * All offsets are 0-based byte offsets into the subject. The pattern likewise
 * uses 0-based offsets. Captures are recorded as (start, len) pairs, where a
 * len of CAP_POSITION marks a position capture `()` and CAP_UNFINISHED marks
 * an open capture being matched.
 *
 * Not for direct stdlib use except via StringLib; lives in its own file to
 * satisfy strict PSR-4 (one class per file).
 */
final class MatchState
{
    private const MAX_CAPTURES = 32;
    private const CAP_UNFINISHED = -1;
    private const CAP_POSITION = -2;
    private const MAX_RECURSION = 220;

    /** @var list<array{start: int, len: int}> */
    private array $capture = [];

    private int $level = 0;
    private int $matchDepth = 0;

    /**
     * Counts match() entries so we can periodically run the interpreter's
     * sandbox checkpoint. Catastrophic backtracking explores an exponential
     * number of match() calls without ever returning to a Lua statement, so
     * the per-statement tick() never fires; sampling here surfaces the
     * wall-clock timeout / instruction budget as a catchable LuaError.
     */
    private int $ticks = 0;

    /** How many match() entries between sandbox checkpoints. */
    private const TICK_INTERVAL = 2048;

    private readonly int $sLen;
    private readonly int $pLen;

    public function __construct(
        public readonly string $subject,
        public readonly string $pattern,
        private readonly Interpreter $interp,
    ) {
        $this->sLen = strlen($subject);
        $this->pLen = strlen($pattern);
    }

    /** Reset capture state for a fresh match attempt at a new position. */
    public function reset(): void
    {
        $this->capture = [];
        $this->level = 0;
        $this->matchDepth = 0;
    }

    /**
     * Try to match pattern[$p..] against subject[$s..].
     * Returns the 0-based end offset in the subject on success, or null.
     */
    public function match(int $s, int $p): ?int
    {
        if (++$this->matchDepth > self::MAX_RECURSION) {
            throw new LuaError('pattern too complex');
        }
        // Periodically charge the matcher's work against the run's wall-clock /
        // instruction budget so catastrophic backtracking inside one stdlib
        // call cannot bypass the sandbox timeout.
        if ((++$this->ticks % self::TICK_INTERVAL) === 0) {
            $this->interp->tickInBuiltin();
        }

        $result = null;
        while (true) {
            if ($p >= $this->pLen) {
                $result = $s;
                break;
            }

            $pc = $this->pattern[$p];
            switch ($pc) {
                case '(':
                    if ($p + 1 < $this->pLen && $this->pattern[$p + 1] === ')') {
                        $result = $this->startCapture($s, $p + 2, self::CAP_POSITION);
                    } else {
                        $result = $this->startCapture($s, $p + 1, self::CAP_UNFINISHED);
                    }
                    break 2;

                case ')':
                    $result = $this->endCapture($s, $p + 1);
                    break 2;

                case '$':
                    if ($p + 1 === $this->pLen) {
                        $result = ($s === $this->sLen) ? $s : null;
                        break 2;
                    }
                    // Not at end of pattern => literal '$'.
                    $result = $this->defaultMatch($s, $p);
                    break 2;

                case '%':
                    $next = $p + 1 < $this->pLen ? $this->pattern[$p + 1] : '';
                    if ($next === 'b') {
                        $s2 = $this->matchBalance($s, $p + 2);
                        if ($s2 === null) {
                            $result = null;
                            break 2;
                        }
                        $s = $s2;
                        $p += 4;

                        continue 2; // loop with new s, p
                    }
                    if ($next === 'f') {
                        $p += 2;
                        if ($p >= $this->pLen || $this->pattern[$p] !== '[') {
                            throw new LuaError("missing '[' after '%f' in pattern");
                        }
                        $ep = $this->classEnd($p);
                        $prev = $s === 0 ? "\0" : $this->subject[$s - 1];
                        $cur = $s < $this->sLen ? $this->subject[$s] : "\0";
                        if (!$this->matchClass2($prev, $p, $ep - 1) && $this->matchClass2($cur, $p, $ep - 1)) {
                            $p = $ep;

                            continue 2;
                        }
                        $result = null;
                        break 2;
                    }
                    if ($next !== '' && ctype_digit($next)) {
                        $s2 = $this->matchCapture($s, (int) $next);
                        if ($s2 === null) {
                            $result = null;
                            break 2;
                        }
                        $s = $s2;
                        $p += 2;

                        continue 2;
                    }
                    // Otherwise a normal class like %a etc; fall through.
                    $result = $this->defaultMatch($s, $p);
                    break 2;

                default:
                    $result = $this->defaultMatch($s, $p);
                    break 2;
            }
        }

        $this->matchDepth--;

        return $result;
    }

    /**
     * Handle a single pattern item (a class possibly followed by a quantifier).
     */
    private function defaultMatch(int $s, int $p): ?int
    {
        $ep = $this->classEnd($p);
        $matches = $s < $this->sLen && $this->singleMatch($this->subject[$s], $p, $ep);

        $quant = $ep < $this->pLen ? $this->pattern[$ep] : '';
        switch ($quant) {
            case '?':
                if ($matches) {
                    $r = $this->match($s + 1, $ep + 1);
                    if ($r !== null) {
                        return $r;
                    }
                }

                return $this->match($s, $ep + 1);

            case '+':
                return $matches ? $this->maxExpand($s + 1, $p, $ep) : null;

            case '*':
                return $this->maxExpand($s, $p, $ep);

            case '-':
                return $this->minExpand($s, $p, $ep);

            default:
                if (!$matches) {
                    return null;
                }

                return $this->match($s + 1, $ep);
        }
    }

    private function maxExpand(int $s, int $p, int $ep): ?int
    {
        $i = 0;
        while ($s + $i < $this->sLen && $this->singleMatch($this->subject[$s + $i], $p, $ep)) {
            $i++;
        }
        while ($i >= 0) {
            $r = $this->match($s + $i, $ep + 1);
            if ($r !== null) {
                return $r;
            }
            $i--;
        }

        return null;
    }

    private function minExpand(int $s, int $p, int $ep): ?int
    {
        while (true) {
            $r = $this->match($s, $ep + 1);
            if ($r !== null) {
                return $r;
            }
            if ($s < $this->sLen && $this->singleMatch($this->subject[$s], $p, $ep)) {
                $s++;
            } else {
                return null;
            }
        }
    }

    private function startCapture(int $s, int $p, int $what): ?int
    {
        if ($this->level >= self::MAX_CAPTURES) {
            throw new LuaError('too many captures');
        }
        $this->capture[$this->level] = ['start' => $s, 'len' => $what];
        $this->level++;
        $r = $this->match($s, $p);
        if ($r === null) {
            $this->level--;
        }

        return $r;
    }

    private function endCapture(int $s, int $p): ?int
    {
        $l = $this->captureToClose();
        $this->capture[$l]['len'] = $s - $this->capture[$l]['start'];
        $r = $this->match($s, $p);
        if ($r === null) {
            $this->capture[$l]['len'] = self::CAP_UNFINISHED;
        }

        return $r;
    }

    private function captureToClose(): int
    {
        for ($l = $this->level - 1; $l >= 0; $l--) {
            if ($this->capture[$l]['len'] === self::CAP_UNFINISHED) {
                return $l;
            }
        }

        throw new LuaError('invalid pattern capture');
    }

    private function matchCapture(int $s, int $index): ?int
    {
        $l = $this->checkCapture($index);
        $clen = $this->capture[$l]['len'];
        $cstart = $this->capture[$l]['start'];
        if ($this->sLen - $s >= $clen
            && substr_compare($this->subject, substr($this->subject, $cstart, $clen), $s, $clen) === 0
        ) {
            return $s + $clen;
        }

        return null;
    }

    private function checkCapture(int $index): int
    {
        $l = $index - 1;
        if ($l < 0 || $l >= $this->level || $this->capture[$l]['len'] === self::CAP_UNFINISHED) {
            throw new LuaError('invalid capture index %' . $index . ' in pattern');
        }

        return $l;
    }

    private function matchBalance(int $s, int $p): ?int
    {
        if ($p + 1 >= $this->pLen) {
            throw new LuaError("missing arguments to '%b' in pattern");
        }
        if ($s >= $this->sLen || $this->subject[$s] !== $this->pattern[$p]) {
            return null;
        }
        $open = $this->pattern[$p];
        $close = $this->pattern[$p + 1];
        $cont = 1;
        $i = $s + 1;
        while ($i < $this->sLen) {
            if ($this->subject[$i] === $close) {
                if (--$cont === 0) {
                    return $i + 1;
                }
            } elseif ($this->subject[$i] === $open) {
                $cont++;
            }
            $i++;
        }

        return null;
    }

    /**
     * Return the offset just past the pattern item starting at $p (handling
     * %-escapes and [...] sets).
     */
    private function classEnd(int $p): int
    {
        $c = $this->pattern[$p];
        $p++;
        if ($c === '%') {
            if ($p >= $this->pLen) {
                throw new LuaError("malformed pattern (ends with '%')");
            }

            return $p + 1;
        }
        if ($c === '[') {
            if ($p < $this->pLen && $this->pattern[$p] === '^') {
                $p++;
            }
            do {
                if ($p >= $this->pLen) {
                    throw new LuaError("malformed pattern (missing ']')");
                }
                $cc = $this->pattern[$p];
                $p++;
                if ($cc === '%') {
                    if ($p >= $this->pLen) {
                        throw new LuaError("malformed pattern (ends with '%')");
                    }
                    $p++;
                }
            } while ($p >= $this->pLen || $this->pattern[$p] !== ']');

            return $p + 1;
        }

        return $p;
    }

    /** Does the single subject char $c match the pattern item at [$p, $ep)? */
    private function singleMatch(string $c, int $p, int $ep): bool
    {
        $pc = $this->pattern[$p];
        switch ($pc) {
            case '.':
                return true;
            case '%':
                return $this->matchClass($c, $this->pattern[$p + 1]);
            case '[':
                return $this->matchClass2($c, $p, $ep - 1);
            default:
                return $pc === $c;
        }
    }

    /** Match a char against a %-class letter (e.g. a, d, s, w, ...). */
    private function matchClass(string $c, string $cl): bool
    {
        $lower = strtolower($cl);
        switch ($lower) {
            case 'a':
                $res = ctype_alpha($c);
                break;
            case 'd':
                $res = ctype_digit($c);
                break;
            case 's':
                $res = $c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\v" || $c === "\f";
                break;
            case 'w':
                $res = ctype_alnum($c);
                break;
            case 'l':
                $res = ctype_lower($c);
                break;
            case 'u':
                $res = ctype_upper($c);
                break;
            case 'p':
                $res = ctype_punct($c);
                break;
            case 'c':
                $res = ctype_cntrl($c);
                break;
            case 'x':
                $res = ctype_xdigit($c);
                break;
            case 'g':
                $res = ctype_graph($c);
                break;
            default:
                // Not a class: an escaped literal char (%% , %( etc.)
                return $cl === $c;
        }

        // Uppercase class letter => complement.
        return ctype_upper($cl) ? !$res : $res;
    }

    /**
     * Match a char against a set [...] occupying pattern[$p .. $ec], where $ec
     * is the index of the closing ']'.
     */
    private function matchClass2(string $c, int $p, int $ec): bool
    {
        $sig = true;
        $i = $p + 1; // skip '['
        if ($i < $ec && $this->pattern[$i] === '^') {
            $sig = false;
            $i++;
        }
        while ($i < $ec) {
            if ($this->pattern[$i] === '%') {
                $i++;
                if ($this->matchClass($c, $this->pattern[$i])) {
                    return $sig;
                }
                $i++;
            } elseif ($i + 2 < $ec && $this->pattern[$i + 1] === '-') {
                // Range a-z.
                if (ord($this->pattern[$i]) <= ord($c) && ord($c) <= ord($this->pattern[$i + 2])) {
                    return $sig;
                }
                $i += 3;
            } else {
                if ($this->pattern[$i] === $c) {
                    return $sig;
                }
                $i++;
            }
        }

        return !$sig;
    }

    /**
     * After a successful match spanning subject[$s..$e), produce the capture
     * list. If there are no explicit captures and $wholeMatchIfNone, return the
     * whole matched substring as the single result.
     *
     * @return list<mixed>
     */
    public function getCaptures(int $s, int $e, bool $wholeMatchIfNone): array
    {
        $n = $this->level;
        if ($n === 0 && $wholeMatchIfNone) {
            return [substr($this->subject, $s, $e - $s)];
        }

        $out = [];
        for ($l = 0; $l < $n; $l++) {
            $out[] = $this->oneCapture($l, $s, $e);
        }

        return $out;
    }

    private function oneCapture(int $l, int $s, int $e): mixed
    {
        $cap = $this->capture[$l];
        if ($cap['len'] === self::CAP_POSITION) {
            return $cap['start'] + 1; // 1-based position
        }
        if ($cap['len'] === self::CAP_UNFINISHED) {
            throw new LuaError('unfinished capture');
        }

        return substr($this->subject, $cap['start'], $cap['len']);
    }
}
