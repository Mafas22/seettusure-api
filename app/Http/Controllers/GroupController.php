<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\User;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GroupController extends Controller
{
    public function index(Request $request)
    {
        $groups = $request->user()->groups()->with('agreement')->get();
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
            'frequency' => 'nullable|string|in:monthly,weekly',
            'duration_months' => 'required|integer|min:2|max:104',
            'start_date' => 'nullable|date|after_or_equal:today',
            'end_date' => 'nullable|date|after:start_date',
        ]);

        $frequency = $validated['frequency'] ?? 'monthly';
        $duration = (int) $validated['duration_months'];
        if ($frequency === 'monthly' && $duration > 60) {
            return response()->json(['message' => 'Monthly groups can run up to 60 months.'], 422);
        }

        $amount = (float) ($validated['contribution_amount'] ?? $validated['monthly_amount']);
        $startCarbon = isset($validated['start_date'])
            ? Carbon::parse($validated['start_date'])->startOfDay()
            : now()->startOfDay();
        $endCarbon = isset($validated['end_date'])
            ? Carbon::parse($validated['end_date'])->startOfDay()
            : $calculator->computeEndDate($startCarbon, $duration, $frequency);

        $group = DB::transaction(function () use ($request, $validated, $amount, $frequency, $duration, $startCarbon, $endCarbon) {
            $group = Group::create([
                'organizer_id' => $request->user()->id,
                'name' => $validated['name'],
                'contribution_cents' => (int) round($amount * 100),
                'frequency' => $frequency,
                'duration_months' => $duration,
                'start_date' => $startCarbon->toDateString(),
                'end_date' => $endCarbon->toDateString(),
                'status' => 'active',
                'join_code' => $this->uniqueJoinCode(),
            ]);

            $group->agreement()->create([
                'payout_rules' => ['payout_type' => 'end_of_term'],
                'penalty_rules' => ['type' => 'percentage', 'amount' => 5],
                'walkout_rules' => ['refund' => false],
            ]);

            $group->members()->attach($request->user()->id, [
                'role' => 'organizer',
                'participation_status' => 'active',
            ]);

            return $group;
        });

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
            'frequency' => 'sometimes|string|in:monthly,weekly',
            'duration_months' => 'sometimes|integer|min:2|max:104',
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
        }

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
            'email' => 'required|email',
        ]);

        $email = strtolower(trim($data['email']));
        $target = User::whereRaw('lower(email) = ?', [$email])->first();

        if (! $target) {
            return response()->json(['message' => 'No registered user found with that email address.'], 404);
        }

        if ($group->members()->where('user_id', $target->id)->exists()) {
            return response()->json(['message' => "{$target->name} is already a member of this group."], 422);
        }

        $group->members()->attach($target->id, [
            'role' => 'member',
            'participation_status' => 'active',
        ]);

        $target->appNotifications()->create([
            'group_id' => $group->id,
            'title' => 'Added to Seettu Group',
            'message' => "You were added to '{$group->name}' by {$request->user()->name}.",
        ]);

        return response()->json([
            'message' => "{$target->name} has been added to the group.",
        ], 201);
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
            $member->appNotifications()->create([
                'group_id' => $group->id,
                'title' => 'Participation Status Updated',
                'message' => "Your participation status in '{$group->name}' was changed to '" . ucfirst($data['participation_status']) . "'.",
            ]);
        }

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

        return response()->json(['message' => 'Member removed.']);
    }

    public function show(Request $request, $id, SeettuCalculator $calculator)
    {
        $userId = $request->user()->id;

        $group = $request->user()->groups()
            ->with(['agreement', 'members:id,name,phone', 'contributions', 'ledgerEntries'])
            ->findOrFail($id);

        $time = $calculator->timeState($group);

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
        $groupData['members'] = collect($groupData['members'])->map(function ($m) use ($paidCountsByUser, $currentPeriod) {
            $uid = (int) $m['id'];
            $paid = (int) ($paidCountsByUser[$uid] ?? 0);
            $m['paid_count'] = $paid;
            $m['behind_count'] = max(0, $currentPeriod - $paid);
            $m['participation_status'] = $m['pivot']['participation_status'] ?? 'active';
            return $m;
        })->values()->all();

        $effectiveStatus = $time['ended'] ? 'completed' : ($group->status ?? 'active');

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
            'my_all_paid' => $allPaid,
            'my_ahead_months' => $ahead,
            'my_participation_status' => $myParticipationStatus,
            'term_start' => $time['start'],
            'term_end' => $time['end'],
            'status' => $effectiveStatus,
        ];

        return response()->json($groupData);
    }

    private function uniqueJoinCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (Group::where('join_code', $code)->exists());

        return $code;
    }
}
