<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ScheduledReport extends Model
{
    use HasFactory;

    protected $fillable = [
        'group_id',
        'generated_by',
        'filter_member_id',
        'report_type',
        'period_start',
        'period_end',
        'is_automated',
        'expected_cents',
        'collected_cents',
        'outstanding_cents',
        'penalties_cents',
        'overdue_count',
        'collection_rate_percent',
        'summary_data',
        'generated_at',
    ];

    protected $casts = [
        'is_automated' => 'boolean',
        'summary_data' => 'array',
        'generated_at' => 'datetime',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function generator()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function filterMember()
    {
        return $this->belongsTo(User::class, 'filter_member_id');
    }
}
