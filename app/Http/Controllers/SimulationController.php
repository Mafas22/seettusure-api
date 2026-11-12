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
            $totalLateFeesCents = $memberContributions->sum('late_fee_cents');
            
            // --- ORIGINAL CALCULATION (Assuming they finish the group) ---
            $origUnpaidCents = max(0, $expectedTotalCents - $totalPaidCents);
            $origFinalPayout = $expectedTotalCents - $totalLateFeesCents;

            $originalSettlements[] = [
                'name' => $member->name,
                'final_payout_cents' => max(0, $origFinalPayout),
            ];

            // --- SIMULATED CALCULATION ---
            $simPaidCents = $totalPaidCents;
            $simUnpaidCents = $origUnpaidCents;
            $simPenaltyCents = 0;
            $simFinalPayout = 0;

            if ($request->scenario === 'miss_last_two') {
                // Scenario: They pay for (duration - 2) months
                $simPaidCents = $group->contribution_cents * ($group->duration_months - 2);
                $simUnpaidCents = $group->contribution_cents * 2; // Unpaid for last 2 months
                $simPenaltyCents = (int) round($simUnpaidCents * ($penaltyRate / 100));
                $simFinalPayout = $simPaidCents - $simPenaltyCents;
            } 
            elseif ($request->scenario === 'walk_out') {
                // Scenario: They walk out right now. 
                // They only get back what they paid, minus a penalty on the remaining unpaid months.
                $simPaidCents = $totalPaidCents;
                $simUnpaidCents = $origUnpaidCents;
                $simPenaltyCents = (int) round($simUnpaidCents * ($penaltyRate / 100));
                $simFinalPayout = $simPaidCents - $simPenaltyCents;
            }

            $simulatedSettlements[] = [
                'name' => $member->name,
                'simulated_paid_cents' => $simPaidCents,
                'simulated_shortfall_cents' => $simUnpaidCents,
                'simulated_penalty_cents' => $simPenaltyCents,
                'simulated_final_payout_cents' => max(0, $simFinalPayout),
                'payout_difference_cents' => max(0, $simFinalPayout) - max(0, $origFinalPayout)
            ];
        }

        $scenarioName = $request->scenario === 'miss_last_two' ? 'Missing the last 2 months' : 'Walking out halfway';

        return response()->json([
            'group_name' => $group->name,
            'scenario' => $scenarioName,
            'current_state' => $originalSettlements,
            'simulated_state' => $simulatedSettlements,
        ]);
    }
}