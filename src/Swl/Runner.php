<?php

namespace Shirahcan\Pml\Swl;

/**
 * Runs one SWL program as the signed-in person, over a product's {@see Host} (disposable helpers 02b).
 *
 * Everything happens in ONE transaction the host opens: a `dry` run always rolls back (and sends nothing), so its
 * steps are what the confirm card shows; a `live` run commits only when nothing threw, and only then are the held
 * notifications sent. Any fault, a refused permission, or a cap ends the run with every change rolled back and its
 * steps marked so. The caps ({@see Limits}) bound steps, time, loop iterations, rows read and call depth.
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
     *               fieldErrors: array<string, string>, exception: ?\Throwable}
     */
    public static function run(array $program, Host $host, array $inputs = [], string $mode = self::DRY, ?Limits $limits = null): array
    {
        $limits ??= new Limits;
        $state = new RunState($limits);
        $globals = new HostGlobals($host, $state);
        $evaluator = new Evaluator(now: $host->today(), limits: $limits);
        $evaluator->records = fn (PslRecord $record, string $name) => $globals->member($record, $name);

        $outcome = ['value' => null, 'error' => null, 'exception' => null];
        try {
            $host->transaction(function () use ($evaluator, $program, $globals, $inputs, &$outcome) {
                $result = $evaluator->run($program, Stdlib::globals() + $globals->globals($inputs));
                if (! $result['ok']) {
                    $outcome['error'] = $result['diagnostics'][0];
                    throw new RunFailed;
                }
                $outcome['value'] = Swl::toPhp($result['value']);
            }, $mode === self::LIVE);
        } catch (RunFailed) {
            // the transaction rolled back; the reason is in $outcome['error']
        } catch (\Throwable $e) {
            // Not a PSL fault: the host or the database failed. The product reports $e; the person sees a plain line.
            $outcome['error'] = ['code' => 'host-error', 'message' => 'Something went wrong on the server, and nothing was changed.', 'line' => 0, 'col' => 0];
            $outcome['exception'] = $e instanceof HostFailure ? ($e->getPrevious() ?? $e) : $e;
        }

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
            'fieldErrors' => [],
            'exception' => $outcome['exception'],
        ];
    }
}
