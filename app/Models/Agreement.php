<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Agreement extends Model
{
    protected $fillable = ['group_id', 'payout_rules', 'penalty_rules', 'walkout_rules'];

    // Tell Laravel to automatically convert these arrays to JSON for the database
    protected $casts = [
        'payout_rules' => 'array',
        'penalty_rules' => 'array',
        'walkout_rules' => 'array',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }
}