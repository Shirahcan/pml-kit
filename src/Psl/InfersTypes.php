<?php

namespace Shirahcan\Pml\Psl;

use stdClass;

/**
 * Type deduction for member checks (disposable helpers 05e, owner 2026-12-07: "deduce (or keep track of) the types").
 * A value's type is known only where the program makes it CERTAIN: a literal or template, a `const` holding one, an
 * SWL field (`input.city = field.text(...)` makes `input.city` a string), a standard function's declared return, or a
 * member's. Everything else is unknown and never checked, so this never guesses: when the type is known and has no
 * such member, the run would fail on it, so the analyzer says so before it runs (an error, with the type's members).
 *
 * A map is never checked (its own entries are members too), nor is anything typed `any`.
 */
trait InfersTypes
{
    /** @var array<string, string> `input.<name>` => its type, from the program's own field declarations */
    private array $fieldTypes = [];

    /** @var array<string, array<string, array<string, string>>>|null the manifest's `types` section */
    private static ?array $memberCache = null;

    /** The SWL field kinds and the value each gives (`field.money` is an exact decimal). */
    private const FIELD_TYPES = ['text' => 'string', 'choice' => 'string', 'date' => 'string', 'number' => 'number', 'money' => 'number'];

    /** @param  array<string, mixed>  $node  an Assign node */
    private function noteFieldDeclaration(array $node): void
    {
        $target = $node['target'] ?? [];
        $value = $node['value'] ?? [];
        if (($target['type'] ?? '') === 'Member' && ($target['object']['type'] ?? '') === 'Identifier' && ($target['object']['name'] ?? '') === 'input'
            && ($value['type'] ?? '') === 'Call' && ($value['callee']['type'] ?? '') === 'Member'
            && ($value['callee']['object']['type'] ?? '') === 'Identifier' && ($value['callee']['object']['name'] ?? '') === 'field') {
            $kind = self::FIELD_TYPES[$value['callee']['name']] ?? null;
            if ($kind !== null) {
                $this->fieldTypes[$target['name']] = $kind;
            } else {
                unset($this->fieldTypes[$target['name']]);
            }
        }
    }

    /**
     * The certain type of an expression, or null.
     *
     * @param  array<string, mixed>  $node
     */
    private function typeOf(array $node, stdClass $scope): ?string
    {
        switch ($node['type'] ?? '') {
            case 'StringLit':
            case 'Template':
                return 'string';
            case 'NumberLit':
                return 'number';
            case 'BoolLit':
                return 'boolean';
            case 'ListLit':
                return 'list';
            case 'Identifier':
                $info = $this->resolve($scope, $node['name']);

                return $info !== null && $info->kind === 'var' && $info->const ? ($info->inferred ?? null) : null;
            case 'Member':
                if (($node['object']['type'] ?? '') === 'Identifier' && ($node['object']['name'] ?? '') === 'input'
                    && $this->resolve($scope, 'input')?->kind !== 'var') {
                    return $this->fieldTypes[$node['name']] ?? null;
                }
                $decl = $this->memberDecl($this->typeOf($node['object'], $scope), $node['name']);

                return isset($decl['property']) ? $this->returnsOf($decl['property']) : null; // a bare method is a function
            case 'Call':
                $callee = $node['callee'];
                if (($callee['type'] ?? '') !== 'Member') {
                    return null;
                }
                if ($this->isStdlibModuleRef($callee['object'], $scope)) {
                    return $this->known($this->stdlibModules()[$callee['object']['name']][$callee['name']]['returns'] ?? null);
                }
                $decl = $this->memberDecl($this->typeOf($callee['object'], $scope), $callee['name']);

                return isset($decl['method']) ? $this->returnsOf($decl['method']) : null;
            default:
                return null;
        }
    }

    /**
     * `x.name` on a value whose type is certain: an error when that type has no such member.
     *
     * @param  array<string, mixed>  $node  a Member node
     */
    private function checkValueMember(array $node, stdClass $scope): void
    {
        $type = $this->typeOf($node['object'], $scope);
        if ($type === null || $type === 'map' || $this->memberDecl($type, $node['name']) !== null) {
            return;
        }
        $members = array_keys($this->stdlibTypes()[$type] ?? []);
        $has = $members === [] ? "A {$type} has no properties or methods." : "A {$type} has: ".implode(', ', $members).'.';
        $this->add('unknown-member', Diagnostic::ERROR, "\"{$node['name']}\" is not something a {$type} has. {$has}", $node['line'], $node['col']);
    }

    /** @return array<string, string>|null */
    private function memberDecl(?string $type, string $name): ?array
    {
        return $type === null ? null : ($this->stdlibTypes()[$type][$name] ?? null);
    }

    private function returnsOf(string $target): ?string
    {
        [$module, $fn] = array_pad(explode('.', $target, 2), 2, '');

        return $this->known($this->stdlibModules()[$module][$fn]['returns'] ?? null);
    }

    private function known(mixed $type): ?string
    {
        return is_string($type) && $type !== 'any' ? $type : null;
    }

    /** @return array<string, array<string, array<string, string>>> */
    private function stdlibTypes(): array
    {
        if (self::$memberCache === null) {
            $path = dirname(__DIR__, 2).'/resources/psl/stdlib/manifest.json';
            $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            self::$memberCache = is_array($data['types'] ?? null) ? $data['types'] : [];
        }

        return self::$memberCache;
    }
}
