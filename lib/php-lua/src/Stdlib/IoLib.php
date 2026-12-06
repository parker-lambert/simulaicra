<?php

declare(strict_types=1);

namespace PhpLua\Stdlib;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;

/**
 * The Lua 5.4 `io` library (minimal but functional).
 *
 * Provides: io.write, io.read, io.open, io.lines, io.close, io.type,
 * io.stdout / io.stderr / io.stdin, plus file-handle methods
 * (read / write / lines / close / seek / flush) reachable through a shared
 * "FILE*" metatable.
 *
 * File handles are Lua tables wearing the FILE* metatable. The underlying PHP
 * stream resource lives in a side table keyed by object id so that LuaTable
 * only ever stores natural Lua values.
 */
final class IoLib
{
    /**
     * Maps a file-handle LuaTable's spl_object_id to its backing state.
     *
     * @var array<int, array{handle: resource|null, mode: string, closeOnGc: bool}>
     */
    private static array $streams = [];

    /** Shared FILE* metatable (built once per process). */
    private static ?LuaTable $fileMetatable = null;

    /** Default input/output handles for io.read / io.write. */
    private static ?LuaTable $defaultInput = null;
    private static ?LuaTable $defaultOutput = null;

    /**
     * Install the `io` library into the interpreter's globals.
     */
    public static function register(Interpreter $interp): void
    {
        $globals = $interp->getGlobals();

        $io = new LuaTable();

        $stdin = self::makeHandle(\STDIN, 'r', false);
        $stdout = self::makeHandle(\STDOUT, 'w', false);
        $stderr = self::makeHandle(\STDERR, 'w', false);

        self::$defaultInput = $stdin;
        self::$defaultOutput = $stdout;

        $io->set('stdin', $stdin);
        $io->set('stdout', $stdout);
        $io->set('stderr', $stderr);

        $io->set('write', static function (array $args, Interpreter $i) use ($stdout): array {
            $target = self::$defaultOutput ?? $stdout;

            return self::fileWrite($target, $args, $i, 'write');
        });

        $io->set('read', static function (array $args, Interpreter $i) use ($stdin): array {
            $target = self::$defaultInput ?? $stdin;

            return self::fileRead($target, $args, $i, 'read');
        });

        $io->set('open', static function (array $args, Interpreter $i): array {
            return self::ioOpen($args, $i);
        });

        $io->set('close', static function (array $args, Interpreter $i): array {
            $handle = $args[0] ?? (self::$defaultOutput);
            if (!$handle instanceof LuaTable) {
                throw self::argError(1, 'close', 'FILE* expected, got ' . LuaType::typeName($args[0] ?? null));
            }

            return self::fileClose($handle);
        });

        $io->set('lines', static function (array $args, Interpreter $i): array {
            return self::ioLines($args, $i);
        });

        $io->set('type', static function (array $args): array {
            $v = $args[0] ?? null;
            if (!$v instanceof LuaTable || !isset(self::$streams[spl_object_id($v)])) {
                return [null];
            }
            $state = self::$streams[spl_object_id($v)];

            return [$state['handle'] === null ? 'closed file' : 'file'];
        });

        $io->set('input', static function (array $args, Interpreter $i): array {
            return self::ioDefault($args, $i, 'r', true);
        });

        $io->set('output', static function (array $args, Interpreter $i): array {
            return self::ioDefault($args, $i, 'w', false);
        });

        $globals->set('io', $io);
    }

    // -----------------------------------------------------------------
    // io.input / io.output
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function ioDefault(array $args, Interpreter $interp, string $mode, bool $isInput): array
    {
        $arg = $args[0] ?? null;
        if ($arg === null) {
            $cur = $isInput ? self::$defaultInput : self::$defaultOutput;

            return [$cur];
        }
        if ($arg instanceof LuaTable && isset(self::$streams[spl_object_id($arg)])) {
            $handle = $arg;
        } elseif (is_string($arg)) {
            $opened = self::ioOpen([$arg, $mode], $interp);
            if ($opened[0] === null) {
                throw new LuaError(is_string($opened[1] ?? null) ? $opened[1] : 'cannot open file');
            }
            $handle = $opened[0];
        } else {
            throw self::argError(1, $isInput ? 'input' : 'output', 'FILE* expected, got ' . LuaType::typeName($arg));
        }

        if ($isInput) {
            self::$defaultInput = $handle;
        } else {
            self::$defaultOutput = $handle;
        }

        return [$handle];
    }

