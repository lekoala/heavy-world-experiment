<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use RuntimeException;

/**
 * Experiment-local restoration of a Moving World reference artifact into a
 * validation worker schema. The artifact schema remains read-only; mutable
 * rows and logical next sequence positions are copied into the worker schema.
 */
final class ReferenceArtifactRestore
{
    /** @var list<string> */
    private const array INSERT_ORDER = [
        'categories',
        'products',
        'warehouses',
        'stock_levels',
        'customers',
        'orders',
        'order_lines',
        'stock_movements',
        'payments',
    ];

    public static function restore(WorldSchema $worker, string $artifactSchema): void
    {
        if (!preg_match('/^[a-z0-9_]+$/', $artifactSchema)) {
            throw new RuntimeException('Invalid reference artifact schema name');
        }
        foreach (self::INSERT_ORDER as $table) {
            $columns = self::commonColumns($worker, $artifactSchema, $table);
            if ($columns === []) {
                throw new RuntimeException('Reference artifact has no restorable columns for ' . $table);
            }
            $columnSql = implode(', ', array_map(self::quoteIdent(...), $columns));
            $worker->db->execute(
                'INSERT INTO ' . self::quoteIdent($table) . ' (' . $columnSql . ') OVERRIDING SYSTEM VALUE '
                . 'SELECT ' . $columnSql . ' FROM ' . self::quoteIdent($artifactSchema) . '.' . self::quoteIdent('mwref_' . $table),
            );
        }

        $sequences = $worker->db->fetchAll(
            'SELECT sequence_name, restart_value FROM ' . self::quoteIdent($artifactSchema) . '.mw_reference_sequences ORDER BY sequence_name',
        );
        foreach ($sequences as $row) {
            $sequence = (string) $row['sequence_name'];
            if (!preg_match('/^[a-z0-9_]+$/', $sequence)) {
                throw new RuntimeException('Invalid sequence name in reference artifact');
            }
            $worker->db->execute(
                'ALTER SEQUENCE ' . self::quoteIdent($worker->schema) . '.' . self::quoteIdent($sequence)
                . ' RESTART WITH ' . (int) $row['restart_value'],
            );
        }
    }

    /** @return list<string> */
    private static function commonColumns(WorldSchema $worker, string $artifactSchema, string $table): array
    {
        $target = self::columns($worker, $worker->schema, $table);
        $source = self::columns($worker, $artifactSchema, 'mwref_' . $table);
        $sourceByName = array_fill_keys($source, true);
        return array_values(array_filter($target, static fn (string $column): bool => isset($sourceByName[$column])));
    }

    /** @return list<string> */
    private static function columns(WorldSchema $worker, string $schema, string $table): array
    {
        $rows = $worker->db->fetchAll(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
            [$schema, $table],
        );
        return array_map(static fn (array $row): string => (string) $row['column_name'], $rows);
    }

    private static function quoteIdent(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
