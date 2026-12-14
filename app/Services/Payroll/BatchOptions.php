<?php

namespace App\Services\Payroll;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BatchOptions
{
    public function academicYearOptions()
    {
        $years = collect();

        foreach (['scholar_term_records', 'term_records'] as $table) {
            if (! Schema::connection('pgsql')->hasTable($table)) {
                continue;
            }

            if (! Schema::connection('pgsql')->hasColumn($table, 'academic_year')
                || ! Schema::connection('pgsql')->hasColumn($table, 'verification_status')
            ) {
                continue;
            }

            $years = $years->merge(
                DB::connection('pgsql')
                    ->table($table)
                    ->whereRaw('LOWER(verification_status) = ?', ['approved'])
                    ->whereNotNull('academic_year')
                    ->pluck('academic_year')
            );
        }

        return $years
            ->filter(fn ($year) => is_string($year) && preg_match('/^\d{4}-\d{4}$/', trim($year)))
            ->map(fn ($year) => trim($year))
            ->unique()
            ->sortByDesc(fn ($year) => (int) Str::before($year, '-'))
            ->take(5)
            ->values()
            ->map(fn ($year) => [
                'id' => $year,
                'name' => $year,
            ]);
    }

    public function statusOptions(): array
    {
        return [
            ['id' => 'draft', 'name' => 'Draft'],
            ['id' => 'submitted_payroll', 'name' => 'Submitted Payroll'],
            ['id' => 'verified_payroll', 'name' => 'For Verification'],
            ['id' => 'rejected_payroll', 'name' => 'Returned Payroll'],
            ['id' => 'approved_payroll', 'name' => 'Approved Payroll'],
        ];
    }

    public function inputArrayValue(mixed $value, string $key = 'name'): mixed
    {
        if (is_array($value)) {
            return $value[$key] ?? $value['name'] ?? $value['id'] ?? null;
        }

        return $value;
    }
}
