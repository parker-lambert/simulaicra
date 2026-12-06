<?php

declare(strict_types=1);

namespace PhpLua\Interpreter;

use LogicException;
use PhpLua\Ast\AssignStat;
use PhpLua\Ast\BinaryExpr;
use PhpLua\Ast\Block;
use PhpLua\Ast\BooleanLiteral;
use PhpLua\Ast\CallExpr;
use PhpLua\Ast\DoStat;
use PhpLua\Ast\Expr;
use PhpLua\Ast\ExpressionStat;
use PhpLua\Ast\FunctionDeclStat;
use PhpLua\Ast\FunctionExpr;
use PhpLua\Ast\GenericForStat;
use PhpLua\Ast\GotoStat;
use PhpLua\Ast\IfStat;
use PhpLua\Ast\IndexExpr;
use PhpLua\Ast\LabelStat;
use PhpLua\Ast\LocalFunctionStat;
use PhpLua\Ast\LocalStat;
use PhpLua\Ast\MethodCallExpr;
use PhpLua\Ast\NameExpr;
use PhpLua\Ast\Node;
use PhpLua\Ast\NumberLiteral;
use PhpLua\Ast\NumericForStat;
use PhpLua\Ast\ParenExpr;
use PhpLua\Ast\RepeatStat;
use PhpLua\Ast\ReturnStat;
use PhpLua\Ast\Stat;
use PhpLua\Ast\StringLiteral;
use PhpLua\Ast\TableExpr;
use PhpLua\Ast\UnaryExpr;
use PhpLua\Ast\Vararg;
use PhpLua\Ast\WhileStat;
use PhpLua\Lexer\Lexer;
use PhpLua\Module\ModuleLoader;
use PhpLua\Parser\Parser;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaFunction;
use PhpLua\Runtime\LuaTable;
use PhpLua\Runtime\LuaType;
use PhpLua\Sandbox\Limits;

/**
 * Tree-walking interpreter for a Lua 5.4 AST.
 *
 * Lua values map to PHP as: nil=>null, boolean=>bool, integer=>int,
 * float=>float, string=>string, table=>LuaTable, function=>LuaFunction|callable.
 * Builtins are PHP callables with the signature
 *   fn(array $args, Interpreter $interp): array
 * returning their Lua results as a list.
 */
final class Interpreter
{
    private readonly Environment $root;
    private readonly LuaTable $globals;

    /** @var list<mixed> varargs for the currently executing function frame */
    private array $varargs = [];

    /** Source line of the call currently being dispatched (for error()). */
    private int $currentLine = 0;

    /**
     * Stack of call-site source lines, one entry pushed per call() dispatch.
     * The top is the line of the innermost call; error(msg, level) walks this
     * to find the position for the requested level.
     *
     * @var list<int>
     */
    private array $callLineStack = [];

    /**
     * Parallel to $callLineStack: whether each active call was invoked as a
     * method (obj:m()). Used to adjust library argument-error numbering.
     *
     * @var list<bool>
     */
    private array $callIsMethodStack = [];

    /** Operand expressions of the binary op currently being evaluated, for
     *  naming the offending value in arithmetic/concat type errors. */
    private ?Expr $binLeftExpr = null;
    private ?Expr $binRightExpr = null;
    private ?Environment $binEnv = null;

    /**
     * Short source identifier used as the prefix in position-tagged error
     * messages, formatted the way Lua's luaO_chunkid would render it. Defaults
     * to "input" for inline/stdin chunks. Per-instance so independent sandboxes
     * never clobber each other's chunk name.
     */
    private string $chunkName = 'input';

    // -----------------------------------------------------------------
    // Sandbox resource limits
    // -----------------------------------------------------------------

    /**
     * How often (in executed statements) the wall-clock deadline is re-read.
     * Checking microtime/hrtime on every statement is wasteful; we only read
     * the clock once every CLOCK_CHECK_INTERVAL statements. The instruction
     * counter (a plain increment+compare) IS checked every statement.
     */
    private const int CLOCK_CHECK_INTERVAL = 1024;

    /**
     * Upper bound on how many __index/__newindex metamethod hops a single
     * index/setIndex resolves before giving up with a catchable error, matching
     * reference Lua's MAXTAGLOOP. Stops a self-referential non-callable
     * metamethod chain from looping forever / overflowing the PHP stack.
     */
    private const int MAX_TAG_LOOP = 2000;

    /** Active resource limits (defaults to the untrusted profile). */
    private Limits $limits;

    /** Statements executed in the current run (reset each run()). */
    private int $instructionCount = 0;

    /** Current non-tail call depth (incremented in call/callLuaFunction). */
    private int $callDepth = 0;

    /** Deadline in nanoseconds (hrtime) for the current run; 0 = no timeout. */
    private int $deadlineNs = 0;

    /**
     * Cached "is any per-statement budget armed?" flag, recomputed at run().
     * When false (the trusted/unlimited profile) execStat skips the tick()
     * call entirely. The limit latch is only ever set inside tick(), so it
     * cannot become live while $ticking is false — the skip is safe.
     */
    private bool $ticking = false;

    /** Bytes written to the output sink in the current run. */
    private int $outputBytes = 0;

    /**
     * Once a HARD per-run budget (instructions or wall-clock) is exhausted,
     * this latch holds the LuaError so every subsequent statement re-throws it
     * immediately. This is what makes a pcall loop unable to "swallow" the
     * limit and resume unbounded work: pcall can catch the throw, but the very
     * next statement the protected (or any) code runs trips the latch again.
     */
    private ?LuaError $limitLatch = null;

    /**
     * Output sink. Receives the raw bytes produced by print / io.write to the
     * default output. Defaults to writing STDOUT. Hosts embedding the
     * interpreter can redirect output by supplying their own sink.
     *
     * @var callable(string): void
     */
    private $outputSink;

    /**
     * Module loader backing `require`, or null when no module system is wired
     * (the safe default: with no loader, `require` is not even registered).
     */
    private ?ModuleLoader $moduleLoader = null;

    public function __construct(?Limits $limits = null)
    {
        $this->globals = new LuaTable();
        $this->root = new Environment(null, $this->globals);
        $this->globals->set('_G', $this->globals);
        $this->limits = $limits ?? new Limits();
        // Default sink writes to PHP's output stream (echo), so it honors
        // ob_start() buffering exactly like the previous print/io.write echo
        // path did. Hosts can redirect with setOutputSink()/setOutputStream().
        $this->outputSink = static function (string $bytes): void {
            echo $bytes;
        };
    }

    /**
     * Replace the active resource limits. Takes effect on the next run()
     * (the per-run counters are reset there). Use {@see Limits::unlimited()}
     * for trusted code.
     */
    public function setLimits(Limits $limits): void
    {
        $this->limits = $limits;
    }

    /** The active resource limits. */
    public function getLimits(): Limits
    {
        return $this->limits;
    }

    /**
     * Set the output sink for print / io.write to the default output. The sink
     * receives the raw bytes. The byte cap ({@see Limits::$outputLimitBytes})
     * is still enforced around it before the sink is called.
     *
     * @param callable(string): void $sink
     */
    public function setOutputSink(callable $sink): void
    {
        $this->outputSink = $sink(...);
    }

    /**
     * Set the output sink to a writable stream resource (e.g. an in-memory
     * php://temp handle the host owns).
     *
     * @param resource $stream
     */
    public function setOutputStream($stream): void
    {
        $this->outputSink = static function (string $bytes) use ($stream): void {
            fwrite($stream, $bytes);
        };
    }

    /**
     * Emit program output through the sandbox output cap. print and io.write
     * (to the default output) route here so a script cannot flood the host
     * with output. Throws a catchable LuaError when the byte cap is exceeded.
     */
    public function writeOutput(string $bytes): void
    {
        $limit = $this->limits->outputLimitBytes;
        if ($limit !== 0) {
            $this->outputBytes += strlen($bytes);
            if ($this->outputBytes > $limit) {
                throw $this->error('output limit exceeded', $this->currentLine);
            }
        }
        ($this->outputSink)($bytes);
    }

    /**
     * Guard a single, about-to-happen allocation of $bytes bytes against the
     * configured per-value size cap ({@see Limits::$maxStringBytes}). A builtin
     * that is about to materialise a large string (string.rep, string.format
     * width padding) or the interpreter's concat path calls this BEFORE doing
     * the allocation, so an oversized request surfaces as a catchable LuaError
     * instead of an uncatchable PHP "memory exhausted" fatal.
     *
     * @throws LuaError when the requested size exceeds the cap
     */
    public function checkAllocation(int|float $bytes, string $what = 'string'): void
    {
        $limit = $this->limits->maxStringBytes;
        if ($limit !== 0 && $bytes > $limit) {
            // Match reference Lua's wording for an oversized string result.
            throw $this->error(
                $what === 'string'
                    ? 'resulting string too large'
                    : 'not enough memory',
                $this->currentLine,
            );
        }
    }

    /** Guard a single builtin/API result list against unbounded PHP array growth. */
    public function checkResultCount(int|float $count): void
    {
        $limit = $this->limits->maxResultCount;
        if ($limit !== 0 && $count > $limit) {
            throw $this->error('too many results', $this->currentLine);
        }
    }

    /** Guard one builtin operation against attacker-chosen huge loop ranges. */
    public function checkBuiltinIterations(int|float $count): void
    {
        $limit = $this->limits->maxBuiltinIterations;
        if ($limit !== 0 && $count > $limit) {
            throw $this->error('operation too large', $this->currentLine);
        }
    }

    /**
     * Mid-builtin sandbox checkpoint. Long-running stdlib calls (notably the
     * Lua-pattern matcher) cannot rely on the per-STATEMENT {@see tick()} hook,
     * because the whole call runs inside one interpreter statement. They call
     * this periodically so the wall-clock deadline and instruction budget still
     * fire — and so the {@see $limitLatch} cannot be bypassed by staying inside
     * a single stdlib call. Throws a catchable LuaError when a hard limit is hit.
     */
    public function tickInBuiltin(): void
    {
        $this->tick($this->currentLine);
    }

    /** The globals table, for stdlib registration. */
    public function getGlobals(): LuaTable
    {
        return $this->globals;
    }

    /**
     * Set the short source id used as the prefix in position-tagged error
     * messages. The facade passes the already-formatted chunk id (see
     * {@see LuaError::formatChunkName()}).
     */
    public function setChunkName(string $chunkName): void
    {
        $this->chunkName = $chunkName;
    }

    /** The short source id used as the prefix in position-tagged errors. */
    public function getChunkName(): string
    {
        return $this->chunkName;
    }

    /** Install (or replace) the module loader backing `require`. */
    public function setModuleLoader(?ModuleLoader $loader): void
    {
        $this->moduleLoader = $loader;
    }