    // -----------------------------------------------------------------
    // io.open
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function ioOpen(array $args, Interpreter $interp): array
    {
        $path = $args[0] ?? null;
        if (!is_string($path)) {
            throw self::argError(1, 'open', 'string expected, got ' . LuaType::typeName($path));
        }
        $mode = $args[1] ?? 'r';
        if (!is_string($mode)) {
            throw self::argError(2, 'open', 'string expected, got ' . LuaType::typeName($mode));
        }

        $phpMode = self::translateMode($mode);
        if ($phpMode === null) {
            throw self::argError(2, 'open', "invalid mode '" . $mode . "'");
        }

        $stream = @fopen($path, $phpMode);
        if ($stream === false) {
            $err = error_get_last();
            $msg = $path . ': ' . ($err['message'] ?? 'cannot open file');

            return [null, $msg, 2];
        }

        return [self::makeHandle($stream, $mode, true)];
    }

    /** Translate a Lua file mode to a PHP fopen mode, or null if invalid. */
    private static function translateMode(string $mode): ?string
    {
        // Strip an optional trailing 'b' (binary) — PHP uses 'b' too.
        $base = rtrim($mode, 'b');
        $binary = str_contains($mode, 'b');

        $valid = ['r', 'w', 'a', 'r+', 'w+', 'a+'];
        if (!in_array($base, $valid, true)) {
            return null;
        }

        return $binary ? $base . 'b' : $base;
    }

    // -----------------------------------------------------------------
    // io.lines
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function ioLines(array $args, Interpreter $interp): array
    {
        $path = $args[0] ?? null;

        if ($path === null) {
            $handle = self::$defaultInput;
            if (!$handle instanceof LuaTable) {
                throw new LuaError('default input file is not open');
            }
            $formats = array_slice($args, 1);

            return [self::makeLineIterator($handle, $formats, false, $interp)];
        }

        if (!is_string($path)) {
            throw self::argError(1, 'lines', 'string expected, got ' . LuaType::typeName($path));
        }

        $opened = self::ioOpen([$path, 'r'], $interp);
        if ($opened[0] === null) {
            throw new LuaError(is_string($opened[1] ?? null) ? $opened[1] : 'cannot open file');
        }
        $handle = $opened[0];
        $formats = array_slice($args, 1);

        return [self::makeLineIterator($handle, $formats, true, $interp)];
    }

    /**
     * Build a stateless iterator closure for generic-for that reads one record
     * per call, optionally closing the handle on EOF.
     *
     * @param list<mixed> $formats
     */
    private static function makeLineIterator(LuaTable $handle, array $formats, bool $closeOnEof, Interpreter $interp): callable
    {
        if ($formats === []) {
            $formats = ['l'];
        }

        return static function (array $a, Interpreter $i) use ($handle, $formats, $closeOnEof): array {
            $results = self::fileRead($handle, $formats, $i, 'lines');
            if (($results[0] ?? null) === null) {
                if ($closeOnEof) {
                    self::fileClose($handle);
                }

                return [null];
            }

            return $results;
        };
    }

    // -----------------------------------------------------------------
    // File-handle construction + metatable
    // -----------------------------------------------------------------

    /**
     * Wrap a PHP stream resource in a Lua file handle (table + FILE* metatable).
     *
     * @param resource $stream
     */
    private static function makeHandle($stream, string $mode, bool $closeOnGc): LuaTable
    {
        $handle = new LuaTable();
        $handle->setMetatable(self::fileMetatable());
        self::$streams[spl_object_id($handle)] = [
            'handle' => $stream,
            'mode' => $mode,
            'closeOnGc' => $closeOnGc,
        ];

        return $handle;
    }

