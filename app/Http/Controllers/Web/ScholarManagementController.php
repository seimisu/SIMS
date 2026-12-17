<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Access\UserPermissions;
use App\Services\Locations;
use App\Services\Scholar\Management\ActivationEmail;
use App\Services\Scholar\Management\ScholarDetails;
use App\Services\Scholar\Management\ScholarList;
use App\Services\Scholar\Management\ScholarOptions;
use App\Services\Scholar\Management\ScholarUpdates;
use App\Services\Scholar\Requests\GradeRequests;
use App\Services\Scholar\Requests\LandbankRequests;
use App\Services\Scholar\Requests\ProfileRequests;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Vinkla\Hashids\Facades\Hashids;

class ScholarManagementController extends Controller
{
    public function index(Request $request, Locations $location)
    {
        $permissions = app(UserPermissions::class);
        $user = Auth::user();

        $options = app(ScholarOptions::class)->build($request, $permissions);

        $schoolFilter = $options['schoolFilter'];
        $programFilter = $options['programFilter'];
        $scholarTypeFilter = $options['scholarTypeFilter'];
        $statusFilter = $options['statusFilter'];
        $academicStatusOptions = $options['academicStatusOptions'];
        $monitoringAcademicYear = $options['monitoringAcademicYear'];
        $monitoringTermId = $options['monitoringTermId'];
        $monitoringSubmissionStatus = $options['monitoringSubmissionStatus'];
        $monitoringYearOptions = $options['monitoringYearOptions'];
        $monitoringTermOptions = $options['monitoringTermOptions'];
        $submissionStatusOptions = $options['submissionStatusOptions'];
        $standingOptions = $options['standingOptions'];
        $selectedMonitoringYear = $options['selectedMonitoringYear'];
        $selectedMonitoringTerm = $options['selectedMonitoringTerm'];
        $selectedSubmissionStatus = $options['selectedSubmissionStatus'];
        $statusOptions = $options['statusOptions'];
        $programOptions = $options['programOptions'];
        $subProgramOptions = $options['subProgramOptions'];
        $yearOptions = $options['yearOptions'];
        $transferCourseOptions = $options['transferCourseOptions'];
        $termOptions = $options['termOptions'];
        $academicPeriodOptions = $options['academicPeriodOptions'];
        $subjectOptions = $options['subjectOptions'];
        $gradeOptions = $options['gradeOptions'];
        $schoolOptions = $options['schoolOptions'];
        $courseOptions = $options['courseOptions'];
        $curriculumOptions = $options['curriculumOptions'];
        $generateSubjects = $options['generateSubjects'];
        $filterSchool = $options['filterSchool'];

        return Inertia::render(
            'Web/scholarsPage',
            [
                'scholars' => app(ScholarList::class)->paginate(
                    $request,
                    $permissions,
                    $user,
                    [
                        'academicYear' => $monitoringAcademicYear,
                        'termId' => $monitoringTermId,
                        'submissionStatus' => $monitoringSubmissionStatus,
                    ],
                    $academicStatusOptions
                ),
                'details' => $request->input('id')
                    ? fn () => app(ScholarDetails::class)->find($request->input('id'), $permissions, $user)
                    : null,
                'resultSearch' => request('findAddress')
                    ? ($location->getFullAddress(request('findAddress'), false) ?? [])
                    : [],
                'schoolFilter' => $schoolFilter,
                'programFilter' => $programFilter,
                'scholarTypeFilter' => $scholarTypeFilter,
                'statusFilter' => $statusFilter,
                'monitoringYearOptions' => $monitoringYearOptions,
                'monitoringTermOptions' => $monitoringTermOptions,
                'submissionStatusOptions' => $submissionStatusOptions,
                'standingOptions' => $standingOptions,
                'selectedMonitoringYear' => $selectedMonitoringYear,
                'selectedMonitoringTerm' => $selectedMonitoringTerm,
                'selectedSubmissionStatus' => $selectedSubmissionStatus,
                'statusOptions' => $statusOptions,
                'programOptions' => $programOptions,
                'subProgramOptions' => $subProgramOptions,
                'yearOptions' => $yearOptions,
                'transferCourseOptions' => $transferCourseOptions,
                'termOptions' => $termOptions,
                'academicPeriodOptions' => $academicPeriodOptions,
                'subjectOptions' => $subjectOptions,
                'gradeOptions' => $gradeOptions,
                'schoolOptions' => $schoolOptions,
                'courseOptions' => $courseOptions,
                'curriculumOptions' => $curriculumOptions,
                'generateSubjects' => $generateSubjects,
                'OpenDetail' => $request->input('id') ?? null,
                'filterSearch' => $request->input('search') ?? null,
                'filterSchool' => $filterSchool,
            ]
        );
    }

    public function update(string $id, string $type, Request $request)
    {
        try {
            if (! app(UserPermissions::class)->can(Auth::user(), 'scholars.update')) {
                abort(403, 'Unauthorized');
            }

            if ($type !== 'personal') {
                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Save Failed',
                    'message' => 'Invalid scholar update type.',
                ]);
            }

