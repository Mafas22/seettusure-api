<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;

class ReportController extends Controller
{
    public function generatePdf(Request $request, $id)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'ledgerEntries'])
            ->findOrFail($id);

        $totalCollectedCents = $group->contributions->sum('amount_cents');
        
        $data = [
            'group' => $group,
            'totalCollected' => $totalCollectedCents / 100,
            'date' => now()->format('Y-m-d H:i:s'),
        ];

        // Load the view and generate the PDF
        $pdf = Pdf::loadView('pdf.report', $data);
        
        // Return the PDF as a download
        return $pdf->download('SeettuSure_Report_' . $group->name . '.pdf');
    }
}