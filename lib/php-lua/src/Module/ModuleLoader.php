<?php

declare(strict_types=1);

namespace PhpLua\Module;

/**
 * Resolves a Lua module name (as passed to `require`) to its source code.
 *
 * This is the single abstraction the module system depends on: `require` never
 * touches the real filesystem itself — it asks a ModuleLoader for the source of
 * a name and runs whatever it gets back. A sandboxed interpreter can therefore
 * serve modules entirely from memory (see {@see ArrayModuleLoader}) with no disk
 * access at all; a host that wants real files opts in explicitly with
 * {@see FilesystemModuleLoader}.
 */
interface ModuleLoader
{
    /**
     * Return the Lua source for the given module name, or null if this loader
     * does not provide it (so `require` reports "module 'name' not found").
     *
     * The name is exactly the string passed to `require` (e.g. "foo.bar"); a
     * loader decides for itself how to map dotted names to its namespace.
     */
    public function resolve(string $name): ?string;
}
