<?php

namespace App\Http\Controllers;

use App\Models\Contribution;
use App\Models\PaymentEvidence;
use App\Services\AppCache;
use App\Services\ContributionRecorder;
use App\Services\SeettuCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Laravel\Firebase\Facades\Firebase;

class PaymentEvidenceController extends Controller
{
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /**
     * List payment evidence submissions and complete verification history for the group.
     */
    public function index(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()
            ->withCount(['contributions as my_paid_count' => fn ($q) => $q->where('user_id', $user->id)])
            ->findOrFail($groupId);

        $isOrganizer = $group->isOrganizedBy($user->id);
        $periodLabel = $group->periodLabel();

        $myPaidCount = (int) ($group->my_paid_count ?? 0);
        $suggestedPeriod = min((int) $group->duration_months, max(1, $myPaidCount > 0 ? $myPaidCount : 1));

        $query = PaymentEvidence::where('group_id', $group->id)
            ->with(['user:id,name', 'reviewer:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! $isOrganizer) {
            $query->where('user_id', $user->id);
        }

        $records = $query->get();

        $formatted = $records->map(fn (PaymentEvidence $e) => $this->formatEvidence($e, $periodLabel))->values();
        $pendingList = $formatted->where('status', 'pending')->values();

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'is_organizer' => $isOrganizer,
            'current_user_id' => (int) $user->id,
            'period_label' => $periodLabel,
            'duration_periods' => (int) $group->duration_months,
            'suggested_period' => $suggestedPeriod,
            'default_amount_cents' => (int) $group->contribution_cents,
            'summary' => [
                'total' => $formatted->count(),
                'pending' => $pendingList->count(),
                'accepted' => $formatted->where('status', 'accepted')->count(),
                'rejected' => $formatted->where('status', 'rejected')->count(),
            ],
            'pending_evidences' => $pendingList,
            'history' => $formatted,
        ]);
    }

    /**
     * Member uploads a payment receipt and/or transaction reference.
     */
    public function store(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->with('organizer')->findOrFail($groupId);

        $data = $request->validate([
            'period_number' => 'nullable|integer|min:1|max:' . (int) $group->duration_months,
            'payment_method' => 'required|string|in:bank_transfer,cash,mobile_wallet,other',
            'transaction_reference' => 'nullable|string|max:120',
            'member_note' => 'nullable|string|max:500',
            'receipt_base64' => 'nullable|string',
            'receipt_name' => 'nullable|string|max:200',
            'receipt_mime' => 'nullable|string|max:100',
            'signature' => 'nullable|string',
            'signed_at' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/'],
        ]);

        $ref = trim((string) ($data['transaction_reference'] ?? ''));
        $hasReceipt = ! empty($data['receipt_base64']);
        $isPayRequest = ! empty($data['signature']) && ! empty($data['signed_at']);
        $canonical = null;

        if ($isPayRequest) {
            $recorder = app(ContributionRecorder::class);

            if (($group->status ?? 'active') !== 'active') {
                return response()->json(['message' => "This Seettu group is currently {$group->status} and is not accepting payments."], 422);
            }
            if (($group->pivot->participation_status ?? 'active') !== 'active') {
                return response()->json(['message' => 'Your participation status does not allow new payments.'], 403);
            }

            $periodNumber = $recorder->nextPeriod($group, $user->id);
            if ($periodNumber > (int) $group->duration_months) {
                return response()->json(['message' => 'All payments of this Seettu are already completed.'], 422);
            }

            $dueDate = app(SeettuCalculator::class)->dueDate($group, $periodNumber);
            if ($dueDate->gt(now()->endOfDay())) {
                return response()->json(['message' => $group->periodLabel() . ' ' . $periodNumber . ' is not due yet. It opens on ' . $dueDate->format('Y-m-d') . '.'], 422);
            }

            $alreadyPending = PaymentEvidence::where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->where('period_number', $periodNumber)
                ->where('status', 'pending')
                ->exists();
            if ($alreadyPending) {
                return response()->json(['message' => 'You already sent a payment request for this payment. Please wait for the organiser to approve it.'], 422);
            }

            if ($data['payment_method'] !== 'cash' && ! $hasReceipt) {
                return response()->json(['message' => 'Please attach your payment receipt screenshot.'], 422);
            }

            try {
                $signedAtCarbon = \Carbon\Carbon::parse($data['signed_at']);
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Invalid signing time.'], 422);
            }
            if (abs(now()->timestamp - $signedAtCarbon->timestamp) > 600) {
                return response()->json(['message' => 'Confirmation expired. Please try again.'], 422);
            }

            $key = $recorder->activeKey($user->id);
            if (! $key) {
                return response()->json(['message' => 'No signing key registered for this account.'], 428);
            }

            $amountForSign = (int) $group->contribution_cents;
            $canonical = $recorder->canonical($group, $user->id, $periodNumber, $amountForSign, $data['signed_at']);
            if (! $recorder->verify($canonical, $data['signature'], $key)) {
                return response()->json(['message' => 'Invalid cryptographic signature.'], 403);
            }

            $data['period_number'] = $periodNumber;
        } elseif (empty($data['period_number'])) {
            return response()->json(['message' => 'Please choose which payment this is for.'], 422);
        } elseif ($ref === '' && ! $hasReceipt && ($data['payment_method'] ?? '') !== 'cash') {
            return response()->json([
                'message' => 'Please attach a receipt photo/PDF or enter a transaction reference.',
            ], 422);
        }

        $receiptPath = null;
        $receiptName = null;
        $receiptMime = null;

        if ($hasReceipt) {
            $mime = strtolower(trim((string) ($data['receipt_mime'] ?? 'image/jpeg')));
            if (! array_key_exists($mime, self::ALLOWED_MIMES)) {
                return response()->json([
                    'message' => 'Only JPG, PNG, WebP images, or PDF receipts are supported.',
                ], 422);
            }

            $raw = base64_decode($data['receipt_base64'], true);
            if ($raw === false || strlen($raw) === 0) {
                return response()->json([
                    'message' => 'Could not read the selected receipt file. Please try selecting it again.',
                ], 422);
            }

            if (strlen($raw) > 4 * 1024 * 1024) {
                return response()->json([
                    'message' => 'Receipt file is too large. Please choose a file under 4 MB.',
                ], 422);
            }

            $ext = self::ALLOWED_MIMES[$mime];
            $filename = 'receipt_' . $group->id . '_' . $user->id . '_' . Str::random(10) . '.' . $ext;
            $receiptPath = "receipts/group_{$group->id}/{$filename}";
            Storage::disk('local')->put($receiptPath, $raw);

            $receiptName = trim((string) ($data['receipt_name'] ?? "receipt.{$ext}"));
            $receiptMime = $mime;
        }

        $contribution = Contribution::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->where('period_number', (int) $data['period_number'])
            ->first();

        $evidence = PaymentEvidence::create([
            'group_id' => $group->id,
            'user_id' => $user->id,
            'contribution_id' => $contribution?->id,
            'period_number' => (int) $data['period_number'],
            'amount_cents' => (int) ($contribution?->amount_cents ?? $group->contribution_cents),
            'payment_method' => $data['payment_method'],
            'transaction_reference' => $ref !== '' ? $ref : null,
            'receipt_name' => $receiptName,
            'receipt_mime' => $receiptMime,
            'receipt_path' => $receiptPath,
            'member_note' => ! empty($data['member_note']) ? trim($data['member_note']) : null,
            'status' => 'pending',
            'signature' => $isPayRequest ? $data['signature'] : null,
            'signed_at' => $isPayRequest ? $data['signed_at'] : null,
            'canonical_record' => $canonical,
        ]);

        $periodLabel = $group->periodLabel();
        if (! $group->isOrganizedBy($user->id) && $group->organizer) {
            $methodText = $data['payment_method'] === 'cash' ? 'paid in cash' : 'paid by ' . str_replace('_', ' ', $data['payment_method']);
            $notifTitle = $isPayRequest ? 'Payment Approval Needed' : 'Payment Proof Submitted';
            $notifBody = $isPayRequest
                ? "{$user->name} says they {$methodText} Rs. " . number_format($evidence->amount_cents / 100, 2) . " for {$periodLabel} {$evidence->period_number} in '{$group->name}'. Please check and approve."
                : "{$user->name} submitted payment proof for {$periodLabel} {$evidence->period_number} in '{$group->name}'." . ($ref !== '' ? " Reference: {$ref}." : '');

            $group->organizer->appNotifications()->create([
                'group_id' => $group->id,
                'title' => $notifTitle,
                'message' => $notifBody,
            ]);

            $this->sendPush($group->organizer->fcm_token, $notifTitle, $notifBody, [
                'type' => 'payment_approval_needed',
                'group_id' => (string) $group->id,
                'evidence_id' => (string) $evidence->id,
            ]);
        }

        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => $isPayRequest
                ? 'Payment request sent. The organiser will check it and confirm your payment.'
                : 'Payment proof uploaded and sent to the organiser for review.',
            'evidence' => $this->formatEvidence($evidence->load(['user:id,name', 'reviewer:id,name']), $periodLabel),
        ], 201);
    }

    /**
     * Organiser accepts or rejects submitted payment evidence (with required rejection reason).
     */
    public function review(Request $request, $groupId, $evidenceId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json([
                'message' => 'Only the group organiser can accept or reject payment proof.',
            ], 403);
        }

        $data = $request->validate([
            'decision' => 'required|in:accepted,rejected',
            'rejection_reason' => 'required_if:decision,rejected|nullable|string|min:4|max:500',
            'review_note' => 'nullable|string|max:500',
        ]);

        $evidence = PaymentEvidence::where('group_id', $group->id)
            ->with('user')
            ->findOrFail($evidenceId);

        if ($evidence->status !== 'pending') {
            return response()->json([
                'message' => 'This payment proof has already been reviewed.',
            ], 422);
        }

        $recorded = null;
        if ($data['decision'] === 'accepted' && $evidence->signature && $evidence->canonical_record && $evidence->user) {
            $recorder = app(ContributionRecorder::class);
            $member = $evidence->user;
            $key = $recorder->activeKey($member->id);

            if ($recorder->nextPeriod($group, $member->id) !== (int) $evidence->period_number) {
                return response()->json([
                    'message' => 'This payment no longer matches the member\'s next due payment. Please reject it and ask the member to send a new request.',
                ], 422);
            }
            if (! $key || ! $recorder->verify($evidence->canonical_record, $evidence->signature, $key)) {
                return response()->json([
                    'message' => 'The member\'s confirmation could not be verified. Ask the member to send a new request.',
                ], 422);
            }

            try {
                $recorded = $recorder->record(
                    $group->loadMissing('agreement'),
                    $member,
                    (int) $evidence->period_number,
                    (int) $evidence->amount_cents,
                    $evidence->canonical_record,
                    $evidence->signature,
                    $key
                );
            } catch (\Throwable $e) {
                \Log::error('Approve payment failed: ' . $e->getMessage());
                return response()->json(['message' => 'Could not record this payment. Please refresh and try again.'], 409);
            }

            $evidence->contribution_id = $recorded['contribution_id'];
        }

        $evidence->update([
            'status' => $data['decision'],
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
            'rejection_reason' => $data['decision'] === 'rejected' ? trim((string) $data['rejection_reason']) : null,
            'review_note' => ! empty($data['review_note']) ? trim((string) $data['review_note']) : null,
        ]);

        $periodLabel = $group->periodLabel();
        if ($evidence->user) {
            if ($data['decision'] === 'accepted') {
                $notifTitle = $recorded !== null ? 'Payment Approved & Marked Paid' : 'Payment Proof Accepted';
                $msg = $recorded !== null
                    ? "Your payment of Rs. " . number_format($evidence->amount_cents / 100, 2) . " for {$periodLabel} {$evidence->period_number} in '{$group->name}' was approved by the organiser and marked as paid."
                        . (($recorded['late_fee_cents'] ?? 0) > 0 ? " Late fee: Rs. " . number_format($recorded['late_fee_cents'] / 100, 2) . "." : '')
                        . (! empty($evidence->review_note) ? " Note: {$evidence->review_note}" : '')
                    : "Your payment proof for {$periodLabel} {$evidence->period_number} in '{$group->name}' was accepted by the organiser."
                        . (! empty($evidence->review_note) ? " Note: {$evidence->review_note}" : '');
            } else {
                $notifTitle = $evidence->signature ? 'Payment Request Rejected' : 'Payment Proof Rejected';
                $msg = "Your payment for {$periodLabel} {$evidence->period_number} in '{$group->name}' was rejected. Reason: {$evidence->rejection_reason}";
            }

            $evidence->user->appNotifications()->create([
                'group_id' => $group->id,
                'title' => $notifTitle,
                'message' => $msg,
            ]);

            $this->sendPush($evidence->user->fcm_token, $notifTitle, $msg, [
                'type' => 'payment_review_result',
                'group_id' => (string) $group->id,
                'decision' => $data['decision'],
            ]);
        }

        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => $data['decision'] === 'accepted'
                ? ($recorded !== null ? 'Payment approved and member marked as paid!' : 'Payment proof accepted and member notified.')
                : 'Payment rejected and reason sent to member.',
            'evidence' => $this->formatEvidence($evidence->load(['user:id,name', 'reviewer:id,name']), $periodLabel),
        ]);
    }

    /**
     * Download/view the uploaded receipt file (organiser or uploader only).
     */
    public function receipt(Request $request, $groupId, $evidenceId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        $evidence = PaymentEvidence::where('group_id', $group->id)->findOrFail($evidenceId);

        if (! $group->isOrganizedBy($user->id) && (int) $evidence->user_id !== (int) $user->id) {
            return response()->json([
                'message' => 'You can only view your own payment receipts.',
            ], 403);
        }

        if (! $evidence->receipt_path || ! Storage::disk('local')->exists($evidence->receipt_path)) {
            return response()->json([
                'message' => 'No receipt file is attached to this entry.',
            ], 404);
        }

        $bytes = Storage::disk('local')->get($evidence->receipt_path);

        return response($bytes, 200, [
            'Content-Type' => $evidence->receipt_mime ?? 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="' . ($evidence->receipt_name ?? 'receipt') . '"',
        ]);
    }

    private function sendPush(?string $fcmToken, string $title, string $body, array $data = []): void
    {
        if (! $fcmToken) {
            return;
        }
        try {
            $fcm = CloudMessage::fromArray([
                'token' => $fcmToken,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $data,
                'android' => [
                    'priority' => 'high',
                    'notification' => [
                        'channel_id' => 'seettu_alerts_v7',
                        'sound' => 'default',
                        'default_sound' => true,
                        'default_vibrate_timings' => true,
                        'visibility' => 'public',
                        'tag' => 'seettu_pay_' . uniqid(),
                    ],
                ],
            ]);
            Firebase::messaging()->send($fcm);
        } catch (\Throwable $e) {
            \Log::warning('PaymentEvidence FCM Push Error: ' . $e->getMessage());
        }
    }

    private function formatEvidence(PaymentEvidence $e, string $periodLabel): array
    {
        $methodLabel = match ($e->payment_method) {
            'cash' => 'Cash',
            'mobile_wallet' => 'Mobile Wallet',
            'other' => 'Other',
            default => 'Bank Transfer',
        };

        $statusLabel = match ($e->status) {
            'accepted' => 'Accepted',
            'rejected' => 'Rejected',
            default => 'Waiting for Review',
        };

        return [
            'id' => (int) $e->id,
            'user_id' => (int) $e->user_id,
            'member_name' => $e->user?->name ?? 'Member',
            'period_number' => (int) $e->period_number,
            'period_text' => "{$periodLabel} {$e->period_number}",
            'amount_cents' => (int) $e->amount_cents,
            'payment_method' => $e->payment_method,
            'payment_method_label' => $methodLabel,
            'transaction_reference' => $e->transaction_reference,
            'has_receipt' => ! empty($e->receipt_path),
            'is_pay_request' => ! empty($e->signature),
            'receipt_name' => $e->receipt_name,
            'receipt_mime' => $e->receipt_mime,
            'member_note' => $e->member_note,
            'status' => $e->status,
            'status_label' => $statusLabel,
            'reviewed_by_name' => $e->reviewer?->name,
            'reviewed_at' => $e->reviewed_at?->format('Y-m-d H:i'),
            'rejection_reason' => $e->rejection_reason,
            'review_note' => $e->review_note,
            'created_at' => $e->created_at?->format('Y-m-d H:i'),
        ];
    }
}
