<?php

namespace App\References;

use App\Models\Barangay;
use App\Models\City;
use App\Models\Province;
use App\Models\Region;
use App\Services\Access\UserPermissions;
use Illuminate\Support\Facades\Auth;

class LocationClass
{
    public function get_regions(bool $main, $search = null)
    {
        if ($main) {
            return Region::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));
                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(code) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(region) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(island) LIKE ?', ["%{$search}%"]);
                });
            })->orderBy('id')->paginate(10);
        } else {
            return
                Region::where('is_active', true)->where('is_delete', false)->get()->when($search, function ($query) {
                    $search = strtolower(request('search'));
                    $query->where(function ($query) use ($search) {
                        $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                    });
                })->map(function ($row) {
                    return [
                        'id' => $row->code,
                        'name' => $row->region,
                    ];
                });
        }
    }


    public function get_provinces(bool $main, $search = null)
    {
        if ($main) {
            return Province::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));

                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(code) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(old_name) LIKE ?', ["%{$search}%"]);
                });
            })->orderBy('id')->paginate(10);
        } else {
            return
                Province::where('is_active', true)->where('is_delete', false)->get()->when($search, function ($query) {
                    $search = strtolower(request('search'));
                    $query->where(function ($query) use ($search) {
                        $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                    });
                })->map(function ($row) {
                    return [
                        'id' => $row->code,
                        'name' => $row->name,
                    ];
                });
        }
    }


    public function get_cities(bool $main, $search = null)
    {
        if ($main) {
            return City::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));
                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(code) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(old_name) LIKE ?', ["%{$search}%"]);
                });
            })->orderBy('id')->paginate(10);
        } else {
            return
                City::where('is_active', true)->where('is_delete', false)->get()->when($search, function ($query) {
                    $search = strtolower(request('search'));
                    $query->where(function ($query) use ($search) {
                        $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                    });
                })->map(function ($row) {
                    return [
                        'id' => $row->code,
                        'name' => $row->name,
                    ];
                });
        }
    }

    public function get_barangay(bool $main, $search = null)
    {
        if ($main) {
            return Barangay::where('is_delete', false)->when($search, function ($query) {
                $search = strtolower(request('search'));
                $query->where(function ($query) use ($search) {
                    $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(code) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(old_name) LIKE ?', ["%{$search}%"]);
                });
            })->orderBy('id')->paginate(10);
        } else {
            return
                Barangay::where('is_active', true)->where('is_delete', false)->limit(10)->get()->when($search, function ($query) {
                    $search = strtolower(request('search'));
                    $query->where(function ($query) use ($search) {
                        $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                    });
                })->map(function ($row) {
                    return [
                        'id' => $row->code,
                        'name' => $row->name,
                    ];
                });
        }
    }

    public function getFullAddress($search  = '', $filterRegion = true)
    {

        return Barangay::where('is_active', true)
            ->where('is_delete', false)
            ->with(['cityCode.provinceCode.regionCode'])
            ->when(
                Auth::check() &&
                    app(UserPermissions::class)->shouldScopeToRegion(Auth::user()) &&
                    Auth::user()->is_verified && $filterRegion,
                function ($query) {
                    $region = Auth::user()->profile->agency->region_code;

                    $query->whereHas('cityCode.provinceCode.regionCode', function ($q) use ($region) {
                        $q->where('code', $region);
                    });
                }
            )
            ->when($search, function ($query, $search) {

                $search = strtolower($search);

                $query->where(function ($q) use ($search) {

                    // barangay
                    $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])

                        // city
                        ->orWhereHas('cityCode', function ($q) use ($search) {
                            $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                        })

                        // province
                        ->orWhereHas('cityCode.provinceCode', function ($q) use ($search) {
                            $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                        })

                        // region
                        ->orWhereHas('cityCode.provinceCode.regionCode', function ($q) use ($search) {
                            $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                        });
                });
            })
            ->limit(1000)
            ->get()
            ->map(function ($row) {
                return [
                    'id' => $row->code . '-' .
                        $row->cityCode->code . '-' .
                        $row->cityCode->provinceCode->code . '-' .
                        $row->cityCode->provinceCode->regionCode->code,

                    'name' => $row->name . ', ' .
                        $row->cityCode->name . ', ' .
                        $row->cityCode->provinceCode->name . ', ' .
                        $row->cityCode->provinceCode->regionCode->name,
                ];
            });
    }
}
