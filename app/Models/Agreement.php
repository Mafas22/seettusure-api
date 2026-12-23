<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Agreement extends Model
{
    protected $fillable = [
        'group_id',
        'version',
        'title',
        'status',
        'schedule_rules',
        'payout_rules',
        'late_fee_rules',
        'penalty_rules',
        'walkout_rules',
        'change_note',
        'terms_hash',
        'created_by',
        'effective_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'schedule_rules' => 'array',
        'payout_rules' => 'array',
        'late_fee_rules' => 'array',
        'penalty_rules' => 'array',
        'walkout_rules' => 'array',
        'effective_at' => 'datetime',
    ];

    public static function computeTermsHash(
        int $groupId,
        int $version,
        array $scheduleRules,
        array $payoutRules,
        array $lateFeeRules,
        array $penaltyRules,
        array $walkoutRules
    ): string {
        $payload = json_encode([
            'group_id' => $groupId,
            'version' => $version,
            'schedule_rules' => $scheduleRules,
            'payout_rules' => $payoutRules,
            'late_fee_rules' => $lateFeeRules,
            'penalty_rules' => $penaltyRules,
            'walkout_rules' => $walkoutRules,
        ], JSON_UNESCAPED_SLASHES);

        return hash('sha256', $payload);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function acceptances()
    {
        return $this->hasMany(AgreementAcceptance::class)->orderBy('decided_at', 'asc');
    }
}
