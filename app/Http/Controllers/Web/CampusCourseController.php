<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\CampusCourseRequest;
use App\Models\CampusCourse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CampusCourseController extends Controller
{
    public function store(CampusCourseRequest $request)
    {
        return DB::connection('pgsql')->transaction(function () use ($request) {
            $data = $request->validated();

            $check = CampusCourse::where('course_id', $data['course']['id'])
                ->where('campus_id', $data['campusId'])
                ->first();
            if ($check) {
                $check->update([
                    'is_delete' => false,
                    'years' => $data['years'],
                ]);
                $this->syncSpecializations($check, $data['specializations'] ?? []);

                return redirect()->back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Campus Course Recreated',
                    'message' => 'Campus course successfully recreated.',
                ]);
            } else {
                $course = CampusCourse::create([
                    'years' => $data['years'],
                    'course_id' => $data['course']['id'],
                    'campus_id' => $data['campusId'],
                    'created_by' => Auth::user()->profile->fullname,
                ]);
                $this->syncSpecializations($course, $data['specializations'] ?? []);

                return redirect()->back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Campus Course Created',
                    'message' => 'Campus course successfully created.',
                ]);
            }

        });
    }

    public function update(CampusCourseRequest $request, string $id, string $type)
    {
        return DB::connection('pgsql')->transaction(function () use ($request, $id, $type) {
            $data = $request->validated();
            $find = CampusCourse::whereHas('campus', fn ($campus) => $campus->notDeleted())->findOrFail($id);

            if ($type == 'form') {

                $find->update([
                    'course_id' => $data['course']['id'],
                    'years' => $data['years'],
                ]);
                $this->syncSpecializations($find, $data['specializations'] ?? []);

                // foreach ($data['subjects'] as $subject) {

                //     if (!empty($subject['id'])) {
                //         $campuseCourseModel = $find->subjects()->find($subject['id']);
                //         $campuseCourseModel->update([
                //             'name'          => $subject['name'],
                //             'subject_code'  => $subject['code'],
                //             'subject_class' => $subject['class']['name'],
                //             'unit'          => $subject['unit'],
                //             'updated_by'    => Auth::user()->profile->fullname,
                //         ]);
                //     } else {
                //         $find->subjects()->create([
                //             'name'          => $subject['name'],
                //             'subject_code'  => $subject['code'],
                //             'subject_class' => $subject['class']['name'],
                //             'unit'          => $subject['unit'],
                //             'created_by'    => Auth::user()->profile->fullname,
                //         ]);
                //     }
                // }
            } else {
                $find->update([
                    'is_active' => $data['isActive'],
                ]);
            }

            return redirect()->back()->with('flash', [
                'status' => 'success',
                'title' => 'Campus Course Updated',
                'message' => 'Campus course successfully updated.',
            ]);
        });
    }

    public function destroy(int $id)
    {

        $find = CampusCourse::whereHas('campus', fn ($campus) => $campus->notDeleted())->findOrFail($id);
        $find->update([
            'is_delete' => true,
        ]);

        return redirect()->back()->with('flash', [
            'status' => 'success',
            'title' => 'Campus Course Deleted',
            'message' => 'Campus course successfully deleted.',
        ]);
    }

    private function syncSpecializations(CampusCourse $course, array $items): void
    {
        foreach ($items as $item) {
            if (filled($item['id'] ?? null)) {
                $course->specializations()->findOrFail($item['id']);
            }
        }

        $kept = [];
        foreach ($items as $item) {
            $attributes = [
                'name' => $item['name'],
                'code' => $item['code'] ?? null,
                'starts_at_year' => $item['starts_at_year'],
                'is_delete' => false,
            ];
            if (filled($item['id'] ?? null)) {
                $specialization = $course->specializations()->findOrFail($item['id']);
                $specialization->fill($attributes)->save();
            } else {
                $specialization = $course->specializations()->create($attributes);
            }
            $kept[] = $specialization->id;
        }
        $course->specializations()->when($kept, fn ($query) => $query->whereNotIn('id', $kept))->update(['is_delete' => true]);
    }
}
