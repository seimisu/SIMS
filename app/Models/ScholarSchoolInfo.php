<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScholarSchoolInfo extends Model
{
    protected $table = 'scholar_school_infos';

    protected $fillable = [
        'scholar_id',
        'campus_id',
        'campus_course_id',
        'award_year',
        'graduated_year',
        'curriculum_id',
        'specialization_id',
        'school_year',

    ];

    public function scholar()
    {
        return $this->belongsTo(Scholar::class, 'scholar_id');
    }

    public function campus()
    {
        return $this->belongsTo(Campus::class, 'campus_id');
    }

    public function course()
    {
        return $this->belongsTo(CampusCourse::class, 'campus_course_id');
    }

    public function curriculum()
    {
        return $this->belongsTo(Curriculum::class, 'curriculum_id');
    }

    public function specialization()
    {
        return $this->belongsTo(CourseSpecialization::class, 'specialization_id');
    }

    public function termRecords()
    {
        return $this->hasMany(ScholarTerm::class, 'scholar_school_id');
    }
}
