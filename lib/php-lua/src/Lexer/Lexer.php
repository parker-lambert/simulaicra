<?php

declare(strict_types=1);

namespace PhpLua\Lexer;

use RuntimeException;
use Throwable;

/**
 * A pure-PHP lexer for Lua 5.4 source code.
 *
 * Produces a flat list of {@see Token} objects terminated by a single Eof token.
 * Numbers are decoded into PHP int|float matching Lua's integer/float subtype rules.
 * Strings are decoded (escapes processed) into their PHP byte-string values.
 */
final class Lexer
{
    private readonly string $source;
    private readonly int $length;

    private int $pos = 0;
    private int $line = 1;
    private int $column = 1;

    /** @var list<Token> */
    private array $tokens = [];

    public function __construct(string $source, private readonly string $chunkName = 'input')
    {
        // Skip a leading shebang line (#!...) the way the Lua reference loader does.
        if (str_starts_with($source, '#')) {
            $nl = strpos($source, "\n");
            $source = $nl === false ? '' : substr($source, $nl);
        }
        $this->source = $source;
        $this->length = strlen($source);
    }

    /**
     * Tokenize the entire source.
     *
     * @return list<Token> All tokens, ending with exactly one Eof token.
     */
    public function tokenize(): array
    {
        $this->tokens = [];

        while (!$this->atEnd()) {
            $this->skipWhitespaceAndComments();
            if ($this->atEnd()) {
                break;
            }
            $this->scanToken();
        }

        $this->tokens[] = new Token(TokenType::Eof, 'eof', $this->line, $this->column);

        return $this->tokens;
    }

    private function scanToken(): void
    {
        $startLine = $this->line;
        $startColumn = $this->column;
        $c = $this->peek();

        // Names and keywords.
        if ($this->isNameStart($c)) {
            $this->scanName($startLine, $startColumn);

            return;
        }

        // Numbers.
        if ($this->isDigit($c) || ($c === '.' && $this->isDigit($this->peek(1)))) {
            $this->scanNumber($startLine, $startColumn);

            return;
        }

        // Short strings.
        if ($c === '"' || $c === "'") {
            $this->scanShortString($c, $startLine, $startColumn);

            return;
        }

        // Long bracket strings: [[ ... ]] or [==[ ... ]==]
        if ($c === '[') {
            $level = $this->checkLongBracket();
            if ($level >= 0) {
                $value = $this->readLongBracket($level, $startLine);
                $this->add(TokenType::String, $value, $startLine, $startColumn);

                return;
            }
        }

        $this->scanSymbol($startLine, $startColumn);
    }

    private function scanName(int $line, int $column): void
    {
        $start = $this->pos;
        while (!$this->atEnd() && $this->isNamePart($this->peek())) {
            $this->advance();
        }
        $text = substr($this->source, $start, $this->pos - $start);

        $keyword = TokenType::KEYWORDS[$text] ?? null;
        if ($keyword !== null) {
            $this->add($keyword, $text, $line, $column);

            return;
        }

        $this->add(TokenType::Name, $text, $line, $column);
    }

    // ---------------------------------------------------------------------
    // Numbers
    // ---------------------------------------------------------------------

    private function scanNumber(int $line, int $column): void
    {
        $start = $this->pos;

        if ($this->peek() === '0' && ($this->peek(1) === 'x' || $this->peek(1) === 'X')) {
            $this->scanHexNumber($line, $column, $start);

            return;
        }

        $this->scanDecimalNumber($line, $column, $start);
    }

    private function scanDecimalNumber(int $line, int $column, int $start): void
    {
        $isFloat = false;

        while ($this->isDigit($this->peek())) {
            $this->advance();
        }

        if ($this->peek() === '.') {
            $isFloat = true;
            $this->advance();
            while ($this->isDigit($this->peek())) {
                $this->advance();
            }
        }

        $e = $this->peek();
        if ($e === 'e' || $e === 'E') {
            $isFloat = true;
            $this->advance();
            $sign = $this->peek();
            if ($sign === '+' || $sign === '-') {
                $this->advance();
            }
            if (!$this->isDigit($this->peek())) {
                $this->error('malformed number near \'' . $this->numberLexeme($start) . '\'', $line);
            }
            while ($this->isDigit($this->peek())) {
                $this->advance();
            }
        }

        $lexeme = $this->numberLexeme($start);

        if (!$isFloat) {
            // Try to keep it an integer if it fits; otherwise Lua promotes to float.
            if (preg_match('/^[0-9]+$/', $lexeme) === 1) {
                $intVal = filter_var($lexeme, FILTER_VALIDATE_INT);
                if ($intVal !== false) {
                    $this->add(TokenType::Number, $intVal, $line, $column);

                    return;
                }
            }
            $this->add(TokenType::Number, (float) $lexeme, $line, $column);

            return;
        }

        $this->add(TokenType::Number, (float) $lexeme, $line, $column);
    }

