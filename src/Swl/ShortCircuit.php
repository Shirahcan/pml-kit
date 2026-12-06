<?php

namespace Shirahcan\Pml\Swl;

/** The marker a `?.` link returns when it meets null, so the whole chain gives null (never a PSL value). */
final class ShortCircuit
{
    private static ?self $instance = null;

    public static function get(): self
    {
        return self::$instance ??= new self;
    }
}
