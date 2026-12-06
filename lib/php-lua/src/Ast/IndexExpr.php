<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Indexing: target[index]  (dot access a.b is sugar with a StringLiteral index). */
final class IndexExpr extends Expr
{
    public const int KIND = self::K_INDEX;

    public function __construct(
        public readonly Expr $target,
        public readonly Expr $index,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
