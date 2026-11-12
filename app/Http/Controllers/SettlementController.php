<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Group;

class SettlementController extends Controller
{
    public function calculate(Request $request, $groupId)
    {
        // Fetch group with all necessary relationships
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $expectedTotalCents = $group->contribution_cents * $group->duration_months;
        $penaltyRate = $group->agreement->penalty_rules['amount'] ?? 5; // Default 5%
        
        $settlements = [];

        foreach ($group->members as $member) {
            // Get all contributions for this specific member in this group
            $memberContributions = $group->contributions->where('user_id', $member->id);
            $totalPaidCents = $memberContributions->sum('amount_cents');
            
            // Calculate shortfall
            $unpaidCents = max(0, $expectedTotalCents - $totalPaidCents);
            
            // Calculate penalty (e.g., 5% of unpaid amount)
            $penaltyCents = 0;
            if ($unpaidCents > 0) {
                $penaltyCents = (int) round($unpaidCents * ($penaltyRate / 100));
            }

            // Final payout = Expected - Unpaid - Penalty
            $finalPayoutCents = $expectedTotalCents - $unpaidCents - $penaltyCents;

            $settlements[] = [
                'user_id' => $member->id,
                'name' => $member->name,
                'role' => $member->pivot->role,
                'expected_cents' => $expectedTotalCents,
                'paid_cents' => $totalPaidCents,
                'unpaid_cents' => $unpaidCents,
                'penalty_cents' => $penaltyCents,
                'final_payout_cents' => max(0, $finalPayoutCents),
            ];
        }

        return response()->json([
            'group_name' => $group->name,
            'duration_months' => $group->duration_months,
            'monthly_cents' => $group->contribution_cents,
            'settlements' => $settlements,
        ]);
    }
}