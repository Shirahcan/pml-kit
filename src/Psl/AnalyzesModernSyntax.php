<?php

namespace Shirahcan\Pml\Psl;

use stdClass;

/**
 * The {@see Analyzer}'s handling of the JS-like syntax (disposable helpers plan 01a): names bound by destructuring and
 * by default / rest / pattern parameters are declared, and the new expression nodes are walked so an undefined name
 * inside an arrow body, a template part or a `?.` chain is still reported. A trait on Analyzer, sharing its scope
 * helpers (`declare`, `walkExpr`, `walkScope`, `newScope`, `checkType`).
 */
trait AnalyzesModernSyntax
{
    /** Loops and switches around the statement being walked: where `break` / `continue` may stand (01b). */
    private int $loopDepth = 0;

    private int $switchDepth = 0;

    /**
     * `break` outside any loop or switch, or `continue` outside any loop, is an error (JS refuses it too). A function
     * body starts fresh: a loop around an arrow does not make `break` inside the arrow valid.
     *
     * @param  array<string, mixed>  $node
     */
    private function checkJump(array $node): void
    {
        if ($node['type'] === 'Break' && $this->loopDepth + $this->switchDepth === 0) {
            $this->add('misplaced-break', Diagnostic::ERROR, '"break" can only be used inside a loop or a switch.', $node['line'], $node['col']);
        }
        if ($node['type'] === 'Continue' && $this->loopDepth === 0) {
            $this->add('misplaced-break', Diagnostic::ERROR, '"continue" can only be used inside a loop.', $node['line'], $node['col']);
        }
    }

    /** Walk a function body with no loop or switch around it, then put the depths back. */
    private function inFunctionBody(callable $walk): void
    {
        [$loops, $switches] = [$this->loopDepth, $this->switchDepth];
        [$this->loopDepth, $this->switchDepth] = [0, 0];
        try {
            $walk();
        } finally {
            [$this->loopDepth, $this->switchDepth] = [$loops, $switches];
        }
    }

    /**
     * Walk one of the new statements (switch, try, throw, for...of). Null when the node is not one of them, else
     * whether it always exits its block (only `throw` does).
     *
     * @param  array<string, mixed>  $node
     */
    private function walkModernStatement(array $node, stdClass $scope): ?bool
    {
        switch ($node['type']) {
            case 'Switch':
                $this->walkExpr($node['discriminant'], $scope);
                $body = $this->newScope($scope); // one scope for every case, as in JS
                $this->switchDepth++;
                foreach ($node['cases'] as $case) {
                    if ($case['test'] !== null) {
                        $this->walkExpr($case['test'], $scope);
                    }
                    $this->walkStatements($case['body'], $body);
                }
                $this->switchDepth--;
                $this->reportUnused($body);

                return false;

            case 'Try':
                $this->walkScope($node['block']['body'], $this->newScope($scope));
                if ($node['handler'] !== null) {
                    $catch = $this->newScope($scope);
                    if ($node['param'] !== null) {
                        $this->declarePattern($node['param'], $catch, false, true);
                    }
                    $this->walkScope($node['handler']['body'], $catch);
                }
                if ($node['finalizer'] !== null) {
                    $this->walkScope($node['finalizer']['body'], $this->newScope($scope));
                }

                return false;

            case 'Throw':
                $this->walkExpr($node['argument'], $scope);

                return true;

            case 'ForOf':
                $this->walkExpr($node['iterable'], $scope);
                $loop = $this->newScope($scope);
                $this->declarePattern($node['target'], $loop, $node['kind'] === 'const', true);
                $this->loopDepth++;
                $this->walkScope($node['body']['body'], $loop);
                $this->loopDepth--;

                return false;

            default:
                return null;
        }
    }
    /**
     * Walk one of the new expression nodes; false when the node is not one of them.
     *
     * @param  array<string, mixed>  $node
     */
    private function walkModernExpr(array $node, stdClass $scope): bool
    {
        switch ($node['type']) {
            case 'ArrowFunc':
                $fnScope = $this->newScope($scope);
                $this->walkParams($node['params'], $fnScope, $node);
                $this->inFunctionBody(function () use ($node, $fnScope): void {
                    if ($node['expressionBody']) {
                        $this->walkExpr($node['body'], $fnScope);
                        $this->reportUnused($fnScope);
                    } else {
                        $this->walkScope($node['body']['body'], $fnScope);
                    }
                });

                return true;

            case 'Template':
                foreach ($node['expressions'] as $expression) {
                    $this->walkExpr($expression, $scope);
                }

                return true;

            case 'OptionalChain':
                $this->walkExpr($node['expression'], $scope);

                return true;

            case 'OptionalMember':
                $this->walkExpr($node['object'], $scope);

                return true;

            case 'OptionalIndex':
                $this->walkExpr($node['object'], $scope);
                $this->walkExpr($node['index'], $scope);

                return true;

            case 'OptionalCall':
                $this->walkExpr($node['callee'], $scope);
                foreach ($node['args'] as $arg) {
                    $this->walkExpr($arg, $scope);
                }

                return true;

            case 'Spread':
                $this->walkExpr($node['argument'], $scope);

                return true;

            default:
                return false;
        }
    }

