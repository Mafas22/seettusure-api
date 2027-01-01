<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Models\AgreementAcceptance;
use App\Models\AppNotification;
use App\Models\Group;
use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AgreementController extends Controller
{
    /**
     * View active agreement, any pending amendment, and complete version & approval history.
     */
    public function index(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->select('groups.id')->findOrFail($groupId);

        $cacheKey = AppCache::groupKey((int) $group->id, 'agreements', (int) $user->id);
        $payload = Cache::remember($cacheKey, AppCache::TTL_LIST, function () use ($user, $groupId) {
            $group = $user->groups()
                ->with([
                    'members:id,name',
                    'agreements.creator:id,name',
                    'agreements.acceptances.user:id,name',
                ])
                ->findOrFail($groupId);

            $activeMembers = $group->members
                ->filter(fn ($m) => ($m->pivot->participation_status ?? 'active') === 'active')
                ->values();
            $activeMemberIds = $activeMembers->pluck('id')->map(fn ($id) => (int) $id)->all();

            $formattedVersions = $group->agreements->map(function (Agreement $ag) use ($user, $activeMembers, $activeMemberIds) {
                return $this->formatAgreement($ag, (int) $user->id, $activeMembers, $activeMemberIds);
            })->values();

            // Attach side-by-side changes from the previous version for complete change history
            $versionsWithDiffs = $formattedVersions->map(function (array $ver, int $idx) use ($formattedVersions) {
                $prev = $formattedVersions->get($idx + 1);
                $ver['changes_from_previous'] = $prev
                    ? array_values(array_filter($this->compareAgreements($prev, $ver), fn ($row) => $row['changed']))
                    : [];
                return $ver;
            })->values();

            $active = $versionsWithDiffs->firstWhere('status', 'active');
            $pending = $versionsWithDiffs->firstWhere('status', 'pending_approval');

            $pendingComparison = ($active && $pending)
                ? $this->compareAgreements($active, $pending)
                : [];

            return [
                'group_id' => $group->id,
                'group_name' => $group->name,
                'is_organizer' => $group->isOrganizedBy($user->id),
                'has_contributions' => $group->contributions()->exists(),
                'active_member_count' => count($activeMemberIds),
                'active_agreement' => $active,
                'pending_agreement' => $pending,
                'pending_comparison' => $pendingComparison,
                'versions' => $versionsWithDiffs,
            ];
        });

        return response()->json($payload);
    }

    /**
     * Create a new Digital Agreement version (Organiser-only).
     * - If only the organiser is an active member, activates immediately.
     * - If other active members exist, enters 'pending_approval' until active members accept.
     */
    public function store(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()->with(['members', 'agreement', 'agreements'])->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json(['message' => 'Only the group organiser can create or amend the digital agreement.'], 403);
        }

        if ($group->agreements->contains(fn ($a) => $a->status === 'pending_approval')) {
            return response()->json([
                'message' => 'There is already a pending agreement version awaiting member approval.',
            ], 422);
        }

        $policies = array_keys(SeettuCalculator::POLICIES);

        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'change_note' => 'nullable|string|max:1000',

            // Schedule rules (editable only before first contribution)
            'contribution_amount' => 'nullable|numeric|min:1',
            'frequency' => 'nullable|string|in:monthly,weekly,daily',
            'duration_periods' => 'nullable|integer|min:2|max:365',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'due_day_note' => 'nullable|string|max:300',

            // End-of-agreement payout conditions
            'payout_release_days' => 'required|integer|min:0|max:30',
            'require_all_dues_settled' => 'required|boolean',
            'conditions_note' => 'nullable|string|max:500',

            // Late-payment penalties
            'grace_days' => 'required|integer|min:0|max:15',
            'late_fee_percent' => 'required|numeric|min:0|max:25',

            // Missing final two periods penalties
            'penalty_policy' => ['required', 'string', Rule::in($policies)],
            'penalty_percent' => 'required|numeric|min:0|max:50',

            // Early-exit and walk-out conditions
            'walkout_refund' => 'required|boolean',
            'walkout_penalty_policy' => ['required', 'string', Rule::in(array_merge(['same_as_default'], $policies))],
            'walkout_penalty_percent' => 'required|numeric|min:0|max:50',
            'notice_days' => 'required|integer|min:0|max:60',
        ]);

        $hasContributions = $group->contributions()->exists();

        $reqCents = isset($data['contribution_amount'])
            ? (int) round(((float) $data['contribution_amount']) * 100)
            : (int) $group->contribution_cents;
        $reqFreq = $data['frequency'] ?? ($group->frequency ?? 'monthly');
        $reqDur = isset($data['duration_periods']) ? (int) $data['duration_periods'] : (int) $group->duration_months;
        $curStart = $calculator->startDate($group)->toDateString();
        $reqStart = isset($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : $curStart;

        $scheduleChanged = $reqCents !== (int) $group->contribution_cents
            || $reqFreq !== ($group->frequency ?? 'monthly')
            || $reqDur !== (int) $group->duration_months
            || $reqStart !== $curStart
            || (! empty($data['end_date']) && $data['end_date'] !== $group->end_date);

        if ($hasContributions && $scheduleChanged) {
            return response()->json([
                'message' => 'Contribution amount, frequency, duration and dates are locked once ledger payments exist. You can still update penalty, grace period, payout, and walk-out terms.',
            ], 422);
        }

        if ($reqFreq === 'monthly' && $reqDur > 60) {
            return response()->json(['message' => 'Monthly groups can run up to 60 months.'], 422);
        }
        if ($reqFreq === 'weekly' && $reqDur > 104) {
            return response()->json(['message' => 'Weekly groups can run up to 104 weeks.'], 422);
        }

        $startCarbon = Carbon::parse($reqStart)->startOfDay();
        $endCarbon = ! empty($data['end_date'])
            ? Carbon::parse($data['end_date'])->startOfDay()
            : $calculator->computeEndDate($startCarbon, $reqDur, $reqFreq);

        if ($endCarbon->lte($startCarbon)) {
            return response()->json(['message' => 'End date must be after start date.'], 422);
        }

        $nextVersion = ((int) $group->agreements->max('version')) + 1;

        $otherActiveMembers = $group->members
            ->filter(fn ($m) => (int) $m->id !== (int) $user->id && ($m->pivot->participation_status ?? 'active') === 'active');
        $needsMemberApproval = $otherActiveMembers->isNotEmpty();

        $scheduleRules = [
            'contribution_cents' => $reqCents,
            'frequency' => $reqFreq,
            'duration_periods' => $reqDur,
            'start_date' => $startCarbon->toDateString(),
            'end_date' => $endCarbon->toDateString(),
            'due_day_note' => $data['due_day_note'] ?? match ($reqFreq) {
                'daily' => 'Due every day starting from the group start date.',
                'weekly' => 'Due every 7 days starting from the group start date.',
                default => 'Due monthly on the start-date anniversary.',
            },
        ];

        $payoutRules = [
            'payout_type' => 'end_of_term',
            'require_all_dues_settled' => (bool) $data['require_all_dues_settled'],
            'payout_release_days' => (int) $data['payout_release_days'],
            'conditions_note' => $data['conditions_note']
                ?? 'No early payouts. Every member receives final settlement at the end of the agreement term.',
        ];

        $lateFeeRules = [
            'grace_days' => (int) $data['grace_days'],
            'late_fee_percent' => (float) $data['late_fee_percent'],
        ];

        $penaltyRules = [
            'policy' => $data['penalty_policy'],
            'amount' => (float) $data['penalty_percent'],
            'still_paid_at_end' => true,
        ];

        $walkoutRules = [
            'refund' => (bool) $data['walkout_refund'],
            'walkout_penalty_policy' => $data['walkout_penalty_policy'],
            'walkout_penalty_percent' => (float) $data['walkout_penalty_percent'],
            'notice_days' => (int) $data['notice_days'],
            'payout_timing' => 'end_of_term',
        ];

        $termsHash = Agreement::computeTermsHash(
            (int) $group->id,
            $nextVersion,
            $scheduleRules,
            $payoutRules,
            $lateFeeRules,
            $penaltyRules,
            $walkoutRules
        );

        $newAgreement = DB::transaction(function () use (
            $group,
            $user,
            $nextVersion,
            $needsMemberApproval,
            $data,
            $scheduleRules,
            $payoutRules,
            $lateFeeRules,
            $penaltyRules,
            $walkoutRules,
            $termsHash,
            $hasContributions,
            $scheduleChanged
        ) {
            if (! $needsMemberApproval) {
                Agreement::where('group_id', $group->id)
                    ->where('status', 'active')
                    ->update(['status' => 'superseded']);
            }

            $ag = Agreement::create([
                'group_id' => $group->id,
                'version' => $nextVersion,
                'title' => $data['title'] ?? "Digital Seettu Agreement (v{$nextVersion})",
                'status' => $needsMemberApproval ? 'pending_approval' : 'active',
                'schedule_rules' => $scheduleRules,
                'payout_rules' => $payoutRules,
                'late_fee_rules' => $lateFeeRules,
                'penalty_rules' => $penaltyRules,
                'walkout_rules' => $walkoutRules,
                'change_note' => $data['change_note'] ?? "Updated agreement terms (v{$nextVersion}).",
                'terms_hash' => $termsHash,
                'created_by' => $user->id,
                'effective_at' => $needsMemberApproval ? null : now(),
            ]);

            AgreementAcceptance::create([
                'agreement_id' => $ag->id,
                'user_id' => $user->id,
                'decision' => 'accepted',
                'comment' => 'Proposed and approved by organiser.',
                'decided_at' => now(),
            ]);

            if (! $needsMemberApproval && ! $hasContributions && $scheduleChanged) {
                $this->syncGroupScheduleFromAgreement($group, $scheduleRules);
            }

            return $ag;
        });

        if ($needsMemberApproval && $otherActiveMembers->isNotEmpty()) {
            $now = now();
            AppNotification::insert($otherActiveMembers->map(fn ($member) => [
                'user_id' => $member->id,
                'group_id' => $group->id,
                'category' => 'agreement_change',
                'title' => "Agreement v{$nextVersion} Awaiting Your Approval",
                'message' => "{$user->name} proposed Digital Agreement v{$nextVersion} for '{$group->name}'. Please review and accept or reject.",
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());
        }

        AppCache::invalidateGroup((int) $group->id, true);

        return response()->json([
            'message' => $needsMemberApproval
                ? "Agreement v{$nextVersion} submitted for member approval."
                : "Agreement v{$nextVersion} is now active.",
            'agreement_id' => $newAgreement->id,
            'status' => $newAgreement->status,
        ], 201);
    }

    /**
     * Member (or organiser) accepts or rejects an agreement version.
     */
    public function respond(Request $request, $groupId, $agreementId)
    {
        $user = $request->user();
        $group = $user->groups()->with(['members', 'organizer'])->findOrFail($groupId);

        $agreement = Agreement::where('group_id', $group->id)->findOrFail($agreementId);

        if (! in_array($agreement->status, ['active', 'pending_approval'], true)) {
            return response()->json([
                'message' => "This agreement version is {$agreement->status} and can no longer be voted on.",
            ], 422);
        }

        $data = $request->validate([
            'decision' => 'required|string|in:accepted,rejected',
            'comment' => 'nullable|string|max:500',
        ]);

        // An already-active v1 agreement can be accepted by members who joined by code; rejections apply to pending amendments
        if ($agreement->status === 'active' && $data['decision'] === 'rejected') {
            return response()->json([
                'message' => 'This agreement is already in effect. Only proposed amendments can be rejected.',
            ], 422);
        }

        if ($data['decision'] === 'rejected' && empty(trim($data['comment'] ?? ''))) {
            return response()->json([
                'message' => 'Please provide a brief reason when rejecting a proposed agreement version.',
            ], 422);
        }

        $finalStatus = DB::transaction(function () use ($group, $user, $agreement, $data) {
            AgreementAcceptance::updateOrInsert(
                ['agreement_id' => $agreement->id, 'user_id' => $user->id],
                [
                    'decision' => $data['decision'],
                    'comment' => $data['comment'] ?? null,
                    'decided_at' => now(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            if ($agreement->status === 'pending_approval') {
                if ($data['decision'] === 'rejected') {
                    $agreement->update(['status' => 'rejected']);
                    return 'rejected';
                }

                // Check if all currently active members have accepted
                $activeMemberIds = $group->members
                    ->filter(fn ($m) => ($m->pivot->participation_status ?? 'active') === 'active')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $acceptedIds = AgreementAcceptance::where('agreement_id', $agreement->id)
                    ->where('decision', 'accepted')
                    ->pluck('user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $missing = array_diff($activeMemberIds, $acceptedIds);
                if (empty($missing)) {
                    Agreement::where('group_id', $group->id)
                        ->where('id', '!=', $agreement->id)
                        ->where('status', 'active')
                        ->update(['status' => 'superseded']);

                    $agreement->update([
                        'status' => 'active',
                        'effective_at' => now(),
                    ]);

                    if (! $group->contributions()->exists() && is_array($agreement->schedule_rules)) {
                        $this->syncGroupScheduleFromAgreement($group, $agreement->schedule_rules);
                    }

                    return 'activated';
                }
            }

            return $agreement->status;
        });

        if ($finalStatus === 'rejected' && $group->organizer && (int) $group->organizer_id !== (int) $user->id) {
            $group->organizer->appNotifications()->create([
                'group_id' => $group->id,
                'title' => "Agreement v{$agreement->version} Rejected",
                'message' => "{$user->name} rejected proposed Agreement v{$agreement->version} in '{$group->name}': {$data['comment']}",
            ]);
        } elseif ($finalStatus === 'activated' && $group->members->isNotEmpty()) {
            $now = now();
            AppNotification::insert($group->members->map(fn ($member) => [
                'user_id' => $member->id,
                'group_id' => $group->id,
                'category' => 'agreement_change',
                'title' => "Agreement v{$agreement->version} Activated",
                'message' => "All active members approved Digital Agreement v{$agreement->version} for '{$group->name}'. It is now in effect.",
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());
        }

        $msg = match ($finalStatus) {
            'activated' => "Accepted! All active members have approved v{$agreement->version}, and it is now active.",
            'rejected' => "Agreement v{$agreement->version} has been rejected. The previous active agreement remains in force.",
            default => 'Your agreement acceptance has been recorded.',
        };

        AppCache::invalidateGroup((int) $group->id, true);

        return response()->json([
            'message' => $msg,
            'agreement_status' => $finalStatus === 'activated' ? 'active' : $finalStatus,
        ]);
    }

    private function syncGroupScheduleFromAgreement(Group $group, array $scheduleRules): void
    {
        $updates = [];
        if (isset($scheduleRules['contribution_cents'])) {
            $updates['contribution_cents'] = (int) $scheduleRules['contribution_cents'];
        }
        if (isset($scheduleRules['frequency'])) {
            $updates['frequency'] = $scheduleRules['frequency'];
        }
        if (isset($scheduleRules['duration_periods'])) {
            $updates['duration_months'] = (int) $scheduleRules['duration_periods'];
        }
        if (! empty($scheduleRules['start_date'])) {
            $updates['start_date'] = $scheduleRules['start_date'];
        }
        if (! empty($scheduleRules['end_date'])) {
            $updates['end_date'] = $scheduleRules['end_date'];
        }
        if (! empty($updates)) {
            $group->update($updates);
        }
    }

    private function formatAgreement(Agreement $ag, int $currentUserId, $activeMembers, array $activeMemberIds): array
    {
        $acceptancesByUser = $ag->acceptances->keyBy('user_id');
        $myRec = $acceptancesByUser->get($currentUserId);

        $acceptedActiveCount = collect($activeMemberIds)
            ->filter(fn ($uid) => optional($acceptancesByUser->get($uid))->decision === 'accepted')
            ->count();

        $approvals = $ag->acceptances->map(fn (AgreementAcceptance $acc) => [
            'user_id' => (int) $acc->user_id,
            'name' => $acc->user?->name ?? 'Member',
            'decision' => $acc->decision,
            'comment' => $acc->comment,
            'decided_at' => $acc->decided_at?->format('Y-m-d H:i'),
        ])->values()->all();

        $pendingNames = $activeMembers
            ->filter(fn ($m) => ! $acceptancesByUser->has($m->id))
            ->pluck('name')
            ->values()
            ->all();

        return [
            'id' => $ag->id,
            'version' => (int) $ag->version,
            'title' => $ag->title,
            'status' => $ag->status,
            'schedule_rules' => $ag->schedule_rules ?? [],
            'payout_rules' => $ag->payout_rules ?? [],
            'late_fee_rules' => $ag->late_fee_rules ?? [],
            'penalty_rules' => $ag->penalty_rules ?? [],
            'walkout_rules' => $ag->walkout_rules ?? [],
            'change_note' => $ag->change_note,
            'terms_hash' => $ag->terms_hash,
            'created_by_name' => $ag->creator?->name ?? 'Organiser',
            'created_at' => $ag->created_at?->format('Y-m-d H:i'),
            'effective_at' => $ag->effective_at?->format('Y-m-d H:i'),
            'my_decision' => $myRec?->decision,
            'my_decided_at' => $myRec?->decided_at?->format('Y-m-d H:i'),
            'accepted_active_count' => $acceptedActiveCount,
            'required_active_count' => count($activeMemberIds),
            'pending_member_names' => $pendingNames,
            'approvals' => $approvals,
        ];
    }

    /**
     * Build a plain-English side-by-side comparison between an original and proposed agreement.
     */
    private function compareAgreements(array $original, array $proposed): array
    {
        $fmtSchedule = function (array $ag): string {
            $s = $ag['schedule_rules'] ?? [];
            $cents = (int) ($s['contribution_cents'] ?? 0);
            $freq = ucfirst((string) ($s['frequency'] ?? 'monthly'));
            $dur = (int) ($s['duration_periods'] ?? 0);
            return 'Rs. ' . number_format($cents / 100, 2) . " ({$freq}, {$dur} periods)";
        };

        $fmtDates = function (array $ag): string {
            $s = $ag['schedule_rules'] ?? [];
            return ($s['start_date'] ?? '-') . ' to ' . ($s['end_date'] ?? '-');
        };

        $fmtPolicy = function (?string $key): string {
            return match ($key) {
                'pct_total' => '% of Full Seettu',
                'flat_one_month' => '1 Period Flat Fee',
                'same_as_default' => 'Same as Default',
                default => '% of Unpaid Amount',
            };
        };

        $rows = [
            [
                'field' => 'Payment & Schedule',
                'original' => $fmtSchedule($original),
                'proposed' => $fmtSchedule($proposed),
            ],
            [
                'field' => 'Agreement Dates',
                'original' => $fmtDates($original),
                'proposed' => $fmtDates($proposed),
            ],
            [
                'field' => 'Payout Release Window',
                'original' => (data_get($original, 'payout_rules.payout_release_days', 3)) . ' day(s) after end',
                'proposed' => (data_get($proposed, 'payout_rules.payout_release_days', 3)) . ' day(s) after end',
            ],
            [
                'field' => 'Auto-Deduct Dues',
                'original' => data_get($original, 'payout_rules.require_all_dues_settled', true) ? 'Yes' : 'No',
                'proposed' => data_get($proposed, 'payout_rules.require_all_dues_settled', true) ? 'Yes' : 'No',
            ],
            [
                'field' => 'Late-Payment Grace Period',
                'original' => (data_get($original, 'late_fee_rules.grace_days', 5)) . ' day(s)',
                'proposed' => (data_get($proposed, 'late_fee_rules.grace_days', 5)) . ' day(s)',
            ],
            [
                'field' => 'Late-Payment Fee',
                'original' => (data_get($original, 'late_fee_rules.late_fee_percent', 2)) . '%',
                'proposed' => (data_get($proposed, 'late_fee_rules.late_fee_percent', 2)) . '%',
            ],
            [
                'field' => 'Missing Final 2 Periods Penalty',
                'original' => data_get($original, 'penalty_rules.amount', 5) . '% (' . $fmtPolicy(data_get($original, 'penalty_rules.policy')) . ')',
                'proposed' => data_get($proposed, 'penalty_rules.amount', 5) . '% (' . $fmtPolicy(data_get($proposed, 'penalty_rules.policy')) . ')',
            ],
            [
                'field' => 'Early-Exit Refund Rule',
                'original' => data_get($original, 'walkout_rules.refund', true) ? 'Refund minus penalty at end' : 'Kept by group (no refund)',
                'proposed' => data_get($proposed, 'walkout_rules.refund', true) ? 'Refund minus penalty at end' : 'Kept by group (no refund)',
            ],
            [
                'field' => 'Early-Exit Penalty',
                'original' => data_get($original, 'walkout_rules.walkout_penalty_percent', 5) . '% (' . $fmtPolicy(data_get($original, 'walkout_rules.walkout_penalty_policy', 'same_as_default')) . ')',
                'proposed' => data_get($proposed, 'walkout_rules.walkout_penalty_percent', 5) . '% (' . $fmtPolicy(data_get($proposed, 'walkout_rules.walkout_penalty_policy', 'same_as_default')) . ')',
            ],
            [
                'field' => 'Early-Exit Notice',
                'original' => (data_get($original, 'walkout_rules.notice_days', 14)) . ' day(s)',
                'proposed' => (data_get($proposed, 'walkout_rules.notice_days', 14)) . ' day(s)',
            ],
        ];

        return array_map(function (array $row) {
            $row['changed'] = $row['original'] !== $row['proposed'];
            return $row;
        }, $rows);
    }
}
