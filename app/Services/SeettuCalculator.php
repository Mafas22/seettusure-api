<?php

namespace App\Services;

use App\Models\Group;
use Carbon\Carbon;

class SeettuCalculator
{
    public const POLICIES = [
        'pct_unpaid' => [
            'label' => 'Percentage of unpaid amount',
            'description' => 'Penalty = penalty % of the periods not paid.',
        ],
        'pct_total' => [
            'label' => 'Percentage of total Seettu',
            'description' => 'Penalty = penalty % of the full agreed total.',
        ],
        'flat_one_month' => [
            'label' => 'Flat: one period contribution',
            'description' => 'Penalty = one period (daily/weekly/monthly) contribution.',
        ],
    ];

    // ---------- time model ----------

    public function startDate(Group $group): Carbon
    {
        if ($group->start_date) {
            return Carbon::parse($group->start_date)->startOfDay();
        }

        return $group->created_at->copy()->startOfDay();
    }

    public function dueDate(Group $group, int $period): Carbon
    {
        $offset = max(0, $period - 1);
        if ($group->isDaily()) {
            return $this->startDate($group)->addDays($offset);
        }
        if ($group->isWeekly()) {
            return $this->startDate($group)->addWeeks($offset);
        }
        return $this->startDate($group)->addMonthsNoOverflow($offset);
    }

    public function computeEndDate(Carbon $start, int $periods, string $frequency): Carbon
    {
        return match ($frequency) {
            'daily' => $start->copy()->addDays($periods),
            'weekly' => $start->copy()->addWeeks($periods),
            default => $start->copy()->addMonthsNoOverflow($periods),
        };
    }

    public function graceDays(Group $group): int
    {
        $group->loadMissing('agreement');
        $default = match ($group->frequency ?? 'monthly') {
            'daily' => (int) config('seettu.daily_grace_days', 1),
            'weekly' => (int) config('seettu.weekly_grace_days', 2),
            default => (int) config('seettu.grace_days', 5),
        };
        return (int) data_get($group->agreement, 'late_fee_rules.grace_days', $default);
    }

    public function lateFeePercent(Group $group): float
    {
        $group->loadMissing('agreement');
        return (float) data_get($group->agreement, 'late_fee_rules.late_fee_percent', config('seettu.late_fee_percent', 2));
    }

    public function lateFee(Group $group, int $amountCents, Carbon $dueDate, Carbon $paidAt): int
    {
        $deadline = $dueDate->copy()->addDays($this->graceDays($group))->endOfDay();
        if ($paidAt->lte($deadline)) {
            return 0;
        }
        return (int) round($amountCents * ($this->lateFeePercent($group)) / 100);
    }

    public function timeState(Group $group, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $start = $this->startDate($group);
        $computedEnd = $this->computeEndDate($start, (int) $group->duration_months, $group->frequency ?? 'monthly');
        $end = $group->end_date ? Carbon::parse($group->end_date)->startOfDay() : $computedEnd;

        if ($now->lt($start)) {
            $elapsed = 0;
        } elseif ($group->isDaily()) {
            $elapsed = max(0, (int) floor($start->diffInDays($now)));
        } elseif ($group->isWeekly()) {
            $elapsed = max(0, (int) floor($start->diffInWeeks($now)));
        } else {
            $elapsed = max(0, (int) floor($start->diffInMonths($now)));
        }

        return [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'current_period' => min((int) $group->duration_months, $elapsed + 1),
            'ended' => $now->gte($end) || $group->status === 'completed',
        ];
    }

    // ---------- settings ----------

    public function penaltyPercent(Group $group): float
    {
        return (float) data_get($group->agreement, 'penalty_rules.amount', config('seettu.penalty_percent', 5));
    }

    public function primaryPolicy(Group $group): string
    {
        $policy = data_get($group->agreement, 'penalty_rules.policy', config('seettu.default_policy', 'pct_unpaid'));
        return array_key_exists($policy, self::POLICIES) ? $policy : 'pct_unpaid';
    }

    public function walkoutRefund(Group $group): bool
    {
        $group->loadMissing('agreement');
        return (bool) data_get($group->agreement, 'walkout_rules.refund', config('seettu.walkout_refund', true));
    }

    public function walkoutPenaltyPercent(Group $group): float
    {
        $group->loadMissing('agreement');
        return (float) data_get($group->agreement, 'walkout_rules.walkout_penalty_percent', $this->penaltyPercent($group));
    }

