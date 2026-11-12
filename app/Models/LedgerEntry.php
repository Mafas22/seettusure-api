<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'group_id',
        'sequence',
        'entry_type',
        'contribution_id',
        'canonical_record',
        'record_hash',
        'prev_hash',
    ];
}