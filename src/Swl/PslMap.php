<?php

namespace Shirahcan\Pml\Swl;

/**
 * A PSL map: string keys in insertion order, shared by reference, like a JS Map. ⚠ PHP turns a numeric-string key
 * ("1") into an int key; read keys through {@see keys()} so they always come back as strings.
 */
final class PslMap
{
    /** @param array<string, mixed> $entries */
    public function __construct(public array $entries = []) {}

    public function get(string $key): mixed
    {
        return array_key_exists($key, $this->entries) ? $this->entries[$key] : null;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->entries));
    }
}
