<?php

namespace Shirahcan\Pml\Swl;

/**
 * The declaration globals of an SWL helper (disposable helpers 02c):
 *
 *   input.x = field.text({..}) | field.number({..}) | field.money({..}) | field.date({..}) | field.choice({..})
 *             | field.file({..}) | field.picker({..})
 *   validate(input.x, value => <true when fine>, "What to tell the person")
 *   throw fieldError("x", "What to tell the person")      (from anywhere in the program)
 *
 * Rules a type understands: required; label; text minLength / maxLength; number and money min / max (money also
 * currency, at most 2 decimals), number integer; date notBefore / notAfter (YYYY-MM-DD, e.g. today()); choice options
 * (values, or {value, label}); file maxSizeMb / types (extensions); picker model (+ where), checked by the host as
 * something the person can see.
 */
final class Inputs
{
    /**
     * The types live under `field` (`field.money({...})`), never as bare globals: `date` and `number` are already the
     * standard library's modules, and one name meaning two things is how a helper silently calls the wrong one.
     *
     * @return array<string, mixed>
     */
    public static function globals(): array
    {
        $field = new PslMap;
        foreach (InputSpec::TYPES as $type) {
            $field->entries[$type] = new NativeFunction("field.{$type}", null, function (array $a) use ($type) {
                $spec = $a[0] ?? null;
                if ($spec !== null && ! $spec instanceof PslMap) {
                    throw new SwlFault('type-mismatch', "field.{$type}() takes a map of the field's rules, like field.{$type}({label: \"...\"}).");
                }

                return new InputSpec($type, $spec === null ? [] : Swl::toPhp($spec));
            });
        }
        $out = ['field' => $field];
        $out['validate'] = new NativeFunction('validate', 3, function (array $a) {
            if (! $a[0] instanceof InputSpec || ! is_string($a[2])) {
                throw new SwlFault('type-mismatch', 'validate() takes a declared field (input.<name>), a function and a message.');
            }
            $a[0]->checks[] = ['fn' => $a[1], 'message' => $a[2]];

            return null;
        });
        $out['fieldError'] = new NativeFunction('fieldError', 2, fn (array $a) => new PslMap([
            'fieldError' => true, 'field' => Values::toString($a[0]), 'message' => Values::toString($a[1]),
        ]));

        return $out;
    }

    /**
     * The leading declarations of a program and the rest: `input.<x> = ...`, `validate(...)` and `const` statements,
     * up to the first statement that is none of these.
     *
     * @param  list<array<string, mixed>>  $body
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    public static function split(array $body): array
    {
        $n = 0;
        foreach ($body as $stmt) {
            $isInput = $stmt['type'] === 'Assign' && $stmt['op'] === '=' && $stmt['target']['type'] === 'Member'
                && $stmt['target']['object']['type'] === 'Identifier' && $stmt['target']['object']['name'] === 'input';
            $isValidate = $stmt['type'] === 'Call' && $stmt['callee']['type'] === 'Identifier' && $stmt['callee']['name'] === 'validate';
            // A const that reads `input` belongs to the program proper: during the declarations a field is its spec,
            // not the person's value yet.
            $isConst = in_array($stmt['type'], ['VarDecl', 'PatternDecl'], true) && $stmt['kind'] === 'const' && ! self::mentionsInput($stmt);
            if (! $isInput && ! $isValidate && ! $isConst) {
                break;
            }
            $n++;
        }

        return [array_slice($body, 0, $n), array_slice($body, $n)];
    }

    private static function mentionsInput(mixed $node): bool
    {
        if (! is_array($node)) {
            return false;
        }
        if (($node['type'] ?? null) === 'Identifier' && ($node['name'] ?? null) === 'input') {
            return true;
        }
        foreach ($node as $child) {
            if (is_array($child) && self::mentionsInput($child)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<InputSpec> the specs the declarations put on the `input` recorder, named */
    public static function collect(PslMap $recorder): array
    {
        $specs = [];
        foreach ($recorder->keys() as $name) {
            $spec = $recorder->entries[$name];
            if ($spec instanceof InputSpec) {
                $spec->name = $name;
                $specs[] = $spec;
            }
        }

        return $specs;
    }
}
