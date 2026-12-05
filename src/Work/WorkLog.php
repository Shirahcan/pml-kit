<?php

namespace Shirahcan\Pml\Work;

/**
 * The log a work session's model reads each turn, kept small however long the session runs (owner 2026-12-04, page by
 * page). A step whose data carries a `record` (a page read, kept whole by the host) shows only that record's handle and
 * what it is about: the model opens a record when it needs it, by handle, instead of the log re-sending every page on
 * every turn. Other data keeps the old rule: the most recent steps longer, older ones cut, and a cut says so.
 *
 * Before this, one session's log reached 314 steps (~700 000 characters) and every older page read was cut to its first
 * 3 000 characters, so the model lost the buttons it had read and read the same page again (14 times in one session).
 *
 * A record has a kind (`record_kind`, default `page`), which names its handle: a code read is `source #<seq>`. A kind
 * listed in SHOWN_WHILE_RECENT is shown whole while it is one of the recent steps (the model reads it at once, without
 * spending a call to open what it just asked for), then by handle like any record (owner 2026-12-05: each read is its own
 * record, fed to the task that asks for it).
 */
final class WorkLog
{
    /** Record kinds shown whole while recent: a code read is asked for to be used at once. */
    public const SHOWN_WHILE_RECENT = ['source'];

    /**
     * @param  list<array{seq: int, type: string, tool?: ?string, summary?: ?string, data?: mixed}>  $log
     * @return list<array<string, mixed>>
     */
    public static function compact(array $log, int $recentSteps = 4, int $recentChars = 20000, int $olderChars = 3000): array
    {
        $recentFrom = count($log) - $recentSteps;
        $out = [];
        foreach (array_values($log) as $i => $step) {
            $data = $step['data'] ?? null;
            $whole = false;
            if (is_array($data) && array_key_exists('record', $data)) {
                $kind = (string) ($data['record_kind'] ?? 'page');
                $handle = (string) ($data['handle'] ?? self::handle((int) $step['seq'], $kind));
                $kept = $data;
                if ($i >= $recentFrom && in_array($kind, self::SHOWN_WHILE_RECENT, true)) {
                    // Handle first, and never cut: the tool already bounds a read (a code read is at most 250 lines).
                    $kept = ['handle' => $handle] + $kept;
                    $whole = true;
                } else {
                    unset($kept['record']);
                    $kept['record'] = ['handle' => $handle, 'kept_whole' => 'open it by its handle when you need what it holds'];
                }
                $data = $kept;
            }
            if ($data !== null) {
                $text = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $max = $i >= $recentFrom ? $recentChars : $olderChars;
                $data = ! $whole && mb_strlen((string) $text) > $max ? mb_substr((string) $text, 0, $max).' ...(cut)' : $text;
            }
            $out[] = $data === null ? $step : ['data' => $data] + $step;
        }

        return $out;
    }

    /** The handle a record is opened by: `<kind> #<seq>` for the step that holds it (`page #42`, `source #42`). */
    public static function handle(int $seq, string $kind = 'page'): string
    {
        return "{$kind} #{$seq}";
    }

    /** The step seq a handle names ("page #42", "source #42", "#42" or "42"), or null. */
    public static function seqOf(string|int $handle): ?int
    {
        if (is_int($handle)) {
            return $handle > 0 ? $handle : null;
        }

        return preg_match('/^\s*(?:(?:page|source)\s*)?#?\s*(\d+)\s*$/i', $handle, $m) === 1 ? (int) $m[1] : null;
    }
}
