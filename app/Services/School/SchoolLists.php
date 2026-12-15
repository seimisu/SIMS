<?php

namespace App\Services\School;

use App\Models\School;
use App\Services\Access\UserPermissions;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

class SchoolLists
{
    public function getSchools(string $typemenu = 'table', $search = null)
    {
        switch ($typemenu) {
            case 'option':
                return School::where('is_active', true)->where('is_delete', false)->get()->map(function ($q) {
                    return [
                        'id' => $q->id,
                        'name' => $q->name,
                    ];
                });
                break;
            default:

                $scopeCampuses = function ($query) {
                    $query->where('is_delete', false)
                        ->where('is_active', true)
                        ->when(Auth::check() && app(UserPermissions::class)->shouldScopeToRegion(Auth::user()), function ($campusQuery) {
                            $campusQuery->whereHas('address', function ($addressQuery) {
                                $addressQuery->where('region_code', app(UserPermissions::class)->regionCodeFor(Auth::user()));
                            });
                        });
                };

                return School::query()
                    ->where('is_delete', false)
                    ->where('is_active', true)
                    ->whereHas('campuses', $scopeCampuses)
                    ->when($search, function ($query) use ($search) {
                        $search = strtolower($search);
                        $query->where(function ($schoolQuery) use ($search) {
                            $schoolQuery->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                                ->orWhereRaw('LOWER(shortcut) LIKE ?', ["%{$search}%"]);
                        });
                    })
                    ->with([
                        'reference',
                        'campuses' => fn ($query) => $scopeCampuses($query->orderByDesc('is_main')->orderBy('agency_id')->orderBy('id')),
                        'campuses.address:id,campus_id,municipality_code,barangay_code,region_code',
                        'campuses.term',
                        'campuses.grading',
                        'campuses.agency',
                        'campuses.semesters' => fn ($query) => $query
                            ->select('id', 'semester_id', 'campus_id', 'school_year', 'status', 'submission_date')
                            ->with('semester:id,name')
                            ->open()
                            ->latest('opened_at'),
                        'campuses.coordinators' => fn ($query) => $query
                            ->select('id', 'school_id', 'email')
                            ->with('profile')
                            ->where('is_active', true),
                    ])
                    ->orderBy('name')
                    ->paginate(10)
                    ->through(fn ($school) => [
                        'id' => $school->id,
                        'name' => $school->name,
                        'shortcut' => $school->shortcut,
                        'photo' => $school->photo,
                        'reference' => $school->reference_array,
                        'campuses' => $school->campuses->map(fn ($campus) => [
                            'id' => $campus->id,
                            'name' => $campus->name,
                            'generated_name' => $campus->generated_name,
                            'is_main' => $campus->is_main,
                            'address' => [
                                'region' => $campus->address?->region_array,
                                'municipality' => $campus->address?->municipality_array,
                                'barangay' => $campus->address?->barangay_array,
                            ],
                            'coordinators' => $campus->coordinators->pluck('profile.fullname'),
                            'term' => $campus->term?->name,
                            'grading' => $campus->grading?->name,
                            'agency' => $campus->agency?->name,
                            'semester' => $campus->semesters->first() ? [
                                'acad_term' => $campus->semesters->first()->semester_array,
                                'school_year' => $campus->semesters->first()->school_year,
                                'status' => $campus->semesters->first()->status,
                                'submission_date' => Carbon::parse($campus->semesters->first()->submission_date)->format('M d, Y'),
                            ] : null,
                        ])->values(),
                    ]);
                break;
                // if (Auth::user()->role_array['name'] == 'regional staff') {
                //     return
                //         SchoolCampuses::where([
                //             'is_delete' => false,
                //             'is_active' => true,
                //         ])
                //         ->orderBy('school_id', 'asc')
                //         ->orderBy('is_main', 'desc')
                //         ->whereHas('address', function ($q) {
                //             $q->where('region_code', Auth::user()->profile->agency->region_code);
                //         })
                //         ->with([
                //             'school:id,name,reference_id,shortcut,photo',
                //             'address:id,campus_id,municipality_code,barangay_code,region_code',
                //             'term',
                //             'grading',
                //             'agency'
                //         ])
                //         ->paginate(10);
                //     break;
                // } else {
                //     return
                //         SchoolCampuses::where([
                //             'is_delete' => false,
                //             'is_active' => true,
                //         ])
                //         ->orderBy('school_id', 'asc')
                //         ->orderBy('is_main', 'desc')
                //         ->with([
                //             'school:id,name,reference_id,shortcut,photo',
                //             'address:id,campus_id,municipality_code,barangay_code,region_code',
                //             'term',
                //             'grading',
                //             'agency'
                //         ])
                //         ->paginate(10);
                //     break;
                // }
        }
    }
}
