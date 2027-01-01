<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\PenaltyRecord;
use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;

class PenaltyController extends Controller
{
    /**
     * Automatically detect overdue payments & final-two-periods penalties,
     * sync penalty history records, and return full penalty details + explanations.
     */
    public function index(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement', 'penaltyRecords.user:id,name', 'penaltyRecords.resolver:id,name'])
            ->findOrFail($groupId);

        $overview = $calculator->penaltyOverview($group);
        $changed = $this->syncPenaltyRecords($group, $overview);

        // Reuse eager-loaded records if nothing changed; only reload when sync actually wrote rows
        $records = $changed
            ? PenaltyRecord::where('group_id', $group->id)
                ->with(['user:id,name', 'resolver:id,name'])
                ->orderByDesc('applied_at')
                ->orderByDesc('id')
                ->get()
            : $group->penaltyRecords
                ->sortByDesc(fn (PenaltyRecord $r) => [$r->applied_at?->timestamp ?? 0, $r->id])
                ->values();

        $periodLabel = $group->periodLabel();
        $overdueCount = count($overview['overdue_contributions']);

        $outstandingTotalCents = (int) $records->where('status', 'outstanding')->sum('amount_cents');
        $settledTotalCents = (int) $records->where('status', 'settled')->sum('amount_cents');
        $waivedTotalCents = (int) $records->where('status', 'waived')->sum('amount_cents');

        // Per-member tracking of outstanding penalties
        $memberPenalties = [];
        foreach ($group->members as $member) {
            $uid = (int) $member->id;
            $mine = $records->where('user_id', $uid);
            $myOverdue = array_values(array_filter(
                $overview['overdue_contributions'],
                fn ($o) => (int) $o['user_id'] === $uid
            ));
            $myFinalTwo = collect($overview['final_two_penalties'])->firstWhere('user_id', $uid);

            $memberPenalties[] = [
                'user_id' => $uid,
                'name' => $member->name,
                'role' => ($member->pivot->role ?? 'member') === 'organizer' ? 'Organiser' : 'Member',
                'overdue_count' => count($myOverdue),
                'overdue_amount_cents' => array_sum(array_column($myOverdue, 'amount_cents')),
                'outstanding_penalty_cents' => (int) $mine->where('status', 'outstanding')->sum('amount_cents'),
                'outstanding_penalty_count' => $mine->where('status', 'outstanding')->count(),
                'settled_penalty_cents' => (int) $mine->where('status', 'settled')->sum('amount_cents'),
                'waived_penalty_cents' => (int) $mine->where('status', 'waived')->sum('amount_cents'),
                'has_final_two_penalty' => $myFinalTwo !== null,
                'final_two_penalty_cents' => $myFinalTwo ? (int) $myFinalTwo['penalty_cents'] : 0,
            ];
        }

        usort($memberPenalties, fn ($a, $b) => $b['outstanding_penalty_cents'] <=> $a['outstanding_penalty_cents']);

        $mySummary = collect($memberPenalties)->firstWhere('user_id', (int) $user->id);

        $history = $records->map(function (PenaltyRecord $r) use ($periodLabel) {
            $title = match ($r->penalty_type) {
                'late_fee' => $r->period_number
                    ? "Late Payment Fee ({$periodLabel} {$r->period_number})"
                    : 'Late Payment Fee',
                'overdue_fee' => $r->period_number
                    ? "Overdue Payment Fee ({$periodLabel} {$r->period_number})"
                    : 'Overdue Payment Fee',
                'final_two_missed' => 'Missing Final 2 Periods Penalty',
                'early_exit' => 'Early Exit Penalty',
                default => 'Group Penalty',
            };

            $statusLabel = match ($r->status) {
                'settled' => 'Paid / Cleared',
                'waived' => 'Waived by Organiser',
                default => 'Unpaid (Deducted at Payout)',
            };

            return [
                'id' => (int) $r->id,
                'user_id' => (int) $r->user_id,
                'member_name' => $r->user?->name ?? 'Member',
                'period_number' => $r->period_number ? (int) $r->period_number : null,
                'penalty_type' => $r->penalty_type,
                'title' => $title,
                'amount_cents' => (int) $r->amount_cents,
                'status' => $r->status,
                'status_label' => $statusLabel,
                'rule_applied' => $r->rule_applied,
                'explanation' => $r->explanation,
                'agreement_version' => (int) $r->agreement_version,
                'applied_at' => $r->applied_at?->format('Y-m-d H:i'),
                'settled_at' => $r->settled_at?->format('Y-m-d H:i'),
                'resolved_by_name' => $r->resolver?->name,
                'resolution_note' => $r->resolution_note,
            ];
        })->values();

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'period_label' => $periodLabel,
            'period_unit' => $group->periodUnit(),
            'is_organizer' => $group->isOrganizedBy($user->id),
            'current_user_id' => (int) $user->id,
            'agreement_version' => $overview['agreement_version'],
            'rules_summary' => $overview['rules_summary'],
            'group_totals' => [
                'overdue_payments_count' => $overdueCount,
                'outstanding_penalties_cents' => $outstandingTotalCents,
                'outstanding_penalties_count' => $records->where('status', 'outstanding')->count(),
                'settled_penalties_cents' => $settledTotalCents,
                'waived_penalties_cents' => $waivedTotalCents,
                'final_two_affected_count' => count($overview['final_two_penalties']),
            ],
            'my_summary' => $mySummary,
            'overdue_contributions' => $overview['overdue_contributions'],
            'final_two_penalties' => $overview['final_two_penalties'],
            'member_penalties' => $memberPenalties,
            'history' => $history,
        ]);
    }

    /**
     * Organiser can mark an outstanding penalty as Paid/Cleared (settled) or Waived.
     */
    public function resolve(Request $request, $groupId, $penaltyId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json([
                'message' => 'Only the group organiser can update a penalty status.',
            ], 403);
        }

        $data = $request->validate([
            'action' => 'required|in:settled,waived',
            'note' => 'nullable|string|max:400',
        ]);

        $record = PenaltyRecord::where('group_id', $group->id)->findOrFail($penaltyId);

        if ($record->status !== 'outstanding') {
            return response()->json([
                'message' => 'This penalty has already been updated.',
            ], 422);
        }

        $record->update([
            'status' => $data['action'],
            'settled_at' => now(),
            'resolved_by' => $user->id,
            'resolution_note' => $data['note'] ?? null,
        ]);

        if ($record->user) {
            $statusText = $data['action'] === 'waived' ? 'waived' : 'marked as paid';
            $record->user->appNotifications()->create([
                'group_id' => $group->id,
                'title' => 'Penalty Updated',
                'message' => 'Your penalty of Rs. ' . number_format($record->amount_cents / 100, 2)
                    . " in '{$group->name}' was {$statusText} by the organiser."
                    . (! empty($data['note']) ? " Note: {$data['note']}" : ''),
            ]);
        }

        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => $data['action'] === 'waived'
                ? 'Penalty waived and member notified.'
                : 'Penalty marked as paid and member notified.',
        ]);
    }

    /**
     * Ensure penalty_records stays automatically in sync with:
     * 1) Paid late contributions (late_fee)
     * 2) Currently overdue unpaid periods (overdue_fee)
     * 3) Missed final two periods (final_two_missed)
     */
    private function syncPenaltyRecords(Group $group, array $overview): bool
    {
        $periodLabel = $group->periodLabel();
        $graceDays = (int) $overview['rules_summary']['grace_days'];
        $lateFeePct = (float) $overview['rules_summary']['late_fee_percent'];
        $version = (int) $overview['agreement_version'];
        $now = now();
        $changed = false;

        // Index already-loaded penaltyRecords in memory to eliminate all N+1 SELECTs
        $existingRecords = $group->penaltyRecords;
        $lateFeeByContribution = $existingRecords
            ->where('penalty_type', 'late_fee')
            ->keyBy('contribution_id');
        $overdueByUserPeriod = $existingRecords
            ->where('penalty_type', 'overdue_fee')
            ->keyBy(fn (PenaltyRecord $r) => $r->user_id . ':' . $r->period_number);
        $finalTwoByUser = $existingRecords
            ->where('penalty_type', 'final_two_missed')
            ->keyBy('user_id');

        $toInsert = [];
        $overdueIdsToDelete = [];

        // 1. Backfill any paid late contributions that don't yet have a PenaltyRecord
        foreach ($group->contributions as $c) {
            if ((int) $c->late_fee_cents <= 0) {
                continue;
            }
            if (! $lateFeeByContribution->has($c->id)) {
                $staleOverdue = $overdueByUserPeriod->get($c->user_id . ':' . $c->period_number);
                if ($staleOverdue && $staleOverdue->status === 'outstanding') {
                    $overdueIdsToDelete[] = $staleOverdue->id;
                }

                $paidAt = $c->confirmed_at ? Carbon::parse($c->confirmed_at) : $now;
                $dueText = $c->due_date ?? 'scheduled date';

                $toInsert[] = [
                    'group_id' => $group->id,
                    'user_id' => $c->user_id,
                    'contribution_id' => $c->id,
                    'period_number' => $c->period_number,
                    'penalty_type' => 'late_fee',
                    'amount_cents' => (int) $c->late_fee_cents,
                    'status' => 'outstanding',
                    'rule_applied' => "{$lateFeePct}% late fee after {$graceDays} grace day(s)",
                    'explanation' => "{$periodLabel} {$c->period_number} was due on {$dueText} with {$graceDays} grace day(s). Because it was paid on {$paidAt->format('Y-m-d')}, a {$lateFeePct}% late fee of Rs. " . number_format($c->late_fee_cents / 100, 2) . " was applied under Group Rules v{$version}.",
                    'agreement_version' => $version,
                    'applied_at' => $paidAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        // 2. Sync currently overdue unpaid periods
        foreach ($overview['overdue_contributions'] as $o) {
            if ((int) $o['late_fee_cents'] <= 0) {
                continue;
            }
            $existing = $overdueByUserPeriod->get($o['user_id'] . ':' . $o['period_number']);

            if (! $existing) {
                $toInsert[] = [
                    'group_id' => $group->id,
                    'user_id' => $o['user_id'],
                    'contribution_id' => null,
                    'period_number' => $o['period_number'],
                    'penalty_type' => 'overdue_fee',
                    'amount_cents' => (int) $o['late_fee_cents'],
                    'status' => 'outstanding',
                    'rule_applied' => $o['rule_applied'],
                    'explanation' => $o['explanation'],
                    'agreement_version' => $version,
                    'applied_at' => Carbon::parse($o['grace_deadline'])->endOfDay(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } elseif ($existing->status === 'outstanding'
                && ((int) $existing->amount_cents !== (int) $o['late_fee_cents']
                    || $existing->rule_applied !== $o['rule_applied']
                    || $existing->explanation !== $o['explanation'])) {
                $existing->update([
                    'amount_cents' => (int) $o['late_fee_cents'],
                    'rule_applied' => $o['rule_applied'],
                    'explanation' => $o['explanation'],
                ]);
                $changed = true;
            }
        }

        // 3. Sync missing final two periods penalties
        $activeFinalTwoUserIds = [];
        foreach ($overview['final_two_penalties'] as $f2) {
            if ((int) $f2['penalty_cents'] <= 0) {
                continue;
            }
            $activeFinalTwoUserIds[] = (int) $f2['user_id'];
            $existing = $finalTwoByUser->get($f2['user_id']);

            if (! $existing) {
                $toInsert[] = [
                    'group_id' => $group->id,
                    'user_id' => $f2['user_id'],
                    'contribution_id' => null,
                    'period_number' => max($f2['missed_periods']),
                    'penalty_type' => 'final_two_missed',
                    'amount_cents' => (int) $f2['penalty_cents'],
                    'status' => 'outstanding',
                    'rule_applied' => $f2['rule_applied'],
                    'explanation' => $f2['explanation'],
                    'agreement_version' => $version,
                    'applied_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } elseif ($existing->status === 'outstanding'
                && ((int) $existing->amount_cents !== (int) $f2['penalty_cents']
                    || $existing->rule_applied !== $f2['rule_applied']
                    || $existing->explanation !== $f2['explanation'])) {
                $existing->update([
                    'amount_cents' => (int) $f2['penalty_cents'],
                    'rule_applied' => $f2['rule_applied'],
                    'explanation' => $f2['explanation'],
                ]);
                $changed = true;
            }
        }

        // Batch-delete stale overdue_fee rows & batch-insert new penalty records
        if (! empty($overdueIdsToDelete)) {
            PenaltyRecord::whereIn('id', $overdueIdsToDelete)->delete();
            $changed = true;
        }
        if (! empty($toInsert)) {
            PenaltyRecord::insert($toInsert);
            $changed = true;
        }

        // Remove outstanding final_two_missed if a member caught up and paid them
        $staleFinalTwoIds = $finalTwoByUser
            ->filter(fn (PenaltyRecord $r) => $r->status === 'outstanding' && ! in_array((int) $r->user_id, $activeFinalTwoUserIds, true))
            ->pluck('id')
            ->all();
        if (! empty($staleFinalTwoIds)) {
            PenaltyRecord::whereIn('id', $staleFinalTwoIds)->delete();
            $changed = true;
        }

        return $changed;
    }
}
