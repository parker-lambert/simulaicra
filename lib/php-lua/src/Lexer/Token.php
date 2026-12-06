<?php

declare(strict_types=1);

namespace PhpLua\Lexer;

/**
 * A single lexical token.
 *
 * For Number tokens, $value holds an int or float (Lua 5.4 distinguishes them).
 * For String tokens, $value holds the decoded PHP string.
 * For Name/keyword/symbol tokens, $value is the lexeme text.
 */
final class Token
{
    public function __construct(
        public readonly TokenType $type,
        public readonly int|float|string $value,
        public readonly int $line,
        public readonly int $column,
    ) {}

    public function __toString(): string
    {
        return sprintf('%s(%s)@%d:%d', $this->type->name, (string) $this->value, $this->line, $this->column);
    }
}
