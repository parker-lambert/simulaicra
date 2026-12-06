<?php

declare(strict_types=1);

namespace PhpLua\Module;

/**
 * An in-memory module loader: a virtual filesystem mapping module names to Lua
 * source strings. This is the safe default for sandboxed interpreters — modules
 * are served entirely from memory, with no disk access.
 */
final class ArrayModuleLoader implements ModuleLoader
{
    /** @var array<string, string> module name => Lua source */
    private array $modules;

    /**
     * @param array<string, string> $modules module name => Lua source
     */
    public function __construct(array $modules = [])
    {
        $this->modules = $modules;
    }

    /** Add or replace a module's source. Returns $this for chaining. */
    public function add(string $name, string $source): self
    {
        $this->modules[$name] = $source;

        return $this;
    }

    public function resolve(string $name): ?string
    {
        return $this->modules[$name] ?? null;
    }
}
