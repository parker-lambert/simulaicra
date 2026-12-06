<?php

declare(strict_types=1);

namespace PhpLua;

use PhpLua\Interpreter\Interpreter;
use PhpLua\Lexer\Lexer;
use PhpLua\Module\ModuleLoader;
use PhpLua\Parser\Parser;
use PhpLua\Runtime\LuaError;
use PhpLua\Runtime\LuaTable;
use PhpLua\Sandbox\Limits;
use PhpLua\Sandbox\Marshal;
use PhpLua\Sandbox\Profile;
use PhpLua\Stdlib\PackageLib;

/**
 * Thin facade over the lexer, parser, interpreter and standard library.
 *
 * Construct once, then call eval()/doFile() to run Lua source. The set of
 * standard libraries that is exposed is decided by the {@see Profile} passed
 * to the constructor.
 *
 * SAFE BY DEFAULT: a plain `new Lua()` uses {@see Profile::Sandboxed}, which
 * does NOT expose `os` or `io` (no filesystem, no `os.exit`, no environment),
 * so it is appropriate for running untrusted, user-supplied Lua. For the
 * host's own scripts that legitimately need the full standard library, use
 * {@see Lua::trusted()} or pass {@see Profile::Trusted} explicitly.
 */
final class Lua
{
    private readonly Interpreter $interp;

    /**
     * @param Profile $profile Which standard libraries to expose. Defaults to
     *                         the safe, sandboxed set (no os/io).
     * @param ?Limits $limits Resource limits (instruction budget, call depth,
     *                        wall-clock timeout, output and allocation caps).
     *                        Defaults to the safe untrusted limits; pass
     *                        {@see Limits::unlimited()} for trusted code, or a
     *                        custom {@see Limits} to tune the budget.
     */
    public function __construct(Profile $profile = Profile::Sandboxed, ?Limits $limits = null)
    {
        $this->interp = new Interpreter($limits);
        $profile->apply($this->interp);
    }

    /**
     * Build a fully-loaded, unrestricted instance with the complete standard
     * library (including os and io) AND all resource limits disabled, for
     * running the HOST's own trusted scripts.
     *
     * Do NOT use this to run untrusted input — it exposes the filesystem,
     * process control and the environment, and applies no resource budget.
     * Use `new Lua()` for that.
     */
    public static function trusted(): self
    {
        return new self(Profile::Trusted, Limits::unlimited());
    }

    /** The resource limits in force for this instance. */
    public function getLimits(): Limits
    {
        return $this->interp->getLimits();
    }

    /**
     * Install a module loader, enabling `require` and the `package` table.
     *
     * The module system is OFF by default — with no loader, `require` is not
     * registered at all, which is the safe default for a sandbox. Calling this
     * with a {@see ModuleLoader} (e.g. an {@see \PhpLua\Module\ArrayModuleLoader}
     * virtual filesystem) wires `require` in. Modules are resolved ONLY through
     * the loader — `require` never touches the real filesystem unless the loader
     * you provide does. Passing null removes the loader and unregisters both
     * `require` and `package`, clearing any cached/preloaded modules from the
     * Lua side. Re-enabling a loader creates a fresh package table.
     *
     * Returns $this for chaining.
     */
    public function setModuleLoader(?ModuleLoader $loader): self
    {
        if ($loader === null) {
            $this->interp->setModuleLoader(null);
            $this->interp->getGlobals()->set('require', null);
            $this->interp->getGlobals()->set('package', null);

            return $this;
        }

        $first = $this->interp->getModuleLoader() === null
            && !$this->interp->getGlobals()->get('require');
        $this->interp->setModuleLoader($loader);
        if ($first) {
            PackageLib::register($this->interp);
        }

        return $this;
    }

    /**
     * Lex, parse and run a chunk of Lua source.
     *
     * @return list<mixed> the chunk's return values
     */
    public function eval(string $code, string $chunkName = 'input'): array
    {
        // Establish the short source id used as the prefix in position-tagged
        // error messages, mirroring Lua's luaO_chunkid. Stored per-instance so
        // independent Lua sandboxes never clobber each other's chunk name.
        $this->interp->setChunkName(LuaError::formatChunkName($chunkName));

        $limits = $this->interp->getLimits();
        if ($limits->maxSourceBytes !== 0 && strlen($code) > $limits->maxSourceBytes) {
            throw new LuaError('source too large');
        }

        $tokens = (new Lexer($code, $chunkName))->tokenize();
        if ($limits->maxTokens !== 0 && count($tokens) > $limits->maxTokens) {
            throw new LuaError('too many tokens');
        }
        $chunk = (new Parser($tokens, $chunkName, $limits))->parse();

        return $this->interp->run($chunk);
    }

