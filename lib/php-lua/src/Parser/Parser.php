<?php

declare(strict_types=1);

namespace PhpLua\Parser;

use PhpLua\Ast\AssignStat;
use PhpLua\Ast\BinaryExpr;
use PhpLua\Ast\Block;
use PhpLua\Ast\BooleanLiteral;
use PhpLua\Ast\BreakStat;
use PhpLua\Ast\CallExpr;
use PhpLua\Ast\DoStat;
use PhpLua\Ast\EmptyStat;
use PhpLua\Ast\Expr;
use PhpLua\Ast\ExpressionStat;
use PhpLua\Ast\FunctionDeclStat;
use PhpLua\Ast\FunctionExpr;
use PhpLua\Ast\GenericForStat;
use PhpLua\Ast\GotoStat;
use PhpLua\Ast\IfClause;
use PhpLua\Ast\IfStat;
use PhpLua\Ast\IndexExpr;
use PhpLua\Ast\LabelStat;
use PhpLua\Ast\LocalFunctionStat;
use PhpLua\Ast\LocalStat;
use PhpLua\Ast\MethodCallExpr;
use PhpLua\Ast\NameExpr;
use PhpLua\Ast\NilLiteral;
use PhpLua\Ast\NumberLiteral;
use PhpLua\Ast\NumericForStat;
use PhpLua\Ast\ParenExpr;
use PhpLua\Ast\RepeatStat;
use PhpLua\Ast\ReturnStat;
use PhpLua\Ast\Stat;
use PhpLua\Ast\StringLiteral;
use PhpLua\Ast\TableExpr;
use PhpLua\Ast\TableField;
use PhpLua\Ast\UnaryExpr;
use PhpLua\Ast\Vararg;
use PhpLua\Ast\WhileStat;
use PhpLua\Lexer\Token;
use PhpLua\Lexer\TokenType;
use PhpLua\Runtime\LuaError;
use PhpLua\Sandbox\Limits;

/**
 * Recursive-descent / precedence-climbing parser for Lua 5.4.
 *
 * Consumes the token stream produced by {@see \PhpLua\Lexer\Lexer} and produces
 * the frozen AST in {@see \PhpLua\Ast}. The top-level chunk is returned as a
 * {@see Block}.
 */
final class Parser
{
    /** @var list<Token> */
    private readonly array $tokens;

    private int $pos = 0;

    /**
     * Binary operator precedence: [left binding power, right binding power].
     * Right-associative operators (`..`, `^`) have right < left.
     *
     * @var array<string, array{int, int}>
     */
    private const array BINARY_PRECEDENCE = [
        'or' => [1, 2],
        'and' => [3, 4],
        '<' => [5, 6],
        '>' => [5, 6],
        '<=' => [5, 6],
        '>=' => [5, 6],
        '~=' => [5, 6],
        '==' => [5, 6],
        '|' => [7, 8],
        '~' => [9, 10],
        '&' => [11, 12],
        '<<' => [13, 14],
        '>>' => [13, 14],
        '..' => [18, 17], // right associative
        '+' => [19, 20],
        '-' => [19, 20],
        '*' => [21, 22],
        '/' => [21, 22],
        '//' => [21, 22],
        '%' => [21, 22],
        // unary operators sit at binding power 23
        '^' => [26, 25], // right associative, binds tighter than unary
    ];

    /** Binding power of unary operators (not # - ~). */
    private const int UNARY_PRECEDENCE = 23;

    /** The short source id used as the prefix in position-tagged errors. */
    private readonly string $errorChunkName;

    private readonly Limits $limits;

    private int $parserDepth = 0;

    /**
     * @param list<Token> $tokens token stream ending in a single Eof token
     */
    public function __construct(array $tokens, string $chunkName = 'input', ?Limits $limits = null)
    {
        $this->tokens = array_values($tokens);
        $this->errorChunkName = LuaError::formatChunkName($chunkName);
        $this->limits = $limits ?? new Limits();
    }

