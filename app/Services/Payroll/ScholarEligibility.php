<?php

namespace App\Services\Payroll;

use App\Models\PayrollBatch;
use App\Models\Status;
use App\Models\Scholar;
use App\Services\Scholar\ScholarStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ScholarEligibility
{
    public function __construct(private readonly PayrollStatus $payrollStatuses) {}

    public function isPartialAllowanceStanding(?string $standing): bool
    {
        return Str::lower(trim((string) $standing)) === 'continue with partial allowance';
    }

    public function standingForBatch(PayrollBatch $batch, int $scholarId): ?string
    {
        $termIds = $this->payrollStatuses
            ->scholarTermRowsQuery($batch, [$scholarId])
            ->pluck('id');

        if ($termIds->isEmpty()) {
            return null;
        }

        return DB::connection('scholars')
            ->table('scholar_processes')
            ->whereIn('term_record_id', $termIds)
            ->value('scholarship_status');
    }

    public function canJoinPayroll(Scholar $scholar): bool
    {
        $eligibleStatusNames = ScholarStatus::ELIGIBLE_FOR_PAYROLL;
        $eligibleStatusIds = Status::where('type', 'scholar')
            ->whereIn(DB::raw('UPPER(name)'), $eligibleStatusNames)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return in_array((int) $scholar->status_id, $eligibleStatusIds, true)
            || in_array(Str::upper(trim($scholar->academic_status ?? '')), $eligibleStatusNames, true);
    }
}
