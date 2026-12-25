<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Group extends Model
{
    protected $fillable = [
        'name',
        'organizer_id',
        'contribution_cents',
        'frequency',
        'duration_months',
        'start_date',
        'end_date',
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

    public function isDaily(): bool
    {
        return ($this->frequency ?? 'monthly') === 'daily';
    }

    public function isWeekly(): bool
    {
        return ($this->frequency ?? 'monthly') === 'weekly';
    }

    public function periodUnit(): string
    {
        return match ($this->frequency ?? 'monthly') {
            'daily' => 'day',
            'weekly' => 'week',
            default => 'month',
        };
    }

    public function periodLabel(): string
    {
        return match ($this->frequency ?? 'monthly') {
            'daily' => 'Day',
            'weekly' => 'Week',
            default => 'Month',
        };
    }

    public function members()
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['role', 'participation_status'])
            ->withTimestamps();
    }

    public function agreement()
    {
        return $this->hasOne(Agreement::class)
            ->where('status', 'active')
            ->orderByDesc('version');
    }

    public function agreements()
    {
        return $this->hasMany(Agreement::class)->orderByDesc('version');
    }

    public function contributions()
    {
        return $this->hasMany(Contribution::class);
    }

    public function ledgerEntries()
    {
        return $this->hasMany(LedgerEntry::class)->orderBy('sequence', 'desc');
    }

    public function penaltyRecords()
    {
        return $this->hasMany(PenaltyRecord::class)->orderByDesc('applied_at')->orderByDesc('id');
    }

    public function earlyExitRequests()
    {
        return $this->hasMany(EarlyExitRequest::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function calculationHistories()
    {
        return $this->hasMany(CalculationHistory::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function paymentEvidences()
    {
        return $this->hasMany(PaymentEvidence::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function disputes()
    {
        return $this->hasMany(Dispute::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function scheduledReports()
    {
        return $this->hasMany(ScheduledReport::class)->orderByDesc('generated_at')->orderByDesc('id');
    }
}