    /**
     * Parse the whole token stream as a chunk.
     */
    public function parse(): Block
    {
        $block = $this->parseBlock();
        $this->expect(TokenType::Eof);

        // Compile-time control-flow validation (goto/label/break), as the
        // reference parser performs.
        $this->checkAstNodeLimit($block);
        (new Resolver($this->errorChunkName))->resolve($block);

        return $block;
    }

    private function enterParser(): void
    {
        $limit = $this->limits->maxParserDepth;
        if ($limit !== 0 && $this->parserDepth >= $limit) {
            throw new LuaError('source nesting too deep');
        }
        $this->parserDepth++;
    }

    private function leaveParser(): void
    {
        $this->parserDepth--;
    }

    private function checkAstNodeLimit(Block $block): void
    {
        $limit = $this->limits->maxAstNodes;
        if ($limit === 0) {
            return;
        }

        $count = 0;
        $stack = [$block];
        while ($stack !== []) {
            $item = array_pop($stack);
            if ($item instanceof \PhpLua\Ast\Node || $item instanceof \PhpLua\Ast\TableField) {
                $count++;
                if ($count > $limit) {
                    throw new LuaError('too many AST nodes');
                }
                foreach (get_object_vars($item) as $value) {
                    if ($value instanceof \PhpLua\Ast\Node || $value instanceof \PhpLua\Ast\TableField) {
                        $stack[] = $value;
                    } elseif (is_array($value)) {
                        foreach ($value as $child) {
                            if ($child instanceof \PhpLua\Ast\Node || $child instanceof \PhpLua\Ast\TableField) {
                                $stack[] = $child;
                            }
                        }
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    private function peek(): Token
    {
        return $this->tokens[$this->pos];
    }

    private function peekType(): TokenType
    {
        return $this->tokens[$this->pos]->type;
    }

    private function advance(): Token
    {
        $tok = $this->tokens[$this->pos];
        if ($tok->type !== TokenType::Eof) {
            $this->pos++;
        }

        return $tok;
    }

    private function check(TokenType $type): bool
    {
        return $this->peekType() === $type;
    }

    private function match(TokenType $type): bool
    {
        if ($this->check($type)) {
            $this->advance();

            return true;
        }

        return false;
    }

    private function expect(TokenType $type): Token
    {
        if (!$this->check($type)) {
            $this->error(sprintf("'%s' expected", $type->value));
        }

        return $this->advance();
    }

    private function expectName(): string
    {
        if (!$this->check(TokenType::Name)) {
            $this->error('<name> expected');
        }

        /** @var string $value */
        $value = $this->advance()->value;

        return $value;
    }

    private function error(string $msg): never
    {
        $tok = $this->peek();
        $near = $tok->type === TokenType::Eof ? '<eof>' : (string) $tok->value;

        throw LuaError::from(sprintf("%s near '%s'", $msg, $near), $tok->line, $this->errorChunkName);
    }

    // ------------------------------------------------------------- statements

    /**
     * Parse a sequence of statements up to a block terminator (end / else /
     * elseif / until / eof). A `return` may only appear as the last statement.
     */
    private function parseBlock(): Block
    {
        $this->enterParser();
        try {
            $line = $this->peek()->line;
            $statements = [];

            while (!$this->isBlockEnd()) {
                if ($this->check(TokenType::Return)) {
                    $statements[] = $this->parseReturn();
                    break;
                }

                $statements[] = $this->parseStatement();
            }

            return new Block($statements, $line);
        } finally {
            $this->leaveParser();
        }
    }

    private function isBlockEnd(): bool
    {
        return match ($this->peekType()) {
            TokenType::End,
            TokenType::Else,
            TokenType::Elseif,
            TokenType::Until,
            TokenType::Eof => true,
            default => false,
        };
    }

    private function parseStatement(): Stat
    {
        $tok = $this->peek();

        return match ($tok->type) {
            TokenType::Semicolon => $this->parseEmpty(),
            TokenType::If => $this->parseIf(),
            TokenType::While => $this->parseWhile(),
            TokenType::Do => $this->parseDo(),
            TokenType::For => $this->parseFor(),
            TokenType::Repeat => $this->parseRepeat(),
            TokenType::Function => $this->parseFunctionDecl(),
            TokenType::Local => $this->parseLocal(),
            TokenType::DoubleColon => $this->parseLabel(),
            TokenType::Break => $this->parseBreak(),
            TokenType::Goto => $this->parseGoto(),
            default => $this->parseExprStatement(),
        };
    }

    private function parseEmpty(): Stat
    {
        $line = $this->advance()->line;

        return new EmptyStat($line);
    }

    private function parseBreak(): Stat
    {
        $line = $this->advance()->line;

        return new BreakStat($line);
    }

    private function parseGoto(): Stat
    {
        $line = $this->advance()->line;
        $label = $this->expectName();

        return new GotoStat($label, $line);
    }

    private function parseLabel(): Stat
    {
        $line = $this->advance()->line; // ::
        $name = $this->expectName();
        $this->expect(TokenType::DoubleColon);

        return new LabelStat($name, $line);
    }

    private function parseReturn(): Stat
    {
        $line = $this->advance()->line; // return
        $values = [];

        if (!$this->isBlockEnd() && !$this->check(TokenType::Semicolon)) {
            $values = $this->parseExprList();
        }

        $this->match(TokenType::Semicolon);

        return new ReturnStat($values, $line);
    }

    private function parseDo(): Stat
    {
        $line = $this->advance()->line; // do
        $body = $this->parseBlock();
        $this->expect(TokenType::End);

        return new DoStat($body, $line);
    }

    private function parseWhile(): Stat
    {
        $line = $this->advance()->line; // while
        $cond = $this->parseExpr();
        $this->expect(TokenType::Do);
        $body = $this->parseBlock();
        $this->expect(TokenType::End);

        return new WhileStat($cond, $body, $line);
    }

    private function parseRepeat(): Stat
    {
        $line = $this->advance()->line; // repeat
        $body = $this->parseBlock();
        $this->expect(TokenType::Until);
        $cond = $this->parseExpr();

        return new RepeatStat($body, $cond, $line);
    }

    private function parseIf(): Stat
    {
        $line = $this->advance()->line; // if
        $clauses = [];

        $cond = $this->parseExpr();
        $this->expect(TokenType::Then);
        $body = $this->parseBlock();
        $clauses[] = new IfClause($cond, $body);

        while ($this->check(TokenType::Elseif)) {
            $this->advance();
            $econd = $this->parseExpr();
            $this->expect(TokenType::Then);
            $ebody = $this->parseBlock();
            $clauses[] = new IfClause($econd, $ebody);
        }

        $elseBody = null;
        if ($this->match(TokenType::Else)) {
            $elseBody = $this->parseBlock();
        }

        $this->expect(TokenType::End);

        return new IfStat($clauses, $elseBody, $line);
    }

    private function parseFor(): Stat
    {
        $line = $this->advance()->line; // for
        $first = $this->expectName();

        // Numeric for: NAME '=' exp ',' exp [',' exp] do
        if ($this->check(TokenType::Assign)) {
            $this->advance();
            $start = $this->parseExpr();
            $this->expect(TokenType::Comma);
            $limit = $this->parseExpr();
            $step = null;
            if ($this->match(TokenType::Comma)) {
                $step = $this->parseExpr();
            }
            $this->expect(TokenType::Do);
            $body = $this->parseBlock();
            $this->expect(TokenType::End);

            return new NumericForStat($first, $start, $limit, $step, $body, $line);
        }

        // Generic for: NAME {',' NAME} in explist do
        $names = [$first];
        while ($this->match(TokenType::Comma)) {
            $names[] = $this->expectName();
        }
        $this->expect(TokenType::In);
        $exprs = $this->parseExprList();
        $this->expect(TokenType::Do);
        $body = $this->parseBlock();
        $this->expect(TokenType::End);

        return new GenericForStat($names, $exprs, $body, $line);
    }

    private function parseFunctionDecl(): Stat
    {
        $line = $this->advance()->line; // function

        // funcname ::= Name {'.' Name} [':' Name]
        $nameTok = $this->peek();
        $name = $this->expectName();
        $target = new NameExpr($name, $nameTok->line);

        while ($this->check(TokenType::Dot)) {
            $dotLine = $this->advance()->line;
            $key = $this->expectName();
            $target = new IndexExpr($target, new StringLiteral($key, $dotLine), $dotLine);
        }

        $isMethod = false;
        if ($this->check(TokenType::Colon)) {
            $colonLine = $this->advance()->line;
            $key = $this->expectName();
            $target = new IndexExpr($target, new StringLiteral($key, $colonLine), $colonLine);
            $isMethod = true;
        }

        $func = $this->parseFunctionBody($line, $isMethod);

        return new FunctionDeclStat($target, $func, $isMethod, $line);
    }

    private function parseLocal(): Stat
    {
        $line = $this->advance()->line; // local

        if ($this->match(TokenType::Function)) {
            $name = $this->expectName();
            $func = $this->parseFunctionBody($line, false);

            return new LocalFunctionStat($name, $func, $line);
        }

        $names = [];
        $attribs = [];

        $names[] = $this->expectName();
        $attribs[] = $this->parseAttrib();

        while ($this->match(TokenType::Comma)) {
            $names[] = $this->expectName();
            $attribs[] = $this->parseAttrib();
        }

        $values = [];
        if ($this->match(TokenType::Assign)) {
            $values = $this->parseExprList();
        }

        return new LocalStat($names, $attribs, $values, $line);
    }

    private function parseAttrib(): string
    {
        if (!$this->match(TokenType::Less)) {
            return '';
        }

        $attr = $this->expectName();
        if ($attr !== 'const' && $attr !== 'close') {
            $this->error(sprintf("unknown attribute '%s'", $attr));
        }
        $this->expect(TokenType::Greater);

        return $attr;
    }

    /**
     * An expression statement is either a function/method call (legal) or an
     * assignment (one or more targets).
     */
    private function parseExprStatement(): Stat
    {
        $line = $this->peek()->line;
        $first = $this->parseSuffixedExpr();

        if ($this->check(TokenType::Assign) || $this->check(TokenType::Comma)) {
            $targets = [$first];
            while ($this->match(TokenType::Comma)) {
                $targets[] = $this->parseSuffixedExpr();
            }

            foreach ($targets as $t) {
                if (!$t instanceof NameExpr && !$t instanceof IndexExpr) {
                    $this->errorAt($line, 'cannot assign to this expression');
                }
            }

            $this->expect(TokenType::Assign);
            $values = $this->parseExprList();

            return new AssignStat($targets, $values, $line);
        }

        if (!$first instanceof CallExpr && !$first instanceof MethodCallExpr) {
            $this->errorAt($line, 'syntax error');
        }

        return new ExpressionStat($first, $line);
    }

    private function errorAt(int $line, string $msg): never
    {
        throw LuaError::from($msg, $line, $this->errorChunkName);
    }

    // ------------------------------------------------------------ expressions

    /**
     * @return Expr[]
     */
    private function parseExprList(): array
    {
        $exprs = [$this->parseExpr()];
        while ($this->match(TokenType::Comma)) {
            $exprs[] = $this->parseExpr();
        }

        return $exprs;
    }

    private function parseExpr(int $minBp = 0): Expr
    {
        $this->enterParser();
        try {
            $left = $this->parseUnary();

            while (true) {
                $op = $this->binaryOpLexeme();
                if ($op === null) {
                    break;
                }

                [$leftBp, $rightBp] = self::BINARY_PRECEDENCE[$op];
                if ($leftBp <= $minBp) {
                    break;
                }

                $opLine = $this->advance()->line;
                $right = $this->parseExpr($rightBp);
                $left = new BinaryExpr($op, $left, $right, $opLine);
            }

            return $left;
        } finally {
            $this->leaveParser();
        }
    }

    private function binaryOpLexeme(): ?string
    {
        return match ($this->peekType()) {
            TokenType::Or => 'or',
            TokenType::And => 'and',
            TokenType::Less => '<',
            TokenType::Greater => '>',
            TokenType::LessEq => '<=',
            TokenType::GreaterEq => '>=',
            TokenType::NotEq => '~=',
            TokenType::Eq => '==',
            TokenType::Pipe => '|',
            TokenType::Tilde => '~',
            TokenType::Ampersand => '&',
            TokenType::ShiftLeft => '<<',
            TokenType::ShiftRight => '>>',
            TokenType::Concat => '..',
            TokenType::Plus => '+',
            TokenType::Minus => '-',
            TokenType::Star => '*',
            TokenType::Slash => '/',
            TokenType::DoubleSlash => '//',
            TokenType::Percent => '%',
            TokenType::Caret => '^',
            default => null,
        };
    }

    private function parseUnary(): Expr
    {
        $op = match ($this->peekType()) {
            TokenType::Not => 'not',
            TokenType::Hash => '#',
            TokenType::Minus => '-',
            TokenType::Tilde => '~',
            default => null,
        };

        if ($op !== null) {
            $line = $this->advance()->line;
            // Unary binds at UNARY_PRECEDENCE; ^ (rightBp 25) still binds tighter.
            $operand = $this->parseExpr(self::UNARY_PRECEDENCE);

            return new UnaryExpr($op, $operand, $line);
        }

        return $this->parsePrimaryExpr();
    }

    /**
     * Simple expressions plus suffixed (prefix) expressions.
     */
    private function parsePrimaryExpr(): Expr
    {
        $tok = $this->peek();

        switch ($tok->type) {
            case TokenType::Nil:
                $this->advance();

                return new NilLiteral($tok->line);

            case TokenType::True:
                $this->advance();

                return new BooleanLiteral(true, $tok->line);

            case TokenType::False:
                $this->advance();

                return new BooleanLiteral(false, $tok->line);

            case TokenType::Number:
                $this->advance();
                /** @var int|float $num */
                $num = $tok->value;

                return new NumberLiteral($num, $tok->line);

            case TokenType::String:
                $this->advance();
                /** @var string $str */
                $str = $tok->value;

                return new StringLiteral($str, $tok->line);

            case TokenType::Ellipsis:
                $this->advance();

                return new Vararg($tok->line);

            case TokenType::Function:
                $this->advance();

                return $this->parseFunctionBody($tok->line, false);

            case TokenType::LBrace:
                return $this->parseTable();

            default:
                return $this->parseSuffixedExpr();
        }
    }

    /**
     * prefixexp ::= primary { '.' Name | '[' exp ']' | ':' Name args | args }
     * where primary is Name or '(' exp ')'.
     */
    private function parseSuffixedExpr(): Expr
    {
        $expr = $this->parsePrefixAtom();

        while (true) {
            $tok = $this->peek();
            switch ($tok->type) {
                case TokenType::Dot:
                    $this->advance();
                    $name = $this->expectName();
                    $expr = new IndexExpr($expr, new StringLiteral($name, $tok->line), $tok->line);
                    break;

                case TokenType::LBracket:
                    $this->advance();
                    $index = $this->parseExpr();
                    $this->expect(TokenType::RBracket);
                    $expr = new IndexExpr($expr, $index, $tok->line);
                    break;

                case TokenType::Colon:
                    $this->advance();
                    $method = $this->expectName();
                    $args = $this->parseCallArgs();
                    $expr = new MethodCallExpr($expr, $method, $args, $tok->line);
                    break;

                case TokenType::LParen:
                case TokenType::String:
                case TokenType::LBrace:
                    $args = $this->parseCallArgs();
                    $expr = new CallExpr($expr, $args, $tok->line);
                    break;

                default:
                    return $expr;
            }
        }
    }

    private function parsePrefixAtom(): Expr
    {
        $tok = $this->peek();

        if ($tok->type === TokenType::LParen) {
            $this->advance();
            $inner = $this->parseExpr();
            $this->expect(TokenType::RParen);

            // Parenthesizing adjusts a multi-value expression to exactly one
            // value, even in tail/list positions. Wrap so the evaluator can
            // distinguish "(f())" from "f()".
            return new ParenExpr($inner, $tok->line);
        }

        if ($tok->type === TokenType::Name) {
            $this->advance();
            /** @var string $name */
            $name = $tok->value;

            return new NameExpr($name, $tok->line);
        }

        $this->error('unexpected symbol');
    }

    /**
     * args ::= '(' [explist] ')' | tableconstructor | String
     *
     * @return Expr[]
     */
    private function parseCallArgs(): array
    {
        $tok = $this->peek();

        if ($tok->type === TokenType::String) {
            $this->advance();
            /** @var string $str */
            $str = $tok->value;

            return [new StringLiteral($str, $tok->line)];
        }

        if ($tok->type === TokenType::LBrace) {
            return [$this->parseTable()];
        }

        $this->expect(TokenType::LParen);
        if ($this->match(TokenType::RParen)) {
            return [];
        }
        $args = $this->parseExprList();
        $this->expect(TokenType::RParen);

        return $args;
    }

    private function parseTable(): Expr
    {
        $line = $this->expect(TokenType::LBrace)->line;
        $fields = [];

        while (!$this->check(TokenType::RBrace)) {
            $fields[] = $this->parseTableField();

            if (!$this->match(TokenType::Comma) && !$this->match(TokenType::Semicolon)) {
                break;
            }
        }

        $this->expect(TokenType::RBrace);

        return new TableExpr($fields, $line);
    }

    private function parseTableField(): TableField
    {
        // [exp] = exp
        if ($this->check(TokenType::LBracket)) {
            $this->advance();
            $key = $this->parseExpr();
            $this->expect(TokenType::RBracket);
            $this->expect(TokenType::Assign);
            $value = $this->parseExpr();

            return new TableField($key, $value);
        }

        // Name = exp  (lookahead: Name followed by '=')
        if ($this->check(TokenType::Name) && $this->peekAt(1)->type === TokenType::Assign) {
            $nameTok = $this->advance();
            /** @var string $name */
            $name = $nameTok->value;
            $this->advance(); // '='
            $value = $this->parseExpr();

            return new TableField(new StringLiteral($name, $nameTok->line), $value);
        }

        // positional
        $value = $this->parseExpr();

        return new TableField(null, $value);
    }

    private function peekAt(int $offset): Token
    {
        $idx = $this->pos + $offset;
        if ($idx >= count($this->tokens)) {
            return $this->tokens[count($this->tokens) - 1];
        }

        return $this->tokens[$idx];
    }

    /**
     * Parse "(params) body end" for a function literal/declaration.
     * When $isMethod, an implicit leading 'self' parameter is prepended.
     */
    private function parseFunctionBody(int $line, bool $isMethod): FunctionExpr
    {
        $this->expect(TokenType::LParen);

        $params = [];
        $isVararg = false;

        if ($isMethod) {
            $params[] = 'self';
        }

        if (!$this->check(TokenType::RParen)) {
            do {
                if ($this->check(TokenType::Ellipsis)) {
                    $this->advance();
                    $isVararg = true;
                    break;
                }
                $params[] = $this->expectName();
            } while ($this->match(TokenType::Comma));
        }

        $this->expect(TokenType::RParen);
        $body = $this->parseBlock();
        $this->expect(TokenType::End);

        return new FunctionExpr($params, $isVararg, $body, $line);
    }
}
