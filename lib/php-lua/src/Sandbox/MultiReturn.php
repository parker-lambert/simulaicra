<?php

declare(strict_types=1);

namespace PhpLua\Sandbox;

/**
 * Marker wrapper letting a registered PHP function return MULTIPLE Lua values.
 *
 * By default a PHP function registered via {@see \PhpLua\Lua::register()}
 * yields a single Lua return value (its result, marshalled). To return several
 * values, return `new MultiReturn([$a, $b, ...])` (or use the
 * {@see \PhpLua\Sandbox\Marshal::multi()} helper); each element is marshalled
 * independently and becomes one Lua return value, in order.
 */
final class MultiReturn
{
    /** @param list<mixed> $values the PHP values to expand into Lua returns */
    public function __construct(public readonly array $values) {}
}
