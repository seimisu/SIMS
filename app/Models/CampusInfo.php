<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampusInfo extends Model
{
    protected $table = 'school_campus_infos';

    protected $fillable = [
        'campus_id',
        'dean',
        'registrar',
        'contact',
        'email',
        'created_by',
        'updated_by',
        'is_delete',
        'is_active',
    ];


    public function campus()
    {
        return $this->belongsTo(Campus::class, 'campus_id');
    }
}
