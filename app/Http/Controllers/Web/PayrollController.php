<?php

namespace App\Http\Controllers\Web;

use App\Exports\PayrollExport;
use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\BatchRecipient;
use App\Models\PayrollBatch;
use App\Models\PayrollBatchRevision;
use App\Models\Reference;
use App\Models\Scholar;
use App\Models\ScholarTerm;
use App\Services\Access\UserPermissions;
use App\Services\Payroll\ActivityLog;
use App\Services\Payroll\AllowanceRules;
use App\Services\Payroll\BatchAssignment;
use App\Services\Payroll\BatchNaming;
use App\Services\Payroll\BatchOptions;
use App\Services\Payroll\HistoricalImport;
use App\Services\Payroll\PayrollDeletion;
use App\Services\Payroll\PayrollNotifications;
use App\Services\Payroll\PayrollStatus;
use App\Services\Payroll\RecipientAmounts;
use App\Services\Payroll\RecipientAssignment;
use App\Services\Payroll\RecipientDetails;
use App\Services\Payroll\RecipientRemoval;
use App\Services\Payroll\ScholarEligibility;
use App\Services\Payroll\SignatoryOptions;
use App\Services\Payroll\StipendCredit;
use App\Services\Payroll\SubmittedPayroll;
use App\Support\FileHash;
use App\Support\WriteGuard;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Vinkla\Hashids\Facades\Hashids;

class PayrollController extends Controller
{
    private const BATCH_SCHOLAR_LIMIT = 300;

    private function permissions(): UserPermissions
    {
        return app(UserPermissions::class);
    }

    private function payrollStatuses(): PayrollStatus
    {
        return app(PayrollStatus::class);
    }

    private function payrollActivities(): ActivityLog
    {
        return app(ActivityLog::class);
    }

    private function payrollNames(): BatchNaming
    {
        return app(BatchNaming::class);
    }

    private function payrollOptions(): BatchOptions
    {
        return app(BatchOptions::class);
    }

    private function payrollBatches(): BatchAssignment
    {
        return app(BatchAssignment::class);
    }

    private function payrollAllowances(): AllowanceRules
    {
        return app(AllowanceRules::class);
    }

    private function payrollSignatoryService(): SignatoryOptions
    {
        return app(SignatoryOptions::class);
    }

    private function payrollEligibility(): ScholarEligibility
    {
        return app(ScholarEligibility::class);
    }

    private function historicalPayrollImports(): HistoricalImport
    {
        return app(HistoricalImport::class);
    }

    private function payrollRevisions(): SubmittedPayroll
    {
        return app(SubmittedPayroll::class);
    }

    private function payrollNotifications(): PayrollNotifications
    {
        return app(PayrollNotifications::class);
    }

    private function payrollRecipientsService(): RecipientDetails
    {
        return app(RecipientDetails::class);
    }

    private function payrollRecipientAttachments(): RecipientAssignment
    {
        return app(RecipientAssignment::class);
    }

    private function payrollSaves(): RecipientAmounts
    {
        return app(RecipientAmounts::class);
    }

    private function payrollDeletions(): PayrollDeletion
    {
        return app(PayrollDeletion::class);
    }

    private function payrollRecipientRemovals(): RecipientRemoval
    {
        return app(RecipientRemoval::class);
    }

    private function logPayrollActivity(
        PayrollBatch $batch,
        string $action,
        ?BatchRecipient $recipient = null,
        ?string $oldStatus = null,
        ?string $newStatus = null,
        ?string $remarks = null,
        array $metadata = []
    ): void {
        $this->payrollActivities()->log($batch, $action, $recipient, $oldStatus, $newStatus, $remarks, $metadata);
    }

    private function actorName(): ?string
    {
        return Auth::user()?->profile?->fullname;
    }

    private function latestSubmittedRevision(PayrollBatch $batch): ?PayrollBatchRevision
    {
        return $this->payrollRevisions()->latestSubmitted($batch);
    }

    private function shouldShowSubmittedSnapshot(PayrollBatch $batch, string $status): bool
    {
        return $this->payrollRevisions()->shouldShowSubmittedSnapshot($status);
    }

    private function submittedRevisionRecipients(PayrollBatch $batch, PayrollBatchRevision $revision)
    {
        return $this->payrollRevisions()->submittedRecipients($batch, $revision);
    }

    private function visiblePayrollActivityLogs(PayrollBatch $batch)
    {
        return $this->payrollActivities()->visibleLogs($batch);
    }

    private function payrollBatchName(array|string|null $region, ?string $term, ?string $academicYear, string|int|null $batch): string
    {
        return $this->payrollNames()->batchName($region, $term, $academicYear, $batch);
    }

    private function acceptingBatch(
        string $region,
        string $academicYear,
        int|string|null $termId,
        ?string $termName,
        ?int $excludeBatchId = null
    ): ?PayrollBatch {
        return $this->payrollBatches()->acceptingBatch($region, $academicYear, $termId, $termName, self::BATCH_SCHOLAR_LIMIT, $excludeBatchId);
    }

