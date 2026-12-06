<?php

declare(strict_types=1);

namespace PhpLua\Interpreter;

use PhpLua\Ast\Expr;

/**
 * Internal control-flow signal returned (not thrown) by statement and block
 * executors to unwind return/break/goto/tail-call without the cost of a PHP
 * exception (which captures a backtrace on every throw, scaling with stack
 * depth). A null return from an executor means NORMAL fall-through — the
 * common, allocation-free path — so a Flow object is only built for the rare
 * non-normal transfer. Actual Lua errors (LuaError) still propagate as thrown
 * exceptions; only these internal signals changed.
 */
final class Flow
{
    public const int RETURN = 1;
    public const int BREAK = 2;
    public const int GOTO = 3;
    public const int TAILCALL = 4;

    /** Shared singleton for `break`, which carries no payload. */
    public static ?Flow $break = null;

    /**
     * @param int $kind one of the RETURN/BREAK/GOTO/TAILCALL constants
     * @param list<mixed> $values return values (RETURN) or tail-call args (TAILCALL)
     * @param string $label goto target label (GOTO)
     * @param mixed $callable tail-call target (TAILCALL)
     * @param int $callLine source line of the tail call (TAILCALL)
     * @param string $desc call descriptor for a tail-call type error (TAILCALL)
     * @param bool $isMethod whether the tail call was a method invocation (TAILCALL)
     * @param Expr|null $descExpr callee expr for a LAZY tail-call descriptor (TAILCALL)
     * @param Environment|null $descEnv environment for the lazy descriptor (TAILCALL)
     */
    public function __construct(
        public readonly int $kind,
        public readonly array $values = [],
        public readonly string $label = '',
        public readonly mixed $callable = null,
        public readonly int $callLine = 0,
        public readonly string $desc = '',
        public readonly bool $isMethod = false,
        public readonly ?Expr $descExpr = null,
        public readonly ?Environment $descEnv = null,
    ) {}

    /** The shared BREAK singleton (no payload, so it can be reused). */
    public static function breakFlow(): Flow
    {
        return self::$break ??= new self(self::BREAK);
    }
}
