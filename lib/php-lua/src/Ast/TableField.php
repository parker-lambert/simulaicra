<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** One field in a table constructor. */
final class TableField
{
    /**
     * Exactly one form is used:
     *  - $key === null  => positional/array entry (value)
     *  - $key is Expr   => [expr] = value  (name = value sugar uses a StringLiteral key)
     */
    public function __construct(
        public readonly ?Expr $key,
        public readonly Expr $value,
    ) {}
}
