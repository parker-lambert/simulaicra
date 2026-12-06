<?php

declare(strict_types=1);

namespace PhpLua\Lexer;

/**
 * All token kinds produced by the Lexer for Lua 5.4 source.
 */
enum TokenType: string
{
    // Literals
    case Number = 'number';
    case String = 'string';
    case Name = 'name';

    // Keywords
    case And = 'and';
    case Break = 'break';
    case Do = 'do';
    case Else = 'else';
    case Elseif = 'elseif';
    case End = 'end';
    case False = 'false';
    case For = 'for';
    case Function = 'function';
    case Goto = 'goto';
    case If = 'if';
    case In = 'in';
    case Local = 'local';
    case Nil = 'nil';
    case Not = 'not';
    case Or = 'or';
    case Repeat = 'repeat';
    case Return = 'return';
    case Then = 'then';
    case True = 'true';
    case Until = 'until';
    case While = 'while';

    // Symbols / operators
    case Plus = '+';
    case Minus = '-';
    case Star = '*';
    case Slash = '/';
    case DoubleSlash = '//';
    case Percent = '%';
    case Caret = '^';
    case Hash = '#';
    case Ampersand = '&';
    case Tilde = '~';
    case Pipe = '|';
    case ShiftLeft = '<<';
    case ShiftRight = '>>';
    case Eq = '==';
    case NotEq = '~=';
    case LessEq = '<=';
    case GreaterEq = '>=';
    case Less = '<';
    case Greater = '>';
    case Assign = '=';
    case LParen = '(';
    case RParen = ')';
    case LBrace = '{';
    case RBrace = '}';
    case LBracket = '[';
    case RBracket = ']';
    case DoubleColon = '::';
    case Semicolon = ';';
    case Colon = ':';
    case Comma = ',';
    case Dot = '.';
    case Concat = '..';
    case Ellipsis = '...';

    case Eof = 'eof';

    /** Map of reserved word lexemes to their token type. */
    public const array KEYWORDS = [
        'and' => self::And,
        'break' => self::Break,
        'do' => self::Do,
        'else' => self::Else,
        'elseif' => self::Elseif,
        'end' => self::End,
        'false' => self::False,
        'for' => self::For,
        'function' => self::Function,
        'goto' => self::Goto,
        'if' => self::If,
        'in' => self::In,
        'local' => self::Local,
        'nil' => self::Nil,
        'not' => self::Not,
        'or' => self::Or,
        'repeat' => self::Repeat,
        'return' => self::Return,
        'then' => self::Then,
        'true' => self::True,
        'until' => self::Until,
        'while' => self::While,
    ];
}
