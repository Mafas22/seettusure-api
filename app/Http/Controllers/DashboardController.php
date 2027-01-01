<?php

namespace App\Http\Controllers;

use App\Models\Dispute;
use App\Models\EarlyExitRequest;
use App\Models\PaymentEvidence;
use App\Models\PenaltyRecord;
use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    public function show(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->select('groups.id')
            ->findOrFail($groupId);

        $cacheKey = AppCache::groupKey((int) $group->id, 'dashboard', (int) $user->id);
        $payload = Cache::remember($cacheKey, AppCache::TTL_LIST, function () use ($user, $groupId, $calculator) {
            return $this->buildDashboardPayload($user, $groupId, $calculator);
        });

        return response()->json($payload);
    }

    private function buildDashboardPayload($user, $groupId, SeettuCalculator $calculator): array
    {
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement', 'agreements'])
            ->findOrFail($groupId);

        $now = now();
        $matrix = $calculator->contributionMatrix($group, $now);
        $settlement = $calculator->settlement($group, $now);
        $pool = $matrix['pool_summary'];
        $totals = $settlement['totals'];

        $duration = (int) $group->duration_months;
        $currentPeriod = (int) $matrix['current_period'];
        $periodLabel = $group->periodLabel();
        $unit = $group->periodUnit();
        $graceDays = $calculator->graceDays($group);
        $activeMembers = $group->members->filter(
            fn ($m) => ($m->pivot->participation_status ?? 'active') === 'active'
        );
        $activeCount = max(1, $activeMembers->count());

        // Upcoming payment deadlines (next 3 periods starting from currentPeriod)
        $upcomingDeadlines = [];
        for ($p = $currentPeriod; $p <= min($duration, $currentPeriod + 2); $p++) {
            $due = $calculator->dueDate($group, $p);
            $graceEnd = $due->copy()->addDays($graceDays);
            $paidForPeriod = $group->contributions->where('period_number', $p)->count();
            $daysUntil = (int) $now->copy()->startOfDay()->diffInDays($due->copy()->startOfDay(), false);

            $timingLabel = $daysUntil < 0
                ? abs($daysUntil) . ' day(s) past due date'
                : ($daysUntil === 0 ? 'Due today' : "Due in {$daysUntil} day(s)");

            $upcomingDeadlines[] = [
                'period_number' => $p,
                'period_text' => "{$periodLabel} {$p}",
                'due_date' => $due->toDateString(),
                'grace_deadline' => $graceEnd->toDateString(),
                'days_until_due' => $daysUntil,
                'timing_label' => $timingLabel,
                'paid_members_count' => $paidForPeriod,
                'active_members_count' => $activeMembers->count(),
                'is_due_now' => $daysUntil <= 0,
            ];
        }

        // Outstanding penalties from penalty_records + calculator (single aggregated query)
        $penaltyAgg = PenaltyRecord::where('group_id', $group->id)
            ->where('status', 'outstanding')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount_cents), 0) as total')
            ->first();
        $outstandingPenaltyRecordsCents = (int) ($penaltyAgg->total ?? 0);
        $outstandingPenaltyCount = (int) ($penaltyAgg->cnt ?? 0);

        $totalPenaltiesCents = max(
            $outstandingPenaltyRecordsCents,
            (int) $totals['late_fees_cents'] + (int) $totals['penalties_cents'] + (int) $pool['accrued_late_fees_cents']
        );

        // Pending early-exit requests
        $pendingExits = EarlyExitRequest::where('group_id', $group->id)
            ->where('status', 'pending')
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EarlyExitRequest $e) => [
                'id' => (int) $e->id,
                'user_id' => (int) $e->user_id,
                'member_name' => $e->user?->name ?? 'Member',
                'reason' => $e->reason,
                'paid_cents' => (int) $e->paid_cents,
                'final_settlement_cents' => (int) $e->final_settlement_cents,
                'created_at' => $e->created_at?->format('Y-m-d H:i'),
            ])
            ->values();

        // Unresolved disputes (open + under_review)
        $unresolvedDisputes = Dispute::where('group_id', $group->id)
            ->whereIn('status', ['open', 'under_review'])
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Dispute $d) => [
                'id' => (int) $d->id,
                'user_id' => (int) $d->user_id,
                'member_name' => $d->user?->name ?? 'Member',
                'category_label' => DisputeController::CATEGORIES[$d->category] ?? 'Group Dispute',
                'subject' => $d->subject,
                'status' => $d->status,
                'status_label' => $d->status === 'under_review' ? 'Under Review' : 'Open',
                'created_at' => $d->created_at?->format('Y-m-d H:i'),
            ])
            ->values();

        $pendingProofsCount = PaymentEvidence::where('group_id', $group->id)
            ->where('status', 'pending')
            ->when(! $group->isOrganizedBy($user->id), fn ($q) => $q->where('user_id', $user->id))
            ->count();

        $pendingAgreement = $group->agreements->firstWhere('status', 'pending_approval');

        // Individual member payment statuses
        $settlementByUser = collect($settlement['settlements'])->keyBy('user_id');
        $memberStatuses = [];
        foreach ($matrix['members'] as $m) {
            $uid = (int) $m['user_id'];
            $sRow = $settlementByUser->get($uid, []);
            $pStatus = (string) ($m['participation_status'] ?? 'active');

            if ($pStatus !== 'active') {
                $standing = ucfirst($pStatus);
                $standingCode = 'inactive';
            } elseif ((int) $m['overdue_count'] > 0) {
                $standing = "{$m['overdue_count']} Overdue";
                $standingCode = 'overdue';
            } elseif ((int) $m['due_now_count'] > 0) {
                $standing = 'Payment Due';
                $standingCode = 'due_now';
            } else {
                $standing = 'Up to Date';
                $standingCode = 'ok';
            }

            $memberStatuses[] = [
                'user_id' => $uid,
                'name' => $m['name'],
                'role' => ($m['role'] ?? 'member') === 'organizer' ? 'Organiser' : 'Member',
                'participation_status' => ucfirst($pStatus),
                'standing_label' => $standing,
                'standing_code' => $standingCode,
                'paid_count' => (int) $m['paid_count'],
                'duration_periods' => $duration,
                'progress_percent' => (float) $m['progress_percent'],
                'overdue_count' => (int) $m['overdue_count'],
                'paid_cents' => (int) $m['paid_cents'],
                'remaining_balance_cents' => (int) $m['remaining_balance_cents'],
                'penalties_cents' => (int) ($sRow['late_fees_cents'] ?? 0) + (int) ($sRow['penalty_cents'] ?? 0) + (int) $m['accrued_late_fees_cents'],
                'expected_payout_cents' => (int) ($sRow['final_payout_cents'] ?? 0),
            ];
        }

        $timeProgressPercent = $duration > 0 ? round(($currentPeriod / $duration) * 100, 1) : 0.0;

        // Members only see their own payment status; the organiser sees everyone's
        if (! $group->isOrganizedBy($user->id)) {
            $mine = fn ($x) => (int) ($x['user_id'] ?? 0) === (int) $user->id;
            $memberStatuses = collect($memberStatuses)->filter($mine)->values()->all();
            $pendingExits = collect($pendingExits)->filter($mine)->values()->all();
            $unresolvedDisputes = collect($unresolvedDisputes)->filter($mine)->values()->all();
        }

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'is_organizer' => $group->isOrganizedBy($user->id),
            'financials' => [
                'expected_contributions_cents' => (int) $pool['expected_total_cents'],
                'collected_contributions_cents' => (int) $pool['collected_total_cents'],
                'outstanding_balances_cents' => (int) $pool['remaining_balance_cents'],
                'overdue_payments_cents' => (int) $pool['overdue_arrears_cents'],
                'overdue_payments_count' => (int) $pool['overdue_periods_count'],
                'overdue_members_count' => (int) $pool['overdue_members_count'],
                'penalties_cents' => $totalPenaltiesCents,
                'outstanding_penalties_count' => $outstandingPenaltyCount,
                'late_fees_collected_cents' => (int) $totals['late_fees_cents'],
                'total_payout_cents' => (int) $totals['payout_cents'],
            ],
            'agreement_progress' => [
                'agreement_version' => (int) ($settlement['agreement_version'] ?? 1),
                'pending_agreement_version' => $pendingAgreement ? (int) $pendingAgreement->version : null,
                'status' => ucfirst((string) ($settlement['status'] ?? 'active')),
                'current_period' => $currentPeriod,
                'duration_periods' => $duration,
                'period_unit' => $unit,
                'period_label' => $periodLabel,
                'term_start' => $settlement['term_start'],
                'term_end' => $settlement['term_end'],
                'payout_release_date' => $settlement['payout_release_date'],
                'time_progress_percent' => $timeProgressPercent,
                'collection_progress_percent' => (float) $pool['pool_progress_percent'],
            ],
            'upcoming_deadlines' => $upcomingDeadlines,
            'member_statuses' => $memberStatuses,
            'pending_exit_requests' => $pendingExits,
            'unresolved_disputes' => $unresolvedDisputes,
            'pending_proofs_count' => $pendingProofsCount,
            'payout_summary' => [
                'status' => ucfirst((string) ($settlement['status'] ?? 'active')),
                'payout_release_date' => $settlement['payout_release_date'],
                'no_early_payouts' => true,
                'total_expected_cents' => (int) $totals['expected_cents'],
                'total_paid_cents' => (int) $totals['paid_cents'],
                'total_late_fees_cents' => (int) $totals['late_fees_cents'],
                'total_penalties_cents' => (int) $totals['penalties_cents'],
                'total_payout_cents' => (int) $totals['payout_cents'],
                'active_members_count' => $activeCount,
            ],
        ];
    }
}
