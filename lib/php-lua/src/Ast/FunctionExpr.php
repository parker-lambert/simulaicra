<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Function literal (closure). */
final class FunctionExpr extends Expr
{
    public const int KIND = self::K_FUNCTION;

    /**
     * Slots assigned by the Resolver, parallel to $params: index of each
     * parameter within the function activation's root scope.
     *
     * @var list<int>
     */
    public array $paramSlots = [];

    /**
     * @param string[] $params named parameters
     * @param bool $isVararg whether the param list ends with ...
     */
    public function __construct(
        public readonly array $params,
        public readonly bool $isVararg,
        public readonly Block $body,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
