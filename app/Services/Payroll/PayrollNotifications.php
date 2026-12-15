<?php

namespace App\Services\Payroll;

use App\Models\PayrollBatch;
use App\Services\Notifications\UserAlerts;

class PayrollNotifications
{
    public function __construct(private readonly UserAlerts $notifications) {}

    public function sendStatusChange(PayrollBatch $batch, string $status): void
    {
        $batchName = $batch->name ?: 'Payroll batch #'.$batch->id;

        if ($status === 'submitted_payroll') {
            $this->notifications->notifyScholarshipStaff(
                'payroll_submitted',
                'Payroll submitted',
                "{$batchName} was submitted for review.",
                '/stipends',
                'batches',
                $batch->id
            );
        }

        if ($status === 'verified_payroll') {
            $this->notifications->notifyScholarshipCoordinators(
                'payroll_verified',
                'Payroll ready for final verification',
                "{$batchName} was verified by scholarship staff.",
                '/stipends',
                'batches',
                $batch->id
            );
        }

        if ($status === 'approved_payroll') {
            $this->notifications->notifyRegionalPayrollResult(
                (string) $batch->region,
                'payroll_approved',
                'Payroll approved',
                "{$batchName} was approved.",
                '/stipends',
                'batches',
                $batch->id
            );

            $this->notifications->notifyCashiers(
                'payroll_ready_for_crediting',
                'Payroll ready for deposit',
                "{$batchName} was approved and is ready for monthly deposit.",
                '/cashier/credits',
                'batches',
                $batch->id
            );
        }

        if ($status === 'rejected_payroll') {
            $this->notifications->notifyRegionalPayrollResult(
                (string) $batch->region,
                'payroll_returned',
                'Payroll returned',
                "{$batchName} was returned for revision.",
                '/stipends',
                'batches',
                $batch->id
            );
        }
    }
}
