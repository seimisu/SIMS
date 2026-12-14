<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PostgresSequenceSynchronizer
{
    private const TABLES = [
        'scholars',
        'school_campus_course_curriculums',
    ];

    public static function synchronize(string $table): void
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException('Unsupported sequence table.');
        }

        $connection = DB::connection('pgsql');
        $wrappedTable = $connection->getQueryGrammar()->wrapTable($table);

        $connection->statement(
            "LOCK TABLE {$wrappedTable} IN SHARE ROW EXCLUSIVE MODE"
        );
        $connection->select(
            "SELECT setval(
                pg_get_serial_sequence(?, 'id'),
                COALESCE(MAX(id), 1),
                MAX(id) IS NOT NULL
            )
            FROM {$wrappedTable}",
            [$table]
        );
    }
}
