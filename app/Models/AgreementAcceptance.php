<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgreementAcceptance extends Model
{
    protected $fillable = [
        'agreement_id',
        'user_id',
        'decision',
        'comment',
        'decided_at',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
    ];

    public function agreement()
    {
        return $this->belongsTo(Agreement::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
