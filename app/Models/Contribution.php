<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contribution extends Model
{
    protected $fillable = [
        'group_id',
        'user_id',
        'period_number',
        'due_date',
        'amount_cents',
        'late_fee_cents',
        'status',
        'confirmed_at',
    ];
}