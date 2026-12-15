<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PayrollBatch extends Model
{
    protected $table = 'batches';


    protected $fillable = [
        'name',
        'region',
        'academic_term',
        'term_id',
        'school_year',
        'is_lock',
        'status',
        'generated_excel_path',
        'generated_excel_name',
        'generated_excel_at',
        'source',
        'is_historical',
        'imported_by',
        'imported_at',
        'import_file_path',
        'import_file_name',
        'import_file_hash',
        'generated_excel_hash',
    ];

    public function logs()
    {
        return $this->hasMany(BatchLog::class, 'batch_id');
    }

    public function latestLog()
    {
        return $this->hasOne(BatchLog::class, 'batch_id')->latestOfMany('created_at');
    }

    public function recipients()
    {
        return $this->hasMany(BatchRecipient::class, 'batch_id');
    }

    public function activityLogs()
    {
        return $this->hasMany(PayrollBatchActivityLog::class, 'batch_id');
    }

    public function revisions()
    {
        return $this->hasMany(PayrollBatchRevision::class, 'batch_id');
    }

    public function monthlyCredits()
    {
        return $this->hasMany(PayrollBatchMonthlyCredit::class, 'batch_id');
    }

    public function term()
    {
        return $this->belongsTo(Reference::class, 'term_id');
    }

}