    private function createAutoBatch(
        string $region,
        string $academicYear,
        int|string|null $termId,
        ?string $termName,
        string $remarks = 'Payroll batch was auto-created.'
    ): PayrollBatch {
        return $this->payrollBatches()->createAutoBatch($region, $academicYear, $termId, $termName, $remarks);
    }

    private function canScholarJoinPayroll(Scholar $scholar): bool
    {
        return $this->payrollEligibility()->canJoinPayroll($scholar);
    }

    public function autoAttachApprovedTerm(ScholarTerm $term): ?PayrollBatch
    {
        $term->loadMissing([
            'term:id,name',
            'scholar.status:id,name',
            'schoolInfo.campus.agency:id,name',
        ]);

        $scholar = $term->scholar;
        $region = $term->schoolInfo?->campus?->agency?->name;
        $termName = $term->term?->name;

        if (! $scholar || ! $region || ! $term->academic_year || (! $term->term_id && ! $termName) || ! $this->canScholarJoinPayroll($scholar)) {
            return null;
        }

        $batch = $this->acceptingBatch($region, $term->academic_year, $term->term_id, $termName)
            ?? $this->createAutoBatch(
                $region,
                $term->academic_year,
                $term->term_id,
                $termName,
                'Payroll batch was auto-created by grade validation.'
            );

        $result = $this->attachScholarsToBatch($batch, [$scholar->id]);

        if ($result['attached'] > 0) {
            $this->logPayrollActivity(
                $batch,
                'scholars_added',
                remarks: '1 scholar was auto-attached after grade validation.',
                metadata: ['source' => 'grade_validation', 'term_record_id' => $term->id]
            );
        }

        return $batch;
    }