    public function walkoutPolicy(Group $group): string
    {
        $group->loadMissing('agreement');
        $wPolicy = data_get($group->agreement, 'walkout_rules.walkout_penalty_policy', 'same_as_default');
        if ($wPolicy && $wPolicy !== 'same_as_default' && array_key_exists($wPolicy, self::POLICIES)) {
            return $wPolicy;
        }
        return $this->primaryPolicy($group);
    }

    // ---------- core maths ----------

    public function penaltyFor(string $policy, int $unpaid, int $expected, int $monthly, float $pct): int
    {
        if ($unpaid <= 0) {
            return 0;
        }

        return match ($policy) {
            'pct_total' => (int) round($expected * $pct / 100),
            'flat_one_month' => $monthly,
            default => (int) round($unpaid * $pct / 100),
        };
    }

    public function evaluate(int $paid, int $late, int $expected, int $monthly, float $pct, string $policy, bool $applyPenalty, bool $refund = true): array
    {
        $unpaid = max(0, $expected - $paid);
        $penalty = $applyPenalty ? $this->penaltyFor($policy, $unpaid, $expected, $monthly, $pct) : 0;
        $payout = $refund ? max(0, $paid - $penalty - $late) : 0;

        return [
            'paid' => $paid,
            'unpaid' => $unpaid,
            'penalty' => $penalty,
            'late' => $late,
            'payout' => $payout,
        ];
    }

    private function facts(Group $group, int $userId): array
    {
        $mine = $group->contributions->where('user_id', $userId);

        return [
            'expected' => (int) $group->contribution_cents * (int) $group->duration_months,
            'monthly' => (int) $group->contribution_cents,
            'paid' => (int) $mine->sum('amount_cents'),
            'late' => (int) $mine->sum('late_fee_cents'),
            'paid_months' => $mine->count(),
        ];
    }

    // ---------- settlement ----------

