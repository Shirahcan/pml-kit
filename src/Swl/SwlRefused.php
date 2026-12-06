<?php

namespace Shirahcan\Pml\Swl;

/**
 * The host said no: a policy, a write rule, a missing permission, a record outside the person's reach. `$message`
 * is user-safe (the product writes it); the step it ends is marked refused, and the whole run rolls back.
 */
final class SwlRefused extends SwlFault
{
    public function __construct(string $message, int $line = 0, int $col = 0)
    {
        parent::__construct('refused', $message, $line, $col);
    }
}
