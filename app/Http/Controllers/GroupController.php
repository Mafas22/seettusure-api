<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Group;

class GroupController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'monthly_amount' => 'required|numeric|min:1',
            'duration_months' => 'required|integer|min:1',
        ]);

        // Create the group
        $group = Group::create([
            'organizer_id' => $request->user()->id,
            'name' => $validated['name'],
            'monthly_amount' => $validated['monthly_amount'],
            'duration_months' => $validated['duration_months'],
        ]);

        // Create default agreement rules automatically
        $group->agreement()->create([
            'payout_rules' => ['payout_type' => 'end_of_term'],
            'penalty_rules' => ['type' => 'percentage', 'amount' => 5],
            'walkout_rules' => ['refund' => false],
        ]);

        // Add the organizer to the group members list
        $group->members()->attach($request->user()->id, ['role' => 'organizer']);

        return response()->json($group->load('agreement'), 201);
    }
}