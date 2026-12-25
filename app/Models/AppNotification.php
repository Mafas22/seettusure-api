<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppNotification extends Model
{
    protected $fillable = ['user_id', 'group_id', 'category', 'title', 'message', 'is_read'];

    protected $casts = [
        'is_read' => 'boolean',
    ];
}
