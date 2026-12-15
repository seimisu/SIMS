<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampusCourse extends Model
{
    protected $table = 'school_campus_courses';

    protected $fillable = [
        'course_id',
        'campus_id',
        'years',
        'created_by',
        'updated_by',
        'is_active',
        'is_delete',
    ];

    protected $casts = ['years' => 'integer'];

    protected $appends = ['course_array'];

    public function scholarCourse()
    {
        return $this->hasMany(ScholarSchoolInfo::class, 'campus_course_id', 'id');
    }

    public function campus()
    {
        return $this->belongsTo(Campus::class, 'campus_id', 'id');
    }

    public function course()
    {
        return $this->belongsTo(Course::class, 'course_id', 'id');
    }

    public function subjects()
    {
        return $this->hasMany(CourseSubject::class, 'course_id', 'id');
    }

    public function curriculum()
    {
        return $this->hasMany(Curriculum::class, 'campus_course_id');
    }

    public function specializations()
    {
        return $this->hasMany(CourseSpecialization::class, 'campus_course_id');
    }

    public function getCourseArrayAttribute()
    {
        return $this->course ? [
            'id' => $this->course->id,
            'name' => $this->course->name,
        ] : null;
    }
}
