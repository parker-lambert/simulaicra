<?php

declare(strict_types=1);

namespace PhpLua\Interpreter;

use LogicException;
use PhpLua\Runtime\LuaTable;

/**
 * A lexical scope, addressed by SLOT rather than by name.
 *
 * The compile-time {@see \PhpLua\Parser\Resolver} assigns every local a
 * (hops, slot) coordinate: `hops` is the number of enclosing scopes to cross
 * from the reading scope to the declaring scope, and `slot` is the index of
 * the variable inside that scope's flat {@see $slots} array. A read/write is
 * then a few pointer hops plus one integer array index — no string hashing and
 * no walking-by-name through the parent chain.
 *
 * Scopes are real PHP objects shared by reference, so a closure that captures a
 * scope (via {@see \PhpLua\Runtime\LuaFunction::$closure}) shares the exact same
 * slot cells as every sibling closure over the same scope — upvalue mutations
 * are visible across them, exactly as Lua requires. Each loop iteration / block
 * entry allocates a fresh scope, so per-iteration captured variables stay
 * distinct (Lua 5.4 fresh-loop-variable semantics).
 *
 * The root scope has no parent and instead backs onto the globals table (_G);
 * free names that the resolver classified as GLOBAL read/write through that
 * table directly via the interpreter (so a metatable on _G is observed).
 */
final class Environment
{
    /** @var array<int, mixed> local variable slots in this scope, by index */
    public array $slots = [];

    /** Marks the scope that begins a function activation (for upvalue naming). */
    public bool $functionScope = false;

    public function __construct(
        public readonly ?Environment $parent = null,
        private ?LuaTable $globals = null,
    ) {
        if ($this->parent === null && $this->globals === null) {
            $this->globals = new LuaTable();
        }
    }

    /** The globals table (_G), found by walking to the root scope. */
    public function getGlobals(): LuaTable
    {
        $env = $this;
        while ($env->parent !== null) {
            $env = $env->parent;
        }

        return $env->globals ?? throw new LogicException('root environment has no globals');
    }

    /** Declare/define a local in this scope at the given slot. */
    public function defineSlot(int $slot, mixed $value): void
    {
        $this->slots[$slot] = $value;
    }
}
