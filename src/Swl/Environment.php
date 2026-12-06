<?php

namespace Shirahcan\Pml\Swl;

/** A lexical scope: bindings plus the enclosing scope (pml-ui environment.ts). */
final class Environment
{
    /** @var array<string, array{value: mixed, const: bool}> */
    private array $vars = [];

    public function __construct(private readonly ?Environment $parent = null) {}

    public function define(string $name, mixed $value, bool $const): void
    {
        $this->vars[$name] = ['value' => $value, 'const' => $const];
    }

    public function hasLocal(string $name): bool
    {
        return array_key_exists($name, $this->vars);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->vars) || ($this->parent?->has($name) ?? false);
    }

    public function get(string $name): mixed
    {
        return array_key_exists($name, $this->vars) ? $this->vars[$name]['value'] : $this->parent?->get($name);
    }

    /** @return 'ok'|'not-found'|'const' */
    public function assign(string $name, mixed $value): string
    {
        if (array_key_exists($name, $this->vars)) {
            if ($this->vars[$name]['const']) {
                return 'const';
            }
            $this->vars[$name]['value'] = $value;

            return 'ok';
        }

        return $this->parent?->assign($name, $value) ?? 'not-found';
    }
}
