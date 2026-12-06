<?php

namespace Shirahcan\Pml\Swl;

/** A function written in PSL: its parameters, its body (a Block node), and the scope it closed over. */
final class PslFunction
{
    /**
     * @param  list<array<string, mixed>>  $params
     * @param  array<string, mixed>  $body
     */
    public function __construct(public readonly array $params, public readonly array $body, public readonly Environment $closure) {}
}
