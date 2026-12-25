<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PenaltyRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'group_id',
        'user_id',
        'contribution_id',
        'period_number',
        'penalty_type',
        'amount_cents',
        'status',
        'rule_applied',
        'explanation',
        'agreement_version',
        'applied_at',
        'settled_at',
        'resolved_by',
        'resolution_note',
    ];

    protected $casts = [
        'applied_at' => 'datetime',
        'settled_at' => 'datetime',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function contribution()
    {
        return $this->belongsTo(Contribution::class);
    }

    public function resolver()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
