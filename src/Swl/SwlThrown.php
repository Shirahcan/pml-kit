<?php

namespace Shirahcan\Pml\Swl;

/** A PSL `throw`: `catch (e)` receives `$value`; uncaught, it ends the run with code `uncaught-throw`. */
final class SwlThrown extends SwlFault
{
    public function __construct(public readonly mixed $value, string $message, int $line, int $col)
    {
        parent::__construct('uncaught-throw', $message, $line, $col);
    }
}