    private static function fileMetatable(): LuaTable
    {
        if (self::$fileMetatable !== null) {
            return self::$fileMetatable;
        }

        $methods = new LuaTable();

        $methods->set('write', static function (array $args, Interpreter $i): array {
            $self = self::expectHandle($args[0] ?? null, 'write');

            return self::fileWrite($self, array_slice($args, 1), $i, 'write');
        });

        $methods->set('read', static function (array $args, Interpreter $i): array {
            $self = self::expectHandle($args[0] ?? null, 'read');

            return self::fileRead($self, array_slice($args, 1), $i, 'read');
        });

        $methods->set('lines', static function (array $args, Interpreter $i): array {
            $self = self::expectHandle($args[0] ?? null, 'lines');

            return [self::makeLineIterator($self, array_slice($args, 1), false, $i)];
        });

        $methods->set('close', static function (array $args): array {
            $self = self::expectHandle($args[0] ?? null, 'close');

            return self::fileClose($self);
        });

        $methods->set('flush', static function (array $args): array {
            $self = self::expectHandle($args[0] ?? null, 'flush');
            $state = self::stateOf($self);
            if ($state['handle'] !== null) {
                @fflush($state['handle']);
            }

            return [$self];
        });

        $methods->set('seek', static function (array $args): array {
            $self = self::expectHandle($args[0] ?? null, 'seek');

            return self::fileSeek($self, array_slice($args, 1));
        });

        $mt = new LuaTable();
        $mt->set('__index', $methods);
        $mt->set('__name', 'FILE*');
        $mt->set('__tostring', static function (array $args): array {
            $self = $args[0] ?? null;
            if ($self instanceof LuaTable && isset(self::$streams[spl_object_id($self)])) {
                $closed = self::$streams[spl_object_id($self)]['handle'] === null;

                return ['file (' . ($closed ? 'closed' : '0x' . dechex(spl_object_id($self))) . ')'];
            }

            return ['file (?)'];
        });

        self::$fileMetatable = $mt;

        return $mt;
    }

