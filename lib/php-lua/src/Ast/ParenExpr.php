<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/**
 * A parenthesized expression `( expr )`.
 *
 * Parentheses are semantically significant in Lua: they adjust a multi-value
 * expression (a function call or `...`) to exactly one value, even in
 * positions that would otherwise expand all results (last list element,
 * return value, table-constructor tail). This wrapper records that the inner
 * expression was parenthesized so the evaluator can perform the adjustment.
 */
final class ParenExpr extends Expr
{
    public const int KIND = self::K_PAREN;

    public function __construct(
        public readonly Expr $inner,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
