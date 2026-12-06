<?php

namespace Shirahcan\Pml\Swl;

/** A PSL list: shared by reference, like a JS array. */
final class PslList
{
    /** @param list<mixed> $items */
    public function __construct(public array $items = []) {}
}
