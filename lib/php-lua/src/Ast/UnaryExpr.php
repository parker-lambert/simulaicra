<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Unary op. $op is one of: - not # ~ */
final class UnaryExpr extends Expr
{
    public const int KIND = self::K_UNARY;

    public function __construct(
        public readonly string $op,
        public readonly Expr $operand,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