    private function scanHexNumber(int $line, int $column, int $start): void
    {
        // consume "0x"
        $this->advance();
        $this->advance();

        $isFloat = false;
        $hasDigits = false;

        while ($this->isHexDigit($this->peek())) {
            $hasDigits = true;
            $this->advance();
        }

        if ($this->peek() === '.') {
            $isFloat = true;
            $this->advance();
            while ($this->isHexDigit($this->peek())) {
                $hasDigits = true;
                $this->advance();
            }
        }

        if (!$hasDigits) {
            $this->error('malformed number near \'' . $this->numberLexeme($start) . '\'', $line);
        }

        $p = $this->peek();
        if ($p === 'p' || $p === 'P') {
            $isFloat = true;
            $this->advance();
            $sign = $this->peek();
            if ($sign === '+' || $sign === '-') {
                $this->advance();
            }
            if (!$this->isDigit($this->peek())) {
                $this->error('malformed number near \'' . $this->numberLexeme($start) . '\'', $line);
            }
            while ($this->isDigit($this->peek())) {
                $this->advance();
            }
        }

        $lexeme = $this->numberLexeme($start);

        if (!$isFloat) {
            // Hex integer. Lua wraps around 64-bit on overflow.
            $this->add(TokenType::Number, $this->parseHexInteger($lexeme), $line, $column);

            return;
        }

        $this->add(TokenType::Number, $this->parseHexFloat($lexeme, $line), $line, $column);
    }

    /**
     * Parse a hex integer literal with 64-bit wraparound semantics (like Lua).
     */
    private function parseHexInteger(string $lexeme): int
    {
        $digits = substr($lexeme, 2); // strip "0x"
        $result = 0;
        foreach (str_split($digits) as $ch) {
            // Multiply by 16 and add, allowing native int overflow wraparound.
            $result = ($result << 4) | hexdec($ch);
        }

        return $result;
    }

    /**
     * Parse a hex float literal of the form 0x1.8p3 into a PHP float.
     */
    private function parseHexFloat(string $lexeme, int $line): float
    {
        if (preg_match('/^0[xX]([0-9a-fA-F]*)(?:\.([0-9a-fA-F]*))?(?:[pP]([+-]?[0-9]+))?$/', $lexeme, $m) !== 1) {
            $this->error('malformed number near \'' . $lexeme . '\'', $line);
        }

        $intPart = $m[1];
        $fracPart = $m[2] ?? '';
        $exp = isset($m[3]) ? (int) $m[3] : 0;

        $mantissa = 0.0;
        foreach (str_split($intPart === '' ? '0' : $intPart) as $ch) {
            $mantissa = $mantissa * 16.0 + (float) hexdec($ch);
        }

        $scale = 1.0;
        if ($fracPart !== '') {
            foreach (str_split($fracPart) as $ch) {
                $scale /= 16.0;
                $mantissa += (float) hexdec($ch) * $scale;
            }
        }

        return $mantissa * (2.0 ** $exp);
    }

    private function numberLexeme(int $start): string
    {
        return substr($this->source, $start, $this->pos - $start);
    }

    // ---------------------------------------------------------------------
    // Short strings
    // ---------------------------------------------------------------------

    private function scanShortString(string $quote, int $line, int $column): void
    {
        $this->advance(); // opening quote
        $buf = '';

        while (true) {
            if ($this->atEnd()) {
                $this->error('unfinished string', $line);
            }

            $c = $this->peek();

            if ($c === $quote) {
                $this->advance();
                break;
            }

            if ($c === "\n" || $c === "\r") {
                $this->error('unfinished string', $this->line);
            }

            if ($c === '\\') {
                $buf .= $this->scanEscape();

                continue;
            }

            $buf .= $c;
            $this->advance();
        }

        $this->add(TokenType::String, $buf, $line, $column);
    }

