<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Http;

class SeettuAIService
{
    public function generateResponse($group, $user, $history, $newMessage)
    {
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $calculator = app(SeettuCalculator::class);
        $summary = $calculator->memberSummary($group, $user->id);
        $matrix = $calculator->contributionMatrix($group);
        $pool = $matrix['pool_summary'];
        $myMatrix = collect($matrix['members'])->firstWhere('user_id', (int) $user->id);
        $overdueMemberLines = collect($matrix['members'])
            ->filter(fn ($m) => ($m['overdue_count'] ?? 0) > 0)
            ->map(fn ($m) => "{$m['name']} ({$m['overdue_count']} overdue)")
            ->join(', ');
        $settlement = $summary['settlement'];
        $me = $summary['me'];
        $missTwo = $summary['miss_last_two'];
        $walkOut = $summary['walk_out'];

        $money = fn ($cents) => 'Rs. ' . number_format(((int) $cents) / 100, 2);

        $totalCollected = $group->contributions->sum('amount_cents');
        $memberNames = $group->members->map(fn ($m) => $m->name . ' [' . ($m->pivot->participation_status ?? 'active') . ']')->join(', ');
        $periodsLeft = max(0, $group->duration_months - $settlement['current_period']);
        $policyLabel = SeettuCalculator::POLICIES[$settlement['penalty_policy']]['label'];
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $freqLabel = ucfirst($group->frequency ?? 'monthly');

        $systemPrompt = "You are Seettu AI, an expert financial assistant for a Sri Lankan app managing 'Seettu' groups.\n"
            . "CURRENT GROUP DATA (computed by the app's calculation engine):\n"
            . "- Group Name: {$group->name}\n"
            . "- Frequency: {$freqLabel}\n"
            . "- Contribution Amount per {$unit}: " . $money($group->contribution_cents) . "\n"
            . "- Duration: {$group->duration_months} {$unitPlural} ({$settlement['term_start']} to {$settlement['term_end']})\n"
            . "- Status: {$settlement['status']}, currently {$unit} {$settlement['current_period']}\n"
            . "- " . ucfirst($unitPlural) . " Remaining: {$periodsLeft}\n"
            . "- Total Collected by the group: " . $money($totalCollected) . " ({$pool['pool_progress_percent']}% of pool target)\n"
            . "- Group Total Remaining Balance: " . $money($pool['remaining_balance_cents']) . "\n"
            . "- Group Overdue Arrears: " . $money($pool['overdue_arrears_cents']) . " (" . ($overdueMemberLines ?: 'none overdue') . ")\n"
            . "- Members ({$group->members->count()}): {$memberNames}\n"
            . "- Digital Agreement: v{$settlement['agreement_version']} | Late fee: {$settlement['late_fee_percent']}% after {$settlement['grace_days']} grace day(s)\n"
            . "- Penalty rule: {$settlement['penalty_percent']}% ({$policyLabel}) | Walk-out refund: " . ($settlement['walkout_refund'] ? 'Yes (paid minus penalty at term end)' : 'No (forfeited to group)') . "\n\n"
            . "THIS USER'S FIGURES:\n"
            . "- Paid so far: " . $money($me['paid_cents']) . " ({$myMatrix['paid_count']} / {$group->duration_months} {$unitPlural}, {$myMatrix['progress_percent']}%)\n"
            . "- Remaining unpaid balance: " . $money($myMatrix['remaining_balance_cents'] ?? 0) . "\n"
            . "- Overdue {$unitPlural} right now: " . ($myMatrix['overdue_count'] ?? 0) . " (" . $money($myMatrix['overdue_cents'] ?? 0) . ")\n"
            . "- Late fees paid so far: " . $money($me['late_fees_cents']) . "\n"
            . "- Projected payout if they finish all {$unitPlural}: " . $money($me['final_payout_cents']) . "\n"
            . "- If they miss the last 2 {$unitPlural}: penalty " . $money($missTwo['simulated_penalty_cents']) . ", payout " . $money($missTwo['simulated_final_payout_cents']) . "\n"
            . "- If they walk out now: penalty " . $money($walkOut['simulated_penalty_cents']) . ", refund " . $money($walkOut['simulated_final_payout_cents']) . " (released at the end of the term)\n\n"
            . "STRICT INSTRUCTIONS:\n"
            . "1. ONLY use the figures above for financial answers. Never invent or recalculate numbers.\n"
            . "2. Late fees are separate from penalties. A penalty applies only if a member misses the last 2 {$unitPlural} or walks out. Do not say the user has a penalty right now if the group is active.\n"
            . "3. LANGUAGE RULES (CRITICAL):\n"
            . "   - If the user speaks in English, reply in English.\n"
            . "   - If the user speaks in Singlish (English letters, Sinhala words e.g. 'mage payout eka kiyada?'), reply in Singlish.\n"
            . "   - If the user speaks in Thanglish (English letters, Tamil words e.g. 'en payout evlo?'), reply in Thanglish.\n"
            . "   - DO NOT use native Sinhala or Tamil scripts unless the user explicitly types in those scripts.\n"
            . "4. FORMATTING: Use Markdown. Use bullet points. Bold numbers (e.g., **Rs. 5,000**). Keep it neat and professional.";

        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        foreach ($history as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }

        $messages[] = ['role' => 'user', 'content' => $newMessage];

        $apiKey = env('GROQ_API_KEY');
        if (!$apiKey) {
            throw new Exception('GROQ_API_KEY is missing.');
        }

        $http = Http::timeout(60)->withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ]);

        // Certificate checking is only skipped on the local dev machine
        if (app()->isLocal()) {
            $http = $http->withoutVerifying();
        }

        $response = $http->post('https://api.groq.com/openai/v1/chat/completions', [
            'model' => 'openai/gpt-oss-120b',
            'messages' => $messages,
            'temperature' => 0.3,
        ]);

        if ($response->failed()) {
            throw new Exception($response->body());
        }

        return trim($response->json('choices.0.message.content'));
    }
}