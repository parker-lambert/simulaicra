<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Method call:  receiver:method(args...)  (implicit self). */
final class MethodCallExpr extends Expr
{
    public const int KIND = self::K_METHOD_CALL;

    /** @param Expr[] $args */
    public function __construct(
        public readonly Expr $receiver,
        public readonly string $method,
        public readonly array $args,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
