<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** return exprs... */
final class ReturnStat extends Stat
{
    public const int KIND = self::K_RETURN;

    /** @param Expr[] $values */
    public function __construct(public readonly array $values, int $line = 0)
    {
        parent::__construct($line);
    }
}
