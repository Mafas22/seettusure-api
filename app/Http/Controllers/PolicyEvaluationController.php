<?php

namespace App\Http\Controllers;

use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PolicyEvaluationController extends Controller
{
    public function evaluate(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()->select('groups.id')->findOrFail($groupId);
        $leaving = max(1, min(10, (int) $request->query('leaving_members', 1)));

        $cacheKey = AppCache::groupKey((int) $group->id, 'policy_eval', $leaving);
        $payload = Cache::remember($cacheKey, AppCache::TTL_POLICY, function () use ($user, $groupId, $leaving, $calculator) {
            $full = $user->groups()
                ->with(['members:id,name', 'contributions', 'agreement'])
                ->findOrFail($groupId);
            return $calculator->evaluatePolicies($full, $leaving);
        });

        return response()->json($payload);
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
