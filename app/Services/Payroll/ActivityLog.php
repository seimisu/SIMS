<?php

namespace App\Services\Payroll;

use App\Models\PayrollBatch;
use App\Models\BatchRecipient;
use App\Models\PayrollBatchActivityLog;
use App\Services\Access\UserPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class ActivityLog
{
    public function log(
        PayrollBatch $batch,
        string $action,
        ?BatchRecipient $recipient = null,
        ?string $oldStatus = null,
        ?string $newStatus = null,
        ?string $remarks = null,
        array $metadata = []
    ): void {
        PayrollBatchActivityLog::create([
            'batch_id' => $batch->id,
            'batch_recipient_id' => $recipient?->id,
            'scholar_id' => $recipient?->scholar_id,
            'action' => $action,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'remarks' => $remarks,
            'metadata' => $metadata ?: null,
            'created_by' => Auth::user()?->profile?->fullname,
        ]);
    }

    public function visibleLogs(PayrollBatch $batch)
    {
        $user = Auth::user();
        $permissions = app(UserPermissions::class);

        $query = $batch->activityLogs()
            ->with('scholar.profile:scholar_id,fname,mname,lname,suffix')
            ->orderBy('created_at', 'desc');

        if ($permissions->isAdministrator($user)) {
            return $query->limit(25)->get();
        }

        if ($permissions->isRegionalRole($user)) {
            $query->whereIn('action', [
                'batch_created',
                'scholars_added',
                'scholar_moved_from_returned_payroll',
                'payroll_saved',
                'payroll_submitted',
                'payroll_verified',
                'payroll_returned',
                'payroll_month_credited',
                'payroll_allowances_credited',
                'scholar_removed',
            ]);
        } elseif ($permissions->isScholarshipReviewer($user)) {
            $query->whereIn('action', [
                'payroll_submitted',
                'payroll_verified',
                'payroll_returned',
                'payroll_approved',
                'scholar_marked_for_removal',
                'scholar_moved_from_returned_payroll',
                'scholar_removal_cancelled',
            ]);
        } elseif ($permissions->isCashier($user)) {
            $query->whereIn('action', [
                'payroll_approved',
                'payroll_month_credited',
                'payroll_allowances_credited',
            ]);
        }

        return $query->limit(25)->get();
    }

    public function label(string $action): string
    {
        return match ($action) {
            'batch_created' => 'Batch created',
            'scholars_added' => 'Scholars added',
            'payroll_saved' => 'Payroll saved',
            'payroll_submitted' => 'Payroll submitted',
            'payroll_verified' => 'Payroll verified by scholarship staff',
            'payroll_approved' => 'Payroll approved',
            'payroll_imported' => 'Historical payroll imported',
            'payroll_returned' => 'Payroll returned',
            'payroll_month_credited' => 'Payroll month deposit',
            'payroll_allowances_credited' => 'Payroll allowance deposits',
            'scholar_marked_for_removal' => 'Scholar marked for removal',
            'scholar_moved_from_returned_payroll' => 'Scholar moved from returned payroll',
            'scholar_removal_cancelled' => 'Scholar removal cancelled',
            'scholar_removed' => 'Scholar removed from draft payroll',
            default => Str::of($action)->replace('_', ' ')->headline()->toString(),
        };
    }
}
