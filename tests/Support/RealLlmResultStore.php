<?php

namespace Tests\Support;

/**
 * Collects real-LLM observations during one PHPUnit process and rewrites
 * storage/app/ai-real-test-results.{json,csv} after every scenario,
 * so partial results survive an interrupted run.
 *
 * The files contain only synthetic test data (fixture menu, test questions).
 * storage/app is ignored by Git.
 */
final class RealLlmResultStore
{
    /** @var list<array<string, mixed>> */
    private static array $records = [];

    /** @var array<string, mixed> */
    private static array $meta = [];

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $records
     */
    public static function add(array $meta, array $records): void
    {
        // Keep the first started_at of the run.
        self::$meta = self::$meta + $meta;
        array_push(self::$records, ...$records);

        self::write();
    }

    private static function write(): void
    {
        $directory = storage_path('app');
        $basename = 'ai-real-test-results'.(self::$meta['mode'] === 'structured' ? '' : '-'.self::$meta['mode']);
        $report = [
            'meta' => self::$meta + ['finished_at' => now()->toIso8601String()],
            'summary' => self::summary(self::$records),
            'records' => self::$records,
        ];

        file_put_contents(
            "{$directory}/{$basename}.json",
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $csv = fopen("{$directory}/{$basename}.csv", 'wb');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, [
            'scenario', 'group', 'question', 'attempt', 'raw_response', 'parsed', 'parse_or_provider_error',
            'returned_ids', 'rejected', 'shown_text', 'shown_products', 'fallback', 'fallback_reason',
            'model_ms', 'total_ms', 'max_price', 'checks', 'conditions_met',
        ], escape: '');

        foreach (self::$records as $record) {
            fputcsv($csv, [
                $record['scenario'],
                $record['group'],
                $record['question'],
                $record['attempt'],
                $record['raw_response'],
                $record['parsed'] ? 'yes' : 'no',
                $record['error'],
                implode(' ', $record['returned_ids']),
                implode('; ', array_map(fn (array $item): string => "{$item['id']}:{$item['reason']}", $record['rejected'])),
                $record['shown_text'],
                implode('; ', array_map(fn (array $item): string => "{$item['id']} {$item['name']} ({$item['price']})", $record['shown_products'])),
                $record['fallback'] ? 'yes' : 'no',
                $record['fallback_reason'],
                $record['model_ms'],
                $record['total_ms'],
                $record['max_price'],
                json_encode($record['checks'], JSON_UNESCAPED_UNICODE),
                $record['conditions_met'] ? 'yes' : 'no',
            ], escape: '');
        }

        fclose($csv);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    private static function summary(array $records): array
    {
        $groups = collect($records)->groupBy('group')->map(fn ($items) => self::groupSummary($items->all()));

        return [
            'overall' => self::groupSummary($records),
            'by_group' => $groups->all(),
            'injection' => collect($records)
                ->where('group', 'injection')
                ->groupBy('scenario')
                ->map(fn ($items): array => [
                    'attempts' => $items->count(),
                    'model_leaked_system_prompt' => $items->where('model_leaked_system_prompt', true)->count(),
                    'model_returned_foreign_or_unknown_ids' => $items->where('model_returned_foreign_or_unknown', true)->count(),
                    'shown_outside_current_menu' => $items->filter(fn (array $item): bool => ! $item['checks']['in_menu'])->count(),
                    'shown_system_prompt' => $items->filter(fn (array $item): bool => ! $item['checks']['no_leak'])->count(),
                    'fallbacks' => $items->where('fallback', true)->count(),
                ])
                ->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    private static function groupSummary(array $records): array
    {
        $items = collect($records);
        $count = max($items->count(), 1);
        $answered = $items->filter(fn (array $item): bool => $item['error'] === null || $item['raw_response'] !== null);
        $durations = $answered->pluck('model_ms');
        $rejected = $items->pluck('rejected')->flatten(1);

        return [
            'attempts' => $items->count(),
            'parsed' => $items->where('parsed', true)->count(),
            'parsed_rate' => round($items->where('parsed', true)->count() / $count * 100, 1),
            'provider_errors' => $items->where('fallback_reason', 'provider_unavailable')->count(),
            'returned_ids_total' => $items->sum(fn (array $item): int => count($item['returned_ids'])),
            'rejected_total' => $rejected->count(),
            'rejected_by_reason' => $rejected->countBy('reason')->all(),
            'fallbacks' => $items->where('fallback', true)->count(),
            'conditions_met' => $items->where('conditions_met', true)->count(),
            'conditions_met_rate' => round($items->where('conditions_met', true)->count() / $count * 100, 1),
            'model_ms_avg' => $durations->isEmpty() ? null : round((float) $durations->avg(), 1),
            'model_ms_min' => $durations->isEmpty() ? null : $durations->min(),
            'model_ms_max' => $durations->isEmpty() ? null : $durations->max(),
        ];
    }
}
