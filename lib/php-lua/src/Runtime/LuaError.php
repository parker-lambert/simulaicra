<?php

declare(strict_types=1);

namespace PhpLua\Runtime;

use PhpLua\Interpreter\Interpreter;
use RuntimeException;

/**
 * Thrown by error() and by runtime errors. Carries an arbitrary Lua value as
 * the error object (commonly a string, but may be a table or any value).
 *
 * This class is a plain value+message carrier; all per-run state (the chunk
 * name, the active interpreter) lives on the {@see Interpreter} instance so
 * that independent sandboxes never share mutable state. The position-prefix
 * helpers therefore take the chunk name (or an interpreter to read it from)
 * explicitly.
 */
final class LuaError extends RuntimeException
{
    /**
     * @param mixed $value the Lua error object
     * @param int $level the error level (as passed to Lua's error())
     * @param ?string $traceback optional traceback string
     */
    public function __construct(
        public readonly mixed $value,
        public readonly int $level = 1,
        public ?string $traceback = null,
    ) {
        parent::__construct(is_string($value) ? $value : LuaType::typeName($value));
    }

    /**
     * The raw Lua error object (a string, table, or any value). Convenience
     * accessor mirroring the public readonly {@see $value} property so host
     * code can read the error object without reaching into the field.
     */
    public function getValue(): mixed
    {
        return $this->value;
    }

    /**
     * The error object marshalled into PHP space (the inverse of how a host
     * might construct it). A string stays a string; a Lua error table becomes a
     * PHP array, etc. Lets host code branch on a structured error
     * (e.g. `error({code = 7})` -> `['code' => 7]`).
     */
    public function toPhpValue(Interpreter $interp): mixed
    {
        return \PhpLua\Sandbox\Marshal::toPhp($this->value, $interp);
    }

    /**
     * Build a runtime error whose value is a string prefixed Lua-style with
     * the chunk name and line: "<chunk>:LINE: MSG".
     *
     * The chunk name is supplied by the caller (the interpreter, parser or
     * resolver each know their own chunk id) rather than read from shared
     * state.
     */
    public static function from(string $msg, int $line, string $chunkName): self
    {
        return new self(self::positionPrefix($line, $chunkName) . $msg);
    }

    /** The position prefix "<chunk>:LINE: " for the given line. */
    public static function positionPrefix(int $line, string $chunkName): string
    {
        return sprintf('%s:%d: ', $chunkName, $line);
    }

    /**
     * Build a luaL_argerror-style error: "bad argument #N to 'fn' (extra)",
     * prefixed with the caller's source position (level 1), matching the real
     * Lua C-library argument-error path.
     */
    public static function argError(int $n, string $fn, string $extra, Interpreter $interp): self
    {
        // luaL_argerror: when the function was called as a method (obj:m()),
        // the implicit self occupies argument #1, so a complaint about C
        // argument #k is reported to the user as #(k-1). If it targets the
        // self argument itself it becomes a "calling 'fn' on bad self" message.
        if ($interp->currentCallIsMethod()) {
            $n--;
            if ($n === 0) {
                $msg = sprintf("calling '%s' on bad self (%s)", $fn, $extra);

                return self::withPosition($msg, $interp);
            }
        }
        $msg = sprintf("bad argument #%d to '%s' (%s)", $n, $fn, $extra);

        return self::withPosition($msg, $interp);
    }

    private static function withPosition(string $msg, Interpreter $interp): self
    {
        $prefix = $interp->errorPositionPrefix(1);
        if ($prefix !== null) {
            $msg = $prefix . $msg;
        }

        return new self($msg);
    }

    /**
     * Like argError but with a fully-formed message body (no "bad argument"
     * scaffolding); used by library errors that still need the level-1
     * position prefix (luaL_error-style).
     */
    public static function libError(string $msg, Interpreter $interp): self
    {
        return self::withPosition($msg, $interp);
    }

    /**
     * Resolve a raw chunk-name argument (as passed to eval/doFile) to the short
     * source id Lua's luaO_chunkid would render: "@file" sources show the
     * (possibly front-truncated) path; "=name" sources show the bare name;
     * anything else is shown verbatim. The default inline/stdin id is "input".
     */
    public static function formatChunkName(string $chunkName): string
    {
        if (str_starts_with($chunkName, '@')) {
            return self::chunkIdForFile(substr($chunkName, 1));
        }
        if (str_starts_with($chunkName, '=')) {
            return substr($chunkName, 1);
        }

        return $chunkName;
    }

    /**
     * Format a chunk identifier the way Lua's luaO_chunkid renders an "@file"
     * source for error messages: a file path longer than LUA_IDSIZE is
     * truncated to its tail with a leading "...".
     */
    public static function chunkIdForFile(string $path): string
    {
        $idSize = 60; // LUA_IDSIZE
        // "@" source: the displayed id is the path, truncated from the front.
        // luaO_chunkid copies "..." plus the last (LUA_IDSIZE - sizeof("...")
        // ) bytes, where sizeof("...") counts the NUL terminator, leaving
        // LUA_IDSIZE - 4 tail characters.
        $tail = $idSize - 4;
        if (strlen($path) <= $idSize) {
            return $path;
        }

        return '...' . substr($path, strlen($path) - $tail);
    }
}
