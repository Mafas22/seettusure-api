<?php

namespace App\Http\Controllers;

use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PolicyEvaluationController extends Controller
{
    public function evaluate(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $leaving = max(1, min(10, (int) $request->query('leaving_members', 1)));

        return response()->json($calculator->evaluatePolicies($group, $leaving));
    }

    public function summaryPdf(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $leaving = max(1, min(10, (int) $request->query('leaving_members', 1)));
        $report = $calculator->evaluatePolicies($group, $leaving);

        $pdf = \App\Services\PdfLocalizer::loadView($request, 'pdf.policy_evaluation', [
            'report' => $report,
            'generatedAt' => now()->format('Y-m-d H:i'),
        ]);

        return $pdf->download('SeettuSure_Policy_Comparison_' . $group->id . '.pdf');
    }
}
