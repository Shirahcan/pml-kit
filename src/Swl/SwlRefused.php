<?php

namespace Shirahcan\Pml\Swl;

/**
 * The host said no: a policy, a write rule, a missing permission, a record outside the person's reach. `$message`
 * is user-safe (the product writes it); the step it ends is marked refused, and the whole run rolls back.
 */
final class SwlRefused extends SwlFault
{
    /** `$field`: the helper field the refusal is about ("This file is password-protected" under the file), if any. */
    public function __construct(string $message, ?string $field = null, int $line = 0, int $col = 0)
    {
        parent::__construct('refused', $message, $line, $col);
        $this->field = $field;
    }
}
