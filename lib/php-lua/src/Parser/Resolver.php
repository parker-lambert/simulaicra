<?php

declare(strict_types=1);

namespace PhpLua\Parser;

use PhpLua\Ast\Block;
use PhpLua\Ast\BreakStat;
use PhpLua\Ast\DoStat;
use PhpLua\Ast\EmptyStat;
use PhpLua\Ast\FunctionDeclStat;
use PhpLua\Ast\FunctionExpr;
use PhpLua\Ast\GenericForStat;
use PhpLua\Ast\GotoStat;
use PhpLua\Ast\IfStat;
use PhpLua\Ast\LabelStat;
use PhpLua\Ast\LocalFunctionStat;
use PhpLua\Ast\LocalStat;
use PhpLua\Ast\NumericForStat;
use PhpLua\Ast\RepeatStat;
use PhpLua\Ast\Stat;
use PhpLua\Ast\WhileStat;
use PhpLua\Runtime\LuaError;

/**
 * Compile-time static-analysis pass for Lua 5.4 control flow.
 *
 * Reference Lua validates these at parse time (lparser.c); this interpreter
 * parses to an AST first, so the checks live here and run before execution:
 *
 *   - `break` must lexically be inside a loop.
 *   - Labels must be unique within a block.
 *   - Every `goto` must resolve to a visible label (same block or an enclosing
 *     one), and a forward `goto` must not jump into the scope of a local
 *     declared between the goto and the target label.
 */
final class Resolver
{
    /**
     * @param string $chunkName the short source id used as the prefix in
     *                          position-tagged errors (already formatted)
     */
    public function __construct(private readonly string $chunkName = 'input') {}

    public function resolve(Block $chunk): void
    {
        // A chunk body is a function body: not in a loop, no enclosing labels.
        $this->resolveBlock($chunk, false, []);

        // Lexical name resolution: assign every local a (hops, slot) coordinate
        // and annotate the AST so the interpreter avoids name hashing at run time.
        (new ScopeResolver())->resolve($chunk);
    }

    /**
     * @param array<string, bool> $outerLabels labels visible from enclosing
     *                                         blocks (name => true)
     */
    private function resolveBlock(Block $block, bool $inLoop, array $outerLabels): void
    {
        $stmts = $block->statements;
        $count = count($stmts);

        // First, collect this block's own labels and reject duplicates.
        /** @var array<string, bool> $localLabels */
        $localLabels = [];
        foreach ($stmts as $s) {
            if ($s instanceof LabelStat) {
                if (isset($localLabels[$s->name])) {
                    throw LuaError::from(
                        sprintf("label '%s' already defined", $s->name),
                        $s->line,
                        $this->chunkName,
                    );
                }
                $localLabels[$s->name] = true;
            }
        }

        // Labels visible inside this block: enclosing labels plus our own.
        $visible = $outerLabels + $localLabels;

        // Index of each label within this block, for the local-scope-jump rule.
        /** @var array<string, int> $labelIndex */
        $labelIndex = [];
        // Number of locals in scope at the point each label appears.
        /** @var array<string, int> $labelLocalCount */
        $labelLocalCount = [];

        // Pending forward gotos awaiting a label in this block:
        // name => list of [stmtIndex, localCountAtGoto, line].
        /** @var array<string, list<array{int, int, int}>> $pending */
        $pending = [];

        $localCount = 0;

        for ($i = 0; $i < $count; $i++) {
            $stat = $stmts[$i];

            if ($stat instanceof LabelStat) {
                // A label at the very end of a block (only void statements
                // after it) introduces no locals into its own scope, so the
                // local-jump restriction is relaxed there. Lua treats trailing
                // labels as being outside the scope of the block's locals.
                $atEnd = $this->onlyVoidAfter($stmts, $i + 1);
                $labelIndex[$stat->name] = $i;
                $labelLocalCount[$stat->name] = $atEnd ? -1 : $localCount;

                // Resolve any pending forward gotos to this label.
                if (isset($pending[$stat->name])) {
                    foreach ($pending[$stat->name] as [$gIdx, $gLocals, $gLine]) {
                        if (!$atEnd && $gLocals < $localCount) {
                            // A local was declared between the goto and the
                            // label and is still in scope at the label.
                            $name = $this->firstLocalAfter($stmts, $gIdx, $i);
                            throw LuaError::from(
                                sprintf("jumps into the scope of local '%s'", $name),
                                $gLine,
                                $this->chunkName,
                            );
                        }
                    }
                    unset($pending[$stat->name]);
                }

                continue;
            }

            if ($stat instanceof LocalStat) {
                $localCount += count($stat->names);

                continue;
            }
            if ($stat instanceof LocalFunctionStat) {
                $localCount++;
                $this->resolveFunction($stat->func);

                continue;
            }

            if ($stat instanceof GotoStat) {
                if (isset($labelIndex[$stat->label])) {
                    // Backward goto: target already seen in this block. Always
                    // legal (jumping backward never enters a new local scope).
                    continue;
                }
                if (isset($visible[$stat->label]) && !isset($localLabels[$stat->label])) {
                    // Resolves to an enclosing block's label.
                    continue;
                }
                // Forward goto into this block (or unknown so far): defer.
                $pending[$stat->label][] = [$i, $localCount, $stat->line];

                continue;
            }

            if ($stat instanceof BreakStat) {
                if (!$inLoop) {
                    throw LuaError::from('break outside a loop', $stat->line, $this->chunkName);
                }

                continue;
            }

            // Recurse into nested blocks / functions.
            $this->resolveStat($stat, $inLoop, $visible);
        }

        // Any goto still pending resolves to no visible label.
        foreach ($pending as $label => $entries) {
            // Could still be visible in an enclosing block.
            if (isset($outerLabels[$label])) {
                continue;
            }
            $line = $entries[0][2];
            throw LuaError::from(
                sprintf("no visible label '%s' for goto", $label),
                $line,
                $this->chunkName,
            );
        }
    }

    /**
     * @param array<string, bool> $visible
     */
    private function resolveStat(Stat $stat, bool $inLoop, array $visible): void
    {
        switch (true) {
            case $stat instanceof DoStat:
                $this->resolveBlock($stat->body, $inLoop, $visible);

                return;

            case $stat instanceof WhileStat:
                $this->resolveBlock($stat->body, true, $visible);

                return;

            case $stat instanceof RepeatStat:
                $this->resolveBlock($stat->body, true, $visible);

                return;

            case $stat instanceof NumericForStat:
                $this->resolveBlock($stat->body, true, $visible);

                return;

            case $stat instanceof GenericForStat:
                $this->resolveBlock($stat->body, true, $visible);

                return;

            case $stat instanceof IfStat:
                foreach ($stat->clauses as $clause) {
                    $this->resolveBlock($clause->body, $inLoop, $visible);
                }
                if ($stat->elseBody !== null) {
                    $this->resolveBlock($stat->elseBody, $inLoop, $visible);
                }

                return;

            case $stat instanceof FunctionDeclStat:
                $this->resolveFunction($stat->func);

                return;

            default:
                // Other statements (assignments, expression statements, etc.)
                // cannot contain goto/label/break at the statement level; any
                // nested function bodies are reached via expressions, which we
                // do not walk here because function bodies are independent
                // scopes handled by resolveFunction when bound to a name.
                return;
        }
    }

    private function resolveFunction(FunctionExpr $func): void
    {
        // A function body is a fresh scope: not in a loop, no inherited labels.
        $this->resolveBlock($func->body, false, []);
    }

    /**
     * Whether every statement at or after $from is "void" (a label or empty
     * statement). Such trailing statements declare no locals.
     *
     * @param Stat[] $stmts
     */
    private function onlyVoidAfter(array $stmts, int $from): bool
    {
        $count = count($stmts);
        for ($j = $from; $j < $count; $j++) {
            if (!($stmts[$j] instanceof LabelStat) && !($stmts[$j] instanceof EmptyStat)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Name of the first local declared in (gotoIndex, labelIndex), for the
     * "jumps into the scope of local" diagnostic.
     *
     * @param Stat[] $stmts
     */
    private function firstLocalAfter(array $stmts, int $gotoIndex, int $labelIndex): string
    {
        for ($j = $gotoIndex + 1; $j < $labelIndex; $j++) {
            $s = $stmts[$j];
            if ($s instanceof LocalStat && $s->names !== []) {
                return $s->names[0];
            }
            if ($s instanceof LocalFunctionStat) {
                return $s->name;
            }
        }

        return '?';
    }
}
