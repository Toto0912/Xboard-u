<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailLog extends Model
{
    protected $table = 'v2_mail_log';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'attempt' => 'integer',
        'is_final' => 'boolean',
        'updated_at' => 'timestamp'
    ];
}
