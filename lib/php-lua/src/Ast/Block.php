<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** A sequence of statements forming a scope/chunk body. */
final class Block extends Node
{
    /** @param Stat[] $statements */
    public function __construct(public readonly array $statements, int $line = 0)
    {
        parent::__construct($line);
    }
}
