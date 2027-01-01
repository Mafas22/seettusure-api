<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\Contribution;
use App\Models\LedgerEntry;
use App\Models\PoolAttestation;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttestationController extends Controller
{
    /**
     * Show current recorded pool balance, active member confirmations,
     * any flagged mismatches, and full attestation history.
     */
    public function index(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $time = $calculator->timeState($group);
        $currentPeriod = (int) $time['current_period'];
        $recordedPoolCents = (int) $group->contributions->sum('amount_cents');
        $lateFeesCents = (int) $group->contributions->sum('late_fee_cents');
        $paymentsCount = $group->contributions->count();

        $attestations = PoolAttestation::where('group_id', $group->id)
            ->with(['user:id,name', 'ledgerEntry:id,sequence,record_hash'])
            ->orderByDesc('id')
            ->get();

        $activeMembers = $group->members
            ->filter(fn ($m) => ($m->pivot->participation_status ?? 'active') === 'active')
            ->values();

        // Latest attestation per member for the current period
        $latestThisPeriodByUser = $attestations
            ->where('period_number', $currentPeriod)
            ->unique('user_id')
            ->keyBy('user_id');

        $confirmedCount = 0;
        $mismatchCount = 0;
        $memberStatuses = [];

        foreach ($activeMembers as $m) {
            $att = $latestThisPeriodByUser->get($m->id);
            $hasDrifted = $att && (int) $att->recorded_pool_cents !== $recordedPoolCents;

            if ($att && $att->status === 'mismatch') {
                $mismatchCount++;
            } elseif ($att && ! $hasDrifted) {
                $confirmedCount++;
            }

            $memberStatuses[] = [
                'user_id' => (int) $m->id,
                'name' => $m->name,
                'role' => $m->pivot->role ?? 'member',
                'status' => $att
                    ? ($att->status === 'mismatch'
                        ? 'mismatch'
                        : ($hasDrifted ? 'outdated' : 'confirmed'))
                    : 'pending',
                'attested_pool_cents' => $att ? (int) $att->attested_pool_cents : null,
                'recorded_pool_cents' => $att ? (int) $att->recorded_pool_cents : null,
                'mismatch_cents' => $att ? (int) $att->mismatch_cents : 0,
                'note' => $att?->note,
                'attested_at' => $att?->attested_at?->format('Y-m-d H:i'),
                'ledger_sequence' => $att?->ledgerEntry?->sequence,
            ];
        }

        $myLatest = $latestThisPeriodByUser->get($user->id);
        $myNeedsConfirm = ! $myLatest || (int) $myLatest->recorded_pool_cents !== $recordedPoolCents;

        $flaggedMismatches = $attestations
            ->where('status', 'mismatch')
            ->values()
            ->map(fn (PoolAttestation $a) => $this->formatAttestation($a, $recordedPoolCents));

        $history = $attestations
            ->values()
            ->map(fn (PoolAttestation $a) => $this->formatAttestation($a, $recordedPoolCents));

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'period_label' => $group->periodLabel(),
            'current_period' => $currentPeriod,
            'recorded_pool_cents' => $recordedPoolCents,
            'late_fees_cents' => $lateFeesCents,
            'payments_count' => $paymentsCount,
            'active_members_count' => $activeMembers->count(),
            'confirmed_count' => $confirmedCount,
            'mismatch_count' => $mismatchCount,
            'my_needs_confirm' => $myNeedsConfirm,
            'member_statuses' => $memberStatuses,
            'mismatches' => $flaggedMismatches,
            'history' => $history,
        ]);
    }

    /**
     * Store a member's digitally signed pool balance attestation in the append-only ledger.
     */
    public function store(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()->with(['members', 'contributions'])->findOrFail($groupId);

        $data = $request->validate([
            'matches' => 'required|boolean',
            'attested_amount' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:500',
            'signature' => 'required|string',
            'signed_at' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/'],
        ]);

        try {
            $signedAt = Carbon::parse($data['signed_at']);
            if (abs(now()->timestamp - $signedAt->timestamp) > 600) {
                return response()->json(['message' => 'Confirmation expired. Please try again.'], 422);
            }
        } catch (Exception $e) {
            return response()->json(['message' => 'Invalid confirmation timestamp.'], 422);
        }

        $time = $calculator->timeState($group);
        $currentPeriod = (int) $time['current_period'];
        $recordedPoolCents = (int) Contribution::where('group_id', $group->id)->sum('amount_cents');

        $matches = (bool) $data['matches'];
        $attestedPoolCents = $matches
            ? $recordedPoolCents
            : (isset($data['attested_amount'])
                ? (int) round(((float) $data['attested_amount']) * 100)
                : $recordedPoolCents);

        if (! $matches && $attestedPoolCents === $recordedPoolCents && empty(trim($data['note'] ?? ''))) {
            return response()->json([
                'message' => 'Please enter the balance amount you expected or explain the difference.',
            ], 422);
        }

        $effectiveMatches = $matches && ($attestedPoolCents === $recordedPoolCents);
        $mismatchCents = $attestedPoolCents - $recordedPoolCents;
        $status = $effectiveMatches ? 'confirmed' : 'mismatch';

        // Rebuild exact canonical record signed on the phone
        $canonicalRecord = sprintf(
            '{"v":2,"type":"attestation","group_id":%d,"user_id":%d,"period":%d,"recorded_pool_cents":%d,"attested_pool_cents":%d,"matches":%s,"signed_at":"%s"}',
            $group->id,
            $user->id,
            $currentPeriod,
            $recordedPoolCents,
            $attestedPoolCents,
            $effectiveMatches ? 'true' : 'false',
            $data['signed_at']
        );

        // Verify against the member's registered active Ed25519 public key
        $key = DB::table('member_keys')
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if (! $key) {
            return response()->json(['message' => 'No device security key registered for your account.'], 428);
        }

        $pk = base64_decode($key->public_key, true);
        $sig = base64_decode($data['signature'], true);
        if ($pk === false || $sig === false
            || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($sig, $canonicalRecord, $pk)) {
            return response()->json(['message' => 'Could not verify your device signature. Please refresh and try again.'], 403);
        }

        $saved = DB::transaction(function () use (
            $group,
            $user,
            $currentPeriod,
            $recordedPoolCents,
            $attestedPoolCents,
            $mismatchCents,
            $status,
            $data,
            $canonicalRecord,
            $key
        ) {
            $lastEntry = LedgerEntry::where('group_id', $group->id)
                ->orderBy('sequence', 'desc')
                ->lockForUpdate()
                ->first();

            $sequence = $lastEntry ? $lastEntry->sequence + 1 : 1;
            $prevHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);
            $recordHash = hash('sha256', $prevHash . "\n" . $canonicalRecord);

            $ledgerEntry = LedgerEntry::create([
                'group_id' => $group->id,
                'sequence' => $sequence,
                'entry_type' => 'attestation',
                'contribution_id' => null,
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

            $att = PoolAttestation::create([
                'group_id' => $group->id,
                'user_id' => $user->id,
                'ledger_entry_id' => $ledgerEntry->id,
                'period_number' => $currentPeriod,
                'recorded_pool_cents' => $recordedPoolCents,
                'attested_pool_cents' => $attestedPoolCents,
                'mismatch_cents' => $mismatchCents,
                'status' => $status,
                'note' => ! empty(trim($data['note'] ?? '')) ? trim($data['note']) : null,
                'attested_at' => now(),
            ]);

            return [
                'attestation_id' => $att->id,
                'sequence' => $sequence,
                'status' => $status,
            ];
        });

        // Notify group members immediately when a balance mismatch is flagged (batched insert)
        if ($status === 'mismatch') {
            $recStr = 'Rs. ' . number_format($recordedPoolCents / 100, 2);
            $attStr = 'Rs. ' . number_format($attestedPoolCents / 100, 2);
            $now = now();
            $rows = $group->members
                ->filter(fn ($member) => (int) $member->id !== (int) $user->id)
                ->map(fn ($member) => [
                    'user_id' => $member->id,
                    'group_id' => $group->id,
                    'category' => 'general',
                    'title' => 'Balance Mismatch Flagged',
                    'message' => "{$user->name} reported a balance difference in '{$group->name}' (expected {$attStr} vs recorded {$recStr}).",
                    'is_read' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->values()
                ->all();
            if (! empty($rows)) {
                AppNotification::insert($rows);
            }
        }

        return response()->json([
            'message' => $status === 'confirmed'
                ? "Balance confirmed and saved (Receipt #{$saved['sequence']})."
                : "Balance difference flagged and saved (Receipt #{$saved['sequence']}). Group members have been notified.",
            'data' => $saved,
        ], 201);
    }

    private function formatAttestation(PoolAttestation $a, int $currentRecordedCents): array
    {
        return [
            'id' => (int) $a->id,
            'user_id' => (int) $a->user_id,
            'member_name' => $a->user?->name ?? 'Member',
            'period_number' => (int) $a->period_number,
            'recorded_pool_cents' => (int) $a->recorded_pool_cents,
            'attested_pool_cents' => (int) $a->attested_pool_cents,
            'mismatch_cents' => (int) $a->mismatch_cents,
            'status' => $a->status,
            'balance_changed_since' => (int) $a->recorded_pool_cents !== $currentRecordedCents,
            'note' => $a->note,
            'attested_at' => $a->attested_at?->format('Y-m-d H:i'),
            'ledger_sequence' => $a->ledgerEntry?->sequence,
        ];
    }
}
