<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class SimulationController extends Controller
{
    public function simulate(Request $request, $groupId)
    {
        $request->validate([
            'scenario' => 'required|string|in:miss_last_two,walk_out',
        ]);

        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $expectedTotalCents = $group->contribution_cents * $group->duration_months;
        $penaltyRate = $group->agreement->penalty_rules['amount'] ?? 5;
        
        $originalSettlements = [];
        $simulatedSettlements = [];

        foreach ($group->members as $member) {
            $memberContributions = $group->contributions->where('user_id', $member->id);
            $totalPaidCents = $memberContributions->sum('amount_cents');
            
            // --- ORIGINAL CALCULATION ---
            $origUnpaidCents = max(0, $expectedTotalCents - $totalPaidCents);
            $origPenaltyCents = $origUnpaidCents > 0 ? (int) round($origUnpaidCents * ($penaltyRate / 100)) : 0;
            $origFinalPayout = $expectedTotalCents - $origUnpaidCents - $origPenaltyCents;

            $originalSettlements[] = [
                'name' => $member->name,
                'final_payout_cents' => max(0, $origFinalPayout),
            ];

            // --- SIMULATED CALCULATION (What if they miss the last 2 months?) ---
            $simulatedMissedMonths = 2;
            $simulatedPaidCents = $totalPaidCents - ($group->contribution_cents * $simulatedMissedMonths);
            $simulatedPaidCents = max(0, $simulatedPaidCents); 

            $simUnpaidCents = max(0, $expectedTotalCents - $simulatedPaidCents);
            $simPenaltyCents = $simUnpaidCents > 0 ? (int) round($simUnpaidCents * ($penaltyRate / 100)) : 0;
            $simFinalPayout = $expectedTotalCents - $simUnpaidCents - $simPenaltyCents;

            $simulatedSettlements[] = [
                'name' => $member->name,
                'simulated_paid_cents' => $simulatedPaidCents,
                'simulated_shortfall_cents' => $simUnpaidCents,
                'simulated_penalty_cents' => $simPenaltyCents,
                'simulated_final_payout_cents' => max(0, $simFinalPayout),
                'payout_difference_cents' => max(0, $simFinalPayout) - max(0, $origFinalPayout)
            ];
        }

        return response()->json([
            'group_name' => $group->name,
            'scenario' => 'Missing the last 2 months',
            'current_state' => $originalSettlements,
            'simulated_state' => $simulatedSettlements,
        ]);
    }
}