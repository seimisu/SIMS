<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Region extends Model
{
    protected $table = 'location_regions';

    protected $fillable = [
        'code',
        'name',
        'region',
        'island',
        'is_active',
        'is_delete',
        'created_by',
        'updated_by',
    ];

    protected $appends = ['island_array'];

    public function getIslandArrayAttribute()
    {
        return $this->island ? [
            'id' => 1,
            'name' => $this->island,
        ] : null;
    }

    public function provinceCode()
    {
        return $this->hasMany(Province::class, 'region_code', 'code');
    }

    public function scholarAddress()
    {
        return $this->hasMany(ScholarAddress::class, 'region_code', 'code');
    }

    public function scholars()
    {
        return $this->hasManyThrough(Scholar::class, ScholarAddress::class, 'region_code', 'id', 'code', 'scholar_id');
    }
}