    public function settlement(Group $group, ?Carbon $now = null): array
    {
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $time = $this->timeState($group, $now);
        $policy = $this->primaryPolicy($group);
        $pct = $this->penaltyPercent($group);
        $walkoutRefund = $this->walkoutRefund($group);
        $walkoutPct = $this->walkoutPenaltyPercent($group);
        $walkoutPolicy = $this->walkoutPolicy($group);
        $releaseDays = (int) data_get($group->agreement, 'payout_rules.payout_release_days', 3);
        $releaseDate = Carbon::parse($time['end'])->addDays($releaseDays)->toDateString();
        $duration = (int) $group->duration_months;
        $unit = $group->periodUnit();

        $rows = [];
        $totalExpected = 0;
        $totalPaid = 0;
        $totalLateFees = 0;
        $totalPenalties = 0;
        $totalPayout = 0;

        foreach ($group->members as $member) {
            $f = $this->facts($group, $member->id);
            $pStatus = $member->pivot->participation_status ?? 'active';
            $isExited = in_array($pStatus, ['exited', 'defaulted'], true);

            if ($isExited) {
                // Exited/defaulted member: evaluated on actual completed contributions under walk-out rules (still paid at end of term!)
                $e = $this->evaluate($f['paid'], $f['late'], $f['expected'], $f['monthly'], $walkoutPct, $walkoutPolicy, true, $walkoutRefund);
                $basisNote = $walkoutRefund
                    ? 'Early exit — refund of paid contributions minus penalty, released at agreement end.'
                    : 'Early exit — paid contributions forfeited under group rules.';
            } else {
                // Active group: projection assuming the member finishes. Ended group: actual completed contributions.
                $paidForCalc = $time['ended'] ? $f['paid'] : $f['expected'];
                $e = $this->evaluate($paidForCalc, $f['late'], $f['expected'], $f['monthly'], $pct, $policy, $time['ended']);
                $basisNote = $time['ended']
                    ? 'Final end-of-agreement payout based on completed payments.'
                    : 'Expected payout at agreement end if all remaining payments are completed.';
            }

            $unpaidCents = max(0, $f['expected'] - $f['paid']);
            $remainingPeriods = max(0, $duration - $f['paid_months']);

            $breakdown = [
                [
                    'label' => "Agreed total ({$duration} {$unit}s)",
                    'amount_cents' => $f['expected'],
                    'type' => 'info',
                ],
                [
                    'label' => "Completed payments ({$f['paid_months']} of {$duration} {$unit}s)",
                    'amount_cents' => $f['paid'],
                    'type' => 'credit',
                ],
                [
                    'label' => "Remaining unpaid ({$remainingPeriods} {$unit}s)",
                    'amount_cents' => $unpaidCents,
                    'type' => $unpaidCents > 0 ? 'warning' : 'info',
                ],
                [
                    'label' => 'Late fees deducted',
                    'amount_cents' => -$f['late'],
                    'type' => $f['late'] > 0 ? 'debit' : 'info',
                ],
                [
                    'label' => $isExited
                        ? "Early-exit penalty ({$walkoutPct}%)"
                        : "Agreement penalty ({$pct}%)",
                    'amount_cents' => -$e['penalty'],
                    'type' => $e['penalty'] > 0 ? 'debit' : 'info',
                ],
                [
                    'label' => 'Final payout (released at end of agreement)',
                    'amount_cents' => $e['payout'],
                    'type' => 'total',
                ],
            ];

            $totalExpected += $f['expected'];
            $totalPaid += $f['paid'];
            $totalLateFees += $f['late'];
            $totalPenalties += $e['penalty'];
            $totalPayout += $e['payout'];

            $rows[] = [
                'user_id' => $member->id,
                'name' => $member->name,
                'role' => $member->pivot->role ?? 'member',
                'participation_status' => $pStatus,
                'paid_periods' => $f['paid_months'],
                'remaining_periods' => $remainingPeriods,
                'expected_cents' => $f['expected'],
                'paid_cents' => $f['paid'],
                'late_fees_cents' => $f['late'],
                'unpaid_cents' => $unpaidCents,
                'penalty_cents' => $e['penalty'],
                'final_payout_cents' => $e['payout'],
                'payout_release_date' => $releaseDate,
                'basis_note' => $basisNote,
                'breakdown' => $breakdown,
            ];
        }

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'frequency' => $group->frequency ?? 'monthly',
            'period_unit' => $unit,
            'duration_months' => $duration,
            'monthly_cents' => (int) $group->contribution_cents,
            'status' => $time['ended'] ? 'ended' : ($group->status ?? 'active'),
            'no_early_payouts' => true,
            'current_period' => $time['current_period'],
            'term_start' => $time['start'],
            'term_end' => $time['end'],
            'payout_release_days' => $releaseDays,
            'payout_release_date' => $releaseDate,
            'agreement_version' => (int) ($group->agreement?->version ?? 1),
            'grace_days' => $this->graceDays($group),
            'late_fee_percent' => $this->lateFeePercent($group),
            'walkout_refund' => $walkoutRefund,
            'penalty_percent' => $pct,
            'penalty_policy' => $policy,
            'policy_label' => self::POLICIES[$policy]['label'],
            'totals' => [
                'expected_cents' => $totalExpected,
                'paid_cents' => $totalPaid,
                'late_fees_cents' => $totalLateFees,
                'penalties_cents' => $totalPenalties,
                'payout_cents' => $totalPayout,
            ],
            'settlements' => $rows,
        ];
    }

    // ---------- simulation ----------

    public function simulate(Group $group, string $scenario, ?string $policy = null): array
    {
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $isWalkOut = $scenario === 'walk_out';
        $defaultPolicy = $isWalkOut ? $this->walkoutPolicy($group) : $this->primaryPolicy($group);
        $primary = ($policy && array_key_exists($policy, self::POLICIES)) ? $policy : $defaultPolicy;
        $pct = $isWalkOut ? $this->walkoutPenaltyPercent($group) : $this->penaltyPercent($group);
        $refund = $isWalkOut ? $this->walkoutRefund($group) : true;

        $current = [];
        $simulated = [];
        $comparison = [];

        foreach (array_keys(self::POLICIES) as $key) {
            $comparison[$key] = [
                'policy' => $key,
                'label' => self::POLICIES[$key]['label'],
                'description' => self::POLICIES[$key]['description'],
                'members' => [],
                'total_penalty_cents' => 0,
                'total_loss_cents' => 0,
                'total_unpaid_cents' => 0,
            ];
        }

        foreach ($group->members as $member) {
            $f = $this->facts($group, $member->id);

            $baseline = $this->evaluate($f['expected'], $f['late'], $f['expected'], $f['monthly'], $pct, $primary, false);

            $simPaid = $scenario === 'miss_last_two'
                ? $f['monthly'] * max(0, (int) $group->duration_months - 2)
                : $f['paid'];

            $current[] = [
                'user_id' => $member->id,
                'name' => $member->name,
                'final_payout_cents' => $baseline['payout'],
            ];

            foreach (array_keys(self::POLICIES) as $key) {
                $e = $this->evaluate($simPaid, $f['late'], $f['expected'], $f['monthly'], $pct, $key, true, $refund);
                $loss = max(0, $baseline['payout'] - $e['payout']);

                $comparison[$key]['members'][] = [
                    'name' => $member->name,
                    'penalty_cents' => $e['penalty'],
                    'payout_cents' => $e['payout'],
                    'loss_cents' => $loss,
                ];
                $comparison[$key]['total_penalty_cents'] += $e['penalty'];
                $comparison[$key]['total_loss_cents'] += $loss;
                $comparison[$key]['total_unpaid_cents'] += $e['unpaid'];

                if ($key === $primary) {
                    $simulated[] = [
                        'user_id' => $member->id,
                        'name' => $member->name,
                        'simulated_paid_cents' => $simPaid,
                        'simulated_shortfall_cents' => $e['unpaid'],
                        'simulated_penalty_cents' => $e['penalty'],
                        'simulated_final_payout_cents' => $e['payout'],
                        'payout_difference_cents' => $loss,
                    ];
                }
            }
        }

        foreach ($comparison as $key => $row) {
            $comparison[$key]['recovery_percent'] = $row['total_unpaid_cents'] > 0
                ? round($row['total_penalty_cents'] / $row['total_unpaid_cents'] * 100, 1)
                : 0;
        }

        $unitPlural = $group->periodUnit() . 's';

        return [
            'group_name' => $group->name,
            'frequency' => $group->frequency ?? 'monthly',
            'period_unit' => $group->periodUnit(),
            'scenario' => $scenario === 'miss_last_two' ? "Missing the last 2 {$unitPlural}" : 'Walking out halfway',
            'policy' => $primary,
            'penalty_percent' => $pct,
            'walkout_refund' => $this->walkoutRefund($group),
            'current_state' => $current,
            'simulated_state' => $simulated,
            'policy_comparison' => array_values($comparison),
        ];
    }

    // ---------- one member's full picture (used by the chatbot) ----------

    public function memberSummary(Group $group, int $userId): array
    {
        $settlement = $this->settlement($group);
        $row = collect($settlement['settlements'])->firstWhere('user_id', $userId);

        $pick = fn (array $sim) => collect($sim['simulated_state'])->firstWhere('user_id', $userId);

        return [
            'settlement' => $settlement,
            'me' => $row,
            'miss_last_two' => $pick($this->simulate($group, 'miss_last_two')),
            'walk_out' => $pick($this->simulate($group, 'walk_out')),
        ];
    }

    // ---------- full contribution schedule, overdue & balance tracker ----------

    public function contributionMatrix(Group $group, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $group->loadMissing(['members', 'contributions.ledgerEntry', 'agreement']);

        $time = $this->timeState($group, $now);
        $duration = (int) $group->duration_months;
        $periodCents = (int) $group->contribution_cents;
        $expectedPerMember = $periodCents * $duration;
        $graceDays = $this->graceDays($group);
        $lateFeePct = $this->lateFeePercent($group);
        $unit = $group->periodUnit();
        $periodLabel = $group->periodLabel();

        $byUserPeriod = [];
        foreach ($group->contributions as $c) {
            $byUserPeriod[(int) $c->user_id][(int) $c->period_number] = $c;
        }

        $memberSummaries = [];
        $paymentRecords = [];

        $poolExpectedCents = 0;
        $poolCollectedCents = 0;
        $poolLateFeesCollectedCents = 0;
        $poolRemainingBalanceCents = 0;
        $poolOverdueCents = 0;
        $poolDueNowCents = 0;
        $poolAccruedLateFeesCents = 0;
        $overdueMembersCount = 0;
        $totalOverduePeriods = 0;

        foreach ($group->members as $member) {
            $uid = (int) $member->id;
            $role = $member->pivot->role ?? 'member';
            $pStatus = $member->pivot->participation_status ?? 'active';

            $paidCount = 0;
            $paidOnTimeCount = 0;
            $paidLateCount = 0;
            $overdueCount = 0;
            $dueNowCount = 0;
            $upcomingCount = 0;

            $paidCents = 0;
            $paidLateFeesCents = 0;
            $overdueCents = 0;
            $dueNowCents = 0;
            $accruedLateFeesCents = 0;

            $periods = [];
            for ($p = 1; $p <= $duration; $p++) {
                $due = $this->dueDate($group, $p);
                $graceDeadline = $due->copy()->addDays($graceDays)->endOfDay();
                $c = $byUserPeriod[$uid][$p] ?? null;

                if ($c) {
                    $isLate = $c->status === 'late' || (int) $c->late_fee_cents > 0;
                    $state = $isLate ? 'paid_late' : 'paid_on_time';
                    $paidCount++;
                    if ($isLate) {
                        $paidLateCount++;
                    } else {
                        $paidOnTimeCount++;
                    }
                    $paidCents += (int) $c->amount_cents;
                    $paidLateFeesCents += (int) $c->late_fee_cents;

                    $periods[] = [
                        'period_number' => $p,
                        'state' => $state,
                        'due_date' => $due->toDateString(),
                        'grace_deadline' => $graceDeadline->toDateString(),
                        'amount_cents' => (int) $c->amount_cents,
                        'late_fee_cents' => (int) $c->late_fee_cents,
                        'confirmed_at' => $c->confirmed_at
                            ? Carbon::parse($c->confirmed_at)->format('Y-m-d H:i')
                            : null,
                        'ledger_sequence' => $c->ledgerEntry?->sequence,
                        'record_hash' => $c->ledgerEntry?->record_hash,
                    ];

                    $paymentRecords[] = [
                        'contribution_id' => (int) $c->id,
                        'user_id' => $uid,
                        'member_name' => $member->name,
                        'period_number' => $p,
                        'due_date' => $due->toDateString(),
                        'amount_cents' => (int) $c->amount_cents,
                        'late_fee_cents' => (int) $c->late_fee_cents,
                        'status' => $isLate ? 'late' : 'confirmed',
                        'confirmed_at' => $c->confirmed_at
                            ? Carbon::parse($c->confirmed_at)->format('Y-m-d H:i')
                            : null,
                        'ledger_sequence' => $c->ledgerEntry?->sequence,
                        'record_hash' => $c->ledgerEntry?->record_hash,
                    ];
                } else {
                    if ($pStatus !== 'active') {
                        $state = 'inactive';
                    } elseif ($now->gt($graceDeadline)) {
                        $state = 'overdue';
                        $overdueCount++;
                        $overdueCents += $periodCents;
                        $estFee = (int) round($periodCents * $lateFeePct / 100);
                        $accruedLateFeesCents += $estFee;
                    } elseif ($now->gte($due->copy()->startOfDay())) {
                        $state = 'due_now';
                        $dueNowCount++;
                        $dueNowCents += $periodCents;
                    } else {
                        $state = 'upcoming';
                        $upcomingCount++;
                    }

                    $periods[] = [
                        'period_number' => $p,
                        'state' => $state,
                        'due_date' => $due->toDateString(),
                        'grace_deadline' => $graceDeadline->toDateString(),
                        'amount_cents' => $periodCents,
                        'late_fee_cents' => $state === 'overdue'
                            ? (int) round($periodCents * $lateFeePct / 100)
                            : 0,
                        'confirmed_at' => null,
                        'ledger_sequence' => null,
                        'record_hash' => null,
                    ];
                }
            }

            $remainingBalanceCents = max(0, $expectedPerMember - $paidCents);
            $immediateDueCents = $overdueCents + $dueNowCents + $accruedLateFeesCents;
            $progressPercent = $duration > 0 ? round(($paidCount / $duration) * 100, 1) : 0.0;

            if ($overdueCount > 0) {
                $overdueMembersCount++;
                $totalOverduePeriods += $overdueCount;
            }

            $poolExpectedCents += $expectedPerMember;
            $poolCollectedCents += $paidCents;
            $poolLateFeesCollectedCents += $paidLateFeesCents;
            $poolRemainingBalanceCents += $remainingBalanceCents;
            $poolOverdueCents += $overdueCents;
            $poolDueNowCents += $dueNowCents;
            $poolAccruedLateFeesCents += $accruedLateFeesCents;

            $memberSummaries[] = [
                'user_id' => $uid,
                'name' => $member->name,
                'role' => $role,
                'participation_status' => $pStatus,
                'paid_count' => $paidCount,
                'paid_on_time_count' => $paidOnTimeCount,
                'paid_late_count' => $paidLateCount,
                'overdue_count' => $overdueCount,
                'due_now_count' => $dueNowCount,
                'upcoming_count' => $upcomingCount,
                'unpaid_count' => max(0, $duration - $paidCount),
                'duration_periods' => $duration,
                'progress_percent' => $progressPercent,
                'expected_cents' => $expectedPerMember,
                'paid_cents' => $paidCents,
                'paid_late_fees_cents' => $paidLateFeesCents,
                'remaining_balance_cents' => $remainingBalanceCents,
                'overdue_cents' => $overdueCents,
                'due_now_cents' => $dueNowCents,
                'accrued_late_fees_cents' => $accruedLateFeesCents,
                'immediate_outstanding_cents' => $immediateDueCents,
                'periods' => $periods,
            ];
        }

        usort($paymentRecords, function ($a, $b) {
            return strcmp($b['confirmed_at'] ?? '', $a['confirmed_at'] ?? '');
        });

        $poolProgressPercent = $poolExpectedCents > 0
            ? round(($poolCollectedCents / $poolExpectedCents) * 100, 1)
            : 0.0;

        return [
            'group_id' => $group->id,
            'group_name' => $group->name,
            'frequency' => $group->frequency ?? 'monthly',
            'period_unit' => $unit,
            'period_label' => $periodLabel,
            'period_amount_cents' => $periodCents,
            'duration_periods' => $duration,
            'current_period' => $time['current_period'],
            'term_start' => $time['start'],
            'term_end' => $time['end'],
            'grace_days' => $graceDays,
            'late_fee_percent' => $lateFeePct,
            'pool_summary' => [
                'expected_total_cents' => $poolExpectedCents,
                'collected_total_cents' => $poolCollectedCents,
                'late_fees_collected_cents' => $poolLateFeesCollectedCents,
                'remaining_balance_cents' => $poolRemainingBalanceCents,
                'overdue_arrears_cents' => $poolOverdueCents,
                'due_now_cents' => $poolDueNowCents,
                'accrued_late_fees_cents' => $poolAccruedLateFeesCents,
                'immediate_outstanding_cents' => $poolOverdueCents + $poolDueNowCents + $poolAccruedLateFeesCents,
                'overdue_members_count' => $overdueMembersCount,
                'overdue_periods_count' => $totalOverduePeriods,
                'pool_progress_percent' => $poolProgressPercent,
            ],
            'members' => $memberSummaries,
            'payment_records' => $paymentRecords,
        ];
    }

    // ---------- late payments, overdue detection & final-two-periods penalty ----------

    public function penaltyOverview(Group $group, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $matrix = $this->contributionMatrix($group, $now);
        $time = $this->timeState($group, $now);
        $duration = (int) $group->duration_months;
        $periodCents = (int) $group->contribution_cents;
        $expectedPerMember = $periodCents * $duration;
        $graceDays = $this->graceDays($group);
        $lateFeePct = $this->lateFeePercent($group);
        $penaltyPct = $this->penaltyPercent($group);
        $policy = $this->primaryPolicy($group);
        $policyLabel = self::POLICIES[$policy]['label'];
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $periodLabel = $group->periodLabel();
        $agreementVersion = (int) ($group->agreement?->version ?? 1);

        // Final two periods are (duration - 1) and duration (or just [1] if duration == 1)
        $finalTwoPeriods = $duration >= 2 ? [$duration - 1, $duration] : [$duration];
        $sampleFinalTwoUnpaid = $periodCents * count($finalTwoPeriods);
        $sampleFinalTwoPenaltyCents = $this->penaltyFor(
            $policy,
            $sampleFinalTwoUnpaid,
            $expectedPerMember,
            $periodCents,
            $penaltyPct
        );

        $overdueContributions = [];
        $finalTwoPenalties = [];

        foreach ($matrix['members'] as $m) {
            $uid = (int) $m['user_id'];
            $pStatus = $m['participation_status'];

            // 1. Collect automatically detected overdue contributions
            foreach ($m['periods'] as $p) {
                if ($p['state'] !== 'overdue') {
                    continue;
                }
                $dueDate = Carbon::parse($p['due_date']);
                $graceDeadline = Carbon::parse($p['grace_deadline'])->endOfDay();
                $daysOverdue = max(1, (int) $graceDeadline->diffInDays($now));
                $estLateFee = (int) $p['late_fee_cents'];
                $isFinalTwo = in_array((int) $p['period_number'], $finalTwoPeriods, true);

                $overdueContributions[] = [
                    'user_id' => $uid,
                    'member_name' => $m['name'],
                    'period_number' => (int) $p['period_number'],
                    'period_text' => "{$periodLabel} {$p['period_number']}",
                    'due_date' => $p['due_date'],
                    'grace_deadline' => $p['grace_deadline'],
                    'days_overdue' => $daysOverdue,
                    'amount_cents' => (int) $p['amount_cents'],
                    'late_fee_cents' => $estLateFee,
                    'is_final_two' => $isFinalTwo,
                    'rule_applied' => "{$lateFeePct}% late fee after {$graceDays} grace day(s)",
                    'explanation' => "{$periodLabel} {$p['period_number']} was due on {$p['due_date']} (grace period ended {$p['grace_deadline']}). It is {$daysOverdue} day(s) overdue, so a {$lateFeePct}% late fee of Rs. " . number_format($estLateFee / 100, 2) . " applies under Group Rules v{$agreementVersion}.",
                ];
            }

            // 2. Evaluate missing the final two periods
            if ($pStatus === 'active') {
                $missedFinalTwo = [];
                foreach ($m['periods'] as $p) {
                    if (! in_array((int) $p['period_number'], $finalTwoPeriods, true)) {
                        continue;
                    }
                    $isPaid = in_array($p['state'], ['paid_on_time', 'paid_late'], true);
                    if (! $isPaid && ($p['state'] === 'overdue' || $time['ended'])) {
                        $missedFinalTwo[] = (int) $p['period_number'];
                    }
                }

                if (count($missedFinalTwo) > 0) {
                    $missedUnpaidCents = count($missedFinalTwo) * $periodCents;
                    $appliedPenaltyCents = $this->penaltyFor(
                        $policy,
                        $missedUnpaidCents,
                        $expectedPerMember,
                        $periodCents,
                        $penaltyPct
                    );
                    $missedListText = implode(' & ', array_map(fn ($num) => "{$periodLabel} {$num}", $missedFinalTwo));

                    $finalTwoPenalties[] = [
                        'user_id' => $uid,
                        'member_name' => $m['name'],
                        'missed_periods' => $missedFinalTwo,
                        'missed_count' => count($missedFinalTwo),
                        'missed_label' => $missedListText,
                        'unpaid_cents' => $missedUnpaidCents,
                        'penalty_cents' => $appliedPenaltyCents,
                        'rule_applied' => "{$penaltyPct}% ({$policyLabel}) — missing final {$unitPlural}",
                        'explanation' => "{$m['name']} missed {$missedListText} of the final 2 {$unitPlural} (Rs. " . number_format($missedUnpaidCents / 100, 2) . " unpaid). Under Group Rules v{$agreementVersion} ({$policyLabel} at {$penaltyPct}%), a penalty of Rs. " . number_format($appliedPenaltyCents / 100, 2) . " is deducted from their end-of-agreement payout.",
                    ];
                }
            }
        }

        usort($overdueContributions, fn ($a, $b) => $b['days_overdue'] <=> $a['days_overdue']);

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'frequency' => $group->frequency ?? 'monthly',
            'period_unit' => $unit,
            'period_label' => $periodLabel,
            'duration_periods' => $duration,
            'current_period' => $time['current_period'],
            'agreement_version' => $agreementVersion,
            'rules_summary' => [
                'grace_days' => $graceDays,
                'late_fee_percent' => $lateFeePct,
                'late_fee_per_period_cents' => (int) round($periodCents * $lateFeePct / 100),
                'late_fee_explanation' => "You have {$graceDays} grace day(s) after each due date. Payments made after the grace period carry a {$lateFeePct}% late fee (Rs. " . number_format((int) round($periodCents * $lateFeePct / 100) / 100, 2) . " per {$unit}).",
                'final_two_policy' => $policy,
                'final_two_policy_label' => $policyLabel,
                'final_two_penalty_percent' => $penaltyPct,
                'final_two_periods' => $finalTwoPeriods,
                'final_two_example_penalty_cents' => $sampleFinalTwoPenaltyCents,
                'final_two_explanation' => "Missing the final 2 {$unitPlural} ({$periodLabel} " . implode(' & ', $finalTwoPeriods) . ") incurs a {$penaltyPct}% penalty ({$policyLabel}) — Rs. " . number_format($sampleFinalTwoPenaltyCents / 100, 2) . " — deducted from your final payout at the end of the agreement.",
            ],
            'overdue_contributions' => $overdueContributions,
            'final_two_penalties' => $finalTwoPenalties,
            'members_matrix' => $matrix['members'],
        ];
    }

    // ---------- early exit & walk-out settlement calculator ----------

    public function earlyExitPreview(Group $group, int $userId, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $time = $this->timeState($group, $now);
        $duration = (int) $group->duration_months;
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $agreementVersion = (int) ($group->agreement?->version ?? 1);

        $walkoutRefund = $this->walkoutRefund($group);
        $walkoutPct = $this->walkoutPenaltyPercent($group);
        $walkoutPolicy = $this->walkoutPolicy($group);
        $policyLabel = self::POLICIES[$walkoutPolicy]['label'];
        $noticeDays = (int) data_get($group->agreement, 'walkout_rules.notice_days', 7);
        $releaseDays = (int) data_get($group->agreement, 'payout_rules.payout_release_days', 3);
        $releaseDate = Carbon::parse($time['end'])->addDays($releaseDays)->toDateString();

        $f = $this->facts($group, $userId);
        $e = $this->evaluate(
            $f['paid'],
            $f['late'],
            $f['expected'],
            $f['monthly'],
            $walkoutPct,
            $walkoutPolicy,
            true,
            $walkoutRefund
        );

        $remainingPeriods = max(0, $duration - $f['paid_months']);
        $remainingObligationCents = max(0, $f['expected'] - $f['paid']);
        $finalSettlementCents = $e['payout'];
        // Money retained inside the group pool (permanently if no refund, or penalty+late fees if refunded at term end)
        $retainedInGroupCents = max(0, $f['paid'] - $finalSettlementCents);

        $ruleApplied = $walkoutRefund
            ? "{$walkoutPct}% early-exit penalty ({$policyLabel}) — remaining balance released at agreement end"
            : "No refund on early exit — all contributed money stays in the group pool";

        if ($walkoutRefund) {
            $explanation = "You have paid Rs. " . number_format($f['paid'] / 100, 2)
                . " ({$f['paid_months']} of {$duration} {$unitPlural}), leaving Rs. "
                . number_format($remainingObligationCents / 100, 2)
                . " unpaid ({$remainingPeriods} {$unitPlural}). Under Group Rules v{$agreementVersion}, an early-exit penalty of Rs. "
                . number_format($e['penalty'] / 100, 2)
                . ($f['late'] > 0 ? " and Rs. " . number_format($f['late'] / 100, 2) . " in late fees are deducted." : " is deducted.")
                . " All money already paid remains inside the group until the agreement ends, and your final settlement of Rs. "
                . number_format($finalSettlementCents / 100, 2)
                . " will be released on {$releaseDate}.";
        } else {
            $explanation = "You have paid Rs. " . number_format($f['paid'] / 100, 2)
                . " ({$f['paid_months']} of {$duration} {$unitPlural}), leaving Rs. "
                . number_format($remainingObligationCents / 100, 2)
                . " unpaid ({$remainingPeriods} {$unitPlural}). Under Group Rules v{$agreementVersion}, early exit forfeits prior payments, so all Rs. "
                . number_format($f['paid'] / 100, 2)
                . " stays inside the group pool and your final settlement is Rs. 0.00.";
        }

        $breakdown = [
            [
                'label' => "Full agreed commitment ({$duration} {$unitPlural})",
                'amount_cents' => $f['expected'],
                'type' => 'info',
            ],
            [
                'label' => "Contributions already paid ({$f['paid_months']} {$unitPlural})",
                'amount_cents' => $f['paid'],
                'type' => 'credit',
            ],
            [
                'label' => "Remaining unpaid obligations ({$remainingPeriods} {$unitPlural})",
                'amount_cents' => $remainingObligationCents,
                'type' => $remainingObligationCents > 0 ? 'warning' : 'info',
            ],
            [
                'label' => 'Late payment fees deducted',
                'amount_cents' => -$f['late'],
                'type' => $f['late'] > 0 ? 'debit' : 'info',
            ],
            [
                'label' => $walkoutRefund
                    ? "Early-exit penalty ({$walkoutPct}%)"
                    : 'Retained by group under early-exit rule',
                'amount_cents' => -($walkoutRefund ? $e['penalty'] : $retainedInGroupCents),
                'type' => ($walkoutRefund ? $e['penalty'] : $retainedInGroupCents) > 0 ? 'debit' : 'info',
            ],
            [
                'label' => 'Money kept inside group pool',
                'amount_cents' => $retainedInGroupCents,
                'type' => 'info',
            ],
            [
                'label' => $walkoutRefund
                    ? "Final settlement (released on {$releaseDate})"
                    : 'Final settlement payout',
                'amount_cents' => $finalSettlementCents,
                'type' => 'total',
            ],
        ];

        return [
            'user_id' => $userId,
            'agreement_version' => $agreementVersion,
            'notice_days_required' => $noticeDays,
            'walkout_refund_allowed' => $walkoutRefund,
            'walkout_penalty_percent' => $walkoutPct,
            'walkout_policy' => $walkoutPolicy,
            'walkout_policy_label' => $policyLabel,
            'paid_periods' => $f['paid_months'],
            'remaining_periods' => $remainingPeriods,
            'duration_periods' => $duration,
            'period_unit' => $unit,
            'expected_cents' => $f['expected'],
            'paid_cents' => $f['paid'],
            'remaining_obligation_cents' => $remainingObligationCents,
            'late_fees_cents' => $f['late'],
            'penalty_cents' => $e['penalty'],
            'retained_in_group_cents' => $retainedInGroupCents,
            'final_settlement_cents' => $finalSettlementCents,
            'payout_release_date' => $releaseDate,
            'rule_applied' => $ruleApplied,
            'explanation' => $explanation,
            'breakdown' => $breakdown,
        ];
    }
}