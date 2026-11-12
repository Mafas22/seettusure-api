<?php

namespace App\Http\Controllers;

use App\Models\Group;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GroupController extends Controller
{
    public function index(Request $request)
    {
        $groups = $request->user()->groups()->with('agreement')->get();
        return response()->json($groups);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'monthly_amount' => 'required|numeric|min:1',
            'duration_months' => 'required|integer|min:1',
        ]);

        $group = DB::transaction(function () use ($request, $validated) {
            $group = Group::create([
                'organizer_id' => $request->user()->id,
                'name' => $validated['name'],
                'contribution_cents' => (int) round($validated['monthly_amount'] * 100),
                'duration_months' => $validated['duration_months'],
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

    public function show(Request $request, $id)
    {
        // Added 'ledgerEntries' to fetch the hash chain
        $group = $request->user()->groups()
            ->with(['agreement', 'members', 'contributions', 'ledgerEntries'])
            ->findOrFail($id);

        return response()->json($group);
    }
}