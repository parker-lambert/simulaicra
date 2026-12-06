<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Numeric for:  for name = start, limit [, step] do body end. */
final class NumericForStat extends Stat
{
    public const int KIND = self::K_NUMERIC_FOR;

    /** Slot of the loop variable in each iteration's fresh scope. */
    public int $varSlot = 0;

    /**
     * Whether the body lexically contains a function literal that could capture
     * this loop's per-iteration scope. When false the interpreter may reuse a
     * single scope object across iterations (no closure observes the variable),
     * which is observationally identical to a fresh variable each iteration.
     */
    public bool $bodyCaptures = true;

    public function __construct(
        public readonly string $var,
        public readonly Expr $start,
        public readonly Expr $limit,
        public readonly ?Expr $step,
        public readonly Block $body,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
