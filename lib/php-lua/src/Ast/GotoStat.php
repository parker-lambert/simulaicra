<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** goto label. */
final class GotoStat extends Stat
{
    public const int KIND = self::K_GOTO;

    public function __construct(public readonly string $label, int $line = 0)
    {
        parent::__construct($line);
    }
}