    public function index(Request $request): Response
    {
        $user = Auth::user();
        $permissions = $this->permissions();

        abort_unless($permissions->can($user, 'payroll.view'), 403, 'Unauthorized');

        $batchRegion = $this->inputArrayValue($request->input('region'));
        $batchTerm = $request->input('term_id');
        $batchTermName = $request->input('term_name');
        $batchAcademicYear = $this->inputArrayValue($request->input('academic_year'));
        $batchStatus = $this->inputArrayValue($request->input('status'));
        $search = Str::lower($request->input('search'));

        return Inertia::render('Web/stipendPage', [
            'payrollPermissions' => fn () => [
                'regionLocked' => $permissions->shouldScopeToRegion($user),
                'canImportHistorical' => $permissions->can($user, 'payroll.update'),
            ],
            'agencyOption' => fn () => Agency::where('is_active', true)
                ->where('is_delete', false)
                ->when($permissions->shouldScopeToRegion($user), function ($query) use ($user) {
                    $query->whereKey($user->profile?->agency_id);
                })
                ->get()
                ->map(function ($role) {
                    return [
                        'id' => $role->id,
                        'name' => $role->name,
                        'slug' => $role->slug,
                        'region_code' => $role->region_code,
                    ];
                }),
            'termOptions' => fn () => Reference::where('is_active', true)
                ->where('is_delete', false)
                ->whereRaw("TRIM(type) = 'Term'")
                ->orderBy('classification')
                ->orderBy('id')
                ->get()
                ->map(fn ($term) => [
                    'id' => $term->id,
                    'name' => trim($term->classification.' - '.$term->name),
                    'term_name' => $term->name,
                ]),
            'academicYearOptions' => fn () => $this->academicYearOptions(),
            'statusOptions' => fn () => $this->batchStatusOptions(),
            'batchFilters' => fn () => [
                'region' => $batchRegion,
                'term_id' => $batchTerm,
                'term_name' => $batchTermName,
                'academic_year' => $batchAcademicYear,
                'status' => $batchStatus,
            ],
            'batches' => fn () => PayrollBatch::whereNull('deleted_at')
                ->when($permissions->shouldScopeToRegion($user), function ($query) use ($permissions, $user) {
                    $query->where('region', $permissions->agencyNameFor($user) ?? '');
                })
                ->when($batchRegion, function ($query) use ($batchRegion) {
                    $query->where('region', $batchRegion);
                })
                ->when($search, function ($query) use ($search) {
                    $query->where(function ($query) use ($search) {
                        $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                            ->orWhereRaw('LOWER(region) LIKE ?', ["%{$search}%"]);
                    });
                })
                ->when($batchTerm || $batchTermName, function ($query) use ($batchTerm, $batchTermName) {
                    $query->where(function ($query) use ($batchTerm, $batchTermName) {
                        if (is_numeric($batchTerm)) {
                            $query->where('term_id', $batchTerm);
                        }

                        if ($batchTermName) {
                            $query->orWhereRaw('LOWER(academic_term) = ?', [Str::lower($batchTermName)]);
                        }
                    });
                })
                ->when($batchAcademicYear, function ($query) use ($batchAcademicYear) {
                    $query->where('school_year', $batchAcademicYear);
                })
                ->when($batchStatus, function ($query) use ($batchStatus) {
                    $query->where('status', $batchStatus);
                })
                ->when($permissions->isScholarshipReviewer($user), function ($query) {
                    $query->whereIn('status', ['submitted_payroll', 'verified_payroll', 'rejected_payroll', 'approved_payroll']);
                })
                ->with([
                    'latestLog',
                    'monthlyCredits',
                ])
                ->withCount([
                    'recipients as scholars_count' => fn ($query) => $query
                        ->where(function ($query) {
                            $query->where('is_for_removal_from_payroll', false)
                                ->orWhereNull('is_for_removal_from_payroll');
                        })
                        ->where('status', '!=', 'for_removal_from_payroll'),
                ])
                ->orderByDesc('updated_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(10)
                ->withQueryString()
                ->through(fn ($q) => [
                    'id' => Hashids::encode($q->id),
                    'name' => $q->name,
                    'region' => $q->region,
                    'term' => $q->academic_term,
                    'sy' => $q->school_year,
                    'scholars_count' => $q->scholars_count,
                    'scholars_limit' => self::BATCH_SCHOLAR_LIMIT,
                    'user' => $q->latestLog?->action_by,
                    'created_at' => $q->latestLog?->created_at
                        ? Carbon::parse($q->latestLog->created_at)->format('M d, Y | h:i a')
                        : null,
                    'remarks' => $q->latestLog?->remarks,
                    'status' => $this->payrollStatuses()->currentBatchStatus($q),
                    'credit_summary' => $this->creditSummary($q),
                    'monthly_credits' => $this->creditRowsForList($q),
                    'requires_export_before_submit' => $this->requiresExportBeforeSubmit($q),
                    'source' => $q->source,
                    'is_historical' => (bool) $q->is_historical,
                    'permissions' => $permissions->payrollBatchPermissions($user, $q, $this->payrollStatuses()->currentBatchStatus($q)),
                ]),
            'details' => fn () => request('id')
                ? $this->batchDetails(request('id'))
                : null,
            'payrollRecipients' => fn () => request('id')
                ? $this->payrollRecipients(request('id'))
                : null,
            'allowanceLimits' => fn () => request('id')
                ? $this->allowanceLimits()
                : [],
            'signatoryOptions' => fn () => request('id')
                ? $this->payrollSignatoryOptions()
                : [],
        ]);
    }

    private function academicYearOptions()
    {
        return $this->payrollOptions()->academicYearOptions();
    }

    private function batchStatusOptions(): array
    {
        return $this->payrollOptions()->statusOptions();
    }

    private function inputArrayValue(mixed $value, string $key = 'name'): mixed
    {
        return $this->payrollOptions()->inputArrayValue($value, $key);
    }

    private function allowanceLimits()
    {
        return $this->payrollAllowances()->limits();
    }

    private function payrollSignatoryOptions()
    {
        return $this->payrollSignatoryService()->options();
    }

    private function payrollSignatory(int|string|null $id): ?array
    {
        return $this->payrollSignatoryService()->find($id);
    }

    private function payrollSignatories(array $ids): array
    {
        return $this->payrollSignatoryService()->findMany($ids);
    }

    private function enforceAllowanceMaximums(array $recipients): void
    {
        $this->payrollAllowances()->enforceMaximums($recipients);
    }

    private function batchDetails(string $hashId): ?array
    {
        $batchId = Hashids::decode($hashId)[0] ?? 0;
        $hasPayrollFileColumns = Schema::hasColumn('batches_logs', 'payroll_file_path')
            && Schema::hasColumn('batches_logs', 'payroll_file_name');
        $logColumns = ['id', 'batch_id', 'status', 'remarks', 'action_by', 'created_at'];

        if ($hasPayrollFileColumns) {
            $logColumns = array_merge($logColumns, ['payroll_file_path', 'payroll_file_name']);
        }

        $batch = PayrollBatch::select(
            'id',
            'name',
            'region',
            'academic_term',
            'term_id',
            'school_year',
            'status',
            'generated_excel_path',
            'generated_excel_name',
            'generated_excel_at',
            'source',
            'is_historical',
        )
            ->whereId($batchId)
            ->first();

        if (! $batch) {
            return null;
        }

        $latestLog = $batch->logs()
            ->select($logColumns)
            ->latest('created_at')
            ->first();
        $status = $this->payrollStatuses()->currentBatchStatus($batch);
        $showingSubmittedSnapshot = $this->shouldShowSubmittedSnapshot($batch, $status)
            && (bool) $this->latestSubmittedRevision($batch);
        $latestPayrollFile = $hasPayrollFileColumns
            ? $batch->logs()
                ->select($logColumns)
                ->whereNotNull('payroll_file_path')
                ->latest('created_at')
                ->first()
            : null;
        $permissions = $this->permissions()->payrollBatchPermissions(Auth::user(), $batch, $status);

        if (! $permissions['canView']) {
            return null;
        }

        $activityLogs = $this->visiblePayrollActivityLogs($batch);
        $monthlyCredits = $permissions['canViewCredits'] && $status === 'approved_payroll'
            ? app(StipendCredit::class)->rowsForBatch($batch)
            : collect();

        return [
            'id' => Hashids::encode($batch->id),
            'name' => $batch->name,
            'region' => $batch->region,
            'term' => $batch->academic_term,
            'term_id' => $batch->term_id,
            'school_year' => $batch->school_year,
            'status' => $status,
            'showing_submitted_snapshot' => $showingSubmittedSnapshot,
            'remarks' => $latestLog?->remarks,
            'remarks_by' => $latestLog?->action_by,
            'remarks_at' => $latestLog?->created_at
                ? Carbon::parse($latestLog->created_at)->format('M d, Y | h:i a')
                : null,
            'payroll_file' => $latestPayrollFile ? [
                'name' => $latestPayrollFile->payroll_file_name,
                'url' => route('private.payroll', ['batch' => Hashids::encode($batch->id), 'file' => $latestPayrollFile->id]),
                'uploaded_by' => $latestPayrollFile->action_by,
                'uploaded_at' => $latestPayrollFile->created_at
                    ? Carbon::parse($latestPayrollFile->created_at)->format('M d, Y | h:i a')
                    : null,
            ] : null,
            'generated_excel_file' => $batch->generated_excel_path ? [
                'name' => $batch->generated_excel_name ?: 'Generated payroll Excel',
                'url' => route('private.payroll', ['batch' => Hashids::encode($batch->id), 'file' => 'excel']),
                'generated_at' => $batch->generated_excel_at
                    ? Carbon::parse($batch->generated_excel_at)->format('M d, Y | h:i a')
                    : null,
            ] : null,
            'requires_export_before_submit' => $this->requiresExportBeforeSubmit($batch),
            'activity_logs' => $activityLogs->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'label' => $this->payrollActivityLabel($log->action),
                'old_status' => $log->old_status,
                'new_status' => $log->new_status,
                'remarks' => $log->remarks,
                'created_by' => $log->created_by,
                'created_at' => $log->created_at
                    ? Carbon::parse($log->created_at)->format('M d, Y | h:i a')
                    : null,
                'scholar_name' => $log->scholar ? trim(collect([
                    $log->scholar?->profile?->lname,
                    $log->scholar?->profile?->fname,
                    $log->scholar?->profile?->mname,
                    $log->scholar?->profile?->suffix,
                ])->filter()->join(' ')) : null,
                'metadata' => $log->metadata,
            ]),
            'monthly_credits' => $monthlyCredits,
            'is_editable' => $permissions['canEdit'],
            'permissions' => $permissions,
        ];
    }

    private function creditSummary(PayrollBatch $batch): array
    {
        $creditService = app(StipendCredit::class);

        if (! $creditService->isCreditEligible($batch)) {
            return [
                'credited' => 0,
                'total' => 0,
            ];
        }

        $credits = $batch->relationLoaded('monthlyCredits')
            ? $batch->monthlyCredits
            : $batch->monthlyCredits()->get();

        return [
            'credited' => $credits->where('status', 'credited')->count(),
            'total' => 5,
        ];
    }

    private function creditRowsForList(PayrollBatch $batch)
    {
        $status = $this->payrollStatuses()->currentBatchStatus($batch);

        if ($status !== 'approved_payroll') {
            return collect();
        }

        return app(StipendCredit::class)->rowsForBatch($batch);
    }

    private function payrollActivityLabel(string $action): string
    {
        return $this->payrollActivities()->label($action);
    }

    private function requiresExportBeforeSubmit(PayrollBatch $batch): bool
    {
        if (! in_array($this->payrollStatuses()->currentBatchStatus($batch), ['draft', 'rejected_payroll'], true)) {
            return false;
        }

        $latestStatusChangeAt = $batch->logs()
            ->whereIn('status', ['draft', 'submitted_payroll', 'rejected_payroll', 'approved_payroll'])
            ->latest('created_at')
            ->value('created_at') ?? $batch->created_at;

        $latestExportAt = $batch->logs()
            ->where('status', 'exported_payroll')
            ->latest('created_at')
            ->value('created_at') ?? $batch->generated_excel_at;

        if (! $latestExportAt) {
            return true;
        }

        return Carbon::parse($latestExportAt)->lessThan(Carbon::parse($latestStatusChangeAt));
    }

    private function payrollRecipients(string $hashId)
    {
        $batchId = Hashids::decode($hashId)[0] ?? 0;
        $batch = PayrollBatch::find($batchId);

        if (! $batch) {
            return collect();
        }

        $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);
        $batchPermissions = $this->permissions()->payrollBatchPermissions(
            Auth::user(),
            $batch,
            $latestStatus
        );

        if (! $batchPermissions['canView']) {
            return collect();
        }

        if ($this->shouldShowSubmittedSnapshot($batch, $latestStatus)) {
            $revision = $this->latestSubmittedRevision($batch);

            if ($revision) {
                return $this->submittedRevisionRecipients($batch, $revision);
            }
        }

        return $this->livePayrollRecipients($batch);
    }

    private function livePayrollRecipients(PayrollBatch $batch)
    {
        return $this->payrollRecipientsService()->liveRows($batch);
    }

    private function payrollExportPayload(string $id): array
    {
        $batchId = Hashids::decode($id)[0] ?? 0;
        $batch = PayrollBatch::with([
            'logs' => fn ($q) => $q
                ->select('id', 'batch_id', 'status', 'remarks', 'action_by', 'created_at')
                ->orderBy('created_at', 'desc'),
            'recipients.scholar.profile:scholar_id,fname,mname,lname,suffix,email,birthdate',
            'recipients.scholar.program:id,name',
            'recipients.scholar.schoolInfo' => fn ($q) => $q
                ->select('id', 'scholar_id', 'campus_id')
                ->latest('id')
                ->with('campus:id,name,generated_name,agency_id'),
            'recipients.stipends' => fn ($q) => $q->orderBy('month_no'),
            'recipients.withhelds' => fn ($q) => $q->orderBy('month_no'),
            'recipients.allowances.allowanceType',
        ])->findOrFail($batchId);

        $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);

        if (! $this->permissions()->payrollBatchPermissions(Auth::user(), $batch, $latestStatus)['canView']) {
            abort(403);
        }

        $rows = $this->payrollRecipients($id)
            ->filter(fn ($row) => ! ($row['is_for_removal'] ?? false))
            ->map(function ($row) {
                return [
                    ...$row,
                    'program' => $row['program'] ?: 'NO PROGRAM',
                    'university' => $row['university'] ?: '',
                    'month_1' => (float) ($row['months']['month_1'] ?? 0),
                    'month_2' => (float) ($row['months']['month_2'] ?? 0),
                    'month_3' => (float) ($row['months']['month_3'] ?? 0),
                    'month_4' => (float) ($row['months']['month_4'] ?? 0),
                    'month_5' => (float) ($row['months']['month_5'] ?? 0),
                ];
            })
            ->groupBy('program')
            ->sortKeys()
            ->all();

        preg_match('/Batch([A-Za-z0-9]+)/i', $batch->name ?? '', $batchMatches);
        $filenameBase = $this->payrollBatchName(
            $batch->region,
            $batch->academic_term,
            $batch->school_year,
            $batchMatches[1] ?? $batch->id
        );

        return [$batch, $rows, $filenameBase];
    }

    public function export(Request $request, string $id)
    {
        $data = $request->validate([
            'prepared_by' => ['required', 'array', 'min:1'],
            'prepared_by.*' => ['required', 'integer'],
            'noted_by' => ['required', 'integer'],
            'certified_by' => ['required', 'integer'],
        ]);

        $preparedBy = $this->payrollSignatories($data['prepared_by']);
        $notedBy = $this->payrollSignatory($data['noted_by']);
        $certifiedBy = $this->payrollSignatory($data['certified_by']);

        if (count($preparedBy) !== count(array_unique(array_map('intval', $data['prepared_by']))) || ! $notedBy || ! $certifiedBy) {
            abort(403);
        }

        [$batch, $rows, $filenameBase] = $this->payrollExportPayload($id);

        $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);
        $permissions = $this->permissions();

        if (
            ! $permissions->can($request->user(), 'payroll.export')
            || ! $permissions->canSubmitPayroll($request->user(), $batch, $latestStatus)
        ) {
            abort(403);
        }

        $exportHash = hash('sha256', json_encode([
            'batch_id' => $batch->id,
            'batch_updated_at' => optional($batch->updated_at)->toISOString(),
            'rows' => $rows,
            'prepared_by' => array_values(array_map('intval', $data['prepared_by'])),
            'noted_by' => (int) $data['noted_by'],
            'certified_by' => (int) $data['certified_by'],
        ]));

        $previousExcelPath = $batch->generated_excel_path;
        $excelName = $filenameBase.'.xlsx';
        $excelPath = "payroll-generated/{$excelName}";
        $shouldRegenerateExcel = $batch->generated_excel_hash !== $exportHash
            || $batch->generated_excel_path !== $excelPath
            || ! Storage::disk('sensitive')->exists($excelPath);

        if ($shouldRegenerateExcel) {
            Excel::store(new PayrollExport($batch, $rows, $preparedBy, $notedBy, $certifiedBy), $excelPath, 'sensitive');

            if ($previousExcelPath && $previousExcelPath !== $excelPath) {
                Storage::disk('sensitive')->delete($previousExcelPath);
            }

            $batch->forceFill([
                'generated_excel_path' => $excelPath,
                'generated_excel_name' => $excelName,
                'generated_excel_at' => now(),
                'generated_excel_hash' => $exportHash,
            ])->save();

            $batch->logs()->create([
                'status' => 'exported_payroll',
                'remarks' => 'Payroll batch was exported.',
                'action_by' => $this->actorName(),
            ]);
        }

        return Pdf::loadView('exports.payroll_pdf', [
            'batch' => $batch,
            'rows' => $rows,
            'monthLabels' => collect(range(1, 5))->map(fn ($month) => "Month {$month}"),
            'preparedBy' => $preparedBy,
            'notedBy' => $notedBy,
            'certifiedBy' => $certifiedBy,
        ])
            ->setPaper('legal', 'landscape')
            ->download($filenameBase.'.pdf');
    }

    public function importHistorical(Request $request): RedirectResponse
    {
        $storedPath = null;
        try {
            return WriteGuard::transaction('historical-payroll-import', function () use ($request, &$storedPath) {
                if (! $this->permissions()->can(Auth::user(), 'payroll.update')) {
                    abort(403, 'Unauthorized');
                }

                [$file, $rows, $scholars] = $this->historicalPayrollImports()->validateImport($request);
                $fileHash = FileHash::uploadedFile($file);

                if (PayrollBatch::where('is_historical', true)->where('import_file_hash', $fileHash)->exists()) {
                    return redirect()->back()->with('flash', [
                        'status' => 'info',
                        'title' => 'Historical Payroll Already Imported',
                        'message' => 'This exact payroll file was already processed, so no duplicate batches were created.',
                    ]);
                }

                $storedPath = $file->store('payroll-historical-imports', 'sensitive');

                [$createdBatches, $createdRecipients] = DB::transaction(function () use ($rows, $scholars, $storedPath, $file, $fileHash) {
                    return $this->historicalPayrollImports()->store(
                        $rows,
                        $scholars,
                        $storedPath,
                        $file->getClientOriginalName(),
                        $this->actorName(),
                        $fileHash
                    );
                });

                return redirect()->back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Historical Payroll Imported',
                    'message' => "{$createdRecipients} recipient(s) imported into {$createdBatches} historical payroll batch(es).",
                ]);
            });
        } catch (\Throwable $exception) {
            if ($storedPath) {
                Storage::disk('sensitive')->delete($storedPath);
            }
            throw $exception;
        }
    }

    public function previewHistorical(Request $request)
    {
        if (! $this->permissions()->can(Auth::user(), 'payroll.update')) {
            abort(403, 'Unauthorized');
        }

        try {
            [$file, $rows, $scholars] = $this->historicalPayrollImports()->validateImport($request);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            Log::error('Historical payroll preview failed.', [
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'Unable to preview the uploaded payroll file.',
                'detail' => 'Please check the file format and contact support if the problem continues.',
            ], 422);
        }

        return response()->json($this->historicalPayrollImports()->previewPayload($file, $rows, $scholars));
    }

    public function update(Request $request, $id, $type)
    {
        if ($type !== 'status') {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Invalid action',
                'message' => 'The requested financial assistance action is not supported.',
            ]);
        }

        $batchId = Hashids::decode($id)[0] ?? 0;
        $data = $request->validate([
            'status' => ['required', 'in:submitted_payroll,verified_payroll,rejected_payroll,approved_payroll'],
            'remarks' => ['required_if:status,rejected_payroll', 'nullable', 'string'],
            'payroll_file' => ['required_if:status,submitted_payroll', 'nullable', 'file', 'mimes:pdf', 'mimetypes:application/pdf', 'max:10240'],
        ]);

        $batch = PayrollBatch::findOrFail($batchId);
        $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);
        $permissions = $this->permissions();
        $isAllowed = match ($data['status']) {
            'submitted_payroll' => $permissions->canSubmitPayroll(Auth::user(), $batch, $latestStatus),
            'verified_payroll' => $permissions->canVerifyPayroll(Auth::user(), $latestStatus),
            'approved_payroll' => $permissions->canApprovePayroll(Auth::user(), $latestStatus),
            'rejected_payroll' => $permissions->can(Auth::user(), 'payroll.return')
                && $permissions->canReviewPayroll(Auth::user(), $latestStatus),
            default => false,
        };

        if (! $isAllowed) {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Unauthorized',
                'message' => 'You are not allowed to perform this payroll action.',
            ]);
        }

        if ($latestStatus === 'approved_payroll') {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Batch locked',
                'message' => 'Verified payroll batches can no longer be changed.',
            ]);
        }

        if ($data['status'] === 'submitted_payroll' && $this->requiresExportBeforeSubmit($batch)) {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Export payroll first',
                'message' => 'Please export the latest payroll batch before submitting it.',
            ]);
        }

        if (
            in_array($data['status'], ['verified_payroll', 'approved_payroll'], true)
            && BatchRecipient::where('batch_id', $batch->id)
                ->where(function ($query) {
                    $query->where('is_for_removal_from_payroll', true)
                        ->orWhere('status', 'for_removal_from_payroll');
                })
                ->exists()
        ) {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Payroll needs return',
                'message' => 'This payroll has scholar(s) marked for removal. Return the payroll before approving it.',
            ]);
        }

        $transitionResult = DB::transaction(function () use ($batchId, $data, $request) {
            $lockedBatch = PayrollBatch::whereKey($batchId)->lockForUpdate()->firstOrFail();
            $lockedStatus = $this->payrollStatuses()->currentBatchStatus($lockedBatch);

            if ($lockedStatus === $data['status']) {
                return [
                    'processed' => false,
                    'moved' => 0,
                ];
            }

            $payrollFilePath = null;
            $payrollFileName = null;

            if (($data['status'] ?? null) === 'submitted_payroll' && $request->hasFile('payroll_file')) {
                $payrollFile = $request->file('payroll_file');
                $payrollFilePath = $payrollFile->store('payroll-submissions', 'sensitive');
                $payrollFileName = $payrollFile->getClientOriginalName();
            }

            $moved = $this->payrollStatuses()->changeStatus(
                $lockedBatch,
                $data['status'],
                $lockedStatus,
                $data['remarks'] ?? null,
                $payrollFilePath,
                $payrollFileName,
                $this->actorName(),
                self::BATCH_SCHOLAR_LIMIT
            );

            if ($data['status'] === 'approved_payroll') {
                app(StipendCredit::class)->ensureForBatch($lockedBatch);
            }

            return [
                'processed' => true,
                'moved' => $moved,
            ];
        });

        if (! $transitionResult['processed']) {
            return redirect()->back()->with('flash', [
                'status' => 'info',
                'title' => 'Already processed',
                'message' => 'This payroll status was already updated.',
            ]);
        }

        $this->sendPayrollBellNotification($batch->fresh(), $data['status']);

        $successFlash = match ($data['status']) {
            'submitted_payroll' => [
                'title' => 'Payroll submitted',
                'message' => 'The payroll batch was successfully submitted.',
            ],
            'approved_payroll' => [
                'title' => 'Payroll approved',
                'message' => 'The payroll batch was successfully approved.',
            ],
            'verified_payroll' => [
                'title' => 'Payroll verified',
                'message' => 'The payroll batch was forwarded to the scholarship coordinator for final verification.',
            ],
            'rejected_payroll' => [
                'title' => 'Payroll rejected',
                'message' => $transitionResult['moved'] > 0
                    ? "The payroll batch was returned. {$transitionResult['moved']} marked scholar(s) were moved to the next accepting payroll batch."
                    : 'The payroll batch was successfully rejected.',
            ],
        };

        return redirect()->back()->with('flash', [
            'status' => 'success',
            ...$successFlash,
        ]);
    }

    private function sendPayrollBellNotification(PayrollBatch $batch, string $status): void
    {
        $this->payrollNotifications()->sendStatusChange($batch, $status);
    }

    private function attachScholarsToBatch(PayrollBatch $batch, iterable $scholarIds, array $ignoredDuplicateBatchIds = []): array
    {
        return $this->payrollRecipientAttachments()->attachScholarsToBatch(
            $batch,
            $scholarIds,
            self::BATCH_SCHOLAR_LIMIT,
            $ignoredDuplicateBatchIds
        );
    }

    public function savePayroll(Request $request, string $id): RedirectResponse
    {
        $batchId = Hashids::decode($id)[0] ?? 0;
        $batch = PayrollBatch::findOrFail($batchId);
        $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);

        if (! $this->permissions()->canEditPayroll(Auth::user(), $batch, $latestStatus)) {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Unauthorized',
                'message' => 'You are not allowed to edit this payroll batch.',
            ]);
        }

        $data = $request->validate([
            'recipients' => ['required', 'array'],
            'recipients.*.id' => ['required', 'string'],
            'recipients.*.account_no' => ['nullable', 'string'],
            'recipients.*.scholarship_status' => ['nullable', 'string'],
            'recipients.*.period' => ['nullable', 'string'],
            'recipients.*.month_1' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.month_2' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.month_3' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.month_4' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.month_5' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.total_withheld' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.remarks' => ['nullable', 'string'],
            'recipients.*.learning_materials_amount' => ['nullable', 'numeric', 'min:0'],
            'recipients.*.clothing_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->enforceAllowanceMaximums($data['recipients']);

        try {
            $changed = DB::transaction(function () use ($batch, $batchId, $data) {
                $changed = $this->payrollSaves()->saveRecipients($batchId, $data['recipients']);

                if ($changed) {
                    $this->logPayrollActivity($batch, 'payroll_saved', remarks: 'Payroll information was saved.');
                }

                return $changed;
            });

            return redirect()->back()->with('flash', [
                'status' => $changed ? 'success' : 'info',
                'title' => $changed ? 'Payroll saved' : 'No changes detected',
                'message' => $changed
                    ? 'Payroll information was saved.'
                    : 'The submitted payroll information was already up to date.',
            ]);
        } catch (\Throwable $th) {
            if ($th instanceof QueryException) {
                throw $th;
            }

            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Something went wrong.',
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function markRecipientForRemoval(Request $request, string $id): RedirectResponse
    {
        $recipientId = Hashids::decode($id)[0] ?? 0;
        $data = $request->validate([
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $recipient = BatchRecipient::with('batch.logs')->findOrFail($recipientId);
            $batch = $recipient->batch;
            $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);

            if (
                ! $batch
                || ! $this->permissions()->can(Auth::user(), 'payroll.recipients.manage-removal')
                || ! $this->permissions()->canReviewPayroll(Auth::user(), $latestStatus)
            ) {
                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Unauthorized',
                    'message' => 'You are not allowed to mark scholars for removal from this payroll batch.',
                ]);
            }

            if ($recipient->is_for_removal_from_payroll || $recipient->status === 'for_removal_from_payroll') {
                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Already marked',
                    'message' => 'This scholar is already marked for removal from the payroll.',
                ]);
            }

            $remarks = trim($data['remarks']);
            DB::transaction(function () use ($batch, $recipient, $remarks) {
                $this->payrollRecipientRemovals()->markForRemoval($batch, $recipient, $remarks, $this->actorName());
            });

            return redirect()->back()->with('flash', [
                'status' => 'success',
                'title' => 'Scholar marked for removal',
                'message' => 'Remove this scholar from the payroll before resubmitting.',
            ]);
        } catch (\Throwable $th) {
            if ($th instanceof QueryException) {
                throw $th;
            }

            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Something went wrong.',
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function cancelRecipientForRemoval(string $id): RedirectResponse
    {
        $recipientId = Hashids::decode($id)[0] ?? 0;

        try {
            $recipient = BatchRecipient::with('batch.logs')->findOrFail($recipientId);
            $batch = $recipient->batch;
            $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);

            if (
                ! $batch
                || ! $this->permissions()->can(Auth::user(), 'payroll.recipients.manage-removal')
                || ! $this->permissions()->canReviewPayroll(Auth::user(), $latestStatus)
            ) {
                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Unauthorized',
                    'message' => 'You are not allowed to cancel removal marks from this payroll batch.',
                ]);
            }

            if (! $recipient->is_for_removal_from_payroll && $recipient->status !== 'for_removal_from_payroll') {
                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Not marked',
                    'message' => 'This scholar is not marked for removal.',
                ]);
            }

            DB::transaction(function () use ($batch, $recipient, $latestStatus) {
                $this->payrollRecipientRemovals()->cancelRemoval($batch, $recipient, $latestStatus);
            });

            return redirect()->back()->with('flash', [
                'status' => 'success',
                'title' => 'Removal cancelled',
                'message' => 'The scholar is back in the payroll list.',
            ]);
        } catch (\Throwable $th) {
            if ($th instanceof QueryException) {
                throw $th;
            }

            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Something went wrong.',
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function destroy($id, $type)
    {
        if ($type === 'batch') {
            $batchId = Hashids::decode($id)[0] ?? 0;

            try {
                $batch = PayrollBatch::with('recipients.stipends', 'recipients.withhelds', 'recipients.allowances')->findOrFail($batchId);
                $latestStatus = $this->payrollStatuses()->currentBatchStatus($batch);

                if (! $this->permissions()->payrollBatchPermissions(Auth::user(), $batch, $latestStatus)['canDelete']) {
                    return redirect()->back()->with('flash', [
                        'status' => 'error',
                        'title' => 'Unauthorized',
                        'message' => 'You are not allowed to delete this payroll batch.',
                    ]);
                }

                DB::transaction(function () use ($batch) {
                    $this->payrollDeletions()->deleteBatch($batch);
                });

                return redirect()->back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Batch deleted',
                    'message' => 'The payroll batch was deleted.',
                ]);
            } catch (\Throwable $th) {
                if ($th instanceof QueryException) {
                    throw $th;
                }

                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Something went wrong.',
                    'message' => $th->getMessage(),
                ]);
            }
        }

        if ($type !== 'recipient') {
            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Invalid action',
                'message' => 'The requested financial assistance action is not supported.',
            ]);
        }

        $recipientId = Hashids::decode($id)[0] ?? 0;

        try {
            $recipient = BatchRecipient::findOrFail($recipientId);

            if (! $recipient->batch || ! $this->permissions()->isAdministrator(Auth::user())) {
                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Unauthorized',
                    'message' => 'Scholars can only be removed through the scholarship review return workflow.',
                ]);
            }

            DB::transaction(function () use ($recipient) {
                $this->payrollDeletions()->deleteRecipient($recipient);
            });

            return redirect()->back()->with('flash', [
                'status' => 'success',
                'title' => 'Payroll updated',
                'message' => 'The scholar is no longer included in this payroll.',
            ]);
        } catch (\Throwable $th) {
            if ($th instanceof QueryException) {
                throw $th;
            }

            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Something went wrong.',
                'message' => $th->getMessage(),
            ]);
        }
    }
}
