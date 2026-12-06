<?php

declare(strict_types=1);

namespace PhpLua\Module;

/**
 * Loads modules from real files under a base directory, mapping a dotted module
 * name to a path the Lua way (`foo.bar` => `<base>/foo/bar.lua`).
 *
 * SECURITY: this loader reads the host filesystem and is therefore NEVER wired
 * into the sandboxed profile automatically — a host must opt in by passing it to
 * {@see \PhpLua\Lua::setModuleLoader()}. It confines reads to $baseDir: a name
 * that would resolve outside the base directory (via `..`, an absolute path, or
 * a symlink) returns null rather than escaping the root.
 */
final class FilesystemModuleLoader implements ModuleLoader
{
    private readonly string $baseDir;

    public function __construct(string $baseDir, private readonly string $extension = 'lua')
    {
        $real = realpath($baseDir);
        // Normalise to a real, slash-terminated root for containment checks.
        $this->baseDir = ($real !== false ? $real : rtrim($baseDir, '/')) . '/';
    }

    public function resolve(string $name): ?string
    {
        // Reject names that could not be a relative module path. Dotted segments
        // map to directories; a literal slash, leading dot, or empty segment is
        // not a valid Lua module name and must not be interpreted as a path.
        if ($name === '' || str_contains($name, '/') || str_contains($name, "\0")) {
            return null;
        }

        $relative = str_replace('.', '/', $name) . '.' . $this->extension;
        $candidate = $this->baseDir . $relative;

        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            return null;
        }

        // Containment: the resolved real path must live under the base dir, so a
        // crafted name (or a symlink) cannot read files outside the root.
        if (!str_starts_with($real, $this->baseDir)) {
            return null;
        }

        $source = @file_get_contents($real);

        return $source === false ? null : $source;
    }
}
