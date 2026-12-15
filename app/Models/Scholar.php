<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Scholar extends Model
{
    protected $table = 'scholars';

    protected $connection = 'pgsql';

    protected $fillable = [
        'spas_no',
        'status_id',
        'academic_status',
        'program_id',
        'type_id',
        'category_id',
        'is_active',
        'is_delete',
        'created_by',
        'updated_by',
        'activation_token',
        'activated_at',
        'award_year',
        'verified_by',
        'verified_at',
        'validate_status',
    ];

    public function logs()
    {
        return $this->hasMany(ActivityLog::class, 'scholar_id', 'id');
    }

    public function payrolls()
    {
        return $this->hasMany(BatchRecipient::class, 'scholar_id', 'id');
    }

    public function requestHistory()
    {
        return $this->hasMany(RequestHistory::class, 'scholar_id', 'id');
    }

    public function subjectRequest()
    {
        return $this->hasMany(StudentSubject::class, 'spas_no', 'spas_no');
    }

    public function profileRequest()
    {
        return $this->hasMany(StudentProfileRequest::class, 'scholar_id', 'id');
    }

    public function landbankRequest()
    {
        return $this->hasMany(StudentLandbankRequest::class, 'scholar_id', 'id');
    }

    public function status()
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function scopeWhereScholarStatus($query, string $status)
    {
        return $query->whereHas('status', fn ($statusQuery) => $statusQuery
            ->where('type', 'scholar')
            ->whereRaw('UPPER(name) = ?', [Str::upper(trim($status))]));
    }

    public function scopeWhereScholarStatusIn($query, array $statuses)
    {
        $names = collect($statuses)->map(fn ($status) => Str::upper(trim($status)))->all();

        return $query->whereHas('status', fn ($statusQuery) => $statusQuery
            ->where('type', 'scholar')
            ->whereIn(DB::raw('UPPER(name)'), $names));
    }

    public function scopeWhereScholarStatusNotIn($query, array $statuses)
    {
        $names = collect($statuses)->map(fn ($status) => Str::upper(trim($status)))->all();

        return $query->whereHas('status', fn ($statusQuery) => $statusQuery
            ->where('type', 'scholar')
            ->whereNotIn(DB::raw('UPPER(name)'), $names));
    }

    public function isBlockedFromServices(): bool
    {
        return \App\Services\Scholar\ScholarStatus::blocksServices(
            $this->status?->name ?? $this->academic_status
        );
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function mainProgram()
    {
        return $this->belongsTo(Reference::class, 'category_id');
    }

    public function landbank()
    {
        return $this->hasOne(ScholarLandbank::class, 'scholar_id');
    }

    public function type()
    {
        return $this->belongsTo(Reference::class, 'type_id');
    }

    public function profile()
    {
        return $this->hasOne(ScholarProfile::class, 'scholar_id');
    }

    public function address()
    {
        return $this->hasOne(ScholarAddress::class, 'scholar_id', 'id');
    }

    public function addressCurrent()
    {
        return $this->hasOne(ScholarCurrentAddress::class, 'scholar_id', 'id');
    }

    public function parent()
    {
        return $this->hasOne(ScholarParentDetails::class, 'scholar_id');
    }

    public function schoolInfo()
    {
        return $this->hasMany(ScholarSchoolInfo::class, 'scholar_id');
    }

    public function termRecords()
    {
        return $this->hasMany(ScholarTerm::class, 'scholar_id');
    }

    public function getTypeArrayAttribute()
    {
        return $this->type_id ? $this->type->only('id', 'name') : null;
    }
}
