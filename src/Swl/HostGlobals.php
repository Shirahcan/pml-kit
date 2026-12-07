<?php

namespace Shirahcan\Pml\Swl;

/**
 * The server-only globals of an SWL run, built over a {@see Host} (disposable helpers 02b):
 *
 *   me                          the signed-in person (a record)
 *   db.<model>.find(id)         one record the person can see, or null
 *   db.<model>.where({..}, {order, limit})   records the person can see (default limit 100)
 *   db.<model>.first({..})      the first match, or null
 *   record.field / record.rel   a field the host exposed / a relation the host allows
 *   record.update({..})         a change under the model's write rules
 *   actions.<name>(...)         a registered domain action (its own policy)
 *   notify(person, template, data)   held until a live run commits; never sent by a dry run
 *   ui.say / ui.table / ui.list, ask(form)   what the page shows next
 *   today(), money.format(amount, currency)        (`input` and the field types are the Runner's, see Inputs)
 *
 * Every read and write records ONE plain step through Host::describe (owner 2026-12-06: natives report themselves),
 * so the dry run's confirm card and the live run's receipt list what happened in the product's words.
 */
final class HostGlobals
{
    public const DEFAULT_LIMIT = 100;

    public function __construct(private readonly Host $host, private readonly RunState $state, private readonly bool $dry = true) {}

    /** @return array<string, mixed> PSL globals by name (`input` is the Runner's: the declarations, then the checked values) */
    public function globals(): array
    {
        $db = new PslMap;
        foreach ($this->host->models() as $model) {
            $db->entries[$model] = new PslMap([
                'find' => $this->native("db.{$model}.find", 1, fn ($a) => $this->step('find', $model, [$a[0]], function () use ($model, $a) {
                    $found = is_string($a[0]) || $a[0] instanceof Decimal ? $this->host->find($model, self::id($a[0])) : null;
                    $this->state->read($found === null ? 0 : 1);

                    return $found;
                })),
                'where' => $this->native("db.{$model}.where", null, fn ($a) => $this->where($model, $a[0] ?? null, $a[1] ?? null)),
                'first' => $this->native("db.{$model}.first", null, function ($a) use ($model) {
                    $list = $this->where($model, $a[0] ?? null, new PslMap(['limit' => Decimal::int(1)]));

                    return $list->items[0] ?? null;
                }),
            ]);
        }
        $actions = new PslMap;
        foreach ($this->host->actions() as $name) {
            // Where the program calls an action it is only CHECKED (Host::action dry). A dry run stops there ("Would
            // ..."); a live run QUEUES it, and the Runner runs the queue after the program finished cleanly, just
            // before the commit (owner 2026-12-06: act last, so nothing after an outside effect can fail and split it
            // from the rolled-back database). The program therefore never sees an action's result.
            $actions->entries[$name] = $this->native("actions.{$name}", null, function ($a) use ($name) {
                $args = array_map([Swl::class, 'toPhp'], $a);
                if ($this->dry) {
                    return $this->step('check', $name, $a, fn () => $this->host->action($name, $args, true));
                }
                $this->guarded('check', $name, $a, fn () => $this->host->action($name, $args, true));
                $this->queued[] = ['name' => $name, 'args' => $args, 'raw' => $a];

                return null;
            });
        }

        return [
            'me' => $this->host->me(),
            'db' => $db,
            'actions' => $actions,
            'notify' => $this->native('notify', null, fn ($a) => $this->notify($a)),
            'ui' => new PslMap([
                'say' => $this->native('ui.say', 1, fn ($a) => $this->show(['kind' => 'say', 'text' => Values::toString($a[0])])),
                'table' => $this->native('ui.table', null, fn ($a) => $this->show(['kind' => 'table', 'rows' => Swl::toPhp($a[0]), 'columns' => Swl::toPhp($a[1] ?? null)])),
                'list' => $this->native('ui.list', 1, fn ($a) => $this->show(['kind' => 'list', 'items' => Swl::toPhp($a[0])])),
            ]),
            // ask(form, carried?) (disposable helpers 06e): the next form to show, and what this step established for it.
            // `carried` is the HOST's to keep and hand the next step (Runner::run's $carried); a host never sends it
            // to the browser and never takes it back from one.
            'ask' => $this->native('ask', null, fn ($a) => $this->show(['kind' => 'ask', 'form' => Swl::toPhp($a[0] ?? null), 'carried' => Swl::toPhp($a[1] ?? null)])),
            'today' => $this->native('today', 0, fn () => $this->host->today()),
            'money' => new PslMap([
                'format' => $this->native('money.format', 2, fn ($a) => $a[0] instanceof Decimal && is_string($a[1]) ? $this->host->formatMoney($a[0], $a[1]) : null),
            ]),
        ];
    }

