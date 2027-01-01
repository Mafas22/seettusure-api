<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\PayoutCalculation;
use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function calculate(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $data = $calculator->settlement($group);
        $data['current_user_id'] = (int) $user->id;
        $data['is_organizer'] = $group->isOrganizedBy($user->id);

        return response()->json($data);
    }

    /**
     * Save a timestamped payout calculation snapshot into calculation history.
     */
    public function saveSnapshot(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $input = $request->validate([
            'note' => 'nullable|string|max:500',
        ]);

        $settlement = $calculator->settlement($group);
        $isFinal = $settlement['status'] === 'ended';
        $totals = $settlement['totals'];

        $record = PayoutCalculation::create([
            'group_id' => $group->id,
            'calculated_by' => $user->id,
            'calculation_type' => $isFinal ? 'final_settlement' : 'projection',
            'agreement_version' => $settlement['agreement_version'],
            'group_status' => $settlement['status'],
            'current_period' => $settlement['current_period'],
            'penalty_policy' => $settlement['penalty_policy'],
            'penalty_percent' => $settlement['penalty_percent'],
            'total_paid_cents' => $totals['paid_cents'],
            'total_late_fees_cents' => $totals['late_fees_cents'],
            'total_penalties_cents' => $totals['penalties_cents'],
            'total_payout_cents' => $totals['payout_cents'],
            'snapshot' => $settlement,
            'note' => ! empty(trim($input['note'] ?? '')) ? trim($input['note']) : null,
            'calculated_at' => now(),
        ]);

        if ($isFinal && $group->isOrganizedBy($user->id)) {
            $now = now();
            $rows = $group->members
                ->filter(fn ($member) => (int) $member->id !== (int) $user->id)
                ->map(fn ($member) => [
                    'user_id' => $member->id,
                    'group_id' => $group->id,
                    'category' => 'settlement',
                    'title' => 'Final Payout Statement Ready',
                    'message' => "Final end-of-agreement payouts have been calculated for '{$group->name}'. Open Final Payouts to view and download your statement.",
                    'is_read' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->values()
                ->all();
            if (! empty($rows)) {
                AppNotification::insert($rows);
            }
        }

        return response()->json([
            'message' => $isFinal
                ? 'Final end-of-agreement payout calculation saved!'
                : 'Payout calculation snapshot saved to history!',
            'id' => $record->id,
        ], 201);
    }

    /**
     * List all saved payout calculation history records for the group.
     */
    public function history(Request $request, $groupId)
    {
        $group = $request->user()->groups()->findOrFail($groupId);

        $rows = PayoutCalculation::where('group_id', $group->id)
            ->with('calculator:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (PayoutCalculation $r) => [
                'id' => (int) $r->id,
                'calculation_type' => $r->calculation_type,
                'agreement_version' => (int) $r->agreement_version,
                'group_status' => $r->group_status,
                'current_period' => (int) $r->current_period,
                'penalty_policy' => $r->penalty_policy,
                'penalty_percent' => (float) $r->penalty_percent,
                'total_paid_cents' => (int) $r->total_paid_cents,
                'total_late_fees_cents' => (int) $r->total_late_fees_cents,
                'total_penalties_cents' => (int) $r->total_penalties_cents,
                'total_payout_cents' => (int) $r->total_payout_cents,
                'note' => $r->note,
                'calculated_by_name' => $r->calculator?->name ?? 'Member',
                'calculated_at' => $r->calculated_at?->format('Y-m-d H:i'),
                'members' => $r->snapshot['settlements'] ?? [],
            ]);

        return response()->json(['history' => $rows]);
    }

    /**
     * Download an individual member's official End-of-Agreement Payout Statement PDF.
     */
    public function statementPdf(Request $request, $groupId, $memberId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        // Regular members can download their own statement; organiser can download any member's statement
        if ((int) $memberId !== (int) $user->id && ! $group->isOrganizedBy($user->id)) {
            return response()->json(['message' => 'You can only download your own payout statement.'], 403);
        }

        $settlement = $calculator->settlement($group);
        $row = collect($settlement['settlements'])->firstWhere('user_id', (int) $memberId);
        if (! $row) {
            return response()->json(['message' => 'Member not found in this group.'], 404);
        }

        $payments = $group->contributions
            ->where('user_id', (int) $memberId)
            ->sortBy('period_number')
            ->values()
            ->map(fn ($c) => [
                'period' => (int) $c->period_number,
                'due_date' => $c->due_date,
                'amount_cents' => (int) $c->amount_cents,
                'late_fee_cents' => (int) $c->late_fee_cents,
                'status' => $c->status,
                'confirmed_at' => $c->confirmed_at
                    ? Carbon::parse($c->confirmed_at)->format('Y-m-d H:i')
                    : '-',
            ]);

        $pdf = \App\Services\PdfLocalizer::loadView($request, 'pdf.payout_statement', [
            'group' => $group,
            'settlement' => $settlement,
            'member' => $row,
            'payments' => $payments,
            'generatedAt' => now()->format('Y-m-d H:i:s'),
        ]);

        $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $row['name']);
        return $pdf->download("SeettuSure_Payout_Statement_{$safeName}_Group{$group->id}.pdf");
    }
}
