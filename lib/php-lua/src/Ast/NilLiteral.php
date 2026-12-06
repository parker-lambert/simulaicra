<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** nil literal. */
final class NilLiteral extends Expr
{
    public const int KIND = self::K_NIL;
}
