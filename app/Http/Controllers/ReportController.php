<?php

namespace App\Http\Controllers;

use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function generatePdf(Request $request, $id, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'ledgerEntries', 'agreement'])
            ->findOrFail($id);

        $settlement = $calculator->settlement($group);

        $data = [
            'group' => $group,
            'totalCollected' => $group->contributions->sum('amount_cents') / 100,
            'date' => now()->format('Y-m-d H:i:s'),
            'settlement' => $settlement,
            'policyLabel' => SeettuCalculator::POLICIES[$settlement['penalty_policy']]['label'],
        ];

        $pdf = Pdf::loadView('pdf.report', $data);

        return $pdf->download('SeettuSure_Report_' . $group->name . '.pdf');
    }

    public function periodic(Request $request, $id, $type, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($id);

        $now = now();
        $from = match ($type) {
            'daily' => $now->copy()->startOfDay(),
            'weekly' => $now->copy()->startOfWeek(),
            default => $now->copy()->startOfMonth(),
        };
        $title = match ($type) {
            'daily' => 'Daily Report',
            'weekly' => 'Weekly Report',
            default => 'Monthly Report',
        };

        $names = $group->members->pluck('name', 'id');

        $payments = $group->contributions
            ->filter(fn ($c) => $c->confirmed_at && Carbon::parse($c->confirmed_at)->between($from, $now))
            ->sortBy('confirmed_at')
            ->values()
            ->map(fn ($c) => [
                'member' => $names[$c->user_id] ?? 'Unknown',
                'period' => $c->period_number,
                'amount' => $c->amount_cents,
                'late_fee' => $c->late_fee_cents,
                'status' => $c->status,
                'when' => Carbon::parse($c->confirmed_at)->format('Y-m-d H:i'),
            ]);

        $time = $calculator->timeState($group);

        $standing = $group->members->map(function ($m) use ($group, $time) {
            $paid = $group->contributions->where('user_id', $m->id)->count();
            return [
                'name' => $m->name,
                'paid_months' => $paid,
                'behind' => max(0, $time['current_period'] - $paid),
            ];
        });

        $data = [
            'group' => $group,
            'title' => $title,
            'from' => $from->format('Y-m-d'),
            'to' => $now->format('Y-m-d'),
            'generated' => $now->format('Y-m-d H:i:s'),
            'payments' => $payments,
            'totalCents' => $payments->sum('amount'),
            'lateCents' => $payments->sum('late_fee'),
            'standing' => $standing,
            'currentPeriod' => $time['current_period'],
            'status' => $time['ended'] ? 'Ended' : 'Active',
        ];

        $pdf = Pdf::loadView('pdf.periodic', $data);

        return $pdf->download('SeettuSure_' . ucfirst($type) . '_Report_' . $group->id . '.pdf');
    }
}