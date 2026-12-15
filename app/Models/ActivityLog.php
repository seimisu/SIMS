<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    protected $table = 'activity_logs';

    protected $fillable = [
        'scholar_id',
        'previous_data',
        'changes_data',
        'created_by',
        'request_type',
    ];

    protected $casts = [
        'previous_data' => 'array',
        'changes_data' => 'array',
    ];

    protected $appends = ['previous_formatted', 'changes_formatted'];

    public function transformFormat($data)
    {
        $lookups = [
            'barangay_code' => [
                'model' => Barangay::class,
                'search' => 'code',
                'display' => 'name',
                'new_key' => 'barangay',
            ],
            'municipality_code' => [
                'model' => City::class,
                'search' => 'code',
                'display' => 'name',
                'new_key' => 'municipality',
            ],
            'province_code' => [
                'model' => Province::class,
                'search' => 'code',
                'display' => 'name',
                'new_key' => 'province',
            ],
            'region_code' => [
                'model' => Region::class,
                'search' => 'code',
                'display' => 'name',
                'new_key' => 'region',
            ],
            'campus_id' => [
                'model' => Campus::class,
                'search' => 'id',
                'display' => 'generated_name',
                'new_key' => 'campus',
            ],
            'campus_course_id' => [
                'model' => Course::class,
                'search' => 'id',
                'display' => 'name',
                'new_key' => 'course',
            ],
            'curriculum_id' => [
                'model' => Curriculum::class,
                'search' => 'id',
                'display' => 'years',
                'new_key' => 'curriculum',
                'prefix' => 'Curriculum ',
            ],
        ];

        foreach ($lookups as $field => $lookup) {
            if (! isset($data[$field])) {
                continue;
            }

            $value = $lookup['model']::where(
                $lookup['search'],
                $data[$field]
            )->value($lookup['display']);

            $data[$lookup['new_key']] = $value
                ? ($lookup['prefix'] ?? '').$value
                : null;

            unset($data[$field]);
        }

        return $data;

    }

    public function getPreviousFormattedAttribute()
    {
        return $this->transformFormat($this->previous_data);
    }

    public function getChangesFormattedAttribute()
    {
        return $this->transformFormat($this->changes_data);
    }

    public function scholar()
    {
        return $this->belongsTo(Scholar::class, 'id', 'scholar_id');
    }
}
