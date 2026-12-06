<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Binary op. $op is the source lexeme: + - * / // % ^ .. == ~= < <= > >= and or & | ~ << >> */
final class BinaryExpr extends Expr
{
    public const int KIND = self::K_BINARY;

    public function __construct(
        public readonly string $op,
        public readonly Expr $left,
        public readonly Expr $right,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
