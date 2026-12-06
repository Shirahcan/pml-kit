<?php

namespace Shirahcan\Pml\Swl;

/**
 * The caps on one SWL run (disposable helpers 02b). Each one, exceeded, ends the run with a plain {@see SwlLimit};
 * none can be caught by the program's own `try`, so a helper can never loop its way past them.
 */
final class Limits
{
    public function __construct(
        public readonly int $steps = 200_000,
        public readonly int $wallMs = 5_000,
        public readonly int $loopIterations = 10_000,
        public readonly int $rowsRead = 2_000,
        public readonly int $depth = 64,
    ) {}
}
