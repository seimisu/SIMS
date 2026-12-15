<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Color extends Model
{
    protected $table = 'list_colors';

    protected $fillable = [
        'background_color',
        'text_color',
        'is_active',
        'is_delete',
        'created_by',
        'updated_by'
    ];


    public function statuses()
    {
        return $this->hasMany(Status::class, 'color_id', 'id');
    }
}
