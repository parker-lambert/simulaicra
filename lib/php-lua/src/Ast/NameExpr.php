<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/** A bare variable reference by name (global or local — resolved at compile time). */
final class NameExpr extends Expr
{
    public const int KIND = self::K_NAME;

    /**
     * Resolved binding, filled in by the compile-time Resolver pass:
     *   $resolvedHops = -1  → GLOBAL (read/write through _G by $name)
     *   $resolvedHops >= 0  → LOCAL/UPVALUE: cross this many enclosing scopes
     *                         from the reading scope, then index $resolvedSlot.
     * $resolvedKind is 'local' | 'upvalue' | 'global', used only to build
     * runtime error descriptors without re-walking the scope chain.
     */
    public int $resolvedHops = -1;
    public int $resolvedSlot = 0;
    public string $resolvedKind = 'global';

    public function __construct(public readonly string $name, int $line = 0)
    {
        parent::__construct($line);
    }
}
