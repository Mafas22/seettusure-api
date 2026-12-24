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

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function ledgerEntry()
    {
        return $this->hasOne(LedgerEntry::class);
    }
}