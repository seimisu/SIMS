<?php

namespace App\Services\Payroll;

use App\Models\PayrollBatch;
use App\Models\BatchRecipient;
use App\Models\Scholar;
use Carbon\Carbon;

class RecipientAssignment
{
    public function __construct(
        private readonly AllowanceRules $allowances,
        private readonly BatchAssignment $batches,
        private readonly ScholarEligibility $eligibility,
        private readonly PayrollStatus $statuses,
        private readonly ActivityLog $activities,
        private readonly SubmittedPayroll $revisions
    ) {}

    public function attachScholarsToBatch(
        PayrollBatch $batch,
        iterable $scholarIds,
        int $batchScholarLimit,
        array $ignoredDuplicateBatchIds = []
    ): array {
        $scholarIds = collect($scholarIds)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $ignoredDuplicateBatchIds = collect($ignoredDuplicateBatchIds)
            ->push($batch->id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $latestStatus = $this->statuses->currentBatchStatus($batch);
        $scholars = Scholar::with(['profile:scholar_id,birthdate', 'landbank:scholar_id,account_number'])
            ->whereIn('id', $scholarIds)
            ->get()
            ->keyBy('id');
        $sameTermRecipientScholarIds = BatchRecipient::whereIn('scholar_id', $scholarIds)
            ->whereNotIn('batch_id', $ignoredDuplicateBatchIds)
            ->whereHas('batch', function ($query) use ($batch) {
                $query->where('region', $batch->region)
                    ->where('school_year', $batch->school_year)
                    ->whereNull('deleted_at');

                $batch->term_id
                    ? $query->where('term_id', $batch->term_id)
                    : $query->where('academic_term', $batch->academic_term);
            })
            ->pluck('scholar_id')
            ->map(fn ($id) => (int) $id)
            ->flip();
        $standingsByScholar = $this->statuses->scholarshipStatusesByScholar($batch, $scholarIds);
        $allowanceDefaults = $this->allowances->visibleFixedDefaults();
        $allowanceTypeIds = $this->allowances->typeIds();
        $monthlyLiving = $allowanceDefaults['monthly_living'] ?? 0;
        $addedCount = 0;
        $attachedCount = 0;
        $attachedScholarIds = [];
        $remainingSlots = max(0, $batchScholarLimit - $this->batches->activeRecipientCount($batch));

        foreach ($scholarIds as $scholarId) {
            $scholar = $scholars->get($scholarId);

            if (! $scholar || $sameTermRecipientScholarIds->has($scholar->id)) {
                continue;
            }

            if (
                $remainingSlots <= 0
                && ! BatchRecipient::where('batch_id', $batch->id)
                    ->where('scholar_id', $scholar->id)
                    ->exists()
            ) {
                break;
            }

            $standing = $standingsByScholar->get($scholar->id);
            $recipientMonthlyLiving = $this->eligibility->isPartialAllowanceStanding($standing) ? $monthlyLiving / 2 : $monthlyLiving;
            $totalMonthlyLiving = $recipientMonthlyLiving * 5;
            $recipient = BatchRecipient::firstOrCreate(
                ['batch_id' => $batch->id, 'scholar_id' => $scholar->id],
                [
                    'account_no' => $scholar->landbank?->account_number,
                    'birthday' => $scholar->profile?->birthdate,
                    'period' => trim($batch->academic_term.' AY '.$batch->school_year),
                    'scholarship_status' => $standing,
                    'total_stipend' => $totalMonthlyLiving,
                    'learning_materials_amount' => $allowanceDefaults['connectivity'] ?? 0,
                    'clothing_amount' => $allowanceDefaults['clothing'] ?? 0,
                    'grand_total' => $totalMonthlyLiving + ($allowanceDefaults['connectivity'] ?? 0) + ($allowanceDefaults['clothing'] ?? 0),
                    'status' => 'pending',
                ]
            );

            if ($recipient->wasRecentlyCreated) {
                $addedCount++;
                $remainingSlots--;

                foreach (range(1, 5) as $month) {
                    $recipient->stipends()->create([
                        'month_no' => $month,
                        'month' => 'Month '.$month,
                        'amount' => $recipientMonthlyLiving,
                        'status' => 'pending',
                    ]);
                }

                foreach (['connectivity', 'clothing'] as $code) {
                    $amount = $allowanceDefaults[$code] ?? 0;

                    if ($amount > 0) {
                        $recipient->allowances()->create([
                            'allowance_type_id' => $allowanceTypeIds[$code] ?? null,
                            'classification' => $code,
                            'amount' => $amount,
                            'status' => 'pending',
                        ]);
                    }
                }
            }

            $attachedCount++;
            $attachedScholarIds[] = $scholar->id;
            $this->statuses->updateScholarTermPayrollStatus($batch, $scholar->id, $latestStatus);
        }

        return ['added' => $addedCount, 'attached' => $attachedCount, 'scholar_ids' => $attachedScholarIds];
    }

    public function moveMarkedRecipientsToNextBatch(PayrollBatch $sourceBatch, int $batchScholarLimit): int
    {
        $recipients = BatchRecipient::with(['stipends', 'withhelds', 'allowances'])
            ->where('batch_id', $sourceBatch->id)
            ->where(function ($query) {
                $query->where('is_for_removal_from_payroll', true)
                    ->orWhere('status', 'for_removal_from_payroll');
            })
            ->get();

        if ($recipients->isEmpty()) {
            return 0;
        }

        $scholarIds = $recipients
            ->pluck('scholar_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($scholarIds->isEmpty()) {
            return 0;
        }

        $targetBatch = $this->batches->acceptingBatch(
            $sourceBatch->region,
            $sourceBatch->school_year,
            $sourceBatch->term_id,
            $sourceBatch->academic_term,
            $batchScholarLimit,
            $sourceBatch->id
        ) ?? $this->batches->createAutoBatch(
            $sourceBatch->region,
            $sourceBatch->school_year,
            $sourceBatch->term_id,
            $sourceBatch->academic_term,
            'Payroll batch was auto-created for scholars removed from a returned payroll.'
        );
        $removalDetails = $this->revisions->forRemovalDetailsByScholar($sourceBatch);

        $result = $this->attachScholarsToBatch($targetBatch, $scholarIds, $batchScholarLimit, [$sourceBatch->id]);
        $attachedScholarIds = collect($result['scholar_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($attachedScholarIds->isEmpty()) {
            return 0;
        }

        $targetRecipientsByScholar = BatchRecipient::where('batch_id', $targetBatch->id)
            ->whereIn('scholar_id', $attachedScholarIds)
            ->get()
            ->keyBy(fn (BatchRecipient $recipient) => (int) $recipient->scholar_id);

        foreach ($recipients as $recipient) {
            if (! $attachedScholarIds->contains((int) $recipient->scholar_id)) {
                continue;
            }

            $targetRecipient = $targetRecipientsByScholar->get((int) $recipient->scholar_id);

            if (! $targetRecipient) {
                continue;
            }

            $details = $removalDetails->get((int) $recipient->scholar_id, []);

            $this->activities->log(
                $sourceBatch,
                'scholar_removed',
                $recipient,
                $recipient->status,
                null,
                $details['remarks'] ?? 'Scholar was removed from the returned payroll and moved to the next accepting payroll batch.',
                ['target_batch_id' => $targetBatch->id, 'target_batch_name' => $targetBatch->name]
            );

            $recipient->stipends()->delete();
            $recipient->withhelds()->delete();
            $recipient->allowances()->delete();
            $recipient->delete();

            $targetRecipient->update([
                'moved_from_batch_id' => $sourceBatch->id,
                'moved_from_batch_name' => $sourceBatch->name,
                'moved_from_reason' => $details['remarks'] ?? null,
                'moved_from_marked_by' => $details['created_by'] ?? null,
                'moved_from_marked_at' => isset($details['raw_created_at'])
                    ? Carbon::parse($details['raw_created_at'])
                    : null,
                'moved_notice_cleared_at' => null,
            ]);

            $this->activities->log(
                $targetBatch,
                'scholar_moved_from_returned_payroll',
                $targetRecipient,
                null,
                $targetRecipient->status,
                $details['remarks'] ?? "Scholar was moved from returned payroll {$sourceBatch->name}.",
                [
                    'source_batch_id' => $sourceBatch->id,
                    'source_batch_name' => $sourceBatch->name,
                    'marked_for_removal_by' => $details['created_by'] ?? null,
                    'marked_for_removal_at' => $details['created_at'] ?? null,
                ]
            );
        }

        return $attachedScholarIds->count();
    }
}
