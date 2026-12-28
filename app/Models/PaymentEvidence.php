<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentEvidence extends Model
{
    use HasFactory;

    protected $table = 'payment_evidences';

    protected $fillable = [
        'group_id',
        'user_id',
        'contribution_id',
        'period_number',
        'amount_cents',
        'payment_method',
        'transaction_reference',
        'receipt_name',
        'receipt_mime',
        'receipt_path',
        'member_note',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'review_note',
        'signature',
        'signed_at',
        'canonical_record',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function contribution()
    {
        return $this->belongsTo(Contribution::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
