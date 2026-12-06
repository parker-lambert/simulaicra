<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** ::label:: */
final class LabelStat extends Stat
{
    public const int KIND = self::K_LABEL;

    public function __construct(public readonly string $name, int $line = 0)
    {
        parent::__construct($line);
    }
}
