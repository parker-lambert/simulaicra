<?php

declare(strict_types=1);

namespace PhpLua\Parser;

use PhpLua\Ast\AssignStat;
use PhpLua\Ast\BinaryExpr;
use PhpLua\Ast\Block;
use PhpLua\Ast\CallExpr;
use PhpLua\Ast\DoStat;
use PhpLua\Ast\Expr;
use PhpLua\Ast\ExpressionStat;
use PhpLua\Ast\FunctionDeclStat;
use PhpLua\Ast\FunctionExpr;
use PhpLua\Ast\GenericForStat;
use PhpLua\Ast\IfStat;
use PhpLua\Ast\IndexExpr;
use PhpLua\Ast\LocalFunctionStat;
use PhpLua\Ast\LocalStat;
use PhpLua\Ast\MethodCallExpr;
use PhpLua\Ast\NameExpr;
use PhpLua\Ast\NumericForStat;
use PhpLua\Ast\ParenExpr;
use PhpLua\Ast\RepeatStat;
use PhpLua\Ast\ReturnStat;
use PhpLua\Ast\Stat;
use PhpLua\Ast\TableExpr;
use PhpLua\Ast\UnaryExpr;
use PhpLua\Ast\WhileStat;

/**
 * Compile-time lexical name-resolution pass.
 *
 * Assigns every LOCAL variable a (hops, slot) coordinate and annotates each
 * NameExpr / local-declaring node with it, so the interpreter never hashes a
 * variable name at run time: a read/write is a fixed number of scope-pointer
 * hops plus one integer array index. Free names are left as GLOBAL
 * (resolvedHops = -1) and resolve through _G as before.
 *
 * The scope structure walked here MUST mirror the interpreter's runtime scope
 * creation exactly, so the statically computed `hops` match the runtime
 * parent-chain depth:
 *
 *   - A function activation introduces ONE scope (its parameters live there);
 *     the body executes directly in that scope.
 *   - `do`, an if/elseif/else arm, a while/repeat body, and a for body each
 *     introduce ONE fresh child scope around their block.
 *   - Each `local` / `local function` statement opens ONE fresh child scope
 *     that holds the newly-declared name(s); subsequent statements of the same
 *     block resolve against that child scope. (This is what makes
 *     `local x = x` bind the RHS to the OUTER x, and what gives each loop
 *     iteration a fresh captured variable.)
 */
final class ScopeResolver
{
    /**
     * Scope stack. Index 0 is the outermost; the last element is the current
     * scope. Each entry: ['names' => array<string,int>, 'next' => int].
     *
     * @var list<array{names: array<string, int>, next: int}>
     */
    private array $scopes = [];

    public function resolve(Block $chunk): void
    {
        // The chunk is a function body: one activation scope, then its block.
        $this->pushScope();
        $this->resolveBlock($chunk);
        $this->popScope();
    }

    private function pushScope(): void
    {
        $this->scopes[] = ['names' => [], 'next' => 0];
    }

    private function popScope(): void
    {
        array_pop($this->scopes);
    }

    /** Declare a local in the current (top) scope and return its slot. */
    private function declare(string $name): int
    {
        $top = count($this->scopes) - 1;
        $slot = $this->scopes[$top]['next']++;
        // A re-declaration in the SAME scope (e.g. duplicate param) overwrites
        // the name->slot map; the new binding shadows for later references.
        $this->scopes[$top]['names'][$name] = $slot;

        return $slot;
    }

    /**
     * Resolve a name to its binding, annotating the NameExpr. Walks the scope
     * stack from innermost outward; the number of scopes crossed is the hop
     * count. A name found in no scope is GLOBAL.
     */
    private function resolveName(NameExpr $expr): void
    {
        $top = count($this->scopes) - 1;
        for ($i = $top; $i >= 0; $i--) {
            $names = $this->scopes[$i]['names'];
            if (isset($names[$expr->name])) {
                $expr->resolvedHops = $top - $i;
                $expr->resolvedSlot = $names[$expr->name];
                $expr->resolvedKind = $expr->resolvedHops === 0 ? 'local' : 'upvalue';

                return;
            }
        }
        $expr->resolvedHops = -1;
        $expr->resolvedKind = 'global';
    }

    private function resolveBlock(Block $block): void
    {
        // Track how many local-introduced scopes we open inside THIS block so
        // we can pop them all when the block ends (matching the interpreter,
        // which discards the whole child chain when execBlock returns).
        $opened = 0;
        foreach ($block->statements as $stat) {
            $opened += $this->resolveStat($stat);
        }
        for ($i = 0; $i < $opened; $i++) {
            $this->popScope();
        }
    }

