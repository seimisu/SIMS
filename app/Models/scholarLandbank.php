<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScholarLandbank extends Model
{
    protected $table = 'scholar_landbanks';

    protected $fillable = [
        'scholar_id',
        'account_number',
        'account_name',
        'uploaded_type',
        'uploaded_file',
        'created_by',
        'updated_by',
    ];

    public function scholar()
    {
        return $this->belongsTo(Scholar::class, 'scholar_id', 'id');
    }
}
