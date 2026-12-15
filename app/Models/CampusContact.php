<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampusContact extends Model
{
    protected $table = 'school_campus_contacts';

    protected $fillable = [
        'campus_id',
        'dean',
        'registrar',
        'email',
        'contact',
        'webpage',
        'verified_by',
        'created_by',
        'updated_by',
        'verified_at'
    ];

    public function campus()
    {
        return $this->belongsTo(Campus::class, 'campus_id', 'id');
    }
}
