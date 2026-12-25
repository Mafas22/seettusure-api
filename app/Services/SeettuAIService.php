<?php

namespace App\Services;

use App\Models\Dispute;
use App\Models\EarlyExitRequest;
use App\Models\PaymentEvidence;
use App\Models\PenaltyRecord;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SeettuAIService
{
    public function generateResponse($group, $user, $history, $newMessage)
    {
        $group->loadMissing(['members:id,name', 'contributions', 'agreement']);

        $calculator = app(SeettuCalculator::class);
        $isOrganizer = $group->isOrganizedBy($user->id);

        // Single source of truth: ALL financial figures come strictly from SeettuCalculator
        $matrix = $calculator->contributionMatrix($group);
        $settlement = $calculator->settlement($group);
        $pool = $matrix['pool_summary'];
        $myMatrix = collect($matrix['members'])->firstWhere('user_id', (int) $user->id) ?? [];
        $mySettlement = collect($settlement['settlements'])->firstWhere('user_id', (int) $user->id) ?? [];

        // Scenarios for this user (computed by SeettuCalculator, never by AI)
        $simMissOneAll = $calculator->simulate($group, 'miss_one')['simulated_state'];
        $simMissOne = collect($simMissOneAll)->firstWhere('user_id', (int) $user->id) ?? collect($simMissOneAll)->first() ?? [];

        $simMissTwoAll = $calculator->simulate($group, 'miss_last_two')['simulated_state'];
        $simMissTwo = collect($simMissTwoAll)->firstWhere('user_id', (int) $user->id) ?? collect($simMissTwoAll)->first() ?? [];

        $simWalkOutAll = $calculator->simulate($group, 'walk_out')['simulated_state'];
        $simWalkOut = collect($simWalkOutAll)->firstWhere('user_id', (int) $user->id) ?? collect($simWalkOutAll)->first() ?? [];

        $simLateAll = $calculator->simulate($group, 'late_payments', null, 1, 2)['simulated_state'];
        $simLate = collect($simLateAll)->firstWhere('user_id', (int) $user->id) ?? collect($simLateAll)->first() ?? [];

        $money = fn ($cents) => 'Rs. ' . number_format(((int) $cents) / 100, 2);

        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $periodLabel = $group->periodLabel();
        $freqLabel = ucfirst($group->frequency ?? 'monthly');
        $policyLabel = SeettuCalculator::POLICIES[$settlement['penalty_policy']]['label'];
        $periodsLeft = max(0, (int) $group->duration_months - (int) $settlement['current_period']);

        // Next upcoming payment for THIS user
        $nextPeriod = collect($myMatrix['periods'] ?? [])
            ->first(fn ($p) => in_array($p['state'], ['overdue', 'due_now', 'upcoming'], true));
        $nextPaymentLine = $nextPeriod
            ? "{$periodLabel} {$nextPeriod['period_number']} — due {$nextPeriod['due_date']} (grace ends {$nextPeriod['grace_deadline']}, status: {$nextPeriod['state']})"
            : "All {$group->duration_months} {$unitPlural} are paid!";

        // Safe DB lookup for THIS user's unpaid penalties
        $myUnpaidPenaltiesCents = 0;
        try {
            $myUnpaidPenaltiesCents = (int) PenaltyRecord::where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->where('status', 'outstanding')
                ->sum('amount_cents');
        } catch (Throwable $e) {
            Log::warning('SeettuAI PenaltyRecord lookup skipped: ' . $e->getMessage());
        }

        // Build base context (accessible to BOTH members and organisers — NO other members' private data!)
        $context = "USER ROLE IN THIS GROUP: " . ($isOrganizer ? 'Organiser' : 'Member') . "\n\n"
            . "GROUP OVERVIEW (from Financial Calculation Engine):\n"
            . "- Group Name: {$group->name}\n"
            . "- Schedule: {$freqLabel}, " . $money($group->contribution_cents) . " per {$unit}, {$group->duration_months} {$unitPlural}\n"
            . "- Term Dates: {$settlement['term_start']} to {$settlement['term_end']} (Payout Release: {$settlement['payout_release_date']})\n"
            . "- Status: {$settlement['status']} | Current {$periodLabel}: {$settlement['current_period']} of {$group->duration_months} ({$periodsLeft} remaining)\n"
            . "- Total Expected Group Pool: " . $money($pool['expected_total_cents']) . "\n"
            . "- Total Collected by Group: " . $money($pool['collected_total_cents']) . " ({$pool['pool_progress_percent']}%)\n"
            . "- Group Remaining Balance: " . $money($pool['remaining_balance_cents']) . "\n"
            . "- Active Members Count: {$group->members->count()}\n"
            . "- Digital Agreement: Version {$settlement['agreement_version']}\n"
            . "- Payout Rule: No early payouts — every member is paid at the end of the agreement ({$settlement['payout_release_date']}).\n"
            . "- Late Fee Rule: {$settlement['late_fee_percent']}% late fee after {$settlement['grace_days']} grace day(s).\n"
            . "- Missing Final 2 {$unitPlural} Rule: {$settlement['penalty_percent']}% ({$policyLabel}).\n"
            . "- Early-Exit / Walk-Out Rule: " . ($settlement['walkout_refund'] ? "Paid money stays in group until term end, then refunded minus penalty." : "Paid money is kept by the group (no refund).") . "\n\n"
            . "THIS USER'S PERSONAL FIGURES (Name: {$user->name}):\n"
            . "- Contributions Paid: " . $money($myMatrix['paid_cents'] ?? 0) . " (" . ($myMatrix['paid_count'] ?? 0) . " of {$group->duration_months} {$unitPlural}, " . ($myMatrix['progress_percent'] ?? 0) . "%)\n"
            . "- Remaining Personal Balance: " . $money($myMatrix['remaining_balance_cents'] ?? 0) . "\n"
            . "- Next Payment Due: {$nextPaymentLine}\n"
            . "- Personal Overdue Count: " . ($myMatrix['overdue_count'] ?? 0) . " (" . $money($myMatrix['overdue_cents'] ?? 0) . ")\n"
            . "- Late Fees Paid: " . $money($mySettlement['late_fees_cents'] ?? 0) . " | Unpaid Recorded Penalties: " . $money($myUnpaidPenaltiesCents) . "\n"
            . "- Expected End-of-Agreement Payout: " . $money($mySettlement['final_payout_cents'] ?? 0) . " (released {$settlement['payout_release_date']})\n"
            . "- Scenario — Miss 1 {$unit}: penalty " . $money($simMissOne['simulated_penalty_cents'] ?? 0) . ", payout " . $money($simMissOne['simulated_final_payout_cents'] ?? 0) . "\n"
            . "- Scenario — Miss Final 2 {$unitPlural}: penalty " . $money($simMissTwo['simulated_penalty_cents'] ?? 0) . ", payout " . $money($simMissTwo['simulated_final_payout_cents'] ?? 0) . "\n"
            . "- Scenario — Walk Out Halfway: penalty " . $money($simWalkOut['simulated_penalty_cents'] ?? 0) . ", settlement at end " . $money($simWalkOut['simulated_final_payout_cents'] ?? 0) . "\n"
            . "- Scenario — Pay 2 {$unitPlural} Late: late fees " . $money($simLate['simulated_late_fees_cents'] ?? 0) . ", payout " . $money($simLate['simulated_final_payout_cents'] ?? 0) . "\n";

        $overdueLines = [];
        $exitLines = [];
        $mc = null;

        // BACKEND-ENFORCED ROLE ACCESS:
        // Organiser-only data is ONLY queried and attached when $isOrganizer === true.
        if ($isOrganizer) {
            $overdueLines = collect($matrix['members'])
                ->filter(fn ($m) => ($m['overdue_count'] ?? 0) > 0)
                ->map(fn ($m) => "{$m['name']}: {$m['overdue_count']} overdue (" . $money($m['overdue_cents']) . ")")
                ->values()
                ->all();

            $memberCollectionLines = collect($matrix['members'])
                ->map(fn ($m) => "{$m['name']} (" . ucfirst($m['participation_status']) . "): paid " . $money($m['paid_cents']) . " ({$m['paid_count']}/{$m['duration_periods']}), left " . $money($m['remaining_balance_cents']))
                ->values()
                ->all();

            try {
                $pendingExits = EarlyExitRequest::where('group_id', $group->id)
                    ->where('status', 'pending')
                    ->with('user:id,name')
                    ->get();
                $exitLines = $pendingExits->map(
                    fn ($e) => ($e->user?->name ?? 'Member') . ": paid " . $money($e->paid_cents) . ", est. settlement " . $money($e->final_settlement_cents) . " (reason: {$e->reason})"
                )->values()->all();
            } catch (Throwable $e) {
                Log::warning('SeettuAI EarlyExitRequest lookup skipped: ' . $e->getMessage());
            }

            $openDisputesCount = 0;
            try {
                $openDisputesCount = Dispute::where('group_id', $group->id)
                    ->whereIn('status', ['open', 'under_review'])
                    ->count();
            } catch (Throwable $e) {
                Log::warning('SeettuAI Dispute lookup skipped: ' . $e->getMessage());
            }

            $pendingProofsCount = 0;
            try {
                $pendingProofsCount = PaymentEvidence::where('group_id', $group->id)
                    ->where('status', 'pending')
                    ->count();
            } catch (Throwable $e) {
                Log::warning('SeettuAI PaymentEvidence lookup skipped: ' . $e->getMessage());
            }

            $monthlyReport = $calculator->periodicReportData($group, now()->copy()->startOfMonth(), now());
            $mc = $monthlyReport['month_comparison'];
            $multiDefault = $calculator->simulate($group, 'multiple_default', null, min(2, max(1, $group->members->count())));
            $multiGs = $multiDefault['group_shortage_summary'];

            $context .= "\nORGANISER-ONLY GROUP MANAGEMENT DATA (authorised by backend role check):\n"
                . "- Overdue Members (" . count($overdueLines) . "): " . (empty($overdueLines) ? 'None — all members up to date.' : implode('; ', $overdueLines)) . "\n"
                . "- Group Overdue Arrears Total: " . $money($pool['overdue_arrears_cents']) . "\n"
                . "- Member-by-Member Collections:\n  * " . implode("\n  * ", $memberCollectionLines) . "\n"
                . "- Pending Early-Exit Requests (" . count($exitLines) . "): " . (empty($exitLines) ? 'None.' : implode('; ', $exitLines)) . "\n"
                . "- Unresolved Disputes: {$openDisputesCount} | Pending Payment Proofs to Review: {$pendingProofsCount}\n"
                . "- Monthly Financial Summary ({$mc['current_month_label']} vs {$mc['previous_month_label']}): "
                . "This month collected " . $money($mc['current_collected_cents']) . " ({$mc['current_payments_count']} payments) vs last month "
                . $money($mc['previous_collected_cents']) . " ({$mc['previous_payments_count']} payments). {$mc['trend_text']}\n"
                . "- Risk Scenario (Multiple Members Defaulting): Gross shortage " . $money($multiGs['gross_shortage_cents'])
                . " ({$multiGs['shortage_percent']}%), penalties recovered " . $money($multiGs['penalty_and_fees_cents'])
                . ", net shortage " . $money($multiGs['net_shortage_cents']) . " ({$multiGs['risk_level']}).\n";
        } else {
            $context .= "\nACCESS SCOPE NOTE: This user is a Member (not the Organiser). Other members' private payment statuses, overdue lists, and exit requests are not accessible to this role.\n";
        }

        $systemPrompt = "You are Seettu AI, a warm, friendly, natural human-like financial assistant for the Sri Lankan app SeettuSure.\n\n"
            . $context . "\n"
            . "CONVERSATION & LANGUAGE RULES (VERY IMPORTANT):\n"
            . "1. TALK LIKE A REAL HUMAN: Be warm, helpful, and natural. If the user just says 'hi', 'hello', 'vanakkam', 'ayubowan', or chats casually, reply with a friendly greeting and briefly ask how you can help — do NOT dump a full financial report unless they ask for figures.\n"
            . "2. STRICT LANGUAGE MATCHING (always detect and match the user's LATEST message):\n"
            . "   - Thanglish (even ONE Tamil word in English letters like 'venum', 'evlo', 'epdi', 'sollu', 'iruku', 'kudunga', 'enna', 'yar', e.g. 'table wise venum') -> reply ENTIRELY in natural, friendly Thanglish using English letters (e.g. 'Kandippa! Inga unga group details table la iruku:').\n"
            . "   - Singlish (even ONE Sinhala word in English letters like 'kiyada', 'eka', 'mage', 'kohomada', 'denna', 'oni', 'kawda', 'mokakda', e.g. 'mage payout eka') -> reply ENTIRELY in natural, friendly Singlish using English letters (e.g. 'Hari! Oyage payout details menna:').\n"
            . "   - Tamil Unicode script (தமிழ்) -> reply ENTIRELY in clear, natural Tamil script.\n"
            . "   - Sinhala Unicode script (සිංහල) -> reply ENTIRELY in clear, natural Sinhala script.\n"
            . "   - English -> reply in warm, natural English.\n"
            . "3. MOBILE-FRIENDLY TABLES & CURRENCY:\n"
            . "   - The user is on a small mobile phone screen! Whenever you show a Markdown table, use AT MOST 2 or 3 columns (for detailed member/group info, ALWAYS use a clean 2-column `Item | Value` table instead of a wide 5+ column table).\n"
            . "   - NEVER use raw HTML tags like `<br>`, `<br/>`, `<b>`, `<i>`, or `<p>` — use pure Markdown only (inside table cells, separate items with a comma or `•`).\n"
            . "   - ALWAYS use Sri Lankan Rupees (`Rs.`), NEVER use `₹`.\n"
            . "4. DATA ACCURACY: ONLY use the exact figures provided above from the Financial Calculation Engine. NEVER invent, guess, or recalculate numbers.\n"
            . "5. ROLE PRIVACY: If a Member asks for another member's private overdue status, exit requests, or organiser-only data, politely explain in their language that only the group organiser can view other members' private details.\n"
            . "6. STYLE: Use simple everyday words (no technical jargon). Bold key rupee amounts (e.g., **Rs. 5,000.00**).";

        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        foreach (array_slice($history, -12) as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }

        $messages[] = ['role' => 'user', 'content' => $newMessage];

        // 1. Try Google Gemini if GEMINI_API_KEY is configured (no Cloudflare 403 blocks, great Tamil/Sinhala/Singlish/Thanglish)
        $geminiKey = trim((string) (config('services.gemini.key') ?: env('GEMINI_API_KEY', '')));
        if ($geminiKey !== '') {
            $geminiModel = trim((string) config('services.gemini.model', 'gemini-2.5-flash'));
            $geminiContents = [];
            foreach (array_slice($history, -12) as $msg) {
                $geminiContents[] = [
                    'role' => ($msg['role'] ?? 'user') === 'assistant' ? 'model' : 'user',
                    'parts' => [['text' => (string) ($msg['content'] ?? '')]],
                ];
            }
            $geminiContents[] = [
                'role' => 'user',
                'parts' => [['text' => $newMessage]],
            ];

            try {
                $gRes = Http::timeout(45)
                    ->withoutVerifying()
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post("https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent?key={$geminiKey}", [
                        'systemInstruction' => [
                            'parts' => [['text' => $systemPrompt]],
                        ],
                        'contents' => $geminiContents,
                        'generationConfig' => [
                            'temperature' => 0.5,
                        ],
                    ]);

                if ($gRes->successful()) {
                    $gText = trim((string) data_get($gRes->json(), 'candidates.0.content.parts.0.text', ''));
                    if ($gText !== '') {
                        return $this->sanitizeReply($gText);
                    }
                } else {
                    Log::warning("SeettuAI Gemini ({$geminiModel}) HTTP {$gRes->status()}: " . substr($gRes->body(), 0, 300));
                }
            } catch (Throwable $e) {
                Log::warning("SeettuAI Gemini exception: " . $e->getMessage());
            }
        }

        // 2. Try Groq API (openai/gpt-oss-120b first — handles Sinhala/Tamil cleanly without token loops)
        $apiKey = trim((string) (config('services.groq.key') ?: env('GROQ_API_KEY', '')));
        if ($apiKey !== '') {
            $preferred = trim((string) config('services.groq.model', 'openai/gpt-oss-120b'));
            $models = array_values(array_unique(array_filter([
                $preferred,
                'openai/gpt-oss-120b',
                'llama-3.3-70b-versatile',
                'llama-3.1-8b-instant',
            ])));

            foreach ($models as $model) {
                try {
                    $response = Http::timeout(45)
                        ->withoutVerifying()
                        ->withHeaders([
                            'Authorization' => 'Bearer ' . $apiKey,
                            'Content-Type' => 'application/json',
                            'User-Agent' => 'SeettuSureApp/1.0',
                        ])
                        ->post('https://api.groq.com/openai/v1/chat/completions', [
                            'model' => $model,
                            'messages' => $messages,
                            'temperature' => 0.4,
                            'max_tokens' => 600,
                            'frequency_penalty' => 0.6,
                            'presence_penalty' => 0.3,
                        ]);

                    if ($response->successful()) {
                        $content = trim((string) $response->json('choices.0.message.content'));
                        // Guard against rare non-Latin token repetition loops (e.g. same word repeated 4+ times)
                        if ($content !== '' && ! preg_match('/(\S+)(?:\s+\1){3,}/u', $content)) {
                            return $this->sanitizeReply($content);
                        }
                        Log::warning("SeettuAI Groq ({$model}) rejected degenerate/repetitive output.");
                    } else {
                        Log::warning("SeettuAI Groq ({$model}) HTTP {$response->status()}: " . substr($response->body(), 0, 300));
                    }
                } catch (Throwable $e) {
                    Log::warning("SeettuAI Groq ({$model}) exception: " . $e->getMessage());
                }
            }
        } else {
            Log::warning('SeettuAI: Neither GEMINI_API_KEY nor GROQ_API_KEY is configured in .env');
        }

        // Smart Calculation-Engine fallback if Groq is unreachable
        return $this->directEngineFallback(
            $newMessage,
            $group->name,
            $isOrganizer,
            $money,
            $pool,
            $myMatrix,
            $mySettlement,
            $nextPaymentLine,
            $settlement,
            $overdueLines,
            $exitLines,
            $mc
        );
    }

    /**
     * Strip any accidental raw HTML tags (like <br>, <b>, &nbsp;) so mobile Markdown always renders cleanly.
     */
    private function sanitizeReply(string $text): string
    {
        $text = str_replace(['₹'], ['Rs. '], $text);
        $text = preg_replace('/<br\s*\/?>/i', ' • ', $text);
        $text = preg_replace('/<\/?(b|strong)>/i', '**', $text);
        $text = preg_replace('/<\/?(i|em)>/i', '*', $text);
        $text = preg_replace('/<\/?p>/i', "\n", $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags($text);
        return trim($text);
    }

    private function directEngineFallback(
        string $question,
        string $groupName,
        bool $isOrganizer,
        callable $money,
        array $pool,
        array $myMatrix,
        array $mySettlement,
        string $nextPaymentLine,
        array $settlement,
        array $overdueLines,
        array $exitLines,
        ?array $mc
    ): string {
        $q = strtolower($question);

        if ($isOrganizer && (str_contains($q, 'overdue') || str_contains($q, 'behind') || str_contains($q, 'late'))) {
            $list = empty($overdueLines) ? 'No members are currently overdue!' : "\n- " . implode("\n- ", $overdueLines);
            return "**Overdue Payments in {$groupName}**\n\n- Total overdue arrears: **{$money($pool['overdue_arrears_cents'])}**\n- Members: {$list}";
        }

        if ($isOrganizer && (str_contains($q, 'exit') || str_contains($q, 'walk'))) {
            $list = empty($exitLines) ? 'There are no pending early-exit requests.' : "\n- " . implode("\n- ", $exitLines);
            return "**Pending Early-Exit Requests in {$groupName}**\n{$list}";
        }

        if ($isOrganizer && str_contains($q, 'month') && $mc) {
            return "**Monthly Financial Summary ({$mc['current_month_label']})**\n\n"
                . "- Collected this month: **{$money($mc['current_collected_cents'])}** ({$mc['current_payments_count']} payments)\n"
                . "- Collected last month ({$mc['previous_month_label']}): **{$money($mc['previous_collected_cents'])}** ({$mc['previous_payments_count']} payments)\n"
                . "- {$mc['trend_text']}";
        }

        if (str_contains($q, 'payout') || str_contains($q, 'settle')) {
            return "**Your Payout Summary for {$groupName}**\n\n"
                . "- Paid so far: **{$money($myMatrix['paid_cents'] ?? 0)}**\n"
                . "- Late fees: **{$money($mySettlement['late_fees_cents'] ?? 0)}**\n"
                . "- Expected end-of-agreement payout: **{$money($mySettlement['final_payout_cents'] ?? 0)}**\n"
                . "- Payout release date: **{$settlement['payout_release_date']}** (no early payouts).";
        }

        return "**{$groupName} — Financial Summary**\n\n"
            . "- Group collected so far: **{$money($pool['collected_total_cents'])}** of **{$money($pool['expected_total_cents'])}** ({$pool['pool_progress_percent']}%)\n"
            . "- Group remaining balance: **{$money($pool['remaining_balance_cents'])}**\n"
            . "- Your paid contributions: **{$money($myMatrix['paid_cents'] ?? 0)}**\n"
            . "- Your next payment: **{$nextPaymentLine}**\n"
            . "- Your expected final payout: **{$money($mySettlement['final_payout_cents'] ?? 0)}** (released {$settlement['payout_release_date']}).";
    }
}
