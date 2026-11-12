<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    // This table has no updated_at column: ledger rows never change.
    public const UPDATED_AT = null;
}