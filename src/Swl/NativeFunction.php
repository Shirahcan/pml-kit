<?php

namespace Shirahcan\Pml\Swl;

/**
 * A host-backed function: the standard library now, the product's globals from 02b. `$impl(list $args, Evaluator)`
 * returns a PSL value; `$arity` is exact, or null for variadic. Only the evaluator calls it, so a program can never
 * reach a PHP function or class by name: nothing a program writes is ever looked up in PHP.
 */
final class NativeFunction
{
    public function __construct(public readonly string $name, public readonly ?int $arity, public readonly \Closure $impl) {}
}