    private function scanEscape(): string
    {
        $this->advance(); // consume backslash
        if ($this->atEnd()) {
            $this->error('unfinished string', $this->line);
        }

        $c = $this->peek();

        switch ($c) {
            case 'a':
                $this->advance();

                return "\x07";
            case 'b':
                $this->advance();

                return "\x08";
            case 'f':
                $this->advance();

                return "\x0C";
            case 'n':
                $this->advance();

                return "\n";
            case 'r':
                $this->advance();

                return "\r";
            case 't':
                $this->advance();

                return "\t";
            case 'v':
                $this->advance();

                return "\x0B";
            case '\\':
                $this->advance();

                return '\\';
            case '"':
                $this->advance();

                return '"';
            case '\'':
                $this->advance();

                return '\'';
            case "\n":
            case "\r":
                // Escaped real newline -> literal "\n", also collapses CRLF/LFCR pairs.
                $this->consumeNewline();

                return "\n";
            case 'x':
                return $this->scanHexEscape();
            case 'z':
                $this->advance();
                $this->skipWhitespaceForZ();

                return '';
            case 'u':
                return $this->scanUnicodeEscape();
            default:
                if ($this->isDigit($c)) {
                    return $this->scanDecimalEscape();
                }
                $this->error('invalid escape sequence \'\\' . $c . '\'', $this->line);
        }
    }

    private function scanHexEscape(): string
    {
        $this->advance(); // consume 'x'
        $hex = '';
        for ($i = 0; $i < 2; $i++) {
            if (!$this->isHexDigit($this->peek())) {
                $this->error('hexadecimal digit expected', $this->line);
            }
            $hex .= $this->peek();
            $this->advance();
        }

        return chr(hexdec($hex));
    }

    private function scanDecimalEscape(): string
    {
        $num = '';
        for ($i = 0; $i < 3 && $this->isDigit($this->peek()); $i++) {
            $num .= $this->peek();
            $this->advance();
        }
        $value = (int) $num;
        if ($value > 255) {
            $this->error('decimal escape too large', $this->line);
        }

        return chr($value);
    }

    private function scanUnicodeEscape(): string
    {
        $this->advance(); // consume 'u'
        if ($this->peek() !== '{') {
            $this->error('missing \'{\' in \\u{xxxx}', $this->line);
        }
        $this->advance(); // consume '{'

        if (!$this->isHexDigit($this->peek())) {
            $this->error('hexadecimal digit expected', $this->line);
        }

        $hex = '';
        while ($this->isHexDigit($this->peek())) {
            $hex .= $this->peek();
            $this->advance();
            // Lua allows code points up to 0x7FFFFFFF.
            if (strlen($hex) > 8) {
                $this->error('UTF-8 value too large', $this->line);
            }
        }

        if ($this->peek() !== '}') {
            $this->error('missing \'}\' in \\u{xxxx}', $this->line);
        }
        $this->advance(); // consume '}'

        $cp = (int) hexdec($hex);
        if ($cp > 0x7FFFFFFF) {
            $this->error('UTF-8 value too large', $this->line);
        }

        return $this->utf8Encode($cp);
    }

    /**
     * Encode a code point using Lua's extended UTF-8 (up to 6 bytes / 0x7FFFFFFF).
     */
    private function utf8Encode(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }

        $bytes = '';
        // Number of continuation bytes.
        $mfb = 0x3F; // maximum that fits in the first byte
        do {
            $bytes = chr(0x80 | ($cp & 0x3F)) . $bytes;
            $cp >>= 6;
            $mfb >>= 1;
        } while ($cp > $mfb);

