<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** while cond do body end. */
final class WhileStat extends Stat
{
    public const int KIND = self::K_WHILE;

    public function __construct(
        public readonly Expr $condition,
        public readonly Block $body,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
