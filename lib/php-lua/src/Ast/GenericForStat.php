<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** Generic for:  for names... in exprs... do body end. */
final class GenericForStat extends Stat
{
    public const int KIND = self::K_GENERIC_FOR;

    /**
     * Slots assigned by the Resolver, parallel to $names: index of each loop
     * variable within the iteration's fresh scope.
     *
     * @var list<int>
     */
    public array $slots = [];

    /**
     * Whether the body lexically contains a function literal that could capture
     * this loop's per-iteration scope (see NumericForStat::$bodyCaptures).
     */
    public bool $bodyCaptures = true;

    /**
     * @param string[] $names
     * @param Expr[] $exprs
     */
    public function __construct(
        public readonly array $names,
        public readonly array $exprs,
        public readonly Block $body,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
