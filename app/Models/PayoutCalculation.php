<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayoutCalculation extends Model
{
    protected $fillable = [
        'group_id',
        'calculated_by',
        'calculation_type',
        'agreement_version',
        'group_status',
        'current_period',
        'penalty_policy',
        'penalty_percent',
        'total_paid_cents',
        'total_late_fees_cents',
        'total_penalties_cents',
        'total_payout_cents',
        'snapshot',
        'note',
        'calculated_at',
    ];

    protected $casts = [
        'snapshot' => 'array',
        'calculated_at' => 'datetime',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function calculator()
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }
}
