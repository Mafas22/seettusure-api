<?php

namespace App\Http\Controllers;

use App\Models\Contribution;
use App\Models\LedgerEntry;
use App\Models\PenaltyRecord;
use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Laravel\Firebase\Facades\Firebase;

class ContributionController extends Controller
{
    public function index(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement'])
            ->findOrFail($groupId);

        $matrix = $calculator->contributionMatrix($group);
        $matrix['current_user_id'] = (int) $user->id;
        $matrix['is_organizer'] = $group->isOrganizedBy($user->id);
        $matrix['my_summary'] = collect($matrix['members'])->firstWhere('user_id', (int) $user->id);

        // Members only see their own payment details; the organiser sees everyone's
        if (! $matrix['is_organizer']) {
            $matrix['members'] = collect($matrix['members'])->where('user_id', (int) $user->id)->values()->all();
            $matrix['payment_records'] = collect($matrix['payment_records'] ?? [])
                ->filter(fn ($r) => (int) ($r['user_id'] ?? 0) === (int) $user->id)->values()->all();
        }

        return response()->json($matrix);
    }

    public function store(Request $request, $groupId)
    {
        $data = $request->validate([
            'signature' => 'required|string',
            'signed_at' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/'],
        ]);

        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);
        $calculator = app(SeettuCalculator::class);
        $periodLabel = $group->periodLabel();
        $unitPlural = $group->periodUnit() . 's';

