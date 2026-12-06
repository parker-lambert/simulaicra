<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Assignment:  targets... = values...  (targets are NameExpr or IndexExpr). */
final class AssignStat extends Stat
{
    public const int KIND = self::K_ASSIGN;

    /**
     * @param Expr[] $targets
     * @param Expr[] $values
     */
    public function __construct(
        public readonly array $targets,
        public readonly array $values,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
