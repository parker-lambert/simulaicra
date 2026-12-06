<?php

declare(strict_types=1);

namespace PhpLua\Sandbox;

/**
 * Resource limits for executing untrusted Lua.
 *
 * Every limit uses 0 to mean "unlimited"; the interpreter then skips that
 * check on the hot path. The defaults are tuned for running untrusted,
 * user-supplied code: generous enough to be invisible to well-behaved
 * scripts, tight enough to stop abuse (runaway loops, deep recursion,
 * output floods).
 *
 * Use {@see Limits::unlimited()} for trusted code where no sandboxing is
 * wanted.
 */
final readonly class Limits
{
    public function __construct(
        /** Max statements executed per run; 0 = unlimited. */
        public int $instructionLimit = 10_000_000,
        /** Max nested (non-tail) Lua/builtin call depth; 0 = unlimited. */
        public int $callDepthLimit = 200,
        /** Wall-clock budget per run in milliseconds; 0 = unlimited. */
        public int $timeoutMs = 5_000,
        /** Max bytes written to the output sink per run; 0 = unlimited. */
        public int $outputLimitBytes = 16 * 1024 * 1024,
        /**
         * Cap on the size (in bytes) of a single value allocation a script can
         * request in one builtin/interpreter step — e.g. the result of
         * string.rep, a concatenation, or a string.format field width. Bounds an
         * allocation BEFORE it happens so a single statement cannot OOM the host
         * with an uncatchable PHP fatal. 0 = unlimited. Mirrors the spirit of
         * Lua's MAX_SIZE string-length cap, raised as a catchable error.
         *
         * Kept well under a typical PHP memory_limit: concatenation needs the old
         * and new strings live simultaneously (~2x), so the cap must leave headroom
         * for that doubling — otherwise the PHP fatal wins the race before the cap
         * fires. 64 MiB is safe under the common 128M/256M memory_limit defaults.
         */
        public int $maxStringBytes = 64 * 1024 * 1024,
        /**
         * Maximum nesting depth the cross-boundary marshaller (PHP<->Lua) will
         * descend before raising a catchable error, so a maliciously deep table
         * or array cannot overflow the native PHP call stack and segfault the
         * host. 0 = unlimited (NOT recommended for untrusted input).
         */
        public int $maxMarshalDepth = 256,
        /** Max values a single builtin/API call may return; 0 = unlimited. */
        public int $maxResultCount = 1_000_000,
        /** Max iterations/items a single builtin operation may process; 0 = unlimited. */
        public int $maxBuiltinIterations = 1_000_000,
        /** Max Lua source bytes accepted by eval/loadChunk; 0 = unlimited. */
        public int $maxSourceBytes = 1024 * 1024,
        /** Max lexer tokens accepted before parsing; 0 = unlimited. */
        public int $maxTokens = 200_000,
        /** Max AST nodes produced by the parser; 0 = unlimited. */
        public int $maxAstNodes = 200_000,
        /** Max recursive parser nesting depth; 0 = unlimited. */
        public int $maxParserDepth = 512,
    ) {}

    /** Limits with every guard disabled, for running trusted code. */
    public static function unlimited(): self
    {
        return new self(
            instructionLimit: 0,
            callDepthLimit: 0,
            timeoutMs: 0,
            outputLimitBytes: 0,
            maxStringBytes: 0,
            maxMarshalDepth: 0,
            maxResultCount: 0,
            maxBuiltinIterations: 0,
            maxSourceBytes: 0,
            maxTokens: 0,
            maxAstNodes: 0,
            maxParserDepth: 0,
        );
    }
}
