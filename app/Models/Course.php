<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Course extends Model
{
    protected $table = 'list_courses';

    protected $fillable = [
        'name',
        'field',
        'abbreviation',
        'is_active',
        'is_delete',
        'created_by',
        'updated_by',
    ];

    protected $appends = ['suggestion_array'];

    public function getSuggestionArrayAttribute()
    {
        return $this->field ? [
            'id' => $this->field,
            'name' => $this->field,
        ] : null;
    }

    public function schoolCampuses()
    {
        return $this->belongsToMany(Campus::class, 'school_campus_courses', 'course_id', 'campus_id')
            ->withPivot('years', 'is_delete');
    }
}