    /** The module loader backing `require`, or null when none is configured. */
    public function getModuleLoader(): ?ModuleLoader
    {
        return $this->moduleLoader;
    }

    /**
     * Compile Lua source to a runnable, slot-resolved chunk (lex + parse +
     * resolve), without running it. Used by `require`/`load` to turn module
     * source into a chunk that {@see runModule()} can then execute under the
     * caller's sandbox budget.
     *
     * @throws LuaError on a lexical or syntactic error
     */
    public function loadChunk(string $source, string $chunkName): Block
    {
        if ($this->limits->maxSourceBytes !== 0 && strlen($source) > $this->limits->maxSourceBytes) {
            throw new LuaError('source too large');
        }

        $tokens = (new Lexer($source, $chunkName))->tokenize();
        if ($this->limits->maxTokens !== 0 && count($tokens) > $this->limits->maxTokens) {
            throw new LuaError('too many tokens');
        }

        return (new Parser($tokens, $chunkName, $this->limits))->parse();
    }

    /**
     * Execute a chunk (the main function) and return its return values.
     *
     * @return list<mixed>
     */
    public function run(Block $chunk): array
    {
        // Reset the per-run sandbox budget so one Interpreter instance can run
        // many chunks, each getting a fresh allowance. (The alternative — a
        // budget shared across an instance's lifetime — would make a host that
        // reuses one Lua object for many independent scripts surprising; a
        // fresh budget per top-level run is the least-astonishing choice. Hosts
        // that want a cumulative cap can create a new instance per request.)
        $this->instructionCount = 0;
        $this->callDepth = 0;
        $this->outputBytes = 0;
        $this->limitLatch = null;
        $this->deadlineNs = $this->limits->timeoutMs !== 0
            ? hrtime(true) + $this->limits->timeoutMs * 1_000_000
            : 0;
        // Arm the per-statement hook only when something can actually fire.
        $this->ticking = $this->limits->instructionLimit !== 0 || $this->deadlineNs !== 0;

        $env = new Environment($this->root);
        $env->functionScope = true;
        $savedVarargs = $this->varargs;
        $this->varargs = [];
        try {
            $flow = $this->execBlock($chunk, $env);
            if ($flow !== null) {
                if ($flow->kind === Flow::RETURN) {
                    return $flow->values;
                }
                if ($flow->kind === Flow::TAILCALL) {
                    // A tail call at chunk top level: dispatch it normally.
                    return $this->call($flow->callable, $flow->values, $flow->callLine, $flow->desc, $flow->isMethod, $flow->descExpr, $flow->descEnv);
                }
            }
        } finally {
            $this->varargs = $savedVarargs;
        }

        return [];
    }

    /**
     * Execute a sub-chunk (e.g. a module body loaded by `require`) WITHOUT
     * resetting the sandbox budget, so it spends from the SAME instruction/
     * time/output allowance as the run that triggered it. This is essential to
     * the sandbox: it stops a script from calling `require` (or `load`) in a
     * loop to keep re-arming a fresh budget and so escape the limits.
     *
     * The chunk runs as a fresh function activation (its own vararg frame and
     * top scope), exactly like a function call, and its return values are
     * returned. The caller is responsible for compiling $chunk (lex+parse+
     * resolve) so slot resolution has run. Args are the values passed to the
     * chunk's `...` (Lua passes the module name and the searcher data).
     *
     * @param list<mixed> $args values bound to the chunk's varargs
     *
     * @return list<mixed>
     */
    public function runModule(Block $chunk, array $args = []): array
    {
        // Crossing into a sub-chunk is a call for depth purposes, so a deeply
        // nested require chain still trips the call-depth guard.
        $this->enterCall(0);
        $env = new Environment($this->root);
        $env->functionScope = true;
        $savedVarargs = $this->varargs;
        $this->varargs = $args;
        try {
            $flow = $this->execBlock($chunk, $env);
            if ($flow !== null) {
                if ($flow->kind === Flow::RETURN) {
                    return $flow->values;
                }
                if ($flow->kind === Flow::TAILCALL) {
                    return $this->call($flow->callable, $flow->values, $flow->callLine, $flow->desc, $flow->isMethod, $flow->descExpr, $flow->descEnv);
                }
            }
        } finally {
            $this->varargs = $savedVarargs;
            $this->callDepth--;
        }

        return [];
    }

    // ---------------------------------------------------------------------
    // Calling convention
    // ---------------------------------------------------------------------

    /**
     * Call a Lua value with a list of arguments, returning its result list.
     * Handles LuaFunction closures, PHP-callable builtins, and the __call
     * metamethod on tables/other values.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    /**
     * Whether a value is a Lua "function" (a LuaFunction closure or a builtin
     * PHP callable). Tables are NOT callable here even though their metatable
     * may carry __call; metamethod-resolution paths must treat a table __index
     * as a table to recurse into, not as a function to invoke.
     */
    public function isCallable(mixed $v): bool
    {
        if ($v instanceof LuaFunction) {
            return true;
        }
        if ($v instanceof LuaTable) {
            return false;
        }

        return is_callable($v);
    }

    /**
     * Account for entering one nested call and enforce the call-depth limit.
     * Tail calls do NOT pass through here a second time — the trampoline in
     * callLuaFunction reuses the same PHP frame for them — so a tail-recursive
     * loop runs at constant depth and never trips this limit, which is the
     * whole point of having the trampoline.
     */
    private function enterCall(int $line): void
    {
        $limit = $this->limits->callDepthLimit;
        if ($limit !== 0 && $this->callDepth >= $limit) {
            // Match Lua's wording for runaway recursion.
            throw $this->error('stack overflow', $line);
        }
        $this->callDepth++;
    }

    /**
     * Call a Lua value with a list of arguments, returning its result list.
     *
     * The error descriptor is computed LAZILY: callers on the hot path pass the
     * callee expression + its environment ($descExpr/$descEnv) instead of an
     * eagerly-built string, so the success path never does any descriptor work.
     * The legacy $desc string (used by __call recursion and external callers)
     * is still honored when no lazy expr is supplied. $isMethod is passed
     * explicitly by method-call sites rather than sniffed from the descriptor.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public function call(
        mixed $callable,
        array $args,
        int $line = 0,
        string $desc = '',
        bool $isMethod = false,
        ?Expr $descExpr = null,
        ?Environment $descEnv = null,
    ): array {
        if ($callable instanceof LuaFunction) {
            $this->enterCall($line);
            $this->callLineStack[] = $line;
            $this->callIsMethodStack[] = $isMethod;
            try {
                return $this->callLuaFunction($callable, $args);
            } finally {
                array_pop($this->callLineStack);
                array_pop($this->callIsMethodStack);
                $this->callDepth--;
            }
        }

        if (is_callable($callable)) {
            $this->enterCall($line);
            $savedLine = $this->currentLine;
            if ($line !== 0) {
                $this->currentLine = $line;
            }
            $this->callLineStack[] = $line;
            $this->callIsMethodStack[] = $isMethod;
            try {
                $result = $callable($args, $this);
            } finally {
                array_pop($this->callLineStack);
                array_pop($this->callIsMethodStack);
                $this->currentLine = $savedLine;
                $this->callDepth--;
            }

            // array_values only matters when the builtin returned a non-list
            // (string/associative keys, or a slice that left gaps); a plain
            // list (the overwhelmingly common case) is returned as-is.
            if (!is_array($result)) {
                return [];
            }

            $this->checkResultCount(count($result));

            return array_is_list($result) ? $result : array_values($result);
        }

        // __call metamethod.
        $mm = $this->getMetamethod($callable, '__call');
        if ($mm !== null) {
            return $this->call($mm, array_merge([$callable], $args), $line);
        }

        if ($descExpr !== null && $descEnv !== null) {
            $desc = $this->describeExpr($descExpr, $descEnv);
        }

        throw $this->error('attempt to call a ' . LuaType::typeName($callable) . ' value' . $desc, $line);
    }

    /**
     * Position prefix for error() at the given level, or null when the level
     * points past the active call stack (then no position is prepended).
     * Level 1 = the function that called error (the line of that call site),
     * level 2 = its caller, etc.
     */
    /** True when the innermost active call was invoked as a method (obj:m()). */
    public function currentCallIsMethod(): bool
    {
        return $this->callIsMethodStack !== [] && end($this->callIsMethodStack);
    }

