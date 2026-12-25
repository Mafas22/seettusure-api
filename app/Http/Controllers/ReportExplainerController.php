<?php

namespace App\Http\Controllers;

use App\Services\SeettuAIService;
use Illuminate\Http\Request;

class ReportExplainerController extends Controller
{
    public function explain(Request $request, $groupId, SeettuAIService $aiService)
    {
        $data = $request->validate([
            'type' => 'nullable|in:weekly,monthly',
            'language' => 'nullable|in:english,singlish,thanglish,tamil,sinhala',
        ]);

        $group = $request->user()->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement'])
            ->findOrFail($groupId);

        $result = $aiService->explainFinancialReport(
            $group,
            $request->user(),
            $data['type'] ?? 'monthly',
            $data['language'] ?? 'english'
        );

        return response()->json($result);
    }
}
