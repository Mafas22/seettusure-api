<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationDelivery extends Model
{
    protected $fillable = [
        'user_id',
        'group_id',
        'category',
        'channel',
        'dedupe_key',
        'title',
        'message',
        'status',
        'attempts',
        'last_error',
        'sent_at',
        'next_retry_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'next_retry_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }
}