    // -----------------------------------------------------------------
    // File operations
    // -----------------------------------------------------------------

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fileWrite(LuaTable $handle, array $args, Interpreter $interp, string $fn): array
    {
        $state = self::stateOf($handle);
        if ($state['handle'] === null) {
            throw new LuaError('attempt to use a closed file');
        }
        $stream = $state['handle'];

        // Writes to the program's standard output go through the interpreter's
        // output sink so the sandbox output cap (and any host-supplied sink)
        // applies. Writes to a real on-disk file (io.open) bypass the cap.
        $toStdout = $stream === \STDOUT;

        foreach ($args as $arg) {
            if (is_string($arg)) {
                $s = $arg;
            } elseif (is_int($arg)) {
                $s = (string) $arg;
            } elseif (is_float($arg)) {
                // file:write / io.write coerce numbers via lua_tostring, which
                // formats floats with the bare %.14g (LUAI_NUMFFORMAT) and does
                // NOT append the trailing ".0" that tostring()/print() add.
                if (is_nan($arg)) {
                    $s = 'nan';
                } elseif (is_infinite($arg)) {
                    $s = $arg > 0 ? 'inf' : '-inf';
                } else {
                    $s = Interpreter::cFormatG($arg, 14);
                }
            } else {
                throw self::argError(1, $fn, 'string expected, got ' . LuaType::typeName($arg));
            }
            if ($toStdout) {
                // writeOutput enforces the output cap and throws a catchable
                // LuaError when exceeded.
                $interp->writeOutput($s);

                continue;
            }
            $written = @fwrite($stream, $s);
            if ($written === false) {
                $err = error_get_last();

                return [null, $err['message'] ?? 'write error'];
            }
        }

        return [$handle];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fileRead(LuaTable $handle, array $args, Interpreter $interp, string $fn): array
    {
        $state = self::stateOf($handle);
        if ($state['handle'] === null) {
            throw new LuaError('attempt to use a closed file');
        }
        $stream = $state['handle'];

        if ($args === []) {
            $args = ['l'];
        }

        $results = [];
        foreach ($args as $format) {
            $results[] = self::readOne($stream, $format, $interp, $fn);
        }

        return $results;
    }

    /**
     * Read a single record according to a Lua read format.
     *
     * @param resource $stream
     */
    private static function readOne($stream, mixed $format, Interpreter $interp, string $fn): mixed
    {
        // Numeric format: read that many bytes.
        if (is_int($format) || is_float($format)) {
            $n = (int) $format;
            if ($n === 0) {
                // Test for EOF.
                return feof($stream) ? null : '';
            }
            $data = fread($stream, $n);

            return ($data === false || $data === '') ? null : $data;
        }

        if (!is_string($format)) {
            throw self::argError(1, $fn, 'invalid format');
        }

        $f = ltrim($format, '*'); // Lua 5.4 tolerates the legacy '*' prefix.

        switch ($f) {
            case 'l': // line without newline
            case 'L': // line with newline
                $line = fgets($stream);
                if ($line === false) {
                    return null;
                }
                if ($f === 'l') {
                    $line = rtrim($line, "\n");
                    $line = rtrim($line, "\r");
                }

                return $line;

            case 'a': // entire rest of file
                $data = stream_get_contents($stream);

                return $data === false ? '' : $data;

            case 'n': // a number
                return self::readNumber($stream, $interp);

            default:
                throw self::argError(1, $fn, "invalid format '" . $format . "'");
        }
    }

    /**
     * Read a Lua number from the stream, skipping leading whitespace. Returns
     * null on failure (and consumes nothing more than the scanned token).
     *
     * @param resource $stream
     */
    private static function readNumber($stream, Interpreter $interp): int|float|null
    {
        // Skip leading whitespace.
        do {
            $c = fgetc($stream);
        } while ($c !== false && ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r"));

        if ($c === false) {
            return null;
        }

        $buf = '';
        // Greedily accumulate characters that can appear in a numeral.
        while ($c !== false && self::isNumeralChar($c)) {
            $buf .= $c;
            $c = fgetc($stream);
        }
        // Push back the non-numeral lookahead char.
        if ($c !== false) {
            fseek($stream, -1, \SEEK_CUR);
        }

        if ($buf === '') {
            return null;
        }

        return $interp->strToNumber($buf);
    }

    private static function isNumeralChar(string $c): bool
    {
        return ctype_xdigit($c)
            || $c === '.' || $c === '-' || $c === '+'
            || $c === 'x' || $c === 'X'
            || $c === 'p' || $c === 'P'
            || $c === 'e' || $c === 'E';
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private static function fileSeek(LuaTable $handle, array $args): array
    {
        $state = self::stateOf($handle);
        if ($state['handle'] === null) {
            throw new LuaError('attempt to use a closed file');
        }
        $stream = $state['handle'];

        $whence = $args[0] ?? 'cur';
        $offset = $args[1] ?? 0;
        if (!is_string($whence)) {
            throw self::argError(1, 'seek', 'string expected, got ' . LuaType::typeName($whence));
        }
        $off = is_int($offset) ? $offset : (is_float($offset) ? (int) $offset : 0);

        $php = match ($whence) {
            'set' => \SEEK_SET,
            'cur' => \SEEK_CUR,
            'end' => \SEEK_END,
            default => throw self::argError(1, 'seek', "invalid option '" . $whence . "'"),
        };

        if (@fseek($stream, $off, $php) !== 0) {
            $err = error_get_last();

            return [null, $err['message'] ?? 'seek error'];
        }

        return [ftell($stream)];
    }

    /**
     * @return list<mixed>
     */
    private static function fileClose(LuaTable $handle): array
    {
        $id = spl_object_id($handle);
        $state = self::$streams[$id] ?? null;
        if ($state === null || $state['handle'] === null) {
            return [true];
        }
        // Never close the standard streams.
        if ($state['closeOnGc']) {
            @fclose($state['handle']);
        }
        self::$streams[$id]['handle'] = null;

        return [true];
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * @return array{handle: resource|null, mode: string, closeOnGc: bool}
     */
    private static function stateOf(LuaTable $handle): array
    {
        $state = self::$streams[spl_object_id($handle)] ?? null;
        if ($state === null) {
            throw new LuaError('bad file handle');
        }

        return $state;
    }

    private static function expectHandle(mixed $v, string $fn): LuaTable
    {
        if (!$v instanceof LuaTable || !isset(self::$streams[spl_object_id($v)])) {
            throw self::argError(1, $fn, 'FILE* expected, got ' . LuaType::typeName($v));
        }

        return $v;
    }

    private static function argError(int $n, string $fn, string $detail): LuaError
    {
        return new LuaError('bad argument #' . $n . " to '" . $fn . "' (" . $detail . ')');
    }
}
