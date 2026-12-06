<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Table constructor:  { ... }. */
final class TableExpr extends Expr
{
    public const int KIND = self::K_TABLE;

    /** @param TableField[] $fields */
    public function __construct(public readonly array $fields, int $line = 0)
    {
        parent::__construct($line);
    }
}
