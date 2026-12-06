<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** A lone semicolon. */
final class EmptyStat extends Stat
{
    public const int KIND = self::K_EMPTY;
}
