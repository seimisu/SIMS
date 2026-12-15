<?php

namespace App\Services\Payroll;

use App\Models\PayrollBatch;
use Illuminate\Support\Str;

class BatchAssignment
{
    public function __construct(
        private readonly ActivityLog $activities,
        private readonly BatchNaming $names
    ) {}

    public function acceptingBatch(
        string $region,
        string $academicYear,
        int|string|null $termId,
        ?string $termName,
        int $batchScholarLimit,
        ?int $excludeBatchId = null
    ): ?PayrollBatch {
        return PayrollBatch::query()
            ->whereNull('deleted_at')
            ->where('school_year', $academicYear)
            ->where('region', $region)
            ->where('status', 'draft')
            ->when($excludeBatchId, fn ($query) => $query->where('id', '!=', $excludeBatchId))
            ->when($termId, fn ($query) => $query->where('term_id', $termId), function ($query) use ($termName) {
                $query->whereRaw('LOWER(academic_term) = ?', [Str::lower($termName)]);
            })
            ->whereRaw(
                '(SELECT COUNT(*) FROM batch_recipients WHERE batch_recipients.batch_id = batches.id) < ?',
                [$batchScholarLimit]
            )
            ->orderByDesc('created_at')
            ->first();
    }

    public function activeRecipientCount(PayrollBatch $batch): int
    {
        return $batch->recipients()->count();
    }

    public function createAutoBatch(
        string $region,
        string $academicYear,
        int|string|null $termId,
        ?string $termName,
        string $remarks
    ): PayrollBatch {
        $batchNo = $this->names->nextBatchNumber($region, $academicYear, $termId, $termName);
        $batch = PayrollBatch::create([
            'region' => $region,
            'academic_term' => $termName,
            'term_id' => $termId,
            'school_year' => $academicYear,
            'name' => $this->names->batchName($region, $termName, $academicYear, $batchNo),
            'status' => 'draft',
        ]);

        $batch->logs()->create([
            'status' => 'draft',
            'action_by' => $region,
        ]);

        $this->activities->log($batch, 'batch_created', remarks: $remarks);

        return $batch;
    }
}
