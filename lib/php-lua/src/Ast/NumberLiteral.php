<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Numeric literal; $value is int or float per Lua 5.4 subtype rules. */
final class NumberLiteral extends Expr
{
    public const int KIND = self::K_NUMBER;

    public function __construct(public readonly int|float $value, int $line = 0)
    {
        parent::__construct($line);
    }
}
