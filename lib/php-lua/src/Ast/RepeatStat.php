<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** repeat body until cond.  (cond sees body's locals — evaluator must honor this.) */
final class RepeatStat extends Stat
{
    public const int KIND = self::K_REPEAT;

    public function __construct(
        public readonly Block $body,
        public readonly Expr $condition,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
