<?php

namespace App\Services;

use App\Models\Contribution;
use App\Models\Group;
use App\Models\LedgerEntry;
use App\Models\PenaltyRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes a confirmed contribution, its protected ledger entry and member signature.
 */
class ContributionRecorder
{
    public function __construct(private SeettuCalculator $calculator)
    {
    }

    public function canonical(Group $group, int $userId, int $period, int $amountCents, string $signedAt): string
    {
        return sprintf(
            '{"v":2,"group_id":%d,"user_id":%d,"period":%d,"amount_cents":%d,"signed_at":"%s"}',
            $group->id,
            $userId,
            $period,
            $amountCents,
            $signedAt
        );
    }

    public function verify(string $canonical, string $signatureB64, object $key): bool
    {
        $publicKey = base64_decode($key->public_key, true);
        $signature = base64_decode($signatureB64, true);

        return $publicKey !== false && $signature !== false
            && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $canonical, $publicKey);
    }

    public function activeKey(int $userId): ?object
    {
        return DB::table('member_keys')->where('user_id', $userId)->where('status', 'active')->first();
    }

    /** Next period the member has to pay. */
    public function nextPeriod(Group $group, int $userId): int
    {
        return Contribution::where('group_id', $group->id)->where('user_id', $userId)->count() + 1;
    }

    public function record(Group $group, User $user, int $period, int $amountCents, string $canonical, string $signature, object $key): array
    {
        $dueDate = $this->calculator->dueDate($group, $period);
        $calculator = $this->calculator;

        return DB::transaction(function () use ($group, $user, $period, $amountCents, $canonical, $signature, $key, $dueDate, $calculator) {
            $lastEntry = LedgerEntry::where('group_id', $group->id)
                ->orderBy('sequence', 'desc')->lockForUpdate()->first();

            $sequence = $lastEntry ? $lastEntry->sequence + 1 : 1;
            $prevHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);
            $recordHash = hash('sha256', $prevHash . "\n" . $canonical);

            $lateFeeCents = $calculator->lateFee($group, $amountCents, $dueDate, now());
            $status = $lateFeeCents > 0 ? 'late' : 'confirmed';

            $contribution = Contribution::create([
                'group_id' => $group->id,
                'user_id' => $user->id,
                'period_number' => $period,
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
                'canonical_record' => $canonical,
                'record_hash' => $recordHash,
                'prev_hash' => $prevHash,
            ]);

            DB::table('ledger_signatures')->insert([
                'ledger_entry_id' => $ledgerEntry->id,
                'member_key_id' => $key->id,
                'role' => 'member',
                'signature' => $signature,
                'created_at' => now(),
            ]);

            PenaltyRecord::where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->where('period_number', $period)
                ->where('penalty_type', 'overdue_fee')
                ->where('status', 'outstanding')
                ->delete();

            if ($lateFeeCents > 0) {
                $graceDays = $calculator->graceDays($group);
                $lateFeePct = $calculator->lateFeePercent($group);
                $version = (int) ($group->agreement?->version ?? 1);
                $pLabel = $group->periodLabel();

                PenaltyRecord::create([
                    'group_id' => $group->id,
                    'user_id' => $user->id,
                    'contribution_id' => $contribution->id,
                    'period_number' => $period,
                    'penalty_type' => 'late_fee',
                    'amount_cents' => $lateFeeCents,
                    'status' => 'outstanding',
                    'rule_applied' => "{$lateFeePct}% late fee after {$graceDays} grace day(s)",
                    'explanation' => "{$pLabel} {$period} was due on {$dueDate->toDateString()} with {$graceDays} grace day(s). Because payment was made on " . now()->format('Y-m-d') . ", a {$lateFeePct}% late fee of Rs. " . number_format($lateFeeCents / 100, 2) . " was applied under Group Rules v{$version}.",
                    'agreement_version' => $version,
                    'applied_at' => now(),
                ]);
            }

            return [
                'contribution_id' => (int) $contribution->id,
                'sequence' => $sequence,
                'late_fee_cents' => $lateFeeCents,
                'status' => $status,
                'period_number' => $period,
            ];
        });
    }
}
