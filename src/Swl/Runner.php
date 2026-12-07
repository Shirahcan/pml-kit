<?php

namespace Shirahcan\Pml\Swl;

/**
 * Runs one SWL program as the signed-in person, over a product's {@see Host} (disposable helpers 02b, 02c).
 *
 * Everything happens in ONE transaction the host opens: a `dry` run always rolls back (and sends nothing), so its
 * steps are what the confirm card shows; a `live` run commits only when nothing threw, and only then are the held
 * notifications sent. Any fault, a refused permission, or a cap ends the run with every change rolled back and its
 * steps marked so. The caps ({@see Limits}) bound steps, time, loop iterations, rows read and call depth.
 *
 * A helper program opens with its field declarations ({@see Inputs}). They run first, the posted values are checked
 * against them ({@see Validation}), and any failure returns `fieldErrors` ({field: message}) with nothing run; only
 * then does the rest of the program run, with `input.<name>` the checked, typed values.
 */
final class Runner
{
    public const DRY = 'dry';

    public const LIVE = 'live';

    /**
     * @param  array<string, mixed>  $program  a Program AST
     * @param  array<string, mixed>  $inputs  the posted form values (plain PHP)
     * @return array{ok: bool, mode: string, value: mixed, ui: list<array<string, mixed>>, steps: list<array<string, string>>,
     *               changes: list<array<string, mixed>>, notifications: list<array<string, mixed>>, error: ?array<string, mixed>,
     *               fieldErrors: array<string, string>, exception: ?\Throwable, stranded: list<array<string, mixed>>}
     */
    public static function run(array $program, Host $host, array $inputs = [], string $mode = self::DRY, ?Limits $limits = null, array $carried = []): array
    {
        $limits ??= new Limits;
        $state = new RunState($limits);
        $outcome = ['value' => null, 'error' => null, 'exception' => null, 'fieldErrors' => []];

        self::inTransaction($host, $mode === self::LIVE, $outcome, function () use ($program, $host, $inputs, $limits, $state, $mode, $carried, &$outcome) {
            [$evaluator, $env, $recorder, $globals] = self::prepare($host, $limits, $state, $mode !== self::LIVE, $carried);
            [$declarations, $rest] = Inputs::split($program['body']);
            self::must($evaluator->runIn($declarations, $env), $outcome);

            $specs = Inputs::collect($recorder);
            if ($specs === []) {
                $env->assign('input', Swl::fromPhp($inputs === [] ? new \stdClass : $inputs)); // a program with no declared fields
            } else {
                try {
                    $checked = Validation::check($specs, $inputs, $host, $evaluator);
                } catch (SwlFault $e) {
                    self::must(['ok' => false, 'value' => null, 'diagnostics' => [$e->diagnostic()]], $outcome);
                }
                if ($checked['errors'] !== []) {
                    $outcome['fieldErrors'] = $checked['errors'];
                    $outcome['error'] = ['code' => 'invalid', 'message' => 'Some answers need fixing.', 'line' => 0, 'col' => 0];
                    throw new RunFailed;
                }
                $env->assign('input', new PslMap($checked['values']));
            }

            $result = self::must($evaluator->runIn($rest, $env), $outcome);
            $outcome['value'] = Swl::toPhp($result['value']);

            // Act last (owner 2026-12-06): the queued actions run only now, after the program finished cleanly.
            try {
                $globals->runQueued();
            } catch (SwlFault $e) {
                self::must(['ok' => false, 'value' => null, 'diagnostics' => [$e->diagnostic()]], $outcome);
            }
        });

        $ok = $outcome['error'] === null;
        if (! $ok && $mode === self::LIVE) {
            $state->rolledBack();
        }
        if ($ok && $mode === self::LIVE) {
            foreach ($state->notifications as $n) {
                $host->notify($n['person'], $n['template'], $n['data']);
            }
        }

        return [
            'ok' => $ok,
            'mode' => $mode,
            'value' => $outcome['value'],
            'ui' => $state->ui,
            'steps' => $state->steps,
            'changes' => $state->changes,
            'notifications' => array_map(fn ($n) => ['to' => $n['person']->id, 'template' => $n['template'], 'data' => $n['data']], $state->notifications),
            'error' => $outcome['error'],
            'fieldErrors' => $outcome['fieldErrors'],
            'exception' => $outcome['exception'],
            // Actions that ran (an outside effect: a calendar, a payment) before a later one failed and the database
            // rolled back: the outside world and the platform now disagree. The product MUST flag these for a person
            // to resolve (owner 2026-12-06); they are never silent.
            'stranded' => array_values(array_filter($state->steps, fn (array $s) => $s['outcome'] === 'kept')),
        ];
    }

