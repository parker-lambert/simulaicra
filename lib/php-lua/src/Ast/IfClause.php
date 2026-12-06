<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** One if/elseif arm. */
final class IfClause
{
    public function __construct(
        public readonly Expr $condition,
        public readonly Block $body,
    ) {}
}
