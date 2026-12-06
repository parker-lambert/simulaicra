<?php

declare(strict_types=1);

namespace PhpLua\Ast;

/**
 * Base type for every AST node. $line records the 1-based source line for
 * error reporting (Lua-style "file:line: message").
 *
 * Every concrete node defines an integer KIND constant; the base constructor
 * copies it into the public $kind instance field via late static binding. The
 * interpreter dispatches on $kind with a match() jump table instead of a linear
 * chain of instanceof tests, which is the hot path for every statement and
 * expression evaluated.
 */
abstract class Node
{
    // Statement kinds.
    public const int K_LOCAL = 1;
    public const int K_ASSIGN = 2;
    public const int K_EXPRESSION = 3;
    public const int K_DO = 4;
    public const int K_IF = 5;
    public const int K_WHILE = 6;
    public const int K_REPEAT = 7;
    public const int K_NUMERIC_FOR = 8;
    public const int K_GENERIC_FOR = 9;
    public const int K_FUNCTION_DECL = 10;
    public const int K_LOCAL_FUNCTION = 11;
    public const int K_RETURN = 12;
    public const int K_BREAK = 13;
    public const int K_GOTO = 14;
    public const int K_LABEL = 15;
    public const int K_EMPTY = 16;

    // Expression kinds.
    public const int K_NIL = 30;
    public const int K_BOOLEAN = 31;
    public const int K_NUMBER = 32;
    public const int K_STRING = 33;
    public const int K_NAME = 34;
    public const int K_VARARG = 35;
    public const int K_INDEX = 36;
    public const int K_CALL = 37;
    public const int K_METHOD_CALL = 38;
    public const int K_PAREN = 39;
    public const int K_FUNCTION = 40;
    public const int K_TABLE = 41;
    public const int K_UNARY = 42;
    public const int K_BINARY = 43;

    // Other nodes (never dispatched on, but need a value).
    public const int K_OTHER = 0;

    /** Discriminant for O(1) dispatch; equals the node's KIND constant. */
    public readonly int $kind;

    public function __construct(public readonly int $line = 0)
    {
        $this->kind = static::KIND;
    }

    /** Per-concrete-class discriminant; overridden by every leaf node. */
    public const int KIND = self::K_OTHER;
}
