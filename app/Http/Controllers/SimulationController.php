<?php

namespace App\Http\Controllers;

use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SimulationController extends Controller
{
    public const SCENARIOS = [
        'miss_one',
        'miss_last_two',
        'multiple_default',
        'late_payments',
        'walk_out',
    ];

    public function simulate(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $data = $request->validate([
            'scenario' => ['required', 'string', Rule::in(self::SCENARIOS)],
            'policy' => ['nullable', 'string', Rule::in(array_keys(SeettuCalculator::POLICIES))],
            'affected_members' => 'nullable|integer|min:1|max:50',
            'late_periods' => 'nullable|integer|min:1|max:60',
        ]);

        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        return response()->json($calculator->simulate(
            $group,
            $data['scenario'],
            $data['policy'] ?? null,
            (int) ($data['affected_members'] ?? ($data['scenario'] === 'multiple_default' ? 2 : 1)),
            (int) ($data['late_periods'] ?? 2)
        ));
    }

    public function compare(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        return response()->json($calculator->compareRiskScenarios($group));
    }

    public function summaryPdf(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $scenario = (string) $request->query('scenario', 'miss_last_two');
        if (! in_array($scenario, self::SCENARIOS, true)) {
            $scenario = 'miss_last_two';
        }
        $affected = max(1, min(50, (int) $request->query('affected_members', $scenario === 'multiple_default' ? 2 : 1)));
        $latePeriods = max(1, min(60, (int) $request->query('late_periods', 2)));

        $sim = $calculator->simulate($group, $scenario, null, $affected, $latePeriods);
        $comparison = $calculator->compareRiskScenarios($group);

        $pdf = \App\Services\PdfLocalizer::loadView($request, 'pdf.simulation_summary', [
            'sim' => $sim,
            'comparison' => $comparison,
            'generatedAt' => now()->format('Y-m-d H:i'),
        ]);

        return $pdf->download('SeettuSure_Simulation_Summary_' . $group->id . '.pdf');
    }
}
