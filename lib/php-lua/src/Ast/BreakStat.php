<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** break. */
final class BreakStat extends Stat
{
    public const int KIND = self::K_BREAK;
}
