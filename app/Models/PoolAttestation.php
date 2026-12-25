<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoolAttestation extends Model
{
    protected $fillable = [
        'group_id',
        'user_id',
        'ledger_entry_id',
        'period_number',
        'recorded_pool_cents',
        'attested_pool_cents',
        'mismatch_cents',
        'status',
        'note',
        'attested_at',
    ];

    protected $casts = [
        'attested_at' => 'datetime',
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
        return $this->belongsTo(LedgerEntry::class);
    }
}
