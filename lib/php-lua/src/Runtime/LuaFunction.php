<?php

declare(strict_types=1);

namespace PhpLua\Runtime;

use PhpLua\Ast\FunctionExpr;

/**
 * A Lua closure: a function literal paired with the environment captured at
 * the point of definition. This is a plain data holder; the evaluator owns
 * invocation (binding params/varargs, running the body, handling returns).
 *
 * The captured environment is left untyped (mixed) so this package does not
 * depend on the evaluator's scope implementation; the evaluator sets and reads
 * it as whatever Environment type it defines.
 */
final class LuaFunction
{
    /**
     * @param FunctionExpr $proto the function literal AST node
     * @param mixed $closure the captured lexical environment (evaluator-defined)
     * @param string $name a name used for tracebacks/tostring (e.g. "?")
     */
    public function __construct(
        public readonly FunctionExpr $proto,
        public mixed $closure,
        public string $name = '?',
    ) {}
}