        if (($group->status ?? 'active') !== 'active') {
            return response()->json([
                'message' => "This Seettu group is currently {$group->status} and is not accepting new contributions.",
            ], 422);
        }

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json([
                'message' => 'Please use "Pay Due" to send a payment request. Your organiser will confirm it.',
            ], 403);
        }

        $pStatus = $group->pivot->participation_status ?? 'active';
        if ($pStatus !== 'active') {
            return response()->json([
                'message' => "Your participation status in this group is '{$pStatus}', so new contributions cannot be recorded.",
            ], 403);
        }

        // 1. The signing time must be recent
        try {
            $signedAt = Carbon::parse($data['signed_at']);
        } catch (Exception $e) {
            return response()->json(['message' => 'Invalid signing time.'], 422);
        }
        if (abs(now()->timestamp - $signedAt->timestamp) > 600) {
            return response()->json(['message' => 'Signature is too old. Please try again.'], 422);
        }

        // 2. The server decides the period and the amount
        $periodNumber = Contribution::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->count() + 1;

        if ($periodNumber > $group->duration_months) {
            return response()->json(['message' => "All {$unitPlural} of this Seettu are already paid."], 422);
        }

        // 2b. Rule A: a period can only be paid once it is due
        $dueDate = $calculator->dueDate($group, $periodNumber);
        if ($dueDate->gt(now()->endOfDay())) {
            return response()->json([
                'message' => $periodLabel . ' ' . $periodNumber . ' is not due yet. It opens on ' . $dueDate->format('Y-m-d') . '.',
            ], 422);
        }

        $amountCents = (int) $group->contribution_cents;

        // 3. The server rebuilds the exact record that must have been signed
        $canonicalRecord = sprintf(
            '{"v":2,"group_id":%d,"user_id":%d,"period":%d,"amount_cents":%d,"signed_at":"%s"}',
            $group->id,
            $user->id,
            $periodNumber,
            $amountCents,
            $data['signed_at']
        );

        // 4. Verify against the REGISTERED key, never a key sent in the request
        $key = DB::table('member_keys')
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if (!$key) {
            return response()->json(['message' => 'No signing key registered for this account.'], 428);
        }

        $publicKey = base64_decode($key->public_key, true);
        $signature = base64_decode($data['signature'], true);

        if ($publicKey === false || $signature === false
            || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $canonicalRecord, $publicKey)) {
            return response()->json(['message' => 'Invalid cryptographic signature.'], 403);
        }

        // 5. Save contribution + ledger entry + signature atomically
        try {
            $result = DB::transaction(function () use ($group, $user, $periodNumber, $amountCents, $canonicalRecord, $data, $key, $calculator, $dueDate) {

                $lastEntry = LedgerEntry::where('group_id', $group->id)
                    ->orderBy('sequence', 'desc')
                    ->lockForUpdate()
                    ->first();

                $sequence = $lastEntry ? $lastEntry->sequence + 1 : 1;
                $prevHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);
                $recordHash = hash('sha256', $prevHash . "\n" . $canonicalRecord);

                $lateFeeCents = $calculator->lateFee($group, $amountCents, $dueDate, now());
                $status = $lateFeeCents > 0 ? 'late' : 'confirmed';

                $contribution = Contribution::create([
                    'group_id' => $group->id,
                    'user_id' => $user->id,
                    'period_number' => $periodNumber,
                    'due_date' => $dueDate->toDateString(),
                    'amount_cents' => $amountCents,
                    'late_fee_cents' => $lateFeeCents,
                    'status' => $status,
                    'confirmed_at' => now(),
                ]);

                $ledgerEntry = LedgerEntry::create([
                    'group_id' => $group->id,
                    'sequence' => $sequence,
                    'entry_type' => 'contribution',
                    'contribution_id' => $contribution->id,
                    'canonical_record' => $canonicalRecord,
                    'record_hash' => $recordHash,
                    'prev_hash' => $prevHash,
                ]);

                DB::table('ledger_signatures')->insert([
                    'ledger_entry_id' => $ledgerEntry->id,
                    'member_key_id' => $key->id,
                    'role' => 'member',
                    'signature' => $data['signature'],
                    'created_at' => now(),
                ]);

                // Clear any unpaid overdue_fee placeholder for this period now that payment is recorded
                PenaltyRecord::where('group_id', $group->id)
                    ->where('user_id', $user->id)
                    ->where('period_number', $periodNumber)
                    ->where('penalty_type', 'overdue_fee')
                    ->where('status', 'outstanding')
                    ->delete();

                // Record permanent late payment penalty history if paid after grace period
                if ($lateFeeCents > 0) {
                    $graceDays = $calculator->graceDays($group);
                    $lateFeePct = $calculator->lateFeePercent($group);
                    $version = (int) ($group->agreement?->version ?? 1);
                    $pLabel = $group->periodLabel();

                    PenaltyRecord::create([
                        'group_id' => $group->id,
                        'user_id' => $user->id,
                        'contribution_id' => $contribution->id,
                        'period_number' => $periodNumber,
                        'penalty_type' => 'late_fee',
                        'amount_cents' => $lateFeeCents,
                        'status' => 'outstanding',
                        'rule_applied' => "{$lateFeePct}% late fee after {$graceDays} grace day(s)",
                        'explanation' => "{$pLabel} {$periodNumber} was due on {$dueDate->toDateString()} with {$graceDays} grace day(s). Because payment was made on " . now()->format('Y-m-d') . ", a {$lateFeePct}% late fee of Rs. " . number_format($lateFeeCents / 100, 2) . " was applied under Group Rules v{$version}.",
                        'agreement_version' => $version,
                        'applied_at' => now(),
                    ]);
                }

                return [
                    'sequence' => $sequence,
                    'record_hash' => $recordHash,
                    'late_fee_cents' => $lateFeeCents,
                    'status' => $status,
                    'period_number' => $periodNumber,
                ];
            });
        } catch (QueryException $e) {
            \Log::error('Contribution save failed: ' . $e->getMessage());
            return response()->json(['message' => 'This month was already recorded, or another payment is in progress. Please refresh.'], 409);
        } catch (Exception $e) {
            \Log::error('Contribution save failed: ' . $e->getMessage());
            return response()->json(['message' => 'Could not save the contribution.'], 500);
        }

        // --- IN-APP NOTIFICATIONS ---
        $user->appNotifications()->create([
            'group_id' => $group->id,
            'title' => 'Contribution Recorded',
            'message' => 'You successfully recorded a contribution of Rs. ' . number_format($amountCents / 100, 2) . ' for ' . $periodLabel . ' ' . $result['period_number'] . '.'
        ]);

        if (! $group->isOrganizedBy($user->id) && $group->organizer) {
            $group->organizer->appNotifications()->create([
                'group_id' => $group->id,
                'title' => 'Member Contribution Received',
                'message' => "{$user->name} recorded Rs. " . number_format($amountCents / 100, 2) . " for {$periodLabel} {$result['period_number']} in '{$group->name}'.",
            ]);
        }

        if ($result['late_fee_cents'] > 0) {
            $user->appNotifications()->create([
                'group_id' => $group->id,
                'title' => 'Late Fee Applied',
                'message' => 'A late fee of Rs. ' . number_format($result['late_fee_cents'] / 100, 2) . ' was applied to your ' . $periodLabel . ' ' . $result['period_number'] . ' contribution.'
            ]);
        }

        // --- PUSH NOTIFICATION (FCM V1) ---
        if ($user->fcm_token) {
            try {
                $fcm = CloudMessage::fromArray([
                    'token' => $user->fcm_token,
                    'notification' => [
                        'title' => 'SeettuSure Payment Successful',
                        'body' => $periodLabel . ' ' . $result['period_number'] . ' contribution of Rs. ' . number_format($amountCents / 100, 2) . ' was verified.',
                    ],
                    'data' => [
                        'period_number' => (string) $result['period_number'],
                    ],
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'channel_id' => 'seettu_alerts_v7',
                            'sound' => 'default',
                            'default_sound' => true,
                            'default_vibrate_timings' => true,
                            'visibility' => 'public',
                            'tag' => 'seettu_' . uniqid() . '_' . $result['period_number'],
                        ],
                    ],
                ]);

                Firebase::messaging()->send($fcm);
            } catch (Exception $e) {
                \Log::error('FCM Push Error: ' . $e->getMessage());
            }
        }

        AppCache::invalidateGroup((int) $group->id);

        $message = 'Payment recorded and protected!';
        if ($result['late_fee_cents'] > 0) {
            $message .= ' A late fee of Rs. ' . number_format($result['late_fee_cents'] / 100, 2) . ' was applied.';
        }

        return response()->json([
            'message' => $message,
            'data' => $result,
        ], 201);
    }
}