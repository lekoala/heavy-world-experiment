<?php

declare(strict_types=1);

namespace HeavyWorld\CrossProcess;

final class MetricsRecorder
{
    /** @param array<string,mixed> $data */
    public static function append(Runtime $runtime, string $type, array $data = []): void
    {
        $event = [
            'type' => $type,
            'at' => microtime(true),
            'strategy' => $runtime->data['strategy'] ?? null,
        ] + $data;
        file_put_contents(
            $runtime->eventsFile(),
            json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n",
            FILE_APPEND | LOCK_EX,
        );
    }

    /** @return array<string,mixed> */
    public static function summarize(Runtime $runtime): array
    {
        $summary = [
            'worldBuilds' => 0,
            'initialWorldBuilds' => 0,
            'snapshotCreations' => 0,
            'restorations' => 0,
            'skippedRestorations' => 0,
            'dirtyChecks' => 0,
            'dirtyChecksDirty' => 0,
            'httpRequests' => 0,
            'sqlCount' => 0,
            'transactionSqlCount' => 0,
            'worldBuildMs' => 0.0,
            'initialWorldBuildMs' => 0.0,
            'snapshotCreationMs' => 0.0,
            'restorationMs' => 0.0,
            'dirtyCheckMs' => 0.0,
            'httpExecutionMs' => 0.0,
        ];
        $file = $runtime->eventsFile();
        if (!is_file($file)) {
            return $summary;
        }
        foreach ((array) file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $event = json_decode((string) $line, true);
            if (!is_array($event)) {
                continue;
            }
            $durationValue = $event['durationMs'] ?? 0.0;
            $sqlValue = $event['sqlCount'] ?? 0;
            $transactionValue = $event['transactionSqlCount'] ?? 0;
            $duration = is_numeric($durationValue) ? (float) $durationValue : 0.0;
            $sqlCount = is_numeric($sqlValue) ? (int) $sqlValue : 0;
            $transactionSqlCount = is_numeric($transactionValue) ? (int) $transactionValue : 0;
            $summary['sqlCount'] += $sqlCount;
            $summary['transactionSqlCount'] += $transactionSqlCount;
            match ($event['type'] ?? '') {
                'world_build' => self::worldBuild($summary, $event, $duration),
                'snapshot_creation' => self::accumulate($summary, 'snapshotCreations', 'snapshotCreationMs', $duration),
                'restoration' => self::accumulate($summary, 'restorations', 'restorationMs', $duration),
                'restoration_skipped' => $summary['skippedRestorations']++,
                'dirty_check' => self::dirtyCheck($summary, $event, $duration),
                'http_execution' => self::accumulate($summary, 'httpRequests', 'httpExecutionMs', $duration),
                default => null,
            };
        }
        foreach ($summary as $key => $value) {
            if (is_float($value)) {
                $summary[$key] = round($value, 3);
            }
        }
        return $summary;
    }

    /** @param array<string,mixed> $summary */
    private static function accumulate(array &$summary, string $countKey, string $durationKey, float $duration): null
    {
        $summary[$countKey]++;
        $summary[$durationKey] += $duration;
        return null;
    }

    /** @param array<string,mixed> $summary @param array<string,mixed> $event */
    private static function worldBuild(array &$summary, array $event, float $duration): null
    {
        self::accumulate($summary, 'worldBuilds', 'worldBuildMs', $duration);
        if (($event['reason'] ?? null) === 'initial') {
            self::accumulate($summary, 'initialWorldBuilds', 'initialWorldBuildMs', $duration);
        }
        return null;
    }

    /** @param array<string,mixed> $summary @param array<string,mixed> $event */
    private static function dirtyCheck(array &$summary, array $event, float $duration): null
    {
        $summary['dirtyChecks']++;
        $summary['dirtyCheckMs'] += $duration;
        if (($event['dirty'] ?? false) === true) {
            $summary['dirtyChecksDirty']++;
        }
        return null;
    }
}
