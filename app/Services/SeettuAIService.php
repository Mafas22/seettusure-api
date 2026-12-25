<?php

namespace App\Services;

use App\Models\Dispute;
use App\Models\EarlyExitRequest;
use App\Models\PaymentEvidence;
use App\Models\PenaltyRecord;
use Exception;
use Illuminate\Support\Facades\Http;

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
        $simMissOne = collect($calculator->simulate($group, 'miss_one')['simulated_state'])->firstWhere('user_id', (int) $user->id)
            ?? collect($calculator->simulate($group, 'miss_one')['simulated_state'])->first();
        $simMissTwo = collect($calculator->simulate($group, 'miss_last_two')['simulated_state'])->firstWhere('user_id', (int) $user->id)
            ?? collect($calculator->simulate($group, 'miss_last_two')['simulated_state'])->first();
        $simWalkOut = collect($calculator->simulate($group, 'walk_out')['simulated_state'])->firstWhere('user_id', (int) $user->id)
            ?? collect($calculator->simulate($group, 'walk_out')['simulated_state'])->first();
        $simLate = collect($calculator->simulate($group, 'late_payments', null, 1, 2)['simulated_state'])->firstWhere('user_id', (int) $user->id)
            ?? collect($calculator->simulate($group, 'late_payments', null, 1, 2)['simulated_state'])->first();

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

        // THIS user's own penalty records only
        $myUnpaidPenaltiesCents = (int) PenaltyRecord::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->where('status', 'outstanding')
            ->sum('amount_cents');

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
            . "- Contributions Paid: " . $money($myMatrix['paid_cents'] ?? 0) . " ({$myMatrix['paid_count']} of {$group->duration_months} {$unitPlural}, {$myMatrix['progress_percent']}%)\n"
            . "- Remaining Personal Balance: " . $money($myMatrix['remaining_balance_cents'] ?? 0) . "\n"
            . "- Next Payment Due: {$nextPaymentLine}\n"
            . "- Personal Overdue Count: " . ($myMatrix['overdue_count'] ?? 0) . " (" . $money($myMatrix['overdue_cents'] ?? 0) . ")\n"
            . "- Late Fees Paid: " . $money($mySettlement['late_fees_cents'] ?? 0) . " | Unpaid Recorded Penalties: " . $money($myUnpaidPenaltiesCents) . "\n"
            . "- Expected End-of-Agreement Payout: " . $money($mySettlement['final_payout_cents'] ?? 0) . " (released {$settlement['payout_release_date']})\n"
            . "- Scenario — Miss 1 {$unit}: penalty " . $money($simMissOne['simulated_penalty_cents'] ?? 0) . ", payout " . $money($simMissOne['simulated_final_payout_cents'] ?? 0) . "\n"
            . "- Scenario — Miss Final 2 {$unitPlural}: penalty " . $money($simMissTwo['simulated_penalty_cents'] ?? 0) . ", payout " . $money($simMissTwo['simulated_final_payout_cents'] ?? 0) . "\n"
            . "- Scenario — Walk Out Halfway: penalty " . $money($simWalkOut['simulated_penalty_cents'] ?? 0) . ", settlement at end " . $money($simWalkOut['simulated_final_payout_cents'] ?? 0) . "\n"
            . "- Scenario — Pay 2 {$unitPlural} Late: late fees " . $money($simLate['simulated_late_fees_cents'] ?? 0) . ", payout " . $money($simLate['simulated_final_payout_cents'] ?? 0) . "\n";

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

            $pendingExits = EarlyExitRequest::where('group_id', $group->id)
                ->where('status', 'pending')
                ->with('user:id,name')
                ->get();
            $exitLines = $pendingExits->map(
                fn ($e) => ($e->user?->name ?? 'Member') . ": paid " . $money($e->paid_cents) . ", est. settlement " . $money($e->final_settlement_cents) . " (reason: {$e->reason})"
            )->values()->all();

            $openDisputesCount = Dispute::where('group_id', $group->id)
                ->whereIn('status', ['open', 'under_review'])
                ->count();
            $pendingProofsCount = PaymentEvidence::where('group_id', $group->id)
                ->where('status', 'pending')
                ->count();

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

        $systemPrompt = "You are Seettu AI, a friendly, plain-English financial assistant for SeettuSure.\n\n"
            . $context . "\n"
            . "STRICT RULES:\n"
            . "1. ONLY use the exact figures provided above from the Financial Calculation Engine. NEVER invent, guess, or manually recalculate rupee amounts.\n"
            . "2. If a Member asks for another member's private overdue status, exit requests, or organiser-only data, politely explain that only the group organiser can view other members' private details.\n"
            . "3. Use simple, everyday language that any Seettu member can understand (avoid technical jargon).\n"
            . "4. LANGUAGE: Reply in English if asked in English, Singlish if asked in Singlish, or Thanglish if asked in Thanglish (use Latin letters unless native script is used).\n"
            . "5. FORMATTING: Use clean Markdown bullet points and bold key rupee amounts (e.g., **Rs. 5,000.00**).";

        $messages = [['role' => 'system', 'content' => $systemPrompt]];

        // Include recent conversation history (last 12 messages) for smooth follow-up context
        foreach (array_slice($history, -12) as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }

        $messages[] = ['role' => 'user', 'content' => $newMessage];

        $apiKey = env('GROQ_API_KEY');
        if (! $apiKey) {
            throw new Exception('AI assistant key is not configured.');
        }

        $http = Http::timeout(60)->withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ]);

        if (app()->isLocal()) {
            $http = $http->withoutVerifying();
        }

        $response = $http->post('https://api.groq.com/openai/v1/chat/completions', [
            'model' => 'openai/gpt-oss-120b',
            'messages' => $messages,
            'temperature' => 0.25,
        ]);

        if ($response->failed()) {
            throw new Exception('AI service returned status ' . $response->status());
        }

        return trim((string) $response->json('choices.0.message.content'));
    }
}
