<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** String literal (already decoded). */
final class StringLiteral extends Expr
{
    public const int KIND = self::K_STRING;

    public function __construct(public readonly string $value, int $line = 0)
    {
        parent::__construct($line);
    }
}