    public function errorPositionPrefix(int $level): ?string
    {
        // The top of callLineStack is the dispatch into error() itself; its
        // value is the line where error() was called (level 1). Each step down
        // is one more activation level.
        $depth = count($this->callLineStack);
        $idx = $depth - $level;
        if ($idx < 0 || $idx >= $depth) {
            return null;
        }
        $line = $this->callLineStack[$idx];
        if ($line === 0) {
            return null;
        }

        return LuaError::positionPrefix($line, $this->chunkName);
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private function callLuaFunction(LuaFunction $fn, array $args): array
    {
        // Trampoline: a `return f(args)` tail call inside the body unwinds here
        // as a TailCallSignal instead of recursing in PHP; we loop to run the
        // next Lua function in this same PHP frame, so tail recursion uses
        // constant PHP stack. Non-Lua tail targets (builtins) are dispatched
        // normally and their results returned.
        $savedVarargs = $this->varargs;
        try {
            while (true) {
                $proto = $fn->proto;
                $closure = $fn->closure;
                $scope = new Environment($closure instanceof Environment ? $closure : $this->root);
                $scope->functionScope = true;

                $paramSlots = $proto->paramSlots;
                $n = count($paramSlots);
                for ($i = 0; $i < $n; $i++) {
                    $scope->slots[$paramSlots[$i]] = $args[$i] ?? null;
                }

                $this->varargs = $proto->isVararg ? array_values(array_slice($args, $n)) : [];

                $flow = $this->execBlock($proto->body, $scope);
                if ($flow === null || $flow->kind === Flow::RETURN) {
                    return $flow === null ? [] : $flow->values;
                }
                if ($flow->kind === Flow::TAILCALL) {
                    if ($flow->callable instanceof LuaFunction) {
                        // Continue the trampoline with the new Lua function.
                        $fn = $flow->callable;
                        $args = $flow->values;

                        continue;
                    }

                    // Tail call to a non-Lua callable (builtin or __call): no
                    // frame reuse possible, dispatch and return its results.
                    return $this->call($flow->callable, $flow->values, $flow->callLine, $flow->desc, $flow->isMethod, $flow->descExpr, $flow->descEnv);
                }

                // BREAK/GOTO must never escape a function body (the Resolver
                // guarantees this); treat as an empty return defensively.
                return [];
            }
        } finally {
            $this->varargs = $savedVarargs;
        }
    }

    // ---------------------------------------------------------------------
    // Statement execution
    // ---------------------------------------------------------------------

    private function execBlock(Block $block, Environment &$env): ?Flow
    {
        $stmts = $block->statements;
        $count = count($stmts);
        /** @var list<array{name: string, value: mixed, line: int}> $toClose */
        $toClose = [];

        // The try/finally guarantees <close> locals are still finalized when a
        // LuaError unwinds through this block. Without an actual throw the
        // try/finally is essentially free; the expensive part that this
        // refactor removes was THROWING a signal per return/break/goto, which
        // now flows back as a returned Flow object instead.
        $i = 0;
        try {
            while ($i < $count) {
                $flow = $this->execStat($stmts[$i], $env, $toClose);
                if ($flow === null) {
                    $i++;

                    continue;
                }
                if ($flow->kind === Flow::GOTO) {
                    $target = $this->findLabel($stmts, $flow->label);
                    if ($target !== null) {
                        $i = $target;

                        continue;
                    }
                }

                // A non-normal, non-resolvable-here flow propagates to the
                // caller (the finally still runs closeAll on the way out).
                return $flow;
            }
        } finally {
            if ($toClose !== []) {
                $this->closeAll($toClose, $env);
            }
        }

        return null;
    }

    /**
     * Per-statement sandbox hook: enforces the instruction budget every
     * statement (a cheap counter compare) and the wall-clock deadline every
     * CLOCK_CHECK_INTERVAL statements. Once a hard budget is blown the
     * {@see $limitLatch} re-throws on every subsequent statement so a pcall
     * loop cannot swallow the error and keep running.
     */
    private function tick(int $line): void
    {
        // Re-throw a latched hard-limit error: pcall may have caught the first
        // throw, but the very next statement trips it again. The latch keeps a
        // single error object so the position stays stable.
        if ($this->limitLatch !== null) {
            throw $this->limitLatch;
        }

        $instructionLimit = $this->limits->instructionLimit;
        if ($instructionLimit !== 0) {
            $this->instructionCount++;
            if ($this->instructionCount > $instructionLimit) {
                throw $this->limitLatch = $this->error('instruction limit exceeded', $line);
            }
        }

        if ($this->deadlineNs !== 0) {
            // Reading hrtime on every statement would dominate the loop, so
            // only sample the clock periodically. Reuse the instruction counter
            // when it is running; otherwise keep a private tick.
            if ($instructionLimit !== 0) {
                $due = ($this->instructionCount % self::CLOCK_CHECK_INTERVAL) === 0;
            } else {
                $due = ((++$this->instructionCount) % self::CLOCK_CHECK_INTERVAL) === 0;
            }
            if ($due && hrtime(true) >= $this->deadlineNs) {
                throw $this->limitLatch = $this->error('timeout', $line);
            }
        }
    }

    /**
     * @param Stat[] $stmts
     */
    private function findLabel(array $stmts, string $label): ?int
    {
        foreach ($stmts as $idx => $s) {
            if ($s instanceof LabelStat && $s->name === $label) {
                return $idx;
            }
        }

        return null;
    }

    /**
     * @param list<array{name: string, value: mixed, line: int}> $toClose
     */
    private function execStat(Stat $stat, Environment &$env, array &$toClose): ?Flow
    {
        // Per-statement sandbox hook. When no instruction/clock limit is armed
        // (the trusted profile), $ticking is false and we skip the call+work
        // entirely — the latch can only be set by tick(), so it cannot be live
        // when ticking is off. Keeps the hot path a single boolean test.
        if ($this->ticking) {
            $this->tick($stat->line);
        }

        // O(1) dispatch on the node's integer kind (a match()/switch jump
        // table) instead of a linear chain of instanceof tests. The branch
        // taken for every statement type is identical to the old
        // switch (true) { instanceof } chain.
        switch ($stat->kind) {
            case Node::K_LOCAL:
                /** @var LocalStat $stat */
                $this->execLocal($stat, $env, $toClose);

                return null;

            case Node::K_ASSIGN:
                /** @var AssignStat $stat */
                $this->execAssign($stat, $env);

                return null;

            case Node::K_EXPRESSION:
                /** @var ExpressionStat $stat */
                $this->evalMulti($stat->expr, $env);

                return null;

            case Node::K_DO:
                /** @var DoStat $stat */
                $doScope = new Environment($env);

                return $this->execBlock($stat->body, $doScope);

            case Node::K_IF:
                /** @var IfStat $stat */
                return $this->execIf($stat, $env);

            case Node::K_WHILE:
                /** @var WhileStat $stat */
                return $this->execWhile($stat, $env);

            case Node::K_REPEAT:
                /** @var RepeatStat $stat */
                return $this->execRepeat($stat, $env);

            case Node::K_NUMERIC_FOR:
                /** @var NumericForStat $stat */
                return $this->execNumericFor($stat, $env);

            case Node::K_GENERIC_FOR:
                /** @var GenericForStat $stat */
                return $this->execGenericFor($stat, $env);

            case Node::K_FUNCTION_DECL:
                /** @var FunctionDeclStat $stat */
                $this->execFunctionDecl($stat, $env);

                return null;

            case Node::K_LOCAL_FUNCTION:
                /** @var LocalFunctionStat $stat */
                // `local function f` pre-declares the name so the body can
                // recurse, so the name IS visible inside its own definition.
                // Introduce a fresh child scope holding the new local.
                $env = new Environment($env);
                $env->slots[$stat->slot] = null;
                $fn = new LuaFunction($stat->func, $env, $stat->name);
                $env->slots[$stat->slot] = $fn;

                return null;

            case Node::K_RETURN:
                /** @var ReturnStat $stat */
                // Proper tail call: `return f(args)` (exactly one return value,
                // a direct call expression). Evaluate the callee and arguments
                // here, then unwind to the call dispatcher to resume the call
                // in the current PHP frame (constant-stack tail recursion).
                if (count($stat->values) === 1) {
                    $only = $stat->values[0];
                    if ($only instanceof CallExpr) {
                        $callee = $this->evalSingle($only->callee, $env);
                        $args = $this->evalExprList($only->args, $env);

                        return new Flow(Flow::TAILCALL, $args, '', $callee, $only->line, '', false, $only->callee, $env);
                    }
                    if ($only instanceof MethodCallExpr) {
                        $receiver = $this->evalSingle($only->receiver, $env);
                        $method = $this->index($receiver, $only->method, $only->line, '', $only->receiver, $env);
                        $args = $this->evalExprList($only->args, $env);

                        return new Flow(Flow::TAILCALL, array_merge([$receiver], $args), '', $method, $only->line, " (method '{$only->method}')", true);
                    }
                }

                return new Flow(Flow::RETURN, $this->evalExprList($stat->values, $env));

            case Node::K_BREAK:
                return Flow::breakFlow();

            case Node::K_GOTO:
                /** @var GotoStat $stat */
                return new Flow(Flow::GOTO, [], $stat->label);

            case Node::K_LABEL:
            case Node::K_EMPTY:
                return null;

            default:
                throw new LogicException('unknown statement type: ' . $stat::class);
        }
    }

    /**
     * @param list<array{name: string, value: mixed, line: int}> $toClose
     */
    private function execLocal(LocalStat $stat, Environment &$env, array &$toClose): void
    {
        // The initializer is evaluated in the current scope, where the new
        // locals are NOT yet visible (a closure in the RHS that names one of
        // them binds to the outer/global definition). The new locals then live
        // in a fresh child scope used by subsequent statements.
        $values = $this->evalExprList($stat->values, $env);
        $env = new Environment($env);
        foreach ($stat->names as $i => $name) {
            $value = $values[$i] ?? null;
            $env->slots[$stat->slots[$i]] = $value;
            $attrib = $stat->attribs[$i] ?? '';
            if ($attrib === 'close' && $value !== null) {
                if (!$value instanceof LuaTable || $this->getMetamethod($value, '__close') === null) {
                    if (!($value === false)) {
                        throw $this->error(
                            "variable '" . $name . "' got a non-closable value",
                            $stat->line,
                        );
                    }
                }
                $toClose[] = ['name' => $name, 'value' => $value, 'line' => $stat->line];
            }
        }
    }

    /**
     * @param list<array{name: string, value: mixed, line: int}> $toClose
     */
    private function closeAll(array $toClose, Environment $env): void
    {
        // Close in reverse order of declaration.
        for ($i = count($toClose) - 1; $i >= 0; $i--) {
            $entry = $toClose[$i];
            $value = $entry['value'];
            if ($value === null || $value === false) {
                continue;
            }
            $mm = $this->getMetamethod($value, '__close');
            if ($mm !== null) {
                $this->call($mm, [$value, null], $entry['line']);
            }
        }
    }

    private function execAssign(AssignStat $stat, Environment $env): void
    {
        $values = $this->evalExprList($stat->values, $env);

        // Pre-evaluate target prefixes (object/key) before assigning, per Lua order.
        $targets = [];
        foreach ($stat->targets as $target) {
            if ($target instanceof NameExpr) {
                $targets[] = ['kind' => 'name', 'expr' => $target];
            } elseif ($target instanceof IndexExpr) {
                $obj = $this->evalSingle($target->target, $env);
                $key = $this->evalSingle($target->index, $env);
                $targets[] = [
                    'kind' => 'index',
                    'obj' => $obj,
                    'key' => $key,
                    'line' => $target->line,
                    'expr' => $target->target,
                ];
            } else {
                throw $this->error('cannot assign to this expression', $stat->line);
            }
        }

        foreach ($targets as $i => $t) {
            $value = $values[$i] ?? null;
            if ($t['kind'] === 'name') {
                $this->writeName($t['expr'], $value, $env, $stat->line);
            } else {
                $this->setIndex($t['obj'], $t['key'], $value, $t['line'], '', $t['expr'], $env);
            }
        }
    }

    private function execIf(IfStat $stat, Environment $env): ?Flow
    {
        foreach ($stat->clauses as $clause) {
            if (LuaType::isTruthy($this->evalSingle($clause->condition, $env))) {
                $clauseScope = new Environment($env);

                return $this->execBlock($clause->body, $clauseScope);
            }
        }
        if ($stat->elseBody !== null) {
            $elseScope = new Environment($env);

            return $this->execBlock($stat->elseBody, $elseScope);
        }

        return null;
    }

    private function execWhile(WhileStat $stat, Environment $env): ?Flow
    {
        while (LuaType::isTruthy($this->evalSingle($stat->condition, $env))) {
            // Tick here too so an empty-body loop (`while true do end`),
            // whose body runs no statements, still consumes budget / hits
            // the timeout instead of spinning forever.
            $this->tick($stat->line);
            $whileScope = new Environment($env);
            $flow = $this->execBlock($stat->body, $whileScope);
            if ($flow !== null) {
                if ($flow->kind === Flow::BREAK) {
                    break;
                }

                // RETURN / TAILCALL / unresolved GOTO propagate out of the loop.
                return $flow;
            }
        }

        return null;
    }

    private function execRepeat(RepeatStat $stat, Environment $env): ?Flow
    {
        do {
            $this->tick($stat->line);
            // The until condition sees the body's locals, so run both in one
            // scope. execBlock advances $scope into the child scopes created
            // by the body's local declarations, so the condition sees them.
            $scope = new Environment($env);
            $flow = $this->execBlock($stat->body, $scope);
            if ($flow !== null) {
                if ($flow->kind === Flow::BREAK) {
                    break;
                }

                return $flow;
            }
            $cond = $this->evalSingle($stat->condition, $scope);
        } while (!LuaType::isTruthy($cond));

        return null;
    }

    private function execNumericFor(NumericForStat $stat, Environment $env): ?Flow
    {
        $start = $this->forNumber($this->evalSingle($stat->start, $env), 'initial value', $stat->line);
        $limit = $this->forNumber($this->evalSingle($stat->limit, $env), 'limit', $stat->line);
        $step = $stat->step !== null
            ? $this->forNumber($this->evalSingle($stat->step, $env), 'step', $stat->line)
            : 1;

        if ($step === 0 || $step === 0.0) {
            throw $this->error("'for' step is zero", $stat->line);
        }

        // Lua 5.4: the loop runs as an integer loop iff BOTH the initial value
        // and the step are integers; the limit is then floored (positive step)
        // or ceiled (negative step) to an integer bound but the loop variable
        // stays an integer. Otherwise everything runs in float.
        if (is_int($start) && is_int($step)) {
            return $this->execIntegerFor($stat, $env, $start, $limit, $step);
        }

        $start = (float) $start;
        $limit = (float) $limit;
        $step = (float) $step;

        // When the body captures no closure, one scope object can be reused
        // across iterations (no closure can observe a per-iteration variable),
        // saving an allocation each iteration. Otherwise a fresh scope per
        // iteration preserves Lua 5.4 fresh-loop-variable capture semantics.
        $reuse = $stat->bodyCaptures ? null : new Environment($env);
        $varSlot = $stat->varSlot;
        $body = $stat->body;

        if ($step > 0) {
            for ($i = $start; $i <= $limit; $i += $step) {
                $scope = $reuse ?? new Environment($env);
                $scope->slots[$varSlot] = $i;
                $flow = $this->execBlock($body, $scope);
                if ($flow !== null) {
                    if ($flow->kind === Flow::BREAK) {
                        break;
                    }

                    return $flow;
                }
            }
        } else {
            for ($i = $start; $i >= $limit; $i += $step) {
                $scope = $reuse ?? new Environment($env);
                $scope->slots[$varSlot] = $i;
                $flow = $this->execBlock($body, $scope);
                if ($flow !== null) {
                    if ($flow->kind === Flow::BREAK) {
                        break;
                    }

                    return $flow;
                }
            }
        }

        return null;
    }

    /**
     * Integer numeric-for. Precomputes the iteration count up front (as Lua
     * 5.4 does) so the loop terminates even when start/limit straddle
     * PHP_INT_MAX / PHP_INT_MIN, where naive "$i += $step" would overflow to a
     * float and never satisfy the bound.
     */
    private function execIntegerFor(
        NumericForStat $stat,
        Environment $env,
        int $start,
        int|float $limit,
        int $step,
    ): ?Flow {
        // Floor/ceil the (possibly float) limit to an integer bound.
        if (is_float($limit)) {
            if (is_nan($limit)) {
                return null; // no iterations
            }
            $bound = $step > 0 ? floor($limit) : ceil($limit);
            // Clamp the bound into the integer range; if it lies entirely
            // beyond the loop variable's reachable range, adjust to start
            // (zero iterations) or to the integer extreme.
            if ($step > 0) {
                if ($bound < (float) PHP_INT_MIN) {
                    return null;
                }
                $limit = $bound >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) $bound;
            } else {
                if ($bound > (float) PHP_INT_MAX) {
                    return null;
                }
                $limit = $bound <= (float) PHP_INT_MIN ? PHP_INT_MIN : (int) $bound;
            }
        }

        if ($step > 0 ? $start > $limit : $start < $limit) {
            return null; // zero iterations
        }

        // Number of iterations minus one, as an unsigned-style magnitude, using
        // exact integer arithmetic that never promotes to float.
        if ($step > 0) {
            $count = $this->udiv($this->intSub($limit, $start), $step);
        } else {
            $count = $this->udiv($this->intSub($start, $limit), $this->intSub(0, $step));
        }

        // Reuse one scope when the body captures no closure (see execNumericFor).
        $reuse = $stat->bodyCaptures ? null : new Environment($env);
        $varSlot = $stat->varSlot;
        $body = $stat->body;

        $i = $start;
        // Run $count + 1 iterations.
        for ($k = 0; ; $k++) {
            $scope = $reuse ?? new Environment($env);
            $scope->slots[$varSlot] = $i;
            $flow = $this->execBlock($body, $scope);
            if ($flow !== null) {
                if ($flow->kind === Flow::BREAK) {
                    break;
                }

                return $flow;
            }
            if ($k >= $count) {
                break;
            }
            $i = $this->intAdd($i, $step);
        }

        return null;
    }