    /**
     * Resolve one statement. Returns the number of fresh scopes it left open
     * (only `local` / `local function` do, since their new locals are visible
     * to the rest of the enclosing block).
     */
    private function resolveStat(Stat $stat): int
    {
        if ($stat instanceof LocalStat) {
            // RHS is evaluated in the CURRENT scope (locals not yet visible).
            foreach ($stat->values as $v) {
                $this->resolveExpr($v);
            }
            // Then a fresh scope holds the new locals for the rest of block.
            $this->pushScope();
            $slots = [];
            foreach ($stat->names as $name) {
                $slots[] = $this->declare($name);
            }
            $stat->slots = $slots;

            return 1;
        }

        if ($stat instanceof LocalFunctionStat) {
            // The name is pre-declared (in a fresh scope) BEFORE the body, so
            // the body can recurse on it.
            $this->pushScope();
            $stat->slot = $this->declare($stat->name);
            $this->resolveFunction($stat->func);

            return 1;
        }

        if ($stat instanceof AssignStat) {
            foreach ($stat->values as $v) {
                $this->resolveExpr($v);
            }
            foreach ($stat->targets as $t) {
                $this->resolveExpr($t);
            }

            return 0;
        }

        if ($stat instanceof ExpressionStat) {
            $this->resolveExpr($stat->expr);

            return 0;
        }

        if ($stat instanceof DoStat) {
            $this->pushScope();
            $this->resolveBlock($stat->body);
            $this->popScope();

            return 0;
        }

        if ($stat instanceof IfStat) {
            foreach ($stat->clauses as $clause) {
                $this->resolveExpr($clause->condition);
                $this->pushScope();
                $this->resolveBlock($clause->body);
                $this->popScope();
            }
            if ($stat->elseBody !== null) {
                $this->pushScope();
                $this->resolveBlock($stat->elseBody);
                $this->popScope();
            }

            return 0;
        }

        if ($stat instanceof WhileStat) {
            $this->resolveExpr($stat->condition);
            $this->pushScope();
            $this->resolveBlock($stat->body);
            $this->popScope();

            return 0;
        }

        if ($stat instanceof RepeatStat) {
            // The until-condition sees the body's locals, so it resolves in the
            // SAME scope chain the body built. The interpreter runs body and
            // condition in one scope whose child chain the body's locals
            // extend; mirror that by resolving the condition before popping.
            $this->pushScope();
            $opened = 0;
            foreach ($stat->body->statements as $bs) {
                $opened += $this->resolveStat($bs);
            }
            $this->resolveExpr($stat->condition);
            for ($i = 0; $i < $opened; $i++) {
                $this->popScope();
            }
            $this->popScope();

            return 0;
        }

        if ($stat instanceof NumericForStat) {
            $this->resolveExpr($stat->start);
            $this->resolveExpr($stat->limit);
            if ($stat->step !== null) {
                $this->resolveExpr($stat->step);
            }
            $stat->bodyCaptures = $this->blockHasFunction($stat->body);
            $this->pushScope();
            $stat->varSlot = $this->declare($stat->var);
            $this->resolveBlock($stat->body);
            $this->popScope();

            return 0;
        }

        if ($stat instanceof GenericForStat) {
            foreach ($stat->exprs as $e) {
                $this->resolveExpr($e);
            }
            $stat->bodyCaptures = $this->blockHasFunction($stat->body);
            $this->pushScope();
            $slots = [];
            foreach ($stat->names as $name) {
                $slots[] = $this->declare($name);
            }
            $stat->slots = $slots;
            $this->resolveBlock($stat->body);
            $this->popScope();

            return 0;
        }

        if ($stat instanceof FunctionDeclStat) {
            // Target (a NameExpr or IndexExpr) resolves in the current scope.
            $this->resolveExpr($stat->target);
            $this->resolveFunction($stat->func);

            return 0;
        }

        if ($stat instanceof ReturnStat) {
            foreach ($stat->values as $v) {
                $this->resolveExpr($v);
            }

            return 0;
        }

        // break / goto / label / empty: nothing to resolve.
        return 0;
    }

    /**
     * Whether a block lexically contains any function literal (closure), which
     * could capture an enclosing loop's per-iteration scope. Used to decide
     * whether a loop must allocate a fresh scope per iteration. A nested loop's
     * body is also scanned (its own loop var is irrelevant; what matters is
     * whether ANY closure exists in the lexical subtree).
     */
    private function blockHasFunction(Block $block): bool
    {
        foreach ($block->statements as $stat) {
            if ($this->statHasFunction($stat)) {
                return true;
            }
        }

        return false;
    }

