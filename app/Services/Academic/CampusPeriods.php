<?php

namespace App\Services\Academic;

use App\Models\Campus;
use App\Models\CampusSemester;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CampusPeriods
{
    public function create(Campus $campus, array $data, int $userId): CampusSemester
    {
        return DB::transaction(function () use ($campus, $data, $userId) {
            $status = $data['status'] ?? CampusSemester::STATUS_DRAFT;

            if ($status === CampusSemester::STATUS_OPEN) {
                $this->closeCurrentPeriod($campus, $userId);
            }

            return $campus->semesters()->create([
                'semester_id' => $data['semesterId'],
                'school_year' => $data['schoolYear'],
                'submission_date' => $data['submissionDate'],
                'status' => $status,
                'opened_at' => $status === CampusSemester::STATUS_OPEN ? now() : null,
                'opened_by' => $status === CampusSemester::STATUS_OPEN ? $userId : null,
                'is_active' => true,
                'is_delete' => false,
            ]);
        });
    }

    public function changeStatus(
        CampusSemester $period,
        string $status,
        int $userId
    ): CampusSemester {
        if (! in_array($status, [CampusSemester::STATUS_OPEN, CampusSemester::STATUS_CLOSED], true)) {
            throw ValidationException::withMessages(['status' => 'The academic period status is invalid.']);
        }

        return DB::transaction(function () use ($period, $status, $userId) {
            if ($status === CampusSemester::STATUS_OPEN) {
                $this->closeCurrentPeriod($period->campus, $userId, $period->id);
                $period->update([
                    'status' => CampusSemester::STATUS_OPEN,
                    'opened_at' => now(),
                    'opened_by' => $userId,
                    'closed_at' => null,
                    'closed_by' => null,
                    'is_active' => true,
                ]);
            } else {
                $period->update([
                    'status' => CampusSemester::STATUS_CLOSED,
                    'closed_at' => now(),
                    'closed_by' => $userId,
                ]);
            }

            return $period->refresh();
        });
    }

    private function closeCurrentPeriod(Campus $campus, int $userId, ?int $exceptId = null): void
    {
        $campus->semesters()
            ->open()
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->update([
                'status' => CampusSemester::STATUS_CLOSED,
                'closed_at' => now(),
                'closed_by' => $userId,
            ]);
    }
}