    /**
     * Unsigned 64-bit division of a non-negative span by a positive divisor.
     * $a is the two's-complement difference (limit-start), which may have
     * wrapped to a negative PHP int when the true magnitude exceeds 2^63; we
     * interpret it as unsigned.
     */
    private function udiv(int $a, int $divisor): int
    {
        if ($a >= 0) {
            return intdiv($a, $divisor);
        }
        // $a represents an unsigned value >= 2^63. Compute floor(u / divisor)
        // using the identity floor(u/d) = 2 * floor((u>>1)/d) + correction,
        // where (u>>1) is the logical right shift (always non-negative).
        $uHalf = ($a >> 1) & PHP_INT_MAX; // logical >> 1
        $q = intdiv($uHalf, $divisor) * 2;
        // Residual: u - q*divisor, computed unsigned. After the estimate the
        // residual is in [0, 2*divisor), so at most one extra divisor fits.
        $rem = $this->intSub($a, $this->intMul($q, $divisor));
        // Interpret $rem as unsigned and subtract divisor while it still fits.
        // At most two corrections are ever needed.
        for ($t = 0; $t < 2; $t++) {
            if (!$this->uGreaterEqual($rem, $divisor)) {
                break;
            }
            $q++;
            $rem = $this->intSub($rem, $divisor);
        }

        return $q;
    }

    /** Unsigned 64-bit comparison: $a >= $b treating both as unsigned. */
    private function uGreaterEqual(int $a, int $b): bool
    {
        if (($a < 0) === ($b < 0)) {
            return $a >= $b;
        }

        // The negative one (top bit set) is the larger unsigned value.
        return $a < 0;
    }