    /**
     * Declare every name a pattern binds (an Identifier, or the names inside a nested pattern), walking each default
     * value first so a default that reads an undefined name is reported.
     *
     * @param  array<string, mixed>  $pattern
     */
    private function declarePattern(array $pattern, stdClass $scope, bool $const, bool $used): void
    {
        switch ($pattern['type']) {
            case 'Identifier':
                $this->declare($scope, $pattern['name'], $const, 'any', $pattern['line'], $pattern['col'], false, null)->used = $used;

                return;

            case 'ObjectPattern':
            case 'ArrayPattern':
                $parts = $pattern['type'] === 'ObjectPattern' ? $pattern['properties'] : array_filter($pattern['elements']);
                foreach ($parts as $part) {
                    if ($part['default'] !== null) {
                        $this->walkExpr($part['default'], $scope);
                    }
                    $this->declarePattern($part['target'], $scope, $const, $used);
                }
                if ($pattern['rest'] !== null) {
                    $this->declare($scope, $pattern['rest'], $const, 'any', $pattern['line'], $pattern['col'], false, null)->used = $used;
                }

                return;
        }
    }

    /**
     * A function's or arrow's parameters into its scope: plain, `= default` (read in the function's scope, so it may
     * use an earlier parameter), `...rest`, or a pattern. Parameters count as used (a signature is not noise).
     *
     * @param  array<int, array<string, mixed>>  $params
     * @param  array<string, mixed>  $node
     */
    private function walkParams(array $params, stdClass $fnScope, array $node): void
    {
        foreach ($params as $param) {
            if (isset($param['default'])) {
                $this->walkExpr($param['default'], $fnScope);
            }
            if (isset($param['pattern'])) {
                $this->declarePattern($param['pattern'], $fnScope, false, true);

                continue;
            }
            $this->checkType($param['paramType'], $node['line'], $node['col']);
            $this->declare($fnScope, $param['name'], false, $param['paramType'] ?? 'any', $node['line'], $node['col'], false, null)->used = true;
        }
    }

    /**
     * How many arguments a function takes, or null when that is not one number (a default or a rest parameter), so
     * the wrong-arity warning stays silent rather than wrong.
     *
     * @param  array<int, array<string, mixed>>  $params
     */
    private function arityOf(array $params): ?int
    {
        foreach ($params as $param) {
            if (isset($param['default']) || ($param['rest'] ?? false)) {
                return null;
            }
        }

        return count($params);
    }

    /**
     * A call with `...args` has no countable arity.
     *
     * @param  array<string, mixed>  $call
     */
    private function hasSpreadArgument(array $call): bool
    {
        foreach ($call['args'] as $arg) {
            if ($arg['type'] === 'Spread') {
                return true;
            }
        }

        return false;
    }
}
