<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/**
 * function a.b.c[:method](...) ... end — desugared form.
 * $target is the assignment target (NameExpr / IndexExpr), $func is the closure.
 * When $isMethod, the closure already has an implicit leading 'self' param.
 */
final class FunctionDeclStat extends Stat
{
    public const int KIND = self::K_FUNCTION_DECL;

    public function __construct(
        public readonly Expr $target,
        public readonly FunctionExpr $func,
        public readonly bool $isMethod,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
