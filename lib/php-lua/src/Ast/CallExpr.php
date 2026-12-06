<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Function call:  callee(args...). */
final class CallExpr extends Expr
{
    public const int KIND = self::K_CALL;

    /** @param Expr[] $args */
    public function __construct(
        public readonly Expr $callee,
        public readonly array $args,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
