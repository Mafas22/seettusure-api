<?php

namespace App\Http\Controllers;

use App\Services\SeettuCalculator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SimulationController extends Controller
{
    public function simulate(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $data = $request->validate([
            'scenario' => 'required|string|in:miss_last_two,walk_out',
            'policy' => ['nullable', 'string', Rule::in(array_keys(SeettuCalculator::POLICIES))],
        ]);

        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        return response()->json($calculator->simulate($group, $data['scenario'], $data['policy'] ?? null));
    }
}