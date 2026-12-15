<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScholarGrade extends Model
{
    protected $table = 'scholar_school_grades';

    protected $fillable = [
        'term_record_id',
        'subject_id',
        'remarks',
        'input_grade',
        'grade_id',
        'is_incomplete',
        'is_drop',
        'is_withdrawn',
        'is_deleted',
    ];

    protected $hidden = ['grade_id', 'subject_id', 'term_record_id', 'created_at', 'updated_at'];

    public function termRecord()
    {
        return $this->belongsTo(ScholarTerm::class, 'term_record_id');
    }

    public function subject()
    {
        return $this->belongsTo(CurriculumSubject::class, 'subject_id');
    }

    public function grade()
    {
        return $this->belongsTo(CampusGrade::class, 'grade_id');
    }

}
