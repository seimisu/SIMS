<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GeolocationFile extends Model
{
    protected $table = 'geolocation_files';

    protected $fillable = [
        'filename',
        'path',
        'created_by',
        'file_hash',
    ];
}
