<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** local function name(...) ... end. */
final class LocalFunctionStat extends Stat
{
    public const int KIND = self::K_LOCAL_FUNCTION;

    /** Slot of the pre-declared name in the fresh scope this statement opens. */
    public int $slot = 0;

    public function __construct(
        public readonly string $name,
        public readonly FunctionExpr $func,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
