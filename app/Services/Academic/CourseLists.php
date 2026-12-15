<?php

namespace App\Services\Academic;

use App\Models\Course;

class CourseLists
{
    public function getCourses(string $typemenu = 'table', $search = null)
    {
        switch ($typemenu) {
            case 'option':
                return Course::where('is_active', true)->where('is_delete', false)->get()->map(function ($role) {
                    return [
                        'id' => $role->id,
                        'name' => $role->name,
                    ];
                });

                break;

            case 'suggestion':
                return Course::select('field')
                    ->distinct()
                    ->get()
                    ->map(function ($q) {
                        return [
                            'id' => $q->field,
                            'name' => $q->field,
                        ];
                    });
                break;
            default:
                return Course::where('is_delete', false)->when($search, function ($query) {
                    $search = strtolower(request('search'));
                    $query->where(function ($query) use ($search) {
                        $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                            ->orWhereRaw('LOWER(field) LIKE ?', ["%{$search}%"])
                            ->orWhereRaw('LOWER(abbreviation) LIKE ?', ["%{$search}%"]);
                    });
                })->orderBy('id', 'desc')->paginate(10);
                break;
        }
    }
}
