<?php

declare(strict_types=1);

namespace PhpLua\Module;

/**
 * Tries several module loaders in order, returning the source from the first
 * one that provides the requested module. Lets a host stack, say, an in-memory
 * loader of built-in modules ahead of a project-specific one.
 */
final class ChainModuleLoader implements ModuleLoader
{
    /** @var list<ModuleLoader> */
    private array $loaders;

    public function __construct(ModuleLoader ...$loaders)
    {
        $this->loaders = array_values($loaders);
    }

    /** Append a loader to the end of the chain. Returns $this for chaining. */
    public function add(ModuleLoader $loader): self
    {
        $this->loaders[] = $loader;

        return $this;
    }

    public function resolve(string $name): ?string
    {
        foreach ($this->loaders as $loader) {
            $source = $loader->resolve($name);
            if ($source !== null) {
                return $source;
            }
        }

        return null;
    }
}