        return chr((~$mfb << 1) & 0xFF | $cp) . $bytes;
    }

    private function skipWhitespaceForZ(): void
    {
        while (!$this->atEnd()) {
            $c = $this->peek();
            if ($c === "\n" || $c === "\r") {
                $this->consumeNewline();
            } elseif ($c === ' ' || $c === "\t" || $c === "\x0B" || $c === "\x0C") {
                $this->advance();
            } else {
                break;
            }
        }
    }

    // ---------------------------------------------------------------------
    // Long brackets (strings and comments)
    // ---------------------------------------------------------------------

    /**
     * If positioned at an opening long bracket [[, [=[, [==[ ..., return its level
     * (number of '=' signs) and consume the opening bracket. Otherwise return -1
     * and leave the position unchanged.
     */
    private function checkLongBracket(): int
    {
        $save = $this->pos;
        $saveLine = $this->line;
        $saveColumn = $this->column;

        // current char is '['
        $this->advance();
        $level = 0;
        while ($this->peek() === '=') {
            $level++;
            $this->advance();
        }
        if ($this->peek() === '[') {
            $this->advance();

            return $level;
        }

        // Not a long bracket; restore.
        $this->pos = $save;
        $this->line = $saveLine;
        $this->column = $saveColumn;

        return -1;
    }

    /**
     * Read the body of a long bracket whose opener was already consumed.
     * A leading newline immediately after the opener is skipped.
     */
    private function readLongBracket(int $level, int $openLine): string
    {
        // Skip first newline directly after the opening bracket.
        if ($this->peek() === "\n" || $this->peek() === "\r") {
            $this->consumeNewline();
        }

        $buf = '';
        $close = ']' . str_repeat('=', $level) . ']';
        $closeLen = strlen($close);

        while (true) {
            if ($this->atEnd()) {
                $this->error('unfinished long bracket (starting at line ' . $openLine . ')', $openLine);
            }

            if ($this->peek() === ']' && substr($this->source, $this->pos, $closeLen) === $close) {
                for ($i = 0; $i < $closeLen; $i++) {
                    $this->advance();
                }
                break;
            }

            $c = $this->peek();
            if ($c === "\n" || $c === "\r") {
                $this->consumeNewline();
                $buf .= "\n";

                continue;
            }

            $buf .= $c;
            $this->advance();
        }

        return $buf;
    }

    // ---------------------------------------------------------------------
    // Whitespace and comments
    // ---------------------------------------------------------------------

    private function skipWhitespaceAndComments(): void
    {
        while (!$this->atEnd()) {
            $c = $this->peek();

            if ($c === ' ' || $c === "\t" || $c === "\x0B" || $c === "\x0C") {
                $this->advance();

                continue;
            }

            if ($c === "\n" || $c === "\r") {
                $this->consumeNewline();

                continue;
            }

            if ($c === '-' && $this->peek(1) === '-') {
                $this->advance();
                $this->advance();
                $this->skipComment();

                continue;
            }

            break;
        }
    }

    private function skipComment(): void
    {
        $commentLine = $this->line;

        // Possible long comment --[[ ... ]] / --[==[ ... ]==]
        if ($this->peek() === '[') {
            $level = $this->checkLongBracket();
            if ($level >= 0) {
                $this->readLongBracket($level, $commentLine);

                return;
            }
        }

        // Line comment: consume to end of line (newline handled by caller).
        while (!$this->atEnd() && $this->peek() !== "\n" && $this->peek() !== "\r") {
            $this->advance();
        }
    }

    // ---------------------------------------------------------------------
    // Symbols / operators
    // ---------------------------------------------------------------------

    private function scanSymbol(int $line, int $column): void
    {
        $c = $this->peek();

        switch ($c) {
            case '+':
                $this->advance();
                $this->add(TokenType::Plus, '+', $line, $column);

                return;
            case '-':
                $this->advance();
                $this->add(TokenType::Minus, '-', $line, $column);

                return;
            case '*':
                $this->advance();
                $this->add(TokenType::Star, '*', $line, $column);

                return;
            case '/':
                $this->advance();
                if ($this->peek() === '/') {
                    $this->advance();
                    $this->add(TokenType::DoubleSlash, '//', $line, $column);

                    return;
                }
                $this->add(TokenType::Slash, '/', $line, $column);

                return;
            case '%':
                $this->advance();
                $this->add(TokenType::Percent, '%', $line, $column);

                return;
            case '^':
                $this->advance();
                $this->add(TokenType::Caret, '^', $line, $column);

                return;
            case '#':
                $this->advance();
                $this->add(TokenType::Hash, '#', $line, $column);

                return;
            case '&':
                $this->advance();
                $this->add(TokenType::Ampersand, '&', $line, $column);

                return;
            case '~':
                $this->advance();
                if ($this->peek() === '=') {
                    $this->advance();
                    $this->add(TokenType::NotEq, '~=', $line, $column);

                    return;
                }
                $this->add(TokenType::Tilde, '~', $line, $column);

                return;
            case '|':
                $this->advance();
                $this->add(TokenType::Pipe, '|', $line, $column);

                return;
            case '<':
                $this->advance();
                if ($this->peek() === '<') {
                    $this->advance();
                    $this->add(TokenType::ShiftLeft, '<<', $line, $column);

                    return;
                }
                if ($this->peek() === '=') {
                    $this->advance();
                    $this->add(TokenType::LessEq, '<=', $line, $column);

                    return;
                }
                $this->add(TokenType::Less, '<', $line, $column);

                return;
            case '>':
                $this->advance();
                if ($this->peek() === '>') {
                    $this->advance();
                    $this->add(TokenType::ShiftRight, '>>', $line, $column);

                    return;
                }
                if ($this->peek() === '=') {
                    $this->advance();
                    $this->add(TokenType::GreaterEq, '>=', $line, $column);

                    return;
                }
                $this->add(TokenType::Greater, '>', $line, $column);

                return;
            case '=':
                $this->advance();
                if ($this->peek() === '=') {
                    $this->advance();
                    $this->add(TokenType::Eq, '==', $line, $column);

                    return;
                }
                $this->add(TokenType::Assign, '=', $line, $column);

                return;
            case '(':
                $this->advance();
                $this->add(TokenType::LParen, '(', $line, $column);

                return;
            case ')':
                $this->advance();
                $this->add(TokenType::RParen, ')', $line, $column);

                return;
            case '{':
                $this->advance();
                $this->add(TokenType::LBrace, '{', $line, $column);

                return;
            case '}':
                $this->advance();
                $this->add(TokenType::RBrace, '}', $line, $column);

                return;
            case '[':
                $this->advance();
                $this->add(TokenType::LBracket, '[', $line, $column);

                return;
            case ']':
                $this->advance();
                $this->add(TokenType::RBracket, ']', $line, $column);

                return;
            case ';':
                $this->advance();
                $this->add(TokenType::Semicolon, ';', $line, $column);

                return;
            case ':':
                $this->advance();
                if ($this->peek() === ':') {
                    $this->advance();
                    $this->add(TokenType::DoubleColon, '::', $line, $column);

                    return;
                }
                $this->add(TokenType::Colon, ':', $line, $column);

                return;
            case ',':
                $this->advance();
                $this->add(TokenType::Comma, ',', $line, $column);

                return;
            case '.':
                $this->advance();
                if ($this->peek() === '.') {
                    $this->advance();
                    if ($this->peek() === '.') {
                        $this->advance();
                        $this->add(TokenType::Ellipsis, '...', $line, $column);

                        return;
                    }
                    $this->add(TokenType::Concat, '..', $line, $column);

                    return;
                }
                $this->add(TokenType::Dot, '.', $line, $column);

                return;
            default:
                $this->error('unexpected symbol near \'' . $c . '\'', $line);
        }
    }

    // ---------------------------------------------------------------------
    // Low-level cursor helpers
    // ---------------------------------------------------------------------

    private function atEnd(): bool
    {
        return $this->pos >= $this->length;
    }

    private function peek(int $offset = 0): string
    {
        $i = $this->pos + $offset;
        if ($i >= $this->length) {
            return '';
        }

        return $this->source[$i];
    }

    private function advance(): void
    {
        $this->pos++;
        $this->column++;
    }

    /**
     * Consume a newline (\n, \r, \r\n, or \n\r as a single line break) and
     * increment the line counter once.
     */
    private function consumeNewline(): void
    {
        $c = $this->peek();
        $this->pos++;
        $next = $this->peek();
        if (($c === "\n" && $next === "\r") || ($c === "\r" && $next === "\n")) {
            $this->pos++;
        }
        $this->line++;
        $this->column = 1;
    }

    private function add(TokenType $type, int|float|string $value, int $line, int $column): void
    {
        $this->tokens[] = new Token($type, $value, $line, $column);
    }

    private function isDigit(string $c): bool
    {
        return $c >= '0' && $c <= '9';
    }

    private function isHexDigit(string $c): bool
    {
        return ($c >= '0' && $c <= '9') || ($c >= 'a' && $c <= 'f') || ($c >= 'A' && $c <= 'F');
    }

    private function isNameStart(string $c): bool
    {
        return ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_';
    }

    private function isNamePart(string $c): bool
    {
        return $this->isNameStart($c) || $this->isDigit($c);
    }

    /**
     * Raise a lexical error. Uses LuaError when available; otherwise RuntimeException
     * with the same "chunk:line: message" format so the integrator can reconcile.
     *
     * @return never
     */
    private function error(string $message, int $line): void
    {
        $full = $this->chunkName . ':' . $line . ': ' . $message;

        if (class_exists('\\PhpLua\\Runtime\\LuaError')) {
            /** @var class-string<Throwable> $cls */
            $cls = '\\PhpLua\\Runtime\\LuaError';
            throw new $cls($full);
        }

        throw new RuntimeException($full);
    }
}
