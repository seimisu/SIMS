<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WriteGuard
{
    public static function transaction(string $key, Closure $callback): mixed
    {
        return DB::connection('pgsql')->transaction(function ($connection) use ($key, $callback) {
            // Released automatically on commit or rollback; shared across app workers.
            $lock = $connection->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', [$key]);
            if (! $lock->acquired) {
                throw ValidationException::withMessages([
                    'import' => 'This operation is already being processed. Please wait and try again.',
                ]);
            }

            return $callback();
        });
    }
}
