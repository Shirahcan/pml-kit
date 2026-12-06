<?php

namespace Shirahcan\Pml\Swl;

/**
 * Checks the person's posted values against the declared fields (disposable helpers 02c), on the server, always: the
 * page checks the same rules as the person types, but the browser is never trusted. Each field gives its checked,
 * typed value or ONE plain message (the first rule it fails), drawn under that field.
 */
final class Validation
{
    /**
     * @param  list<InputSpec>  $specs
     * @param  array<string, mixed>  $posted  raw form values (strings; a file as {name, size, type})
     * @return array{values: array<string, mixed>, errors: array<string, string>} typed PSL values by field
     */
    public static function check(array $specs, array $posted, Host $host, Evaluator $evaluator): array
    {
        $values = [];
        $errors = [];
        foreach ($specs as $spec) {
            [$value, $error] = self::field($spec, $posted[$spec->name] ?? null, $host);
            if ($error === null && $value !== null) {
                foreach ($spec->checks as $check) {
                    if (! Values::truthy($evaluator->callFunction($check['fn'], [$value], ['line' => 0, 'col' => 0]))) {
                        $error = $check['message'];
                        break;
                    }
                }
            }
            if ($error !== null) {
                $errors[$spec->name] = $error;
            } else {
                $values[$spec->name] = $value;
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /** @return array{0: mixed, 1: ?string} the typed value, or the message */
    private static function field(InputSpec $spec, mixed $raw, Host $host): array
    {
        $label = $spec->label();
        $r = $spec->rules;
        $empty = $raw === null || (is_string($raw) && trim($raw) === '') || $raw === [];
        if ($empty) {
            return [null, $spec->required() ? "{$label} is required." : null];
        }

        switch ($spec->type) {
            case 'text':
                $text = is_string($raw) ? trim($raw) : Values::toString(Swl::fromPhp($raw));
                $len = mb_strlen($text);
                if (isset($r['minLength']) && $len < (int) $r['minLength']) {
                    return [null, "{$label} must be at least {$r['minLength']} characters."];
                }
                if (isset($r['maxLength']) && $len > (int) $r['maxLength']) {
                    return [null, "{$label} must be at most {$r['maxLength']} characters."];
                }

                return [$text, null];

            case 'number':
            case 'money':
                $s = is_string($raw) ? str_replace([',', ' '], '', trim($raw)) : (string) $raw;
                if (! preg_match('/^-?\d+(\.\d+)?$/', $s)) {
                    return [null, "{$label} must be a number."];
                }
                $n = Decimal::fromString($s);
                $money = $spec->type === 'money';
                $show = fn (string $v) => $money && is_string($r['currency'] ?? null) ? $host->formatMoney(Decimal::fromString($v), $r['currency']) : $v;
                if ($money && $n->scale > 2) {
                    return [null, "{$label} can have at most 2 decimal places."];
                }
                if (($r['integer'] ?? false) === true && $n->scale > 0) {
                    return [null, "{$label} must be a whole number."];
                }
                if (isset($r['min']) && is_numeric($r['min']) && $n->compare(Decimal::fromString((string) $r['min'])) < 0) {
                    return [null, "{$label} must be at least {$show((string) $r['min'])}."];
                }
                if (isset($r['max']) && is_numeric($r['max']) && $n->compare(Decimal::fromString((string) $r['max'])) > 0) {
                    return [null, "{$label} must be at most {$show((string) $r['max'])}."];
                }

                return [$n, null];

            case 'date':
                $d = is_string($raw) ? trim($raw) : '';
                if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    return [null, "Pick a valid date for {$label}."];
                }
                if (is_string($r['notBefore'] ?? null) && $d < $r['notBefore']) {
                    return [null, "{$label} can't be before {$r['notBefore']}."];
                }
                if (is_string($r['notAfter'] ?? null) && $d > $r['notAfter']) {
                    return [null, "{$label} can't be after {$r['notAfter']}."];
                }

                return [$d, null];

            case 'choice':
                $allowed = array_map(fn ($o) => is_array($o) ? (string) ($o['value'] ?? '') : (string) $o, (array) ($r['options'] ?? []));

                return in_array((string) $raw, $allowed, true) ? [(string) $raw, null] : [null, "Pick one of the options for {$label}."];

            case 'file':
                if (! is_array($raw) || ! isset($raw['name'], $raw['size'])) {
                    return [null, "Choose a file for {$label}."];
                }
                if (isset($r['maxSizeMb']) && (int) $raw['size'] > (float) $r['maxSizeMb'] * 1024 * 1024) {
                    return [null, "{$label} must be smaller than {$r['maxSizeMb']} MB."];
                }
                $types = array_map(fn ($t) => strtolower(ltrim((string) $t, '.')), (array) ($r['types'] ?? []));
                $ext = strtolower(pathinfo((string) $raw['name'], PATHINFO_EXTENSION));
                if ($types !== [] && ! in_array($ext, $types, true)) {
                    return [null, "{$label} must be a ".implode(' or ', array_map('strtoupper', $types)).' file.'];
                }

                return [Swl::fromPhp($raw), null];

            case 'picker':
                $found = is_string($r['model'] ?? null) ? $host->find($r['model'], (string) $raw) : null;

                return $found !== null ? [$found, null] : [null, "Pick {$label} from the list."];
        }

        return [null, "{$label} is not a field type I know."];
    }
}
