<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OtpRequest extends Model
{
    protected $table = 'otp_requests';

    protected $fillable = [
        'user_id',
        'generated_token',
        'expires_at',
        'attempts',
        'status'
    ];
}
