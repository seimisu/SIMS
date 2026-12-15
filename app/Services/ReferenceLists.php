<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Color;
use App\Models\Reference;
use App\Models\Role;
use App\Models\Status;
use App\Services\Access\UserPermissions;
use Illuminate\Support\Facades\Auth;

class ReferenceLists
{
    public function getStatuses(bool $main, $search = null)
    {
        if ($main) {
            return Status::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));

                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                });
            })->with('color')->orderBy('type')->paginate(10);
        } else {
            return
                Status::where('is_active', true)->where('is_delete', false)->get()->map(function ($q) {
                    return [
                        'id' => $q->id,
                        'name' => $q->name,
                    ];
                });
        }
    }

    public function getColors(bool $main, $search = null)
    {
        if ($main) {
            return Color::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));

                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(background_color) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(text_color) LIKE ?', ["%{$search}%"]);
                });
            })->orderBy('id')->paginate(10);
        } else {
            return
                Color::where('is_active', true)->where('is_delete', false)->get()->map(function ($q) {
                    return [
                        'id' => $q->id,
                        'name' => $q->background_color.' '.$q->text_color,
                        'bgColor' => $q->background_color,
                        'textColor' => $q->text_color,
                    ];
                });
        }
    }

    public function getRoles(bool $main, $search = null)
    {
        if ($main) {
            return Role::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));

                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(description) LIKE ?', ["%{$search}%"]);
                });
            })->with(['users', 'permissions:id,name,label,group_name'])->orderBy('id')->paginate(10);
        } else {
            return
                Role::where('is_active', true)->where('is_delete', false)->get()->map(function ($role) {
                    return [
                        'id' => $role->id,
                        'name' => $role->name,
                    ];
                });
        }
    }

    public function getAgencies(bool $main, $search = null)
    {
        if ($main) {
            return Agency::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));
                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(slug) LIKE ?', ["%{$search}%"]);
                });
            })->orderBy('id', 'desc')->paginate(10);
        } else {

            $permissions = app(UserPermissions::class);

            if (Auth::check() && $permissions->shouldScopeToRegion(Auth::user()) && Auth::user()->is_verified) {
                return
                    Agency::where('is_active', true)->where('is_delete', false)->where('id', Auth::user()->profile->agency_array['id'])->get()->map(function ($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                        ];
                    });
            } else {
                return
                    Agency::where('is_active', true)->where('is_delete', false)->get()->map(function ($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                        ];
                    });
            }
        }
    }

    public function getRefs(string $main, $search = null, $type = null, $classification = null, $filterType = null)
    {
        switch ($main) {
            case 'option':

                return
                    Reference::where('is_active', true)->where('is_delete', false)
                        ->when($type, function ($query) use ($type) {
                            $query->where('type', $type);
                        })->when($classification, function ($query) use ($classification) {
                            $query->where('classification', $classification);
                        })
                        ->get()
                        ->map(function ($q) {
                            return [
                                'id' => $q->id,
                                'name' => $q->name,
                            ];
                        });
                break;
            case 'distinct':

                return
                    Reference::where('is_active', true)->where('is_delete', false)
                        ->select($type.' as name')
                        ->distinct()
                        ->get()
                        ->map(function ($q) {
                            return [
                                'id' => $q->name,
                                'name' => $q->name,
                            ];
                        });
                break;
            default:
                return Reference::where('is_delete', false)
                    ->when($filterType !== null, function ($query) use ($filterType) {
                        $query->where('type', $filterType);
                    })
                    ->when($search, function ($query) {
                        $search = strtolower(request('search'));

                        $query->where(function ($query) use ($search) {
                            $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                                ->orWhereRaw('LOWER(classification) LIKE ?', ["%{$search}%"])
                                ->orWhereRaw('LOWER(type) LIKE ?', ["%{$search}%"])
                                ->orWhereRaw('LOWER(others) LIKE ?', ["%{$search}%"]);
                        });
                    })
                    ->orderBy('id', 'desc')
                    ->paginate(10);
                break;
        }
    }

}
