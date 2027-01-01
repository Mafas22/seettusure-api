<?php

namespace App\Http\Controllers;

use App\Models\CalculationHistory;
use App\Services\SeettuCalculator;
use Illuminate\Http\Request;

class CalculationController extends Controller
{
    /**
     * Return live unified financial calculation summary + agreement validation + saved history.
     */
    public function index(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement'])
            ->findOrFail($groupId);

        $summary = $calculator->financialCalculationSummary($group);

        $history = CalculationHistory::where('group_id', $group->id)
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (CalculationHistory $h) => [
                'id' => (int) $h->id,
                'calculation_type' => $h->calculation_type,
                'agreement_version' => (int) $h->agreement_version,
                'validated_against_agreement' => (bool) $h->validated_against_agreement,
                'total_contributions_cents' => (int) $h->total_contributions_cents,
                'outstanding_balance_cents' => (int) $h->outstanding_balance_cents,
                'total_penalties_cents' => (int) $h->total_penalties_cents,
                'total_payout_cents' => (int) $h->total_payout_cents,
                'summary_note' => $h->summary_note,
                'saved_by' => $h->user?->name ?? 'Member',
                'created_at' => $h->created_at?->format('Y-m-d H:i'),
                'group_steps' => data_get($h->payload, 'group_steps', []),
            ])
            ->values();

        return response()->json([
            'summary' => $summary,
            'history' => $history,
            'is_organizer' => $group->isOrganizedBy($user->id),
        ]);
    }

    /**
     * Save a verified financial calculation snapshot to calculation history.
     */
    public function saveSnapshot(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement'])
            ->findOrFail($groupId);

        $data = $request->validate([
            'note' => 'nullable|string|max:400',
        ]);

        $summary = $calculator->financialCalculationSummary($group);
        $headline = $summary['headline_totals'];
        $validation = $summary['agreement_validation'];

        $record = CalculationHistory::create([
            'group_id' => $group->id,
            'triggered_by' => $user->id,
            'calculation_type' => 'full_summary',
            'agreement_version' => $summary['agreement_version'],
            'validated_against_agreement' => (bool) $validation['all_passed'],
            'total_contributions_cents' => $headline['total_contributions_cents'],
            'outstanding_balance_cents' => $headline['outstanding_balance_cents'],
            'total_penalties_cents' => $headline['total_penalties_cents'],
            'total_payout_cents' => $headline['total_payout_cents'],
            'summary_note' => ! empty($data['note'])
                ? trim($data['note'])
                : "Verified calculation snapshot under Group Rules v{$summary['agreement_version']}.",
            'payload' => [
                'group_steps' => $summary['group_steps'],
                'validation' => $validation,
            ],
        ]);

        return response()->json([
            'message' => 'Calculation record saved to history.',
            'id' => (int) $record->id,
        ], 201);
    }
}
