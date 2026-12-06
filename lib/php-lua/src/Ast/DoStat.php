<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** do ... end. */
final class DoStat extends Stat
{
    public const int KIND = self::K_DO;

    public function __construct(public readonly Block $body, int $line = 0)
    {
        parent::__construct($line);
    }
}