            $data = $request->validate([
                'first_name' => 'required|string|max:255',
                'middle_name' => 'nullable|string|max:255',
                'last_name' => 'required|string|max:255',
                'suffix' => 'nullable|string|max:255',
                'email' => 'required|email|max:255',
                'contact_no' => 'nullable|string|max:20',
                'birth_place' => 'nullable|string|max:255',
                'birth_date' => 'required|date',
                'religion' => 'nullable|string|max:255',
                'civil_status' => 'nullable|string|max:255',
                'fulladdress' => 'required|max:255',
                'address' => 'nullable|max:255',
                'fulladdressCurrent' => 'nullable',
                'addressCurrent' => 'nullable',
                'program' => 'nullable',
                'sub_program' => 'nullable',
                'award_year' => 'nullable',
                'status' => 'nullable',
                'school' => 'required',
                'course' => 'required',
                'curriculum' => 'required',
                'schoolId' => ['nullable', 'integer', 'min:1'],
                'guardian_name' => 'nullable|string|max:255',
                'guardian_id_no' => 'nullable|string|max:255',
                'guardian_place_issue' => 'nullable|string|max:255',
                'guardian_date_issue' => 'nullable|date',
                'acc_name' => 'nullable|string|max:255',
                'acc_no' => [
                    'nullable',
                    'string',
                    function ($attribute, $value, $fail) {
                        if ($value !== '**********************' && strlen($value) > 16) {
                            $fail('The Landbank account number must not be greater than 16 characters.');
                        }
                    },
                ],
            ]);

            $decodedId = Hashids::decode($id)[0] ?? 0;
            $flash = app(ScholarUpdates::class)->updatePersonal($decodedId, $data);

            return redirect()->back()->with('flash', $flash);
        } catch (\Throwable $th) {
            if ($th instanceof QueryException) {
                throw $th;
            }

            return redirect()->back()->with('flash', [
                'status' => 'error',
                'title' => 'Save Failed',
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function activation(string $id)
    {
        try {
            $decodedId = Hashids::decode($id)[0] ?? 0;
            $flash = app(ActivationEmail::class)->sendActivationLink($decodedId);
        } catch (\Throwable $th) {
            if ($th instanceof QueryException) {
                throw $th;
            }
            $flash = [
                'status' => 'error',
                'title' => 'Activation Email Failed',
                'message' => $th->getMessage(),
            ];
        }

        return redirect()->back()->with('flash', $flash);
    }

    public function revealLandbank(string $id, Request $request)
    {

        $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = Auth::user();
        $permissions = app(UserPermissions::class);

        if (! $permissions->can($user, 'scholars.landbank.view-sensitive')) {
            abort(403, 'Unauthorized');
        }

        if (! Hash::check($request->input('password'), $user->password)) {
            return response()->json([
                'message' => 'Incorrect password.',
            ], 422);
        }

        $landbank = app(ScholarDetails::class)
            ->revealLandbank($id, $permissions, $user);

        if (! $landbank) {
            abort(404);
        }

        return response()->json($landbank);
    }

    public function profileRequest(string $type, Request $request)
    {
        $permission = $type === 'accept' ? 'profile-requests.approve' : 'profile-requests.reject';
        if (! app(UserPermissions::class)->can(Auth::user(), $permission)) {
            abort(403, 'Unauthorized');
        }

        $flash = app(ProfileRequests::class)->decide($type, $request->input('data'));

        return redirect()->back()->with('flash', $flash);
    }

    public function landbankRequest(string $type, Request $request)
    {
        $permission = $type === 'accept' ? 'landbank-requests.approve' : 'landbank-requests.reject';
        if (! app(UserPermissions::class)->can(Auth::user(), $permission)) {
            abort(403, 'Unauthorized');
        }

        $flash = app(LandbankRequests::class)->decide($type, $request->input('data'));

        return redirect()->back()->with('flash', $flash);
    }

    public function gradeRequest(string $type, Request $request)
    {
        $permission = $type === 'accept' ? 'grade-submissions.approve' : 'grade-submissions.reject';
        if (! app(UserPermissions::class)->can(Auth::user(), $permission)) {
            abort(403, 'Unauthorized');
        }

        $flash = app(GradeRequests::class)->decide($type, $request->input('data'));

        return redirect()->back()->with('flash', $flash);
    }

    public function transfer(string $id, string $type, Request $request)
    {
        $decodedId = Hashids::decode($id)[0] ?? 0;
        if ($type == 'school') {
            $data = $request->validate([
                'school' => 'required',
                'course' => 'required',
            ]);

            $flash = app(ScholarUpdates::class)->transferSchool($decodedId, $data);

            return redirect()->back()->with('flash', $flash);
        } else {
            return redirect()->back()->with([
                'flash' => [
                    'status' => 'error',
                    'title' => 'Transfer Failed',
                    'message' => 'Invalid transfer type.',
                ],
            ]);
        }
    }
}
