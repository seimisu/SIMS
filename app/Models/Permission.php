<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $table = 'list_permissions';

    protected $fillable = [
        'name',
        'label',
        'group_name',
        'description',
        'is_active',
    ];

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'list_role_permissions', 'permission_id', 'role_id')
            ->withTimestamps();
    }

    public function routes()
    {
        return $this->hasMany(PermissionRoute::class, 'permission_id');
    }
}
