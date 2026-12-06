<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** true / false literal. */
final class BooleanLiteral extends Expr
{
    public const int KIND = self::K_BOOLEAN;

    public function __construct(public readonly bool $value, int $line = 0)
    {
        parent::__construct($line);
    }
}
