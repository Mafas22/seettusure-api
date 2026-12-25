<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalculationHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'group_id',
        'triggered_by',
        'calculation_type',
        'agreement_version',
        'validated_against_agreement',
        'total_contributions_cents',
        'outstanding_balance_cents',
        'total_penalties_cents',
        'total_payout_cents',
        'summary_note',
        'payload',
    ];

    protected $casts = [
        'validated_against_agreement' => 'boolean',
        'payload' => 'array',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
