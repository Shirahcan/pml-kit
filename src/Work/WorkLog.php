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
 */
final class WorkLog
{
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
            if (is_array($data) && array_key_exists('record', $data)) {
                $kept = $data;
                unset($kept['record']);
                $kept['record'] = [
                    'handle' => (string) ($data['handle'] ?? self::handle((int) $step['seq'])),
                    'kept_whole' => 'open it by its handle when you need what it holds',
                ];
                $data = $kept;
            }
            if ($data !== null) {
                $text = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $max = $i >= $recentFrom ? $recentChars : $olderChars;
                $data = mb_strlen((string) $text) > $max ? mb_substr((string) $text, 0, $max).' ...(cut)' : $text;
            }
            $out[] = $data === null ? $step : ['data' => $data] + $step;
        }

        return $out;
    }

    /** The handle a record is opened by: `page #<seq>` for the step that holds it. */
    public static function handle(int $seq): string
    {
        return "page #{$seq}";
    }

    /** The step seq a handle names ("page #42", "#42" or "42"), or null. */
    public static function seqOf(string|int $handle): ?int
    {
        if (is_int($handle)) {
            return $handle > 0 ? $handle : null;
        }

        return preg_match('/^\s*(?:page\s*)?#?\s*(\d+)\s*$/i', $handle, $m) === 1 ? (int) $m[1] : null;
    }
}
