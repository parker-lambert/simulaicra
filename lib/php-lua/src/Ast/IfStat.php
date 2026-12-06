<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** if/elseif/else. */
final class IfStat extends Stat
{
    public const int KIND = self::K_IF;

    /** @param IfClause[] $clauses ordered if, elseif... */
    public function __construct(
        public readonly array $clauses,
        public readonly ?Block $elseBody,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
