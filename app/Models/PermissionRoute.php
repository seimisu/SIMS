<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PermissionRoute extends Model
{
    protected $table = 'list_permission_routes';

    protected $fillable = [
        'route_name',
        'permission_id',
    ];

    public function permission()
    {
        return $this->belongsTo(Permission::class, 'permission_id');
    }
}