    /**
     * Run a Lua source file from disk.
     *
     * @return list<mixed> the chunk's return values
     */
    public function doFile(string $path): array
    {
        $code = @file_get_contents($path);
        if ($code === false) {
            throw new LuaError(sprintf('cannot open %s', $path));
        }

        // Skip an optional shebang line, as the standalone Lua interpreter does.
        if (str_starts_with($code, '#')) {
            $nl = strpos($code, "\n");
            $code = $nl === false ? '' : "\n" . substr($code, $nl + 1);
        }

        return $this->eval($code, '@' . $path);
    }

    /** The globals table, for direct PHP-side inspection or registration. */
    public function getGlobals(): LuaTable
    {
        return $this->interp->getGlobals();
    }

    /** The underlying interpreter, for advanced embedding scenarios. */
    public function getInterpreter(): Interpreter
    {
        return $this->interp;
    }

    // -----------------------------------------------------------------------
    // Embedding API: expose PHP to Lua and call Lua from PHP.
    //
    // SECURITY: a function registered here runs with the HOST's authority — it
    // is ordinary PHP, not sandboxed Lua. Exposing a function that touches the
    // filesystem, network, etc. re-introduces that capability to Lua scripts.
    // The host is responsible for what it chooses to expose. Marshalling only
    // converts values; it never bypasses the interpreter's execution limits for
    // the Lua-side work a callback may trigger.
    // -----------------------------------------------------------------------

    /**
     * Expose a PHP callable as a Lua global.
     *
     * The Lua function receives its arguments marshalled to natural PHP values
     * (passed variadically) and its return value is marshalled back to Lua: a
     * plain return becomes a single Lua value; returning a
     * {@see \PhpLua\Sandbox\MultiReturn} (e.g. via {@see Marshal::multi()})
     * yields multiple Lua return values; returning null yields no values.
     */
    public function register(string $name, callable $fn): void
    {
        $this->interp->getGlobals()->set($name, Marshal::toLua($fn, $this->interp));
    }

    /**
     * Register a namespace table of functions and/or values as a Lua global
     * (e.g. `registerTable('http', ['get' => fn($url) => ...])`).
     *
     * Each member value is marshalled with {@see Marshal::toLua()}: callables
     * become Lua functions, arrays become nested tables, scalars pass through.
     *
     * @param array<string, mixed> $members
     */
    public function registerTable(string $name, array $members): void
    {
        $table = new LuaTable();
        foreach ($members as $key => $value) {
            $table->set($key, Marshal::toLua($value, $this->interp));
        }
        $this->interp->getGlobals()->set($name, $table);
    }

    /**
     * Set a Lua global from a PHP value (marshalled PHP -> Lua).
     */
    public function setGlobal(string $name, mixed $value): void
    {
        $this->interp->getGlobals()->set($name, Marshal::toLua($value, $this->interp));
    }

    /**
     * Read a Lua global as a PHP value (marshalled Lua -> PHP).
     */
    public function getGlobal(string $name): mixed
    {
        return Marshal::toPhp($this->interp->getGlobals()->get($name), $this->interp);
    }

    /**
     * Invoke a Lua-defined global function from PHP, returning its FIRST return
     * value marshalled to PHP. Arguments are marshalled PHP -> Lua.
     *
     * @throws LuaError if the global is not callable, or the call errors
     */
    public function call(string $name, mixed ...$args): mixed
    {
        $results = $this->callMulti($name, ...$args);

        return $results[0] ?? null;
    }

    /**
     * Like {@see call()} but returns ALL of the Lua function's return values as
     * a PHP list, each marshalled Lua -> PHP.
     *
     * @return list<mixed>
     *
     * @throws LuaError if the global is not callable, or the call errors
     */
    public function callMulti(string $name, mixed ...$args): array
    {
        $callable = $this->interp->getGlobals()->get($name);
        if (!$this->interp->isCallable($callable)) {
            throw new LuaError("attempt to call a non-function global '" . $name . "'");
        }

        $luaArgs = [];
        foreach ($args as $arg) {
            $luaArgs[] = Marshal::toLua($arg, $this->interp);
        }

        $results = $this->interp->call($callable, $luaArgs);

        return array_map(
            fn(mixed $v): mixed => Marshal::toPhp($v, $this->interp),
            $results,
        );
    }
}
