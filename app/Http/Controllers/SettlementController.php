<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function calculate(Request $request, $groupId)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $expectedTotalCents = $group->contribution_cents * $group->duration_months;
        $penaltyRate = $group->agreement->penalty_rules['amount'] ?? 5;
        $currentPeriod = $group->contributions->max('period_number') ?? 0;
        
        $settlements = [];

        foreach ($group->members as $member) {
            $memberContributions = $group->contributions->where('user_id', $member->id);
            
            $totalPaidCents = $memberContributions->sum('amount_cents');
            $totalLateFeesCents = $memberContributions->sum('late_fee_cents');
            
            $unpaidCents = max(0, $expectedTotalCents - $totalPaidCents);
            
            // Penalty is ONLY applied if the group is completed and they missed payments.
            // For an active group, there is NO penalty yet.
            $penaltyCents = 0;
            if ($currentPeriod >= $group->duration_months && $unpaidCents > 0) {
                $penaltyCents = (int) round($unpaidCents * ($penaltyRate / 100));
            }

            // Projected Payout = Total Expected - Late Fees - Penalty (if any)
            $finalPayoutCents = $expectedTotalCents - $totalLateFeesCents - $penaltyCents;

            $settlements[] = [
                'user_id' => $member->id,
                'name' => $member->name,
                'role' => $member->pivot->role,
                'expected_cents' => $expectedTotalCents,
                'paid_cents' => $totalPaidCents,
                'late_fees_cents' => $totalLateFeesCents,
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