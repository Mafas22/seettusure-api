<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Exception;

class SeettuAIService
{
    public function generateResponse($group, $user, $history, $newMessage)
    {
        // 1. Gather real financial data
        $totalCollectedCents = $group->contributions->sum('amount_cents');
        $currentPeriod = $group->contributions->max('period_number') ?? 0;
        $monthsLeft = max(0, $group->duration_months - $currentPeriod);
        $memberCount = $group->members->count();
        $memberNames = $group->members->pluck('name')->join(', ');
        
        $expectedTotalCents = $group->contribution_cents * $group->duration_months;
        $penaltyRate = $group->agreement->penalty_rules['amount'] ?? 5;
        
        $myContributions = $group->contributions->where('user_id', $user->id);
        $myPaidCents = $myContributions->sum('amount_cents');
        $myLateFeesCents = $myContributions->sum('late_fee_cents');
        
        $myUnpaidCents = max(0, $expectedTotalCents - $myPaidCents);
        
        // Penalty only applies at the end of the term
        $myPenaltyCents = 0;
        if ($currentPeriod >= $group->duration_months && $myUnpaidCents > 0) {
            $myPenaltyCents = (int) round($myUnpaidCents * ($penaltyRate / 100));
        }
        
        $myFinalPayoutCents = $expectedTotalCents - $myLateFeesCents - $myPenaltyCents;

        // 2. The STRICT Prompt
        $systemPrompt = "You are Seettu AI, an expert financial assistant for a Sri Lankan app managing 'Seettu' groups.\n"
            . "CURRENT GROUP DATA:\n"
            . "- Group Name: {$group->name}\n"
            . "- Monthly Amount: Rs. " . ($group->contribution_cents / 100) . "\n"
            . "- Duration: {$group->duration_months} months\n"
            . "- Total Collected: Rs. " . ($totalCollectedCents / 100) . "\n"
            . "- Current Month: {$currentPeriod}\n"
            . "- Months Remaining: {$monthsLeft}\n"
            . "- Members ({$memberCount}): {$memberNames}\n"
            . "- User's Estimated Final Payout (If they finish the group): Rs. " . ($myFinalPayoutCents / 100) . "\n"
            . "- User's Late Fees Paid: Rs. " . ($myLateFeesCents / 100) . "\n\n"
            . "STRICT INSTRUCTIONS:\n"
            . "1. ONLY use the data above for financial answers. Never invent numbers.\n"
            . "2. IMPORTANT BUSINESS LOGIC: Late fees are separate from penalties. A 5% penalty is ONLY applied if a user misses the last 2 months or walks out. Do not tell the user they have a penalty right now if the group is still active.\n"
            . "3. LANGUAGE RULES (CRITICAL):\n"
            . "   - If the user speaks in English, reply in English.\n"
            . "   - If the user speaks in Singlish (English letters, Sinhala words e.g. 'mage payout eka kiyada?'), reply in Singlish.\n"
            . "   - If the user speaks in Thanglish (English letters, Tamil words e.g. 'en payout evlo?'), reply in Thanglish.\n"
            . "   - DO NOT use native Sinhala or Tamil scripts unless the user explicitly types in those scripts.\n"
            . "4. FORMATTING: Use Markdown. Use bullet points. Bold numbers (e.g., **Rs. 5,000**). Keep it neat and professional.";

        // 3. Build Message Array
        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        
        foreach ($history as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }
        
        $messages[] = ['role' => 'user', 'content' => $newMessage];

        // 4. Call Groq
        $apiKey = env('GROQ_API_KEY');
        if (!$apiKey) throw new Exception("GROQ_API_KEY is missing.");

        $response = Http::withoutVerifying()
            ->timeout(60)
            ->withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post("https://api.groq.com/openai/v1/chat/completions", [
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