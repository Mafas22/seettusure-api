<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Models\AgreementAcceptance;
use App\Models\AppNotification;
use App\Models\Group;
use App\Models\User;
use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Laravel\Firebase\Facades\Firebase;

class GroupController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $activeRole = $user->isOrganizerAccount() ? 'organizer' : 'member';
        $groups = Cache::remember(
            AppCache::userGroupsKey((int) $user->id, $activeRole),
            AppCache::TTL_LIST,
            fn () => $user->groups()
                ->wherePivot('role', $activeRole)
                ->with('agreement')
                ->get()
                ->toArray()
        );
        return response()->json($groups);
    }

    public function store(Request $request, SeettuCalculator $calculator)
    {
        if (! $request->user()->isOrganizerAccount()) {
            return response()->json([
                'message' => 'Only Organiser accounts can create a Seettu group. Switch your account role to Organiser in My Profile first.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'monthly_amount' => 'required_without:contribution_amount|nullable|numeric|min:1',
            'contribution_amount' => 'required_without:monthly_amount|nullable|numeric|min:1',
            'frequency' => 'nullable|string|in:monthly,weekly,daily',
            'duration_months' => 'required|integer|min:2|max:365',
            'start_date' => 'nullable|date|after_or_equal:today',
            'end_date' => 'nullable|date|after:start_date',
        ]);

        $frequency = $validated['frequency'] ?? 'monthly';
        $duration = (int) $validated['duration_months'];
        if ($frequency === 'monthly' && $duration > 60) {
            return response()->json(['message' => 'Monthly groups can run up to 60 months.'], 422);
        }
        if ($frequency === 'weekly' && $duration > 104) {
            return response()->json(['message' => 'Weekly groups can run up to 104 weeks.'], 422);
        }

        $amount = (float) ($validated['contribution_amount'] ?? $validated['monthly_amount']);
        $startCarbon = isset($validated['start_date'])
            ? Carbon::parse($validated['start_date'])->startOfDay()
            : now()->startOfDay();
        $endCarbon = isset($validated['end_date'])
            ? Carbon::parse($validated['end_date'])->startOfDay()
            : $calculator->computeEndDate($startCarbon, $duration, $frequency);

        $group = DB::transaction(function () use ($request, $validated, $amount, $frequency, $duration, $startCarbon, $endCarbon) {
            $amountCents = (int) round($amount * 100);
            $group = Group::create([
                'organizer_id' => $request->user()->id,
                'name' => $validated['name'],
                'contribution_cents' => $amountCents,
                'frequency' => $frequency,
                'duration_months' => $duration,
                'start_date' => $startCarbon->toDateString(),
                'end_date' => $endCarbon->toDateString(),
                'status' => 'active',
                'join_code' => $this->uniqueJoinCode(),
            ]);

            $dueDayNote = match ($frequency) {
                'daily' => 'Due every day starting from the group start date.',
                'weekly' => 'Due every 7 days starting from the group start date.',
                default => 'Due monthly on the start-date anniversary.',
            };
            $defaultGrace = match ($frequency) {
                'daily' => 1,
                'weekly' => 2,
                default => 5,
            };
            $scheduleRules = [
                'contribution_cents' => $amountCents,
                'frequency' => $frequency,
                'duration_periods' => $duration,
                'start_date' => $startCarbon->toDateString(),
                'end_date' => $endCarbon->toDateString(),
                'due_day_note' => $dueDayNote,
            ];
            $payoutRules = [
                'payout_type' => 'end_of_term',
                'require_all_dues_settled' => true,
                'payout_release_days' => 3,
                'conditions_note' => 'No early payouts. Every member receives final settlement at the end of the agreement term.',
            ];
            $lateFeeRules = [
                'grace_days' => $defaultGrace,
                'late_fee_percent' => 2.0,
            ];
            $penaltyRules = [
                'policy' => 'pct_unpaid',
                'amount' => 5.0,
                'still_paid_at_end' => true,
            ];
            $walkoutRules = [
                'refund' => true,
                'walkout_penalty_policy' => 'same_as_default',
                'walkout_penalty_percent' => 5.0,
                'notice_days' => 14,
                'payout_timing' => 'end_of_term',
            ];

            $termsHash = Agreement::computeTermsHash(
                (int) $group->id,
                1,
                $scheduleRules,
                $payoutRules,
                $lateFeeRules,
                $penaltyRules,
                $walkoutRules
            );

            $agreement = Agreement::create([
                'group_id' => $group->id,
                'version' => 1,
                'title' => 'Initial Seettu Agreement (v1)',
                'status' => 'active',
                'schedule_rules' => $scheduleRules,
                'payout_rules' => $payoutRules,
                'late_fee_rules' => $lateFeeRules,
                'penalty_rules' => $penaltyRules,
                'walkout_rules' => $walkoutRules,
                'change_note' => 'Initial agreement created with the group.',
                'terms_hash' => $termsHash,
                'created_by' => $request->user()->id,
                'effective_at' => now(),
            ]);

            AgreementAcceptance::create([
                'agreement_id' => $agreement->id,
                'user_id' => $request->user()->id,
                'decision' => 'accepted',
                'comment' => 'Created and approved by organiser.',
                'decided_at' => now(),
            ]);

            $group->members()->attach($request->user()->id, [
                'role' => 'organizer',
                'participation_status' => 'active',
            ]);

            return $group;
        });

        AppCache::invalidateUserGroups((int) $request->user()->id);

        return response()->json($group->load('agreement'), 201);
    }

    public function update(Request $request, $id, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()->findOrFail($id);

        if (! $group->isOrganizedBy($request->user()->id)) {
            return response()->json(['message' => 'Only the organiser can edit group settings.'], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'status' => 'sometimes|string|in:active,paused,completed',
            'regenerate_join_code' => 'sometimes|boolean',
            'contribution_amount' => 'sometimes|numeric|min:1',
            'monthly_amount' => 'sometimes|numeric|min:1',
            'frequency' => 'sometimes|string|in:monthly,weekly,daily',
            'duration_months' => 'sometimes|integer|min:2|max:365',
            'start_date' => 'sometimes|date',
            'end_date' => 'sometimes|nullable|date',
        ]);

        $hasContributions = $group->contributions()->exists();

        // Check if caller attempted to alter financial/schedule parameters after contributions started
        $newAmountCents = isset($validated['contribution_amount']) || isset($validated['monthly_amount'])
            ? (int) round(((float) ($validated['contribution_amount'] ?? $validated['monthly_amount'])) * 100)
            : (int) $group->contribution_cents;
        $newFrequency = $validated['frequency'] ?? ($group->frequency ?? 'monthly');
        $newDuration = isset($validated['duration_months']) ? (int) $validated['duration_months'] : (int) $group->duration_months;
        $curStart = $calculator->startDate($group)->toDateString();
        $newStart = isset($validated['start_date']) ? Carbon::parse($validated['start_date'])->toDateString() : $curStart;

        $scheduleChanged = $newAmountCents !== (int) $group->contribution_cents
            || $newFrequency !== ($group->frequency ?? 'monthly')
            || $newDuration !== (int) $group->duration_months
            || $newStart !== $curStart
            || (array_key_exists('end_date', $validated) && $validated['end_date'] && $validated['end_date'] !== $group->end_date);

        if ($hasContributions && $scheduleChanged) {
            return response()->json([
                'message' => 'Contribution amount, frequency, duration and dates cannot be changed after payments have been recorded on the ledger.',
            ], 422);
        }

        if ($newFrequency === 'monthly' && $newDuration > 60) {
            return response()->json(['message' => 'Monthly groups can run up to 60 months.'], 422);
        }
        if ($newFrequency === 'weekly' && $newDuration > 104) {
            return response()->json(['message' => 'Weekly groups can run up to 104 weeks.'], 422);
        }

        $updates = [];
        if (isset($validated['name'])) {
            $updates['name'] = $validated['name'];
        }
        if (isset($validated['status'])) {
            $updates['status'] = $validated['status'];
        }
        if (! empty($validated['regenerate_join_code'])) {
            $updates['join_code'] = $this->uniqueJoinCode();
        }

        if (! $hasContributions && $scheduleChanged) {
            $startCarbon = Carbon::parse($newStart)->startOfDay();
            $endCarbon = ! empty($validated['end_date'])
                ? Carbon::parse($validated['end_date'])->startOfDay()
                : $calculator->computeEndDate($startCarbon, $newDuration, $newFrequency);

            if ($endCarbon->lte($startCarbon)) {
                return response()->json(['message' => 'End date must be after start date.'], 422);
            }

            $updates['contribution_cents'] = $newAmountCents;
            $updates['frequency'] = $newFrequency;
            $updates['duration_months'] = $newDuration;
            $updates['start_date'] = $startCarbon->toDateString();
            $updates['end_date'] = $endCarbon->toDateString();
        }

        if (! empty($updates)) {
            $group->update($updates);

            // Keep active agreement's schedule_rules synced if schedule changed before any contributions
            if (! $hasContributions && $scheduleChanged) {
                $activeAg = $group->agreement()->first();
                if ($activeAg) {
                    $newSchedule = array_merge($activeAg->schedule_rules ?? [], [
                        'contribution_cents' => $newAmountCents,
                        'frequency' => $newFrequency,
                        'duration_periods' => $newDuration,
                        'start_date' => $updates['start_date'],
                        'end_date' => $updates['end_date'],
                    ]);
                    $newHash = Agreement::computeTermsHash(
                        (int) $group->id,
                        (int) $activeAg->version,
                        $newSchedule,
                        $activeAg->payout_rules ?? [],
                        $activeAg->late_fee_rules ?? [],
                        $activeAg->penalty_rules ?? [],
                        $activeAg->walkout_rules ?? []
                    );
                    $activeAg->update([
                        'schedule_rules' => $newSchedule,
                        'terms_hash' => $newHash,
                    ]);
                }
            }
        }

        AppCache::invalidateGroup((int) $group->id, true);

        return response()->json([
            'message' => 'Group settings updated.',
            'group' => $group->fresh()->load('agreement'),
        ]);
    }

    public function join(Request $request)
    {
        $request->validate([
            'join_code' => 'required|string',
        ]);

        $cleanCode = strtoupper(trim($request->join_code));
        $group = Group::where('join_code', $cleanCode)->first();

        if (! $group) {
            return response()->json(['message' => 'Invalid join code. Please check and try again.'], 404);
        }

        if (($group->status ?? 'active') === 'completed') {
            return response()->json(['message' => 'This Seettu group has already completed and is closed to new members.'], 422);
        }

        if ($group->members()->where('user_id', $request->user()->id)->exists()) {
            return response()->json(['message' => 'You are already a member of this group.'], 400);
        }

        $group->members()->attach($request->user()->id, [
            'role' => 'member',
            'participation_status' => 'active',
        ]);

        $this->notifyGroupMemberJoined($group, $request->user());
        AppCache::invalidateGroup((int) $group->id);
        AppCache::invalidateUserGroups((int) $request->user()->id);

        return response()->json(['message' => 'Successfully joined the group!', 'group' => $group], 200);
    }

    public function addMember(Request $request, $id)
    {
        $group = $request->user()->groups()->findOrFail($id);

        if (! $group->isOrganizedBy($request->user()->id)) {
            return response()->json(['message' => 'Only the organiser can add members directly.'], 403);
        }

        if (($group->status ?? 'active') === 'completed') {
            return response()->json(['message' => 'Cannot add members to a completed Seettu group.'], 422);
        }

        $data = $request->validate([
            'email' => 'required|string|max:255',
        ]);

        $target = User::findByEmailOrCode((string) $data['email']);

        if (! $target) {
            return response()->json(['message' => 'No registered user found with that email or User ID.'], 404);
        }

        if ($group->members()->where('user_id', $target->id)->exists()) {
            return response()->json(['message' => "{$target->name} is already a member of this group."], 422);
        }

        $group->members()->attach($target->id, [
            'role' => 'member',
            'participation_status' => 'active',
        ]);

        $addedTitle = 'Added to Seettu Group';
        $addedBody = "You were added to '{$group->name}' by {$request->user()->name}.";
        $target->appNotifications()->create([
            'group_id' => $group->id,
            'title' => $addedTitle,
            'message' => $addedBody,
        ]);
        $this->sendPush($target->fcm_token, $addedTitle, $addedBody, [
            'type' => 'added_to_group',
            'group_id' => (string) $group->id,
        ]);

        $this->notifyGroupMemberJoined($group, $target);
        AppCache::invalidateGroup((int) $group->id);
        AppCache::invalidateUserGroups((int) $target->id);

        return response()->json([
            'message' => "{$target->name} has been added to the group.",
        ], 201);
    }

    private function notifyGroupMemberJoined(Group $group, User $joinedUser): void
    {
        $title = 'New Member Joined';
        $body = "{$joinedUser->name} joined '{$group->name}'.";

        $group->loadMissing(['members:id,name,fcm_token', 'organizer:id,name,fcm_token']);
        $recipients = $group->members;
        if ($group->organizer && ! $recipients->contains('id', $group->organizer->id)) {
            $recipients = $recipients->push($group->organizer);
        }

        $now = now();
        $rows = [];
        foreach ($recipients as $recipient) {
            if ((int) $recipient->id === (int) $joinedUser->id) {
                continue;
            }
            $rows[] = [
                'user_id' => $recipient->id,
                'group_id' => $group->id,
                'category' => 'general',
                'title' => $title,
                'message' => $body,
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $this->sendPush($recipient->fcm_token, $title, $body, [
                'type' => 'member_joined',
                'group_id' => (string) $group->id,
            ]);
        }
        if (! empty($rows)) {
            AppNotification::insert($rows);
        }
    }

    public function updateMemberStatus(Request $request, $id, $userId)
    {
        $group = $request->user()->groups()->findOrFail($id);

        if (! $group->isOrganizedBy($request->user()->id)) {
            return response()->json(['message' => 'Only the organiser can manage member participation status.'], 403);
        }

        $data = $request->validate([
            'participation_status' => 'required|string|in:active,paused,exited,defaulted',
        ]);

        $member = $group->members()->where('user_id', $userId)->first();
        if (! $member) {
            return response()->json(['message' => 'That person is not a member of this group.'], 404);
        }

        if ((int) $userId === (int) $group->organizer_id && $data['participation_status'] !== 'active') {
            return response()->json(['message' => 'The group organiser must remain active.'], 422);
        }

        $group->members()->updateExistingPivot($userId, [
            'participation_status' => $data['participation_status'],
        ]);

        if ((int) $userId !== (int) $request->user()->id) {
            $statusTitle = 'Participation Status Updated';
            $statusBody = "Your participation status in '{$group->name}' was changed to '" . ucfirst($data['participation_status']) . "'.";
            $member->appNotifications()->create([
                'group_id' => $group->id,
                'title' => $statusTitle,
                'message' => $statusBody,
            ]);
            $this->sendPush($member->fcm_token, $statusTitle, $statusBody, [
                'type' => 'member_status_updated',
                'group_id' => (string) $group->id,
            ]);
        }

        // If marked as exited, notify every member in the group AND the organiser immediately (batched insert)
        if ($data['participation_status'] === 'exited') {
            $exitTitle = 'Member Exited Seettu';
            $exitBody = "{$member->name} has exited from '{$group->name}'.";
            $group->loadMissing(['members:id,name,fcm_token', 'organizer:id,name,fcm_token']);
            $recipients = $group->members;
            if ($group->organizer && ! $recipients->contains('id', $group->organizer->id)) {
                $recipients = $recipients->push($group->organizer);
            }
            $now = now();
            $rows = [];
            foreach ($recipients as $recipient) {
                if ((int) $recipient->id === (int) $member->id) {
                    continue;
                }
                $rows[] = [
                    'user_id' => $recipient->id,
                    'group_id' => $group->id,
                    'category' => 'general',
                    'title' => $exitTitle,
                    'message' => $exitBody,
                    'is_read' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->sendPush($recipient->fcm_token, $exitTitle, $exitBody, [
                    'type' => 'member_exited',
                    'group_id' => (string) $group->id,
                ]);
            }
            if (! empty($rows)) {
                AppNotification::insert($rows);
            }
        }

        AppCache::invalidateGroup((int) $group->id, true);

        return response()->json([
            'message' => "Updated {$member->name}'s status to {$data['participation_status']}.",
        ]);
    }

    public function removeMember(Request $request, $id, $userId)
    {
        $group = $request->user()->groups()->findOrFail($id);

        if (! $group->isOrganizedBy($request->user()->id)) {
            return response()->json(['message' => 'Only the organiser can remove members.'], 403);
        }
        if ((int) $userId === (int) $group->organizer_id) {
            return response()->json(['message' => 'The organiser cannot be removed.'], 422);
        }
        if (! $group->members()->where('user_id', $userId)->exists()) {
            return response()->json(['message' => 'That person is not a member.'], 404);
        }
        if ($group->contributions()->where('user_id', $userId)->exists()) {
            return response()->json(['message' => 'This member already has recorded payments, so they cannot be removed. Change their status to Exited instead.'], 422);
        }

        $group->members()->detach($userId);
        AppCache::invalidateGroup((int) $group->id);
        AppCache::invalidateUserGroups((int) $userId);

        return response()->json(['message' => 'Member removed.']);
    }

    public function show(Request $request, $id, SeettuCalculator $calculator)
    {
        $userId = $request->user()->id;

        $group = $request->user()->groups()
            ->with(['agreement.acceptances', 'agreements.acceptances', 'members:id,name', 'contributions.ledgerEntry', 'ledgerEntries'])
            ->findOrFail($id);

        $time = $calculator->timeState($group);
        $matrix = $calculator->contributionMatrix($group);
        $matrixMembersById = collect($matrix['members'])->keyBy('user_id');
        $myMatrix = $matrixMembersById->get((int) $userId);
        $poolSummary = $matrix['pool_summary'];

        $totalCollectedCents = $group->contributions->sum('amount_cents');
        $currentPeriod = $time['current_period'];
        $periodsRemaining = max(0, $group->duration_months - $currentPeriod);
        $totalMembers = $group->members->count();
        $myPaid = $group->contributions->where('user_id', $userId)->count();

        $myMember = $group->members->firstWhere('id', $userId);
        $myParticipationStatus = $myMember?->pivot?->participation_status ?? 'active';

        // Next period this user must pay, and whether it can be paid yet
        $nextPeriod = $myPaid + 1;
        $allPaid = $nextPeriod > $group->duration_months;
        $nextDue = $allPaid ? null : $calculator->dueDate($group, $nextPeriod);
        $nextOpen = ! $allPaid
            && $nextDue->lte(now()->endOfDay())
            && ($group->status ?? 'active') === 'active'
            && $myParticipationStatus === 'active';

        // Positive = periods ahead of the calendar, negative = periods behind
        $ahead = $myPaid - $currentPeriod;
        if ($time['ended']) {
            $ahead = $myPaid - (int) $group->duration_months;
        }

        $paidCountsByUser = $group->contributions->groupBy('user_id')->map->count();

        $groupData = $group->toArray();
        $groupData['is_organizer'] = $group->isOrganizedBy($userId);
        $groupData['has_contributions'] = $group->contributions->isNotEmpty();
        $groupData['members'] = collect($groupData['members'])->map(function ($m) use ($paidCountsByUser, $currentPeriod, $matrixMembersById) {
            $uid = (int) $m['id'];
            $paid = (int) ($paidCountsByUser[$uid] ?? 0);
            $mm = $matrixMembersById->get($uid);
            $m['paid_count'] = $paid;
            $m['behind_count'] = max(0, $currentPeriod - $paid);
            $m['overdue_count'] = (int) ($mm['overdue_count'] ?? 0);
            $m['due_now_count'] = (int) ($mm['due_now_count'] ?? 0);
            $m['remaining_balance_cents'] = (int) ($mm['remaining_balance_cents'] ?? 0);
            $m['overdue_cents'] = (int) ($mm['overdue_cents'] ?? 0);
            $m['progress_percent'] = (float) ($mm['progress_percent'] ?? 0);
            $m['participation_status'] = $m['pivot']['participation_status'] ?? 'active';
            return $m;
        })->values()->all();

        $effectiveStatus = $time['ended'] ? 'completed' : ($group->status ?? 'active');

        $activeAg = $group->agreement;
        $pendingAg = $group->agreements->firstWhere('status', 'pending_approval');
        $acceptedActive = $activeAg
            ? $activeAg->acceptances->contains(fn ($a) => (int) $a->user_id === (int) $userId && $a->decision === 'accepted')
            : true;
        $respondedPending = $pendingAg
            ? $pendingAg->acceptances->contains(fn ($a) => (int) $a->user_id === (int) $userId)
            : true;

        $myPendingEvidence = \App\Models\PaymentEvidence::where('group_id', $group->id)
            ->where('user_id', $userId)
            ->where('status', 'pending')
            ->whereNotNull('signature')
            ->orderByDesc('id')
            ->first();

        $groupData['summary'] = [
            'total_collected_cents' => $totalCollectedCents,
            'frequency' => $group->frequency ?? 'monthly',
            'period_unit' => $group->periodUnit(),
            'period_label' => $group->periodLabel(),
            'current_period' => $currentPeriod,
            'months_remaining' => $periodsRemaining,
            'periods_remaining' => $periodsRemaining,
            'total_members' => $totalMembers,
            'active_members' => collect($groupData['members'])->where('participation_status', 'active')->count(),
            'my_paid_count' => $myPaid,
            'my_next_period' => $nextPeriod,
            'my_next_due' => $nextDue ? $nextDue->toDateString() : null,
            'my_next_open' => $nextOpen,
            'my_pending_payment_period' => $myPendingEvidence ? (int) $myPendingEvidence->period_number : null,
            'my_all_paid' => $allPaid,
            'my_ahead_months' => $ahead,
            'my_participation_status' => $myParticipationStatus,
            'term_start' => $time['start'],
            'term_end' => $time['end'],
            'status' => $effectiveStatus,
            'active_agreement_version' => $activeAg ? (int) $activeAg->version : 1,
            'accepted_active_agreement' => $acceptedActive,
            'pending_agreement_version' => $pendingAg ? (int) $pendingAg->version : null,
            'needs_pending_vote' => $pendingAg !== null && ! $respondedPending && $myParticipationStatus === 'active',
            'my_remaining_balance_cents' => (int) ($myMatrix['remaining_balance_cents'] ?? 0),
            'my_overdue_count' => (int) ($myMatrix['overdue_count'] ?? 0),
            'my_overdue_cents' => (int) ($myMatrix['overdue_cents'] ?? 0),
            'my_due_now_count' => (int) ($myMatrix['due_now_count'] ?? 0),
            'my_progress_percent' => (float) ($myMatrix['progress_percent'] ?? 0),
            'pool_remaining_balance_cents' => (int) ($poolSummary['remaining_balance_cents'] ?? 0),
            'pool_overdue_cents' => (int) ($poolSummary['overdue_arrears_cents'] ?? 0),
            'overdue_members_count' => (int) ($poolSummary['overdue_members_count'] ?? 0),
            'pool_progress_percent' => (float) ($poolSummary['pool_progress_percent'] ?? 0),
        ];

        // Members see who joined (names only); money details are for the organiser
        if (! $groupData['is_organizer']) {
            $groupData['members'] = collect($groupData['members'])->map(fn ($m) => [
                'id' => (int) $m['id'],
                'name' => $m['name'],
                'pivot' => ['role' => $m['pivot']['role'] ?? 'member'],
                'participation_status' => $m['participation_status'],
            ])->values()->all();
            $myContribs = collect($groupData['contributions'] ?? [])->filter(fn ($c) => (int) ($c['user_id'] ?? 0) === (int) $userId)->values();
            $myIds = $myContribs->pluck('id')->all();
            $groupData['ledger_entries'] = collect($groupData['ledger_entries'] ?? [])
                ->filter(fn ($l) => in_array($l['contribution_id'] ?? null, $myIds, true))->values()->all();
            $groupData['contributions'] = $myContribs->all();
        }

        return response()->json($groupData);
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
                        'tag' => 'seettu_grp_' . uniqid(),
                    ],
                ],
            ]);
            Firebase::messaging()->send($fcm);
        } catch (\Throwable $e) {
            \Log::warning('GroupController FCM Push Error: ' . $e->getMessage());
        }
    }

    private function uniqueJoinCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (Group::where('join_code', $code)->exists());

        return $code;
    }
}