    private function forNumber(mixed $v, string $which, int $line): int|float
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        // Lua 5.4 does NOT coerce string bounds in a numeric for: a string is a
        // "bad 'for' <which>" error even when it looks numeric.
        throw $this->error(
            "bad 'for' " . $which . ' (number expected, got ' . LuaType::typeName($v) . ')',
            $line,
        );
    }

    private function execGenericFor(GenericForStat $stat, Environment $env): ?Flow
    {
        $exprs = $this->evalExprList($stat->exprs, $env);
        $iterator = $exprs[0] ?? null;
        $state = $exprs[1] ?? null;
        $control = $exprs[2] ?? null;

        // Reuse one scope when the body captures no closure (see execNumericFor).
        $reuse = $stat->bodyCaptures ? null : new Environment($env);
        $slots = $stat->slots;
        $body = $stat->body;

        while (true) {
            $results = $this->call($iterator, [$state, $control], $stat->line);
            $first = $results[0] ?? null;
            if ($first === null) {
                break;
            }
            $control = $first;
            $this->tick($stat->line);
            $scope = $reuse ?? new Environment($env);
            foreach ($slots as $i => $slot) {
                $scope->slots[$slot] = $results[$i] ?? null;
            }
            $flow = $this->execBlock($body, $scope);
            if ($flow !== null) {
                if ($flow->kind === Flow::BREAK) {
                    break;
                }

                return $flow;
            }
        }

        return null;
    }

    private function execFunctionDecl(FunctionDeclStat $stat, Environment $env): void
    {
        $name = $this->functionDeclName($stat->target);
        $fn = new LuaFunction($stat->func, $env, $name);

        $target = $stat->target;
        if ($target instanceof NameExpr) {
            $this->writeName($target, $fn, $env, $stat->line);
        } elseif ($target instanceof IndexExpr) {
            $obj = $this->evalSingle($target->target, $env);
            $key = $this->evalSingle($target->index, $env);
            $this->setIndex($obj, $key, $fn, $target->line);
        } else {
            throw $this->error('invalid function declaration target', $stat->line);
        }
    }

    private function functionDeclName(Expr $target): string
    {
        if ($target instanceof NameExpr) {
            return $target->name;
        }
        if ($target instanceof IndexExpr && $target->index instanceof StringLiteral) {
            return $target->index->value;
        }

        return '?';
    }

    // ---------------------------------------------------------------------
    // Expression evaluation
    // ---------------------------------------------------------------------

    /** Evaluate an expression to a single value (multi-results truncated to 1). */
    public function evalSingle(Expr $expr, Environment $env): mixed
    {
        // Only call/method-call/vararg expressions can produce multiple values;
        // route those through evalMulti and truncate. The kind compare replaces
        // three chained instanceof tests on the hot path.
        $kind = $expr->kind;
        if ($kind === Node::K_CALL || $kind === Node::K_METHOD_CALL || $kind === Node::K_VARARG) {
            $values = $this->evalMulti($expr, $env);

            return $values[0] ?? null;
        }

        return $this->evalSimple($expr, $env);
    }

    /**
     * Evaluate an expression that may produce multiple values (calls / ...).
     *
     * @return list<mixed>
     */
    private function evalMulti(Expr $expr, Environment $env): array
    {
        switch ($expr->kind) {
            case Node::K_CALL:
                /** @var CallExpr $expr */
                $callee = $this->evalSingle($expr->callee, $env);
                $args = $this->evalExprList($expr->args, $env);

                return $this->call($callee, $args, $expr->line, '', false, $expr->callee, $env);

            case Node::K_METHOD_CALL:
                /** @var MethodCallExpr $expr */
                $receiver = $this->evalSingle($expr->receiver, $env);
                $method = $this->index($receiver, $expr->method, $expr->line, '', $expr->receiver, $env);
                $args = $this->evalExprList($expr->args, $env);

                return $this->call($method, array_merge([$receiver], $args), $expr->line, " (method '{$expr->method}')", true);

            case Node::K_VARARG:
                return $this->varargs;

            case Node::K_PAREN:
                /** @var ParenExpr $expr */
                // Parentheses adjust to exactly one value.
                return [$this->evalSingle($expr->inner, $env)];

            default:
                return [$this->evalSimple($expr, $env)];
        }
    }

    private function evalSimple(Expr $expr, Environment $env): mixed
    {
        switch ($expr->kind) {
            case Node::K_NAME:
                /** @var NameExpr $expr */
                return $this->readName($expr, $env);

            case Node::K_NUMBER:
                /** @var NumberLiteral $expr */
                return $expr->value;

            case Node::K_BINARY:
                /** @var BinaryExpr $expr */
                return $this->evalBinary($expr, $env);

            case Node::K_STRING:
                /** @var StringLiteral $expr */
                return $expr->value;

            case Node::K_INDEX:
                /** @var IndexExpr $expr */
                $obj = $this->evalSingle($expr->target, $env);
                $key = $this->evalSingle($expr->index, $env);

                return $this->index($obj, $key, $expr->line, '', $expr->target, $env);

            case Node::K_NIL:
                return null;

            case Node::K_BOOLEAN:
                /** @var BooleanLiteral $expr */
                return $expr->value;

            case Node::K_VARARG:
                return $this->varargs[0] ?? null;

            case Node::K_CALL:
            case Node::K_METHOD_CALL:
                $values = $this->evalMulti($expr, $env);

                return $values[0] ?? null;

            case Node::K_PAREN:
                /** @var ParenExpr $expr */
                // Parentheses adjust the inner expression to a single value.
                return $this->evalSingle($expr->inner, $env);

            case Node::K_FUNCTION:
                /** @var FunctionExpr $expr */
                return new LuaFunction($expr, $env, '?');

            case Node::K_TABLE:
                /** @var TableExpr $expr */
                return $this->evalTable($expr, $env);

            case Node::K_UNARY:
                /** @var UnaryExpr $expr */
                return $this->evalUnary($expr, $env);

            default:
                throw new LogicException('unknown expression type: ' . $expr::class);
        }
    }

    private function evalTable(TableExpr $expr, Environment $env): LuaTable
    {
        $table = new LuaTable();
        $arrayIndex = 1;
        $fields = $expr->fields;
        $count = count($fields);

        // Lua 5.4 evaluates all constructor fields in source order (for side
        // effects), but the positional array items are emitted via SETLIST,
        // which runs after the keyed assignments. So a positional write at
        // index N overrides an explicit [N]=... regardless of textual order.
        // We collect both in source order, apply keyed first, positional last.
        /** @var list<array{key: mixed, value: mixed}> $keyed */
        $keyed = [];
        /** @var list<mixed> $positional */
        $positional = [];

        foreach ($fields as $i => $field) {
            if ($field->key !== null) {
                $key = $this->evalSingle($field->key, $env);
                $value = $this->evalSingle($field->value, $env);
                if ($key === null) {
                    throw $this->error('table index is nil', $expr->line);
                }
                $keyed[] = ['key' => $key, 'value' => $value];

                continue;
            }

            // Positional. Last positional field expands multiple values.
            $isLast = ($i === $count - 1);
            $valExpr = $field->value;
            if ($isLast && ($valExpr instanceof CallExpr || $valExpr instanceof MethodCallExpr || $valExpr instanceof Vararg)) {
                foreach ($this->evalMulti($valExpr, $env) as $v) {
                    $positional[] = $v;
                }
            } else {
                $positional[] = $this->evalSingle($valExpr, $env);
            }
        }

        foreach ($keyed as $entry) {
            $table->set($entry['key'], $entry['value']);
        }
        foreach ($positional as $v) {
            $table->set($arrayIndex++, $v);
        }

        return $table;
    }

    /**
     * Evaluate a list of expressions to a flattened value list. The final
     * expression expands if it is a call or vararg; all earlier ones truncate.
     *
     * @param Expr[] $exprs
     *
     * @return list<mixed>
     */
    private function evalExprList(array $exprs, Environment $env): array
    {
        $values = [];
        $count = count($exprs);
        foreach ($exprs as $i => $expr) {
            if ($i === $count - 1
                && ($expr instanceof CallExpr || $expr instanceof MethodCallExpr || $expr instanceof Vararg)
            ) {
                foreach ($this->evalMulti($expr, $env) as $v) {
                    $values[] = $v;
                }
            } else {
                $values[] = $this->evalSingle($expr, $env);
            }
        }

        return $values;
    }

    private function evalUnary(UnaryExpr $expr, Environment $env): mixed
    {
        $line = $expr->line;
        switch ($expr->op) {
            case 'not':
                return !LuaType::isTruthy($this->evalSingle($expr->operand, $env));

            case '-':
                $v = $this->evalSingle($expr->operand, $env);
                $n = $this->toArithNumber($v);
                if ($n !== null) {
                    return is_int($n) ? $this->intSub(0, $n) : -$n;
                }
                $mm = $this->getMetamethod($v, '__unm');
                if ($mm !== null) {
                    return $this->call($mm, [$v, $v], $line)[0] ?? null;
                }

                throw $this->arithError($v, $line);

            case '#':
                $v = $this->evalSingle($expr->operand, $env);
                if (is_string($v)) {
                    return strlen($v);
                }
                if ($v instanceof LuaTable) {
                    $mm = $this->getMetamethod($v, '__len');
                    if ($mm !== null) {
                        return $this->call($mm, [$v], $line)[0] ?? null;
                    }

                    return $v->length();
                }
                $mm = $this->getMetamethod($v, '__len');
                if ($mm !== null) {
                    return $this->call($mm, [$v], $line)[0] ?? null;
                }

                throw $this->error('attempt to get length of a ' . LuaType::typeName($v) . ' value', $line);

            case '~':
                $v = $this->evalSingle($expr->operand, $env);
                $i = $this->toInteger($v);
                if ($i !== null) {
                    return $this->wrapInt(~$i);
                }
                $mm = $this->getMetamethod($v, '__bnot');
                if ($mm !== null) {
                    return $this->call($mm, [$v, $v], $line)[0] ?? null;
                }

                throw $this->bitwiseError($v, $line);

            default:
                throw new LogicException('unknown unary op: ' . $expr->op);
        }
    }

    private function evalBinary(BinaryExpr $expr, Environment $env): mixed
    {
        $op = $expr->op;

        // Short-circuit logicals.
        if ($op === 'and') {
            $left = $this->evalSingle($expr->left, $env);

            return LuaType::isTruthy($left) ? $this->evalSingle($expr->right, $env) : $left;
        }
        if ($op === 'or') {
            $left = $this->evalSingle($expr->left, $env);

            return LuaType::isTruthy($left) ? $left : $this->evalSingle($expr->right, $env);
        }

        $left = $this->evalSingle($expr->left, $env);
        $right = $this->evalSingle($expr->right, $env);

        // Record operand expressions so arith/concat type errors can name the
        // offending variable/field, then clear them afterwards.
        $this->binLeftExpr = $expr->left;
        $this->binRightExpr = $expr->right;
        $this->binEnv = $env;
        try {
            return $this->applyBinary($op, $left, $right, $expr->line);
        } finally {
            $this->binLeftExpr = null;
            $this->binRightExpr = null;
            $this->binEnv = null;
        }
    }

    /** Public so stdlib helpers can reuse operator semantics. */
    public function applyBinary(string $op, mixed $left, mixed $right, int $line = 0): mixed
    {
        switch ($op) {
            case '+':
            case '-':
            case '*':
            case '/':
            case '//':
            case '%':
            case '^':
                return $this->arith($op, $left, $right, $line);

            case '&':
            case '|':
            case '~':
            case '<<':
            case '>>':
                return $this->bitwise($op, $left, $right, $line);

            case '..':
                return $this->concat($left, $right, $line);

            case '==':
                return $this->valuesEqual($left, $right, $line);

            case '~=':
                return !$this->valuesEqual($left, $right, $line);

            case '<':
                return $this->lessThan($left, $right, $line);

            case '>':
                return $this->lessThan($right, $left, $line);

            case '<=':
                return $this->lessEqual($left, $right, $line);

            case '>=':
                return $this->lessEqual($right, $left, $line);

            default:
                throw new LogicException('unknown binary op: ' . $op);
        }
    }

    // ---------------------------------------------------------------------
    // Arithmetic
    // ---------------------------------------------------------------------

    private function arith(string $op, mixed $left, mixed $right, int $line): mixed
    {
        $a = $this->toArithNumber($left);
        $b = $this->toArithNumber($right);

        if ($a !== null && $b !== null) {
            return $this->numericArith($op, $a, $b, $line);
        }

        $event = match ($op) {
            '+' => '__add',
            '-' => '__sub',
            '*' => '__mul',
            '/' => '__div',
            '//' => '__idiv',
            '%' => '__mod',
            '^' => '__pow',
            default => throw new LogicException('bad arith op'),
        };
        $mm = $this->getMetamethod($left, $event) ?? $this->getMetamethod($right, $event);
        if ($mm !== null) {
            return $this->call($mm, [$left, $right], $line)[0] ?? null;
        }

        // When a string operand is involved (a number-looking string that
        // failed to coerce, or any string mixed with another value), Lua emits
        // the "attempt to <op> a 'X' with a 'Y'" form naming both operand
        // types and no variable descriptor. Otherwise it names the offending
        // value's type with a variable descriptor.
        if (is_string($left) || is_string($right)) {
            $opname = match ($op) {
                '+' => 'add',
                '-' => 'sub',
                '*' => 'mul',
                '/' => 'div',
                '//' => 'idiv',
                '%' => 'mod',
                '^' => 'pow',
            };

            throw $this->error(
                "attempt to {$opname} a '" . LuaType::typeName($left) . "' with a '" . LuaType::typeName($right) . "'",
                $line,
            );
        }

        $bad = $a === null ? $left : $right;
        $desc = $this->binOperandDesc($a === null);

        throw $this->error('attempt to perform arithmetic on a ' . $this->objTypeName($bad) . ' value' . $desc, $line);
    }

    /**
     * Descriptor for the offending binary operand: $leftIsBad chooses the left
     * or right operand expression captured by evalBinary.
     */
    private function binOperandDesc(bool $leftIsBad): string
    {
        $expr = $leftIsBad ? $this->binLeftExpr : $this->binRightExpr;
        if ($expr === null || $this->binEnv === null) {
            return '';
        }

        return $this->describeExpr($expr, $this->binEnv);
    }

    private function numericArith(string $op, int|float $a, int|float $b, int $line): int|float
    {
        switch ($op) {
            case '+':
                if (is_int($a) && is_int($b)) {
                    return $this->intAdd($a, $b);
                }

                return (float) $a + (float) $b;

            case '-':
                if (is_int($a) && is_int($b)) {
                    return $this->intSub($a, $b);
                }

                return (float) $a - (float) $b;

            case '*':
                if (is_int($a) && is_int($b)) {
                    return $this->intMul($a, $b);
                }

                return (float) $a * (float) $b;

            case '/':
                return $this->floatDiv((float) $a, (float) $b);

            case '^':
                return (float) $a ** (float) $b;

            case '//':
                if (is_int($a) && is_int($b)) {
                    if ($b === 0) {
                        // This Homebrew Lua 5.4.8 build reports integer //0 as
                        // "attempt to divide by zero" (not the 'n//0' wording).
                        throw $this->error('attempt to divide by zero', $line);
                    }

                    return $this->wrapInt($this->intFloorDiv($a, $b));
                }

                return floor($this->floatDiv((float) $a, (float) $b));

            case '%':
                if (is_int($a) && is_int($b)) {
                    if ($b === 0) {
                        throw $this->error('attempt to perform \'n%0\'', $line);
                    }

                    return $this->wrapInt($this->intMod($a, $b));
                }

                return $this->floatMod((float) $a, (float) $b);

            default:
                throw new LogicException('bad numeric arith op');
        }
    }

    private function intFloorDiv(int $a, int $b): int
    {
        // PHP_INT_MIN / -1 overflows in two's complement: the true quotient
        // (2^63) is unrepresentable, so Lua wraps it back to PHP_INT_MIN.
        // intdiv()/% would raise ArithmeticError here, so special-case it.
        if ($b === -1) {
            return $this->intSub(0, $a);
        }
        $q = intdiv($a, $b);
        // Adjust toward negative infinity.
        if (($a % $b !== 0) && (($a < 0) !== ($b < 0))) {
            $q -= 1;
        }

        return $q;
    }

    private function intMod(int $a, int $b): int
    {
        // PHP_INT_MIN % -1 raises ArithmeticError in PHP; the result is 0.
        if ($b === -1) {
            return 0;
        }
        $r = $a % $b;
        if ($r !== 0 && (($r < 0) !== ($b < 0))) {
            $r += $b;
        }

        return $r;
    }

    private function floatMod(float $a, float $b): float
    {
        if (is_infinite($b)) {
            if (is_nan($a) || is_infinite($a)) {
                return NAN;
            }

            // a - floor(a/b)*b ; with infinite b this is a if signs work out.
            if (($a >= 0) === ($b > 0)) {
                return $a;
            }

            return $b;
        }
        if ($b === 0.0) {
            return NAN;
        }
        $r = fmod($a, $b);
        if ($r !== 0.0 && (($r < 0) !== ($b < 0))) {
            $r += $b;
        }

        return $r;
    }

    /**
     * IEEE float division that never raises: a zero divisor yields
     * inf/-inf/nan like C/Lua rather than PHP's DivisionByZeroError.
     */
    private function floatDiv(float $a, float $b): float
    {
        // PHP's fdiv() follows IEEE 754: x/0.0 yields inf/-inf/nan instead of
        // raising DivisionByZeroError, exactly matching C/Lua semantics.
        return fdiv($a, $b);
    }

    /**
     * Wrap an arithmetic result into the Lua 64-bit signed integer range.
     * PHP int arithmetic that overflows PHP_INT_MAX silently promotes the
     * result to float; this re-wraps it with two's-complement semantics so the
     * result is always an int in [PHP_INT_MIN, PHP_INT_MAX].
     */
    private function wrapInt(int|float $v): int
    {
        if (is_int($v)) {
            return $v;
        }

        // Reduce the (overflowed) float modulo 2^64, then map into the signed
        // 64-bit range. Used only as a fallback; exact integer ops below avoid
        // any float promotion in the first place.
        $twoPow64 = 18446744073709551616.0; // 2^64
        $m = fmod($v, $twoPow64);
        if ($m < 0) {
            $m += $twoPow64;
        }
        if ($m >= 9223372036854775808.0) { // 2^63
            return (int) ($m - $twoPow64);
        }

        return (int) $m;
    }

    /**
     * Exact two's-complement 64-bit integer addition (wraps on overflow).
     * Computed with 32-bit limbs so no intermediate float promotion occurs.
     */
    private function intAdd(int $a, int $b): int
    {
        $mask = 0xFFFFFFFF;
        $aLo = $a & $mask;
        $aHi = ($a >> 32) & $mask;
        $bLo = $b & $mask;
        $bHi = ($b >> 32) & $mask;

        $lo = $aLo + $bLo;
        $carry = $lo >> 32;
        $lo &= $mask;
        $hi = ($aHi + $bHi + $carry) & $mask;

        return $this->fromLimbs($hi, $lo);
    }

    private function intSub(int $a, int $b): int
    {
        // a - b == a + (~b + 1) in two's complement.
        return $this->intAdd($a, $this->intAdd(~$b, 1));
    }

    /**
     * Exact two's-complement 64-bit integer multiplication (wraps on overflow).
     * Uses 16-bit limbs so every partial product stays within PHP's int range
     * (no float promotion).
     */
    private function intMul(int $a, int $b): int
    {
        $m = 0xFFFF;
        // Four 16-bit limbs of each operand (limb 0 = least significant).
        $x = [$a & $m, ($a >> 16) & $m, ($a >> 32) & $m, ($a >> 48) & $m];
        $y = [$b & $m, ($b >> 16) & $m, ($b >> 32) & $m, ($b >> 48) & $m];

        // Accumulate result limbs (only need the low four for 64-bit result).
        $r = [0, 0, 0, 0];
        for ($i = 0; $i < 4; $i++) {
            $carry = 0;
            for ($j = 0; $i + $j < 4; $j++) {
                $sum = $r[$i + $j] + $x[$i] * $y[$j] + $carry;
                $r[$i + $j] = $sum & $m;
                $carry = $sum >> 16;
            }
        }

        $lo = ($r[1] << 16) | $r[0];
        $hi = ($r[3] << 16) | $r[2];

        return $this->fromLimbs($hi, $lo);
    }

    /** Reassemble a signed 64-bit int from two unsigned 32-bit limbs. */
    private function fromLimbs(int $hi, int $lo): int
    {
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    // ---------------------------------------------------------------------
    // Bitwise
    // ---------------------------------------------------------------------

    private function bitwise(string $op, mixed $left, mixed $right, int $line): mixed
    {
        $a = $this->toInteger($left);
        $b = $this->toInteger($right);

        if ($a !== null && $b !== null) {
            switch ($op) {
                case '&':
                    return $a & $b;
                case '|':
                    return $a | $b;
                case '~':
                    return $a ^ $b;
                case '<<':
                    return $this->shiftLeft($a, $b);
                case '>>':
                    return $this->shiftLeft($a, -$b);
            }
        }

        $event = match ($op) {
            '&' => '__band',
            '|' => '__bor',
            '~' => '__bxor',
            '<<' => '__shl',
            '>>' => '__shr',
            default => throw new LogicException('bad bit op'),
        };
        $mm = $this->getMetamethod($left, $event) ?? $this->getMetamethod($right, $event);
        if ($mm !== null) {
            return $this->call($mm, [$left, $right], $line)[0] ?? null;
        }

        // Determine which operand failed; a number with no integer rep gives a
        // different message than a non-number.
        $bad = $a === null ? $left : $right;
        if (is_int($bad) || is_float($bad) || (is_string($bad) && $this->strToNumber($bad) !== null)) {
            throw $this->error('number has no integer representation', $line);
        }

        throw $this->bitwiseError($bad, $line);
    }

    /** Logical left shift by $n (negative shifts right); Lua semantics. */
    private function shiftLeft(int $value, int $n): int
    {
        if ($n <= -64 || $n >= 64) {
            return 0;
        }
        if ($n >= 0) {
            return $value << $n;
        }

        // Logical right shift: treat $value as unsigned.
        $shift = -$n;

        return ($value >> $shift) & (PHP_INT_MAX >> ($shift - 1));
    }

    // ---------------------------------------------------------------------
    // Concatenation
    // ---------------------------------------------------------------------

    private function concat(mixed $left, mixed $right, int $line): mixed
    {
        $ls = $this->concatString($left);
        $rs = $this->concatString($right);
        if ($ls !== null && $rs !== null) {
            // Bound the joined length before allocating so a doubling loop
            // (s = s..s) raises a catchable error instead of OOM-ing the host.
            $this->checkAllocation(strlen($ls) + strlen($rs), 'string');

            return $ls . $rs;
        }

        $mm = $this->getMetamethod($left, '__concat') ?? $this->getMetamethod($right, '__concat');
        if ($mm !== null) {
            return $this->call($mm, [$left, $right], $line)[0] ?? null;
        }

        $bad = $ls === null ? $left : $right;
        $desc = $this->binOperandDesc($ls === null);

        throw $this->error('attempt to concatenate a ' . $this->objTypeName($bad) . ' value' . $desc, $line);
    }

    private function concatString(mixed $v): ?string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $this->numberToString($v);
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // Comparison
    // ---------------------------------------------------------------------

    private function valuesEqual(mixed $a, mixed $b, int $line): bool
    {
        // Exact cross-subtype number equality (avoids the precision loss of
        // coercing a 64-bit integer to a double). Mirrors luaV_equalobj.
        $aNum = is_int($a) || is_float($a);
        $bNum = is_int($b) || is_float($b);
        if ($aNum && $bNum) {
            return $this->numbersEqual($a, $b);
        }

        if (LuaType::rawEquals($a, $b)) {
            return true;
        }

        // __eq only fires when both are tables (or both userdata) and raw-unequal.
        if ($a instanceof LuaTable && $b instanceof LuaTable) {
            $mm = $this->getMetamethod($a, '__eq') ?? $this->getMetamethod($b, '__eq');
            if ($mm !== null) {
                return LuaType::isTruthy($this->call($mm, [$a, $b], $line)[0] ?? null);
            }
        }

        return false;
    }

    private function lessThan(mixed $a, mixed $b, int $line): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $this->numberLessThan($a, $b);
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) < 0;
        }

        $mm = $this->getMetamethod($a, '__lt') ?? $this->getMetamethod($b, '__lt');
        if ($mm !== null) {
            return LuaType::isTruthy($this->call($mm, [$a, $b], $line)[0] ?? null);
        }

        throw $this->compareError($a, $b, $line);
    }

    private function lessEqual(mixed $a, mixed $b, int $line): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $this->numberLessEqual($a, $b);
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <= 0;
        }

        $mm = $this->getMetamethod($a, '__le') ?? $this->getMetamethod($b, '__le');
        if ($mm !== null) {
            return LuaType::isTruthy($this->call($mm, [$a, $b], $line)[0] ?? null);
        }

        // LUA_COMPAT_LT_LE: fall back to "not (b < a)" via __lt when __le is
        // absent (the reference build enables this compatibility path).
        $mmlt = $this->getMetamethod($a, '__lt') ?? $this->getMetamethod($b, '__lt');
        if ($mmlt !== null) {
            return !LuaType::isTruthy($this->call($mmlt, [$b, $a], $line)[0] ?? null);
        }

        throw $this->compareError($a, $b, $line);
    }

    /**
     * Exact equality between two Lua numbers across the int/float subtypes.
     * When comparing an integer with a float, the comparison is done without
     * rounding the integer to a double (mirrors luaV_equalobj). A float equals
     * an integer only when it is integral and within the integer range.
     */
    private function numbersEqual(int|float $a, int|float $b): bool
    {
        if (is_int($a) && is_int($b)) {
            return $a === $b;
        }
        if (is_float($a) && is_float($b)) {
            return $a == $b; // NaN handled by IEEE semantics
        }
        // One int, one float.
        $i = is_int($a) ? $a : $b;
        $f = is_int($a) ? $b : $a;
        if (is_nan($f) || is_infinite($f)) {
            return false;
        }
        // The float must be integral and exactly representable as this int.
        if (floor($f) !== $f) {
            return false;
        }
        // Compare by converting the float to an integer only when in range.
        if ($f < -9223372036854775808.0 || $f >= 9223372036854775808.0) {
            return false;
        }

        return (int) $f === $i;
    }

    /** Exact a < b for two Lua numbers (no precision-losing coercion). */
    private function numberLessThan(int|float $a, int|float $b): bool
    {
        // Any comparison involving NaN is false.
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return false;
        }
        if (is_int($a) && is_int($b)) {
            return $a < $b;
        }
        if (is_float($a) && is_float($b)) {
            return $a < $b;
        }
        if (is_int($a)) {
            // int a < float b  (LTintfloat)
            return $this->intLtFloat($a, $b);
        }

        // float a < int b  (LTfloatint): a < b  <=>  not (b <= a)
        return !$this->intLeFloat($b, $a);
    }

    /** Exact a <= b for two Lua numbers. */
    private function numberLessEqual(int|float $a, int|float $b): bool
    {
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return false;
        }
        if (is_int($a) && is_int($b)) {
            return $a <= $b;
        }
        if (is_float($a) && is_float($b)) {
            return $a <= $b;
        }
        if (is_int($a)) {
            // int a <= float b  (LEintfloat)
            return $this->intLeFloat($a, $b);
        }

        // float a <= int b  (LEfloatint): a <= b  <=>  not (b < a)
        return !$this->intLtFloat($b, $a);
    }

    /** Integer i < float f, exact (Lua's LTintfloat). */
    private function intLtFloat(int $i, float $f): bool
    {
        if (is_nan($f)) {
            return false;
        }
        // If f is large enough that it exceeds maxinteger, i < f is true.
        if ($f >= 9223372036854775808.0) { // 2^63 > maxinteger
            return true;
        }
        if ($f < -9223372036854775808.0) { // < mininteger
            return false;
        }
        // f is now in [mininteger, maxinteger); compare i with floor(f) exactly,
        // accounting for any fractional part of f.
        $ff = floor($f);
        $fi = (int) $ff;
        if ($i < $fi) {
            return true;
        }
        if ($i > $fi) {
            return false;
        }

        // i == floor(f): i < f iff f has a fractional part.
        return $ff !== $f;
    }

    /** Integer i <= float f, exact (Lua's LEintfloat). */
    private function intLeFloat(int $i, float $f): bool
    {
        if (is_nan($f)) {
            return false;
        }
        if ($f >= 9223372036854775808.0) {
            return true;
        }
        if ($f < -9223372036854775808.0) {
            return false;
        }
        $fi = (int) floor($f);

        return $i <= $fi;
    }

    private function compareError(mixed $a, mixed $b, int $line): LuaError
    {
        $ta = LuaType::typeName($a);
        $tb = LuaType::typeName($b);
        if ($ta === $tb) {
            return $this->error('attempt to compare two ' . $ta . ' values', $line);
        }

        return $this->error('attempt to compare ' . $ta . ' with ' . $tb, $line);
    }

    // ---------------------------------------------------------------------
    // Indexing (with metamethods)
    // ---------------------------------------------------------------------

    /** Read obj[key], honoring the __index metamethod chain. */
    /**
     * Resolve a bare name (NameExpr) read. A declared local is read straight
     * from its scope; a free name is a GLOBAL read, which must go through
     * index() on the globals table so a metatable on _G (with __index) is
     * observed exactly as in reference Lua.
     */
    private function readName(NameExpr $expr, Environment $env): mixed
    {
        $hops = $expr->resolvedHops;
        if ($hops < 0) {
            // GLOBAL: must go through index() so a metatable on _G is observed.
            return $this->index($this->globals, $expr->name);
        }
        while ($hops-- > 0) {
            /** @var Environment $env */
            $env = $env->parent;
        }

        return $env->slots[$expr->resolvedSlot];
    }

    /**
     * Resolve a bare name (NameExpr) write. A declared local is assigned in its
     * scope; a free name is a GLOBAL write, which must go through setIndex() on
     * the globals table so a metatable on _G (with __newindex) is observed.
     */
    private function writeName(NameExpr $expr, mixed $value, Environment $env, int $line): void
    {
        $hops = $expr->resolvedHops;
        if ($hops < 0) {
            $this->setIndex($this->globals, $expr->name, $value, $line);

            return;
        }
        while ($hops-- > 0) {
            /** @var Environment $env */
            $env = $env->parent;
        }
        $env->slots[$expr->resolvedSlot] = $value;
    }

    public function index(
        mixed $obj,
        mixed $key,
        int $line = 0,
        string $desc = '',
        ?Expr $descExpr = null,
        ?Environment $descEnv = null,
    ): mixed {
        // Iterate the __index chain rather than recursing in PHP, and bound it
        // the way reference Lua does (MAXTAGLOOP) so a self-referential
        // non-callable __index ('local mt={} setmetatable(mt,mt) mt.__index=mt')
        // raises a catchable error instead of overflowing the PHP stack / OOM.
        $loop = 0;
        while (true) {
            if (++$loop > self::MAX_TAG_LOOP) {
                throw $this->error("'__index' chain too long; possible loop", $line);
            }

            if ($obj instanceof LuaTable) {
                $raw = $obj->get($key);
                if ($raw !== null) {
                    return $raw;
                }
                $mt = $obj->getMetatable();
                if ($mt === null) {
                    return null;
                }
                $index = $mt->get('__index');
                if ($index === null) {
                    return null;
                }
                if ($this->isCallable($index)) {
                    return $this->call($index, [$obj, $key], $line)[0] ?? null;
                }

                // Non-function __index: re-index the metamethod value itself
                // (lvm.c luaV_finishget). A table re-targets; other types error.
                $obj = $index;

                continue;
            }

            if (is_string($obj)) {
                // Strings delegate to the string library via the string
                // metatable stored in globals (registered by stdlib).
                $stringMt = $this->stringMetatable();
                if ($stringMt !== null) {
                    $index = $stringMt->get('__index');
                    if ($index instanceof LuaTable) {
                        $obj = $index;

                        continue;
                    }
                    if ($index !== null) {
                        return $this->call($index, [$obj, $key], $line)[0] ?? null;
                    }
                }

                return null;
            }

            $mm = $this->getMetamethod($obj, '__index');
            if ($mm !== null) {
                if ($this->isCallable($mm)) {
                    return $this->call($mm, [$obj, $key], $line)[0] ?? null;
                }

                $obj = $mm;

                continue;
            }

            if ($descExpr !== null && $descEnv !== null) {
                $desc = $this->describeExpr($descExpr, $descEnv);
            }

            throw $this->error('attempt to index a ' . LuaType::typeName($obj) . ' value' . $desc, $line);
        }
    }

    /** Write obj[key] = val, honoring the __newindex metamethod. */
    public function setIndex(
        mixed $obj,
        mixed $key,
        mixed $val,
        int $line = 0,
        string $desc = '',
        ?Expr $descExpr = null,
        ?Environment $descEnv = null,
    ): void {
        // Iterate the __newindex chain (bounded like reference Lua's MAXTAGLOOP)
        // instead of recursing, so a self-referential non-callable __newindex
        // raises a catchable error rather than overflowing the PHP stack / OOM.
        $loop = 0;
        while (true) {
            if (++$loop > self::MAX_TAG_LOOP) {
                throw $this->error("'__newindex' chain too long; possible loop", $line);
            }

            if ($obj instanceof LuaTable) {
                $raw = $obj->get($key);
                if ($raw !== null) {
                    $obj->set($key, $val);

                    return;
                }
                $mt = $obj->getMetatable();
                $newindex = $mt?->get('__newindex');
                if ($newindex === null) {
                    if ($key === null) {
                        throw $this->error('table index is nil', $line);
                    }
                    if (is_float($key) && is_nan($key)) {
                        throw $this->error('table index is NaN', $line);
                    }
                    $obj->set($key, $val);

                    return;
                }
                if ($this->isCallable($newindex)) {
                    $this->call($newindex, [$obj, $key, $val], $line);

                    return;
                }

                // Non-function __newindex: re-target the write at the
                // metamethod value (lvm.c luaV_finishset).
                $obj = $newindex;

                continue;
            }

            $mm = $this->getMetamethod($obj, '__newindex');
            if ($mm !== null) {
                if ($this->isCallable($mm)) {
                    $this->call($mm, [$obj, $key, $val], $line);

                    return;
                }

                $obj = $mm;

                continue;
            }

            if ($descExpr !== null && $descEnv !== null) {
                $desc = $this->describeExpr($descExpr, $descEnv);
            }

            throw $this->error('attempt to index a ' . LuaType::typeName($obj) . ' value' . $desc, $line);
        }
    }

    private function stringMetatable(): ?LuaTable
    {
        $stringLib = $this->globals->get('string');
        if (!$stringLib instanceof LuaTable) {
            return null;
        }
        // Convention: stdlib sets a metatable on strings via a registry table
        // named "string" whose own metatable carries __index = string. We look
        // for an explicit "__string_metatable" registry entry first.
        $registered = $this->globals->get('__string_metatable');
        if ($registered instanceof LuaTable) {
            return $registered;
        }

        // Fallback: build a metatable pointing __index at the string library.
        $mt = new LuaTable();
        $mt->set('__index', $stringLib);

        return $mt;
    }

    // ---------------------------------------------------------------------
    // Metatable helpers
    // ---------------------------------------------------------------------

    /** Return the metatable of a value (only tables carry one here), or null. */
    public function getMetatable(mixed $v): ?LuaTable
    {
        if ($v instanceof LuaTable) {
            return $v->getMetatable();
        }
        if (is_string($v)) {
            return $this->stringMetatable();
        }

        return null;
    }

    /** Source line of the call currently being dispatched into a builtin. */
    public function currentLine(): int
    {
        return $this->currentLine;
    }

    /** Look up a metamethod by event name on a value. */
    public function getMetamethod(mixed $v, string $event): mixed
    {
        $mt = $this->getMetatable($v);
        if ($mt === null) {
            return null;
        }

        return $mt->get($event);
    }

    // ---------------------------------------------------------------------
    // tostring / tonumber coercion (public for stdlib)
    // ---------------------------------------------------------------------

    /** Lua tostring: honors __tostring and __name; ints have no .0, floats Lua-style. */
    public function tostring(mixed $v): string
    {
        $mm = $this->getMetamethod($v, '__tostring');
        if ($mm !== null) {
            $r = $this->call($mm, [$v])[0] ?? null;
            // luaL_tolstring accepts anything lua_isstring accepts: strings AND
            // numbers (the number is coerced to its string form). Other types
            // (nil/boolean/table) are rejected.
            if (is_string($r)) {
                return $r;
            }
            if (is_int($r) || is_float($r)) {
                return $this->numberToString($r);
            }

            throw new LuaError("'__tostring' must return a string");
        }

        if ($v === null) {
            return 'nil';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v) || is_float($v)) {
            return $this->numberToString($v);
        }
        if (is_string($v)) {
            return $v;
        }
        if ($v instanceof LuaTable) {
            $mt = $v->getMetatable();
            $name = $mt?->get('__name');
            $tag = is_string($name) ? $name : 'table';

            return $tag . ': 0x' . dechex(spl_object_id($v));
        }
        if ($v instanceof LuaFunction) {
            return 'function: 0x' . dechex(spl_object_id($v));
        }
        if (is_callable($v)) {
            return is_object($v)
                ? 'function: 0x' . dechex(spl_object_id($v))
                : 'function: builtin';
        }

        return LuaType::typeName($v) . ': ?';
    }

    /** Lua number-to-string formatting (%.14g for floats, plain for ints). */
    public function numberToString(int|float $v): string
    {
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_nan($v)) {
            return 'nan';
        }
        if (is_infinite($v)) {
            return $v > 0 ? 'inf' : '-inf';
        }
        $s = self::cFormatG($v, 14);
        // Lua prints floats with integral value as "n.0".
        if (!str_contains($s, '.') && !str_contains($s, 'e') && !str_contains($s, 'E')
            && !str_contains($s, 'n') && !str_contains($s, 'i')
        ) {
            $s .= '.0';
        }

        return $s;
    }

    /**
     * Format a float like C's printf("%.<prec>g", v), normalising the two
     * differences from PHP's sprintf:
     *   1. PHP keeps a ".0" mantissa in exponential form ("1.0e+15"); C emits
     *      "1e+15" (trailing zeros stripped from the mantissa for %g).
     *   2. PHP pads the exponent to a 1-digit minimum ("e+5"); C pads to 2
     *      digits minimum ("e+05").
     */
    public static function cFormatG(float $v, int $prec): string
    {
        return self::padExponent(self::stripGMantissa(sprintf('%.' . $prec . 'g', $v)));
    }

    /**
     * For %g/%G output: strip a purely-zero ".0" fraction from the mantissa in
     * exponential form ("1.0e+15" -> "1e+15"). PHP keeps it; C/Lua %g does not.
     * Other (non-zero) fractions are left untouched as PHP already trims them.
     */
    public static function stripGMantissa(string $s): string
    {
        if (preg_match('/^([^eE]*)([eE])([+-]?\d+)$/', $s, $mm) !== 1) {
            return $s;
        }
        [, $mantissa, $e, $exp] = $mm;
        if (str_contains($mantissa, '.')) {
            $mantissa = rtrim(rtrim($mantissa, '0'), '.');
        }

        return $mantissa . $e . $exp;
    }

    /**
     * Zero-pad the exponent of a printf result (%e/%E/%g/%G) to at least two
     * digits, matching C/Lua ("e+5" -> "e+05"). The mantissa is left intact so
     * this is safe for %e (which must keep its trailing zeros).
     */
    public static function padExponent(string $s): string
    {
        if (preg_match('/^(.*)([eE])([+-]?)(\d+)$/', $s, $mm) !== 1) {
            return $s;
        }
        [, $mantissa, $e, $sign, $digits] = $mm;
        if ($sign === '') {
            $sign = '+';
        }
        if (strlen($digits) < 2) {
            $digits = str_pad($digits, 2, '0', STR_PAD_LEFT);
        }

        return $mantissa . $e . $sign . $digits;
    }

    /**
     * Coerce a value to a number for arithmetic (numbers pass through, numeric
     * strings convert), or null if not coercible.
     */
    public function toArithNumber(mixed $v): int|float|null
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_string($v)) {
            return $this->strToNumber($v);
        }

        return null;
    }

    /**
     * Coerce a value to an integer for bitwise ops: ints pass, floats with an
     * integral value convert, numeric strings convert when integral; else null.
     */
    public function toInteger(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            if (is_finite($v) && floor($v) === $v
                && $v >= (float) PHP_INT_MIN && $v <= (float) PHP_INT_MAX
            ) {
                return (int) $v;
            }

            return null;
        }
        if (is_string($v)) {
            $n = $this->strToNumber($v);
            if ($n === null) {
                return null;
            }

            return $this->toInteger($n);
        }

        return null;
    }

    /**
     * Parse a Lua numeric literal from a string (decimal int/float, hex int,
     * hex float, leading/trailing spaces allowed). Returns int|float or null.
     */
    public function strToNumber(string $s): int|float|null
    {
        $t = trim($s);
        if ($t === '') {
            return null;
        }

        $sign = 1;
        $body = $t;
        if ($body[0] === '+' || $body[0] === '-') {
            $sign = $body[0] === '-' ? -1 : 1;
            $body = substr($body, 1);
        }

        // Hexadecimal.
        if (preg_match('/^0[xX]/', $body)) {
            $hex = substr($body, 2);
            // Hex float with '.' or binary exponent 'p'.
            if (preg_match('/[.pP]/', $hex)) {
                $val = $this->parseHexFloat($hex);
                if ($val === null) {
                    return null;
                }

                return $sign < 0 ? -$val : $val;
            }
            if ($hex === '' || !preg_match('/^[0-9a-fA-F]+$/', $hex)) {
                return null;
            }
            // Hex integers wrap modulo 2^64 in Lua.
            $val = 0;
            foreach (str_split($hex) as $ch) {
                $val = ($val << 4) | hexdec($ch);
            }

            return $sign < 0 ? $this->wrapInt(-$val) : $val;
        }

        // Decimal integer. Keeps the integer subtype when it fits a PHP int
        // (round-trips), otherwise overflows to float per Lua.
        if (preg_match('/^[0-9]+$/', $body)) {
            $asInt = (int) $body;
            if ((float) $asInt === (float) $body) {
                return $sign < 0 ? -$asInt : $asInt;
            }

            return $sign < 0 ? -(float) $body : (float) $body;
        }

        // Decimal float.
        if (preg_match('/^(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/', $body)) {
            $f = (float) $body;

            return $sign < 0 ? -$f : $f;
        }

        return null;
    }

    private function parseHexFloat(string $hex): ?float
    {
        if (!preg_match('/^([0-9a-fA-F]*)(?:\.([0-9a-fA-F]*))?(?:[pP]([+-]?[0-9]+))?$/', $hex, $m)) {
            return null;
        }
        $intPart = $m[1];
        $fracPart = $m[2] ?? '';
        $exp = isset($m[3]) ? (int) $m[3] : 0;
        if ($intPart === '' && $fracPart === '') {
            return null;
        }

        $mantissa = 0.0;
        foreach (str_split($intPart === '' ? '0' : $intPart) as $ch) {
            $mantissa = $mantissa * 16 + hexdec($ch);
        }
        $scale = 1.0 / 16.0;
        foreach (str_split($fracPart) as $ch) {
            if ($ch === '') {
                continue;
            }
            $mantissa += hexdec($ch) * $scale;
            $scale /= 16.0;
        }

        return $mantissa * (2.0 ** $exp);
    }

    // ---------------------------------------------------------------------
    // Errors
    // ---------------------------------------------------------------------

    private function error(string $msg, int $line): LuaError
    {
        // Line 0 means "no source position" (e.g. an error raised from inside a
        // C library iterator), so emit the bare message like reference Lua.
        if ($line === 0) {
            return new LuaError($msg);
        }

        return LuaError::from($msg, $line, $this->chunkName);
    }

    private function arithError(mixed $v, int $line): LuaError
    {
        return $this->error('attempt to perform arithmetic on a ' . $this->objTypeName($v) . ' value', $line);
    }

    private function bitwiseError(mixed $v, int $line): LuaError
    {
        return $this->error('attempt to perform bitwise operation on a ' . $this->objTypeName($v) . ' value', $line);
    }

    /**
     * Build the Lua "(kind 'name')" descriptor for the expression that
     * produced an offending value in a runtime error (index/call/arith/concat),
     * or '' when the expression has no name (a literal, a call result, ...).
     * Mirrors lvm.c's varinfo()/getobjname.
     */
    private function describeExpr(?Expr $expr, Environment $env): string
    {
        if ($expr instanceof NameExpr) {
            return " ({$expr->resolvedKind} '{$expr->name}')";
        }
        if ($expr instanceof IndexExpr) {
            // t.field / t["field"] : a constant string key names a field.
            $key = $expr->index;
            if ($key instanceof StringLiteral) {
                return " (field '{$key->value}')";
            }

            return '';
        }
        if ($expr instanceof MethodCallExpr) {
            return " (method '{$expr->method}')";
        }

        return '';
    }

    /**
     * Type name used in runtime error messages. When the value's metatable
     * carries a string __name, that name replaces the basic type name (mirrors
     * luaT_objtypename), so e.g. a tagged table reports as "Widget" not "table".
     */
    public function objTypeName(mixed $v): string
    {
        $mt = $this->getMetatable($v);
        if ($mt !== null) {
            $name = $mt->get('__name');
            if (is_string($name)) {
                return $name;
            }
        }

        return LuaType::typeName($v);
    }
}
