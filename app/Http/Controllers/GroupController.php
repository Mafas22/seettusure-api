<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Services\SeettuCalculator;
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

    public function store(Request $request)
    {
        if (! $request->user()->isOrganizerAccount()) {
            return response()->json([
                'message' => 'Only Organiser accounts can create a Seettu group. Switch your account role to Organiser in My Profile first.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'monthly_amount' => 'required|numeric|min:1',
            'duration_months' => 'required|integer|min:2|max:60',
            'start_date' => 'nullable|date|after_or_equal:today',
        ]);

        $group = DB::transaction(function () use ($request, $validated) {
            $group = Group::create([
                'organizer_id' => $request->user()->id,
                'name' => $validated['name'],
                'contribution_cents' => (int) round($validated['monthly_amount'] * 100),
                'duration_months' => $validated['duration_months'],
                'start_date' => $validated['start_date'] ?? now()->toDateString(),
                'join_code' => strtoupper(Str::random(6)),
            ]);

            $group->agreement()->create([
                'payout_rules' => ['payout_type' => 'end_of_term'],
                'penalty_rules' => ['type' => 'percentage', 'amount' => 5],
                'walkout_rules' => ['refund' => false],
            ]);

            $group->members()->attach($request->user()->id, ['role' => 'organizer']);

            return $group;
        });

        return response()->json($group->load('agreement'), 201);
    }

    public function join(Request $request)
    {
        $request->validate([
            'join_code' => 'required|string',
        ]);

        $cleanCode = strtoupper(trim($request->join_code));
        $group = Group::where('join_code', $cleanCode)->first();

        if (!$group) {
            return response()->json(['message' => 'Invalid join code. Please check and try again.'], 404);
        }

        if ($group->members()->where('user_id', $request->user()->id)->exists()) {
            return response()->json(['message' => 'You are already a member of this group.'], 400);
        }

        $group->members()->attach($request->user()->id, ['role' => 'member']);

        return response()->json(['message' => 'Successfully joined the group!', 'group' => $group], 200);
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
            return response()->json(['message' => 'This member already has recorded payments, so they cannot be removed. Use the exit process instead.'], 422);
        }

        $group->members()->detach($userId);

        return response()->json(['message' => 'Member removed.']);
    }

    public function show(Request $request, $id, SeettuCalculator $calculator)
    {
        $userId = $request->user()->id;

        $group = $request->user()->groups()
            ->with(['agreement', 'members:id,name', 'contributions', 'ledgerEntries'])
            ->findOrFail($id);

        $time = $calculator->timeState($group);

        $totalCollectedCents = $group->contributions->sum('amount_cents');
        $currentPeriod = $time['current_period'];
        $monthsRemaining = max(0, $group->duration_months - $currentPeriod);
        $totalMembers = $group->members->count();
        $myPaid = $group->contributions->where('user_id', $userId)->count();

        // Next month this user must pay, and whether it can be paid yet
        $nextPeriod = $myPaid + 1;
        $allPaid = $nextPeriod > $group->duration_months;
        $nextDue = $allPaid ? null : $calculator->dueDate($group, $nextPeriod);
        $nextOpen = !$allPaid && $nextDue->lte(now()->endOfDay());

        // Positive = months ahead of the calendar, negative = months behind
        $ahead = $myPaid - $currentPeriod;
        if ($time['ended']) {
            $ahead = $myPaid - (int) $group->duration_months;
        }

        $groupData = $group->toArray();
        $groupData['is_organizer'] = $group->isOrganizedBy($userId);
        $groupData['summary'] = [
            'total_collected_cents' => $totalCollectedCents,
            'current_period' => $currentPeriod,
            'months_remaining' => $monthsRemaining,
            'total_members' => $totalMembers,
            'my_paid_count' => $myPaid,
            'my_next_period' => $nextPeriod,
            'my_next_due' => $nextDue ? $nextDue->toDateString() : null,
            'my_next_open' => $nextOpen,
            'my_all_paid' => $allPaid,
            'my_ahead_months' => $ahead,
            'term_start' => $time['start'],
            'term_end' => $time['end'],
            'status' => $time['ended'] ? 'ended' : 'active',
        ];

        return response()->json($groupData);
    }
}