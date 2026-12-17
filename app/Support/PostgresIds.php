<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

class PostgresIds
{
    public const TABLES = [
        'scholars',
        'school_campus_course_curriculums',
        'list_programs',
        'location_barangays',
        'location_cities',
        'location_provinces',
        'location_regions',
        'school_campus_addresses',
        'school_campuses',
    ];

    public static function synchronize(string $table): void
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException('Unsupported sequence table.');
        }

        $connection = DB::connection('pgsql');
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('ID synchronization requires a transaction.');
        }
        $wrappedTable = $connection->getQueryGrammar()->wrapTable($table);

        $connection->statement(
            "LOCK TABLE {$wrappedTable} IN SHARE ROW EXCLUSIVE MODE"
        );
        $state = self::inspect($table);
        if ($state['needs_repair']) {
            // Never lower an existing counter or restart an empty table's sequence.
            $connection->select('SELECT setval(CAST(? AS regclass), ?, true)', [
                $state['sequence'], $state['max_id'],
            ]);
        }
    }

    public static function inspect(string $table): array
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException('Unsupported sequence table.');
        }
        $connection = DB::connection('pgsql');
        $wrappedTable = $connection->getQueryGrammar()->wrapTable($table);
        $tableState = $connection->selectOne(
            "SELECT MAX(id) AS max_id, pg_get_serial_sequence(?, 'id') AS sequence_name FROM {$wrappedTable}",
            [$table]
        );
        if ($tableState->max_id === null) {
            return ['max_id' => null, 'sequence' => $tableState->sequence_name, 'last_value' => null, 'needs_repair' => false];
        }
        if (! $tableState->sequence_name) {
            throw new RuntimeException('The table has no associated ID sequence.');
        }

        $sequence = $connection->getQueryGrammar()->wrapTable($tableState->sequence_name);
        $state = $connection->selectOne(
            "SELECT last_value, is_called, seqincrement, seqcache, seqcycle
            FROM {$sequence} CROSS JOIN pg_sequence
            WHERE seqrelid = CAST(? AS regclass)",
            [$tableState->sequence_name]
        );
        $needsRepair = $state->last_value < $tableState->max_id
            || ($state->last_value == $tableState->max_id && ! $state->is_called);
        if ($needsRepair && ($state->seqincrement != 1 || $state->seqcache != 1 || $state->seqcycle)) {
            throw new RuntimeException('This ID sequence requires manual review of its increment, cache, or cycling settings.');
        }

        return [
            'max_id' => $tableState->max_id,
            'sequence' => $tableState->sequence_name,
            'last_value' => $state->last_value,
            'needs_repair' => $needsRepair,
        ];
    }
}
