<?php

namespace Shirahcan\Pml\Tests\Swl;

use Shirahcan\Pml\Swl\Decimal;
use Shirahcan\Pml\Swl\Host;
use Shirahcan\Pml\Swl\PslList;
use Shirahcan\Pml\Swl\PslRecord;
use Shirahcan\Pml\Swl\SwlRefused;

/**
 * An in-memory product for the Runner's tests: cases and people, a transaction that really rolls back (a snapshot),
 * one write rule (a case's `status` may change, nothing else), and one action with its own policy (`reassign`, only
 * on a case the person owns).
 */
final class FakeHost implements Host
{
    /** @var array<string, array<string, array<string, mixed>>> */
    public array $db = [
        'case' => [
            'c1' => ['title' => 'Spousal Sponsorship', 'status' => 'open', 'owner' => 'u1', 'client' => 'p1', 'fee' => '100'],
            'c2' => ['title' => 'Study Permit', 'status' => 'open', 'owner' => 'u1', 'client' => 'p2', 'fee' => '50'],
            'c3' => ['title' => 'Work Permit', 'status' => 'closed', 'owner' => 'u2', 'client' => 'p1', 'fee' => '75'],
        ],
        'person' => ['p1' => ['name' => 'Maria Garcia'], 'p2' => ['name' => 'Ada Obi'], 'u1' => ['name' => 'Consultant One']],
    ];

    /** @var list<array{to: string, template: string}> */
    public array $sent = [];

    public ?\Throwable $failRelation = null;

    public function me(): PslRecord
    {
        return $this->record('person', 'u1');
    }

    public function today(): string
    {
        return '2026-12-06';
    }

    public function models(): array
    {
        return ['case', 'person'];
    }

    public function actions(): array
    {
        return ['reassign', 'charge'];
    }

    public function templates(): array
    {
        return ['case_reminder'];
    }

    public function query(string $model, array $where, ?string $order, int $limit): array
    {
        $rows = array_filter($this->db[$model], function (array $row) use ($where) {
            foreach ($where as $k => $v) {
                if (($row[$k] ?? null) != $v) {
                    return false;
                }
            }

            return true;
        });

        return array_slice(array_map(fn ($id) => $this->record($model, (string) $id), array_keys($rows)), 0, $limit);
    }

    public function find(string $model, string $id): ?PslRecord
    {
        return isset($this->db[$model][$id]) ? $this->record($model, $id) : null;
    }

    public function relation(PslRecord $record, string $name): PslRecord|PslList|null
    {
        if ($this->failRelation !== null) {
            throw $this->failRelation;
        }

        return $record->model === 'case' && $name === 'client' ? $this->record('person', $this->db['case'][$record->id]['client']) : null;
    }

    public function update(PslRecord $record, array $fields): PslRecord
    {
        foreach (array_keys($fields) as $field) {
            if ($record->model !== 'case' || $field !== 'status') {
                throw new SwlRefused("You can't change the {$field} here.");
            }
        }
        $this->db[$record->model][$record->id] = array_merge($this->db[$record->model][$record->id], $fields);

        return $this->record($record->model, $record->id);
    }

    /** How many times an action really ran (a dry run must never). */
    public int $ran = 0;

    public function action(string $name, array $args, bool $dry): mixed
    {
        // `charge`: passes its check, then the outside service says no when it really runs.
        if ($name === 'charge') {
            if (! $dry) {
                throw new SwlRefused('The card was declined.');
            }

            return null;
        }
        $case = $args[0];
        if (! $case instanceof PslRecord || $this->db['case'][$case->id]['owner'] !== 'u1') {
            throw new SwlRefused('Only the consultant on the case can reassign it.');
        }
        if ($dry) {
            return null; // checked, never done
        }
        $this->ran++;
        $this->db['case'][$case->id]['client'] = $args[1];

        return null;
    }

    public function notify(PslRecord $person, string $template, array $data): void
    {
        $this->sent[] = ['to' => $person->id, 'template' => $template];
    }

    public function formatMoney(Decimal $amount, string $currency): string
    {
        return '$'.$amount->toString().' '.$currency;
    }

    public function transaction(\Closure $work, bool $commit): mixed
    {
        $snapshot = $this->db;
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $this->db = $snapshot;
            throw $e;
        }
        if (! $commit) {
            $this->db = $snapshot;
        }

        return $result;
    }

    public function describe(string $op, string $name, array $args, mixed $result): string
    {
        return match ($op) {
            'query' => 'Found '.($result instanceof PslList ? count($result->items) : 0)." {$name} records",
            'find' => "Opened a {$name}",
            'update' => "Updated {$args[0]->label}",
            'action' => "Ran {$name}",
            'check' => "Would {$name}",
            'notify' => "Emailed {$args[0]->label}",
            default => $op,
        };
    }

    private function record(string $model, string $id): PslRecord
    {
        // A host shows fields, never its foreign keys: `case.client` is the relation, not the raw id.
        $row = array_diff_key($this->db[$model][$id], ['owner' => true, 'client' => true]);
        $fields = array_map(fn ($v) => is_numeric($v) && $model === 'case' && $v === $row['fee'] ? Decimal::fromString((string) $v) : $v, $row);

        return new PslRecord($model, $id, $fields, (string) ($row['title'] ?? $row['name'] ?? $id));
    }
}
