<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Geolocation extends Model
{
    protected $table = 'geolocations';

    protected $fillable = [
        'psgc_code',
        'name',
        'old_name',
        'district',
        'zipcode',
        'type',
    ];
}
