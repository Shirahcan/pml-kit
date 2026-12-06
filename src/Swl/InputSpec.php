<?php

namespace Shirahcan\Pml\Swl;

/**
 * One declared helper field (disposable helpers 02c): `input.amount = field.money({label: "Amount", min: 1, required: true})`.
 * Made by an input type native during the declarations, named when it is assigned to `input.<name>`, and given its
 * custom checks by `validate(input.<name>, fn, message)`. Never a value a program computes with: in the rest of the
 * program `input.<name>` is the person's checked, typed value.
 */
final class InputSpec
{
    public const TYPES = ['text', 'number', 'money', 'date', 'choice', 'file', 'picker'];

    public string $name = '';

    /** @var list<array{fn: mixed, message: string}> */
    public array $checks = [];

    /** @param array<string, mixed> $rules plain PHP (Swl::toPhp of the declared map) */
    public function __construct(public readonly string $type, public readonly array $rules) {}

    public function label(): string
    {
        $label = $this->rules['label'] ?? null;

        return is_string($label) && $label !== '' ? $label : ucfirst(str_replace('_', ' ', $this->name));
    }

    public function required(): bool
    {
        return ($this->rules['required'] ?? false) === true;
    }

    /** What the page needs to draw and pre-check the field (04a); the custom checks run on the server. */
    public function export(): array
    {
        return ['name' => $this->name, 'type' => $this->type, 'label' => $this->label()] + $this->rules + ['custom_checks' => count($this->checks)];
    }
}
