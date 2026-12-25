<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EarlyExitRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'group_id',
        'user_id',
        'status',
        'reason',
        'agreement_version',
        'notice_days_required',
        'walkout_refund_allowed',
        'paid_periods',
        'remaining_periods',
        'expected_cents',
        'paid_cents',
        'remaining_obligation_cents',
        'late_fees_cents',
        'penalty_cents',
        'retained_in_group_cents',
        'final_settlement_cents',
        'payout_release_date',
        'rule_applied',
        'explanation',
        'breakdown',
        'reviewed_by',
        'reviewed_at',
        'organizer_note',
    ];

    protected $casts = [
        'walkout_refund_allowed' => 'boolean',
        'breakdown' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
