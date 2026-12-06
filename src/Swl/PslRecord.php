<?php

namespace Shirahcan\Pml\Swl;

/**
 * One record a host query or relation returned (disposable helpers 02b): `case.status` reads a field the host
 * exposed, `case.client` follows a relation the host allows (scoped to the person), and `case.update({...})` asks the
 * host to change it under the model's write rules. The host decides every field it shows: a record never carries a
 * column the host did not put in `$fields`.
 */
final class PslRecord
{
    /** @param array<string, mixed> $fields PSL values by field name */
    public function __construct(
        public readonly string $model,
        public readonly string $id,
        public readonly array $fields,
        public readonly string $label = '',
    ) {}
}
