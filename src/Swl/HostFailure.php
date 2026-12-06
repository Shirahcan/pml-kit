<?php

namespace Shirahcan\Pml\Swl;

/**
 * The host (or its database) failed inside a native: not a PSL fault, so the evaluator lets it through untouched, the
 * transaction rolls back, and the {@see Runner} hands the original exception (`getPrevious()`) to the product to report.
 */
final class HostFailure extends \RuntimeException
{
    public function __construct(\Throwable $cause)
    {
        parent::__construct('The host failed: '.$cause->getMessage(), 0, $cause);
    }
}
