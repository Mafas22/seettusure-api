<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Group extends Model
{
    protected $fillable = [
        'name',
        'organizer_id',
        'contribution_cents',
        'duration_months',
        'start_date',
        'status',
        'join_code',
    ];

    public function organizer()
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function isOrganizedBy($userId): bool
    {
        return (int) $this->organizer_id === (int) $userId;
    }

    public function members()
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    public function agreement()
    {
        return $this->hasOne(Agreement::class);
    }

    public function contributions()
    {
        return $this->hasMany(Contribution::class);
    }

    public function ledgerEntries()
    {
        return $this->hasMany(LedgerEntry::class)->orderBy('sequence', 'desc');
    }
}