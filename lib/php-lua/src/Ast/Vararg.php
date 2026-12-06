<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** The `...` vararg expression. */
final class Vararg extends Expr
{
    public const int KIND = self::K_VARARG;
}
