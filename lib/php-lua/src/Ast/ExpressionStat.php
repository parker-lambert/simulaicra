<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** An expression used as a statement (only call/method-call are legal in Lua). */
final class ExpressionStat extends Stat
{
    public const int KIND = self::K_EXPRESSION;

    public function __construct(public readonly Expr $expr, int $line = 0)
    {
        parent::__construct($line);
    }
}