    /** `record.name`: a field the host exposed, `update`, or a relation the host allows (rows counted). */
    public function member(PslRecord $record, string $name): mixed
    {
        if (array_key_exists($name, $record->fields)) {
            return $record->fields[$name];
        }
        if ($name === 'update') {
            return $this->native("{$record->model}.update", 1, fn ($a) => $this->step('update', $record->model, [$record, $a[0]], function () use ($record, $a) {
                if (! $a[0] instanceof PslMap) {
                    throw new SwlFault('type-mismatch', 'update() takes a map of the fields to change.');
                }
                $fields = Swl::toPhp($a[0]);
                $updated = $this->host->update($record, $fields);
                $this->state->changes[] = ['op' => 'update', 'model' => $record->model, 'id' => $record->id, 'fields' => $fields];

                return $updated;
            }));
        }
        try {
            $related = $this->host->relation($record, $name);
        } catch (SwlFault $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new HostFailure($e);
        }
        $this->state->read($related instanceof PslList ? count($related->items) : ($related === null ? 0 : 1));

        return $related;
    }

    private function where(string $model, mixed $conditions, mixed $options): PslList
    {
        $where = $conditions instanceof PslMap ? Swl::toPhp($conditions) : [];
        $order = $options instanceof PslMap && is_string($options->get('order')) ? $options->get('order') : null;
        $limit = $options instanceof PslMap && $options->get('limit') instanceof Decimal ? (int) $options->get('limit')->toInt() : self::DEFAULT_LIMIT;

        return $this->step('query', $model, [$where], function () use ($model, $where, $order, $limit) {
            $rows = $this->host->query($model, $where, $order, max(1, min($limit, self::DEFAULT_LIMIT)));
            $this->state->read(count($rows));

            return new PslList($rows);
        });
    }

    /** @param list<mixed> $a */
    private function notify(array $a): null
    {
        if (! ($a[0] ?? null) instanceof PslRecord || ! is_string($a[1] ?? null)) {
            throw new SwlFault('type-mismatch', 'notify() takes a person and a template name.');
        }
        // Checked when queued, not when sent: a send happens after commit, where a refusal could no longer roll back.
        if (! in_array($a[1], $this->host->templates(), true)) {
            throw new SwlRefused("I can't send the \"{$a[1]}\" message from here.");
        }
        $data = ($a[2] ?? null) instanceof PslMap ? Swl::toPhp($a[2]) : [];
        $this->state->notifications[] = ['person' => $a[0], 'template' => $a[1], 'data' => $data];
        $this->state->did($this->host->describe('notify', $a[1], [$a[0], $data], null));

        return null;
    }

    private function show(array $output): null
    {
        $this->state->ui[] = $output;

        return null;
    }

    /** @var list<array{name: string, args: list<mixed>, raw: list<mixed>}> live actions waiting for the program to finish */
    private array $queued = [];

    /**
     * Run the queued actions in order (a live run, after the program finished cleanly, inside the transaction). An
     * action that ran is marked kept: if a later one fails, the database rolls back but an outside effect cannot.
     */
    public function runQueued(): void
    {
        foreach ($this->queued as $q) {
            $this->step('action', $q['name'], $q['raw'], fn () => $this->host->action($q['name'], $q['args'], false), kept: true);
            $this->state->changes[] = ['op' => 'action', 'name' => $q['name'], 'args' => $q['args']];
        }
        $this->queued = [];
    }

    /** Run one host call and record its plain line: done, or refused with the host's reason (then the run ends). */
    private function step(string $op, string $name, array $args, \Closure $call, bool $kept = false): mixed
    {
        $result = $this->guarded($op, $name, $args, $call);
        $this->state->did($this->host->describe($op, $name, $args, $result), $kept);

        return $result;
    }

    /** A host call whose refusal is recorded as a refused step; no line when it passes (the caller decides). */
    private function guarded(string $op, string $name, array $args, \Closure $call): mixed
    {
        try {
            return $call();
        } catch (SwlRefused $e) {
            $this->state->refused($this->host->describe($op, $name, $args, null), $e->getMessage());
            throw $e;
        } catch (SwlFault|HostFailure $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new HostFailure($e);
        }
    }

    private function native(string $name, ?int $arity, \Closure $impl): NativeFunction
    {
        return new NativeFunction($name, $arity, $impl);
    }

    private static function id(string|Decimal $id): string
    {
        return $id instanceof Decimal ? $id->toString() : $id;
    }
}
