<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** local name <attrib>, ... = values...  Attributes: '' | 'const' | 'close'. */
final class LocalStat extends Stat
{
    public const int KIND = self::K_LOCAL;

    /**
     * Slots assigned by the Resolver, parallel to $names: the index of each
     * new local within the fresh scope this statement opens.
     *
     * @var list<int>
     */
    public array $slots = [];

    /**
     * @param string[] $names
     * @param array<int,string> $attribs parallel to $names; '' when none
     * @param Expr[] $values
     */
    public function __construct(
        public readonly array $names,
        public readonly array $attribs,
        public readonly array $values,
        int $line = 0,
    ) {
        parent::__construct($line);
    }
}
