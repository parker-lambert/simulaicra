<?php
/**
 * A hand-written PSR-4 autoloader for the vendored shyim/php-lua library
 * (src/ copied verbatim from https://github.com/shyim/php-lua, MIT licensed
 * — see LICENSE in this same directory). No Composer anywhere else in this
 * codebase, and the library itself has zero runtime dependencies beyond
 * PHP 8.3+, so a single small autoloader is simpler and more transparent
 * than adding a build step just for this one library.
 *
 * Vendored rather than referenced, since the live server has no package
 * manager step in its deploy path — deploy.php copies files, it does not
 * run `composer install`.
 */
spl_autoload_register(function ($class) {
    $prefix = 'PhpLua\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) require $file;
});
