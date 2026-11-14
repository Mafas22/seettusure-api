<?php

namespace App\Http\Controllers;

use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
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
}