    private function statHasFunction(Stat $stat): bool
    {
        if ($stat instanceof LocalFunctionStat || $stat instanceof FunctionDeclStat) {
            return true;
        }
        if ($stat instanceof LocalStat || $stat instanceof ReturnStat) {
            foreach ($stat->values as $e) {
                if ($this->exprHasFunction($e)) {
                    return true;
                }
            }

            return false;
        }
        if ($stat instanceof AssignStat) {
            foreach ($stat->values as $e) {
                if ($this->exprHasFunction($e)) {
                    return true;
                }
            }
            foreach ($stat->targets as $e) {
                if ($this->exprHasFunction($e)) {
                    return true;
                }
            }

            return false;
        }
        if ($stat instanceof ExpressionStat) {
            return $this->exprHasFunction($stat->expr);
        }
        if ($stat instanceof DoStat) {
            return $this->blockHasFunction($stat->body);
        }
        if ($stat instanceof WhileStat) {
            return $this->exprHasFunction($stat->condition) || $this->blockHasFunction($stat->body);
        }
        if ($stat instanceof RepeatStat) {
            return $this->blockHasFunction($stat->body) || $this->exprHasFunction($stat->condition);
        }
        if ($stat instanceof NumericForStat) {
            return $this->exprHasFunction($stat->start)
                || $this->exprHasFunction($stat->limit)
                || ($stat->step !== null && $this->exprHasFunction($stat->step))
                || $this->blockHasFunction($stat->body);
        }
        if ($stat instanceof GenericForStat) {
            foreach ($stat->exprs as $e) {
                if ($this->exprHasFunction($e)) {
                    return true;
                }
            }

            return $this->blockHasFunction($stat->body);
        }
        if ($stat instanceof IfStat) {
            foreach ($stat->clauses as $clause) {
                if ($this->exprHasFunction($clause->condition) || $this->blockHasFunction($clause->body)) {
                    return true;
                }
            }

            return $stat->elseBody !== null && $this->blockHasFunction($stat->elseBody);
        }

        return false;
    }

    private function exprHasFunction(Expr $expr): bool
    {
        if ($expr instanceof FunctionExpr) {
            return true;
        }
        if ($expr instanceof IndexExpr) {
            return $this->exprHasFunction($expr->target) || $this->exprHasFunction($expr->index);
        }
        if ($expr instanceof CallExpr) {
            if ($this->exprHasFunction($expr->callee)) {
                return true;
            }
            foreach ($expr->args as $a) {
                if ($this->exprHasFunction($a)) {
                    return true;
                }
            }

            return false;
        }
        if ($expr instanceof MethodCallExpr) {
            if ($this->exprHasFunction($expr->receiver)) {
                return true;
            }
            foreach ($expr->args as $a) {
                if ($this->exprHasFunction($a)) {
                    return true;
                }
            }

            return false;
        }
        if ($expr instanceof ParenExpr) {
            return $this->exprHasFunction($expr->inner);
        }
        if ($expr instanceof BinaryExpr) {
            return $this->exprHasFunction($expr->left) || $this->exprHasFunction($expr->right);
        }
        if ($expr instanceof UnaryExpr) {
            return $this->exprHasFunction($expr->operand);
        }
        if ($expr instanceof TableExpr) {
            foreach ($expr->fields as $field) {
                if ($field->key !== null && $this->exprHasFunction($field->key)) {
                    return true;
                }
                if ($this->exprHasFunction($field->value)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    private function resolveFunction(FunctionExpr $func): void
    {
        // A function body is a fresh activation scope holding its parameters.
        $this->pushScope();
        $slots = [];
        foreach ($func->params as $p) {
            $slots[] = $this->declare($p);
        }
        $func->paramSlots = $slots;
        $this->resolveBlock($func->body);
        $this->popScope();
    }

    private function resolveExpr(Expr $expr): void
    {
        if ($expr instanceof NameExpr) {
            $this->resolveName($expr);

            return;
        }
        if ($expr instanceof IndexExpr) {
            $this->resolveExpr($expr->target);
            $this->resolveExpr($expr->index);

            return;
        }
        if ($expr instanceof CallExpr) {
            $this->resolveExpr($expr->callee);
            foreach ($expr->args as $a) {
                $this->resolveExpr($a);
            }

            return;
        }
        if ($expr instanceof MethodCallExpr) {
            $this->resolveExpr($expr->receiver);
            foreach ($expr->args as $a) {
                $this->resolveExpr($a);
            }

            return;
        }
        if ($expr instanceof ParenExpr) {
            $this->resolveExpr($expr->inner);

            return;
        }
        if ($expr instanceof BinaryExpr) {
            $this->resolveExpr($expr->left);
            $this->resolveExpr($expr->right);

            return;
        }
        if ($expr instanceof UnaryExpr) {
            $this->resolveExpr($expr->operand);

            return;
        }
        if ($expr instanceof TableExpr) {
            foreach ($expr->fields as $field) {
                if ($field->key !== null) {
                    $this->resolveExpr($field->key);
                }
                $this->resolveExpr($field->value);
            }

            return;
        }
        if ($expr instanceof FunctionExpr) {
            $this->resolveFunction($expr);
        }

        // Literals / vararg: no names to resolve.
    }
}