    /**
     * The helper's fields, for the page (04a): its declarations run in a transaction that always rolls back.
     *
     * @return array{ok: bool, fields: list<array<string, mixed>>, error: ?array<string, mixed>, exception: ?\Throwable}
     */
    public static function declare(array $program, Host $host, ?Limits $limits = null): array
    {
        $outcome = ['value' => null, 'error' => null, 'exception' => null, 'fieldErrors' => []];
        $fields = [];
        self::inTransaction($host, false, $outcome, function () use ($program, $host, $limits, &$outcome, &$fields) {
            [$evaluator, $env, $recorder] = self::prepare($host, $limits ?? new Limits, new RunState($limits ?? new Limits), true);
            self::must($evaluator->runIn(Inputs::split($program['body'])[0], $env), $outcome);
            $fields = array_map(fn (InputSpec $s) => $s->export(), Inputs::collect($recorder));
        });

        return ['ok' => $outcome['error'] === null, 'fields' => $fields, 'error' => $outcome['error'], 'exception' => $outcome['exception']];
    }

    /** @return array{0: Evaluator, 1: Environment, 2: PslMap, 3: HostGlobals} the evaluator, the run's scope, the `input` recorder, the host globals */
    private static function prepare(Host $host, Limits $limits, RunState $state, bool $dry, array $carried = []): array
    {
        $globals = new HostGlobals($host, $state, $dry);
        $evaluator = new Evaluator(now: $host->today(), limits: $limits);
        $evaluator->records = fn (PslRecord $record, string $name) => $globals->member($record, $name);
        $env = new Environment;
        $recorder = new PslMap;
        // `carried`: what the previous step passed through ask(form, carried); an empty map on a first step (06e).
        $given = ['input' => $recorder, 'carried' => Swl::fromPhp($carried === [] ? new \stdClass : $carried)];
        foreach (Stdlib::globals() + $globals->globals() + Inputs::globals() + $given as $name => $value) {
            $env->define((string) $name, $value, false);
        }
        $evaluator->start();

        return [$evaluator, $env, $recorder, $globals];
    }

    /** A failed part of the run ends it: its reason (and the field it names, if any) goes into the outcome. */
    private static function must(array $result, array &$outcome): array
    {
        if (! $result['ok']) {
            $outcome['error'] = $result['diagnostics'][0];
            if (isset($outcome['error']['field'])) {
                $outcome['fieldErrors'][$outcome['error']['field']] = $outcome['error']['message'];
            }
            throw new RunFailed;
        }

        return $result;
    }

    private static function inTransaction(Host $host, bool $commit, array &$outcome, \Closure $work): void
    {
        try {
            $host->transaction($work, $commit);
        } catch (RunFailed) {
            // the transaction rolled back; the reason is in $outcome['error']
        } catch (\Throwable $e) {
            // Not a PSL fault: the host or the database failed. The product reports it; the person sees a plain line.
            $outcome['error'] = ['code' => 'host-error', 'message' => 'Something went wrong on the server, and nothing was changed.', 'line' => 0, 'col' => 0];
            $outcome['exception'] = $e instanceof HostFailure ? ($e->getPrevious() ?? $e) : $e;
        }
    }
}
