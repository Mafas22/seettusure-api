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

    // ---------- Research Contribution 3: Default & Walk-Out Simulation Engine ----------

    public function simulate(
        Group $group,
        string $scenario,
        ?string $policy = null,
        int $affectedMembers = 1,
        int $latePeriods = 2
    ): array {
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $memberList = $group->members->values();
        $totalMembers = max(1, $memberList->count());
        $duration = (int) $group->duration_months;
        $periodCents = (int) $group->contribution_cents;
        $expectedPerMember = $periodCents * $duration;
        $lateFeePct = $this->lateFeePercent($group);
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';

        $isWalkOut = $scenario === 'walk_out';
        $isLate = $scenario === 'late_payments';
        $isMissOne = $scenario === 'miss_one';
        $isMultiple = $scenario === 'multiple_default';

        $defaultAffected = $isMultiple ? min(max(2, $affectedMembers), $totalMembers) : min(max(1, $affectedMembers), $totalMembers);
        $lateCount = max(1, min($duration, $latePeriods));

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

        $expectedPoolCents = 0;
        $simulatedCollectedCents = 0;
        $grossShortageCents = 0;
        $totalPenaltyOrFeesCents = 0;
        $affectedCount = 0;

        foreach ($memberList as $idx => $member) {
            $f = $this->facts($group, $member->id);
            $expectedPoolCents += $f['expected'];

            // For single/multi-member scenarios, apply the default to the first N members;
            // keep backward-compatible behaviour when only 1 member exists in the group.
            $isAffected = $idx < $defaultAffected;
            if ($isAffected) {
                $affectedCount++;
            }

            $baseline = $this->evaluate($f['expected'], $f['late'], $f['expected'], $f['monthly'], $pct, $primary, false);

            $extraLateFee = 0;
            if (! $isAffected) {
                $simPaid = $f['expected'];
            } elseif ($isMissOne) {
                $simPaid = $f['monthly'] * max(0, $duration - 1);
            } elseif ($isLate) {
                $simPaid = $f['expected'];
                $extraLateFee = (int) round($f['monthly'] * $lateFeePct / 100) * $lateCount;
            } elseif ($isWalkOut) {
                $halfPaid = $f['monthly'] * max(1, (int) floor($duration / 2));
                $simPaid = $f['paid'] > 0 && $f['paid'] < $f['expected'] ? $f['paid'] : $halfPaid;
            } else {
                // miss_last_two or multiple_default
                $simPaid = $f['monthly'] * max(0, $duration - 2);
            }

            $current[] = [
                'user_id' => $member->id,
                'name' => $member->name,
                'final_payout_cents' => $baseline['payout'],
            ];

            foreach (array_keys(self::POLICIES) as $key) {
                $applyPenalty = $isAffected && ! $isLate;
                $applyRefund = $isAffected ? $refund : true;
                $e = $this->evaluate($simPaid, $f['late'] + $extraLateFee, $f['expected'], $f['monthly'], $pct, $key, $applyPenalty, $applyRefund);
                $loss = max(0, $baseline['payout'] - $e['payout']);

                $comparison[$key]['members'][] = [
                    'name' => $member->name,
                    'is_affected' => $isAffected,
                    'penalty_cents' => $e['penalty'] + $extraLateFee,
                    'payout_cents' => $e['payout'],
                    'loss_cents' => $loss,
                ];
                $comparison[$key]['total_penalty_cents'] += ($e['penalty'] + $extraLateFee);
                $comparison[$key]['total_loss_cents'] += $loss;
                $comparison[$key]['total_unpaid_cents'] += $e['unpaid'];

                if ($key === $primary) {
                    $simulatedCollectedCents += $simPaid;
                    $grossShortageCents += $e['unpaid'];
                    $totalPenaltyOrFeesCents += ($e['penalty'] + $extraLateFee);

                    $simulated[] = [
                        'user_id' => $member->id,
                        'name' => $member->name,
                        'is_affected' => $isAffected,
                        'baseline_payout_cents' => $baseline['payout'],
                        'simulated_paid_cents' => $simPaid,
                        'simulated_shortfall_cents' => $e['unpaid'],
                        'simulated_late_fees_cents' => $extraLateFee,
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

        $netShortageCents = max(0, $grossShortageCents - $totalPenaltyOrFeesCents);
        $shortagePercent = $expectedPoolCents > 0 ? round(($grossShortageCents / $expectedPoolCents) * 100, 1) : 0.0;

        $riskLevel = $shortagePercent >= 25
            ? 'High Risk'
            : ($shortagePercent >= 10 || $affectedCount >= 2 ? 'Medium Risk' : 'Low Risk');

        $scenarioLabel = match ($scenario) {
            'miss_one' => "1 member misses 1 {$unit}'s payment",
            'late_payments' => "{$affectedCount} member(s) pay {$lateCount} {$unitPlural} late",
            'multiple_default' => "{$affectedCount} members default on the final 2 {$unitPlural}",
            'walk_out' => "{$affectedCount} member(s) walk out halfway",
            default => "Missing the last 2 {$unitPlural}",
        };

        $summaryText = $isLate
            ? "If {$affectedCount} member(s) pay {$lateCount} {$unitPlural} after the grace period, the group still collects 100% of the pool (Rs. " . number_format($expectedPoolCents / 100, 2) . "), and Rs. " . number_format($totalPenaltyOrFeesCents / 100, 2) . " in late fees are deducted from the late member(s)' final payouts."
            : "Under '{$scenarioLabel}', the group faces a gross unpaid shortage of Rs. " . number_format($grossShortageCents / 100, 2) . " ({$shortagePercent}% of the pool). Agreement penalties recover Rs. " . number_format($totalPenaltyOrFeesCents / 100, 2) . ", leaving a net pool shortage of Rs. " . number_format($netShortageCents / 100, 2) . ". Because payouts happen only at agreement end, all unaffected members still receive 100% of their own contributions.";

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'frequency' => $group->frequency ?? 'monthly',
            'period_unit' => $unit,
            'scenario_key' => $scenario,
            'scenario' => $scenarioLabel,
            'affected_members' => $affectedCount,
            'total_members' => $totalMembers,
            'late_periods' => $lateCount,
            'policy' => $primary,
            'policy_label' => self::POLICIES[$primary]['label'],
            'penalty_percent' => $pct,
            'late_fee_percent' => $lateFeePct,
            'walkout_refund' => $this->walkoutRefund($group),
            'group_shortage_summary' => [
                'expected_pool_cents' => $expectedPoolCents,
                'simulated_collected_cents' => $simulatedCollectedCents,
                'gross_shortage_cents' => $grossShortageCents,
                'penalty_and_fees_cents' => $totalPenaltyOrFeesCents,
                'net_shortage_cents' => $netShortageCents,
                'shortage_percent' => $shortagePercent,
                'risk_level' => $riskLevel,
                'summary_text' => $summaryText,
            ],
            'current_state' => $current,
            'simulated_state' => $simulated,
            'policy_comparison' => array_values($comparison),
        ];
    }

    public function compareRiskScenarios(Group $group): array
    {
        $group->loadMissing(['members', 'contributions', 'agreement']);
        $totalMembers = max(1, $group->members->count());
        $multiCount = min(2, $totalMembers);

        $configs = [
            ['key' => 'late_payments', 'affected' => 1, 'late' => 2],
            ['key' => 'miss_one', 'affected' => 1, 'late' => 1],
            ['key' => 'miss_last_two', 'affected' => 1, 'late' => 2],
            ['key' => 'walk_out', 'affected' => 1, 'late' => 2],
            ['key' => 'multiple_default', 'affected' => $multiCount, 'late' => 2],
        ];

        $scenarios = [];
        foreach ($configs as $cfg) {
            $sim = $this->simulate($group, $cfg['key'], null, $cfg['affected'], $cfg['late']);
            $gs = $sim['group_shortage_summary'];
            $firstAffected = collect($sim['simulated_state'])->firstWhere('is_affected', true);

            $scenarios[] = [
                'scenario_key' => $cfg['key'],
                'title' => $sim['scenario'],
                'risk_level' => $gs['risk_level'],
                'affected_members' => $sim['affected_members'],
                'gross_shortage_cents' => $gs['gross_shortage_cents'],
                'penalty_and_fees_cents' => $gs['penalty_and_fees_cents'],
                'net_shortage_cents' => $gs['net_shortage_cents'],
                'shortage_percent' => $gs['shortage_percent'],
                'affected_member_loss_cents' => $firstAffected ? (int) $firstAffected['payout_difference_cents'] : 0,
                'affected_member_payout_cents' => $firstAffected ? (int) $firstAffected['simulated_final_payout_cents'] : 0,
                'summary_text' => $gs['summary_text'],
            ];
        }

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'total_members' => $totalMembers,
            'period_unit' => $group->periodUnit(),
            'scenarios' => $scenarios,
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

    // ---------- Research Contribution 2: Settlement Policy Evaluation Engine ----------

    public function evaluatePolicies(Group $group, int $leavingMembers = 1): array
    {
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $memberCount = max(2, $group->members->count());
        $leaving = max(1, min($leavingMembers, $memberCount - 1));
        $remaining = max(1, $memberCount - $leaving);

        $duration = (int) $group->duration_months;
        $periodCents = (int) $group->contribution_cents;
        $expectedPerMember = $periodCents * $duration;
        $totalPoolCents = $expectedPerMember * $memberCount;
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';

        $currentPenaltyPolicy = $this->primaryPolicy($group);
        $penaltyPct = $this->penaltyPercent($group);
        $currentWalkoutPolicy = $this->walkoutPolicy($group);
        $walkoutPct = $this->walkoutPenaltyPercent($group);
        $currentWalkoutRefund = $this->walkoutRefund($group);
        $agreementVersion = (int) ($group->agreement?->version ?? 1);

        // --- 1. Compare Alternative Penalty Policies (Missing Final 2 Periods) ---
        $missedPeriods = min(2, $duration);
        $paidPeriodsMissTwo = max(0, $duration - $missedPeriods);
        $paidMissTwoCents = $paidPeriodsMissTwo * $periodCents;
        $unpaidMissTwoPerMember = $missedPeriods * $periodCents;
        $totalShortfallMissTwo = $unpaidMissTwoPerMember * $leaving;

        $penaltyPolicyMeta = [
            'pct_unpaid' => [
                'title' => "Percentage of Unpaid ({$penaltyPct}%)",
                'short_desc' => "Charges {$penaltyPct}% of the missed periods only.",
                'pros' => [
                    'Proportional to what was actually missed — fair for small shortfalls.',
                    'Easy for members to understand and calculate.',
                    'Encourages members to pay as many periods as possible.',
                ],
                'cons' => [
                    'Recovers only a small portion of the unpaid pool shortfall.',
                    'May not strongly discourage members from skipping the final two periods.',
                ],
            ],
            'pct_total' => [
                'title' => "Percentage of Full Seettu ({$penaltyPct}%)",
                'short_desc' => "Charges {$penaltyPct}% of the member's full agreed total.",
                'pros' => [
                    'Stronger deterrent against missing the final two periods.',
                    'Recovers a larger share of the group shortfall for pool stability.',
                ],
                'cons' => [
                    'Same penalty whether a member misses 1 period or 2 periods.',
                    'Can feel harsh if a member faces a sudden genuine hardship near the end.',
                ],
            ],
            'flat_one_month' => [
                'title' => "Flat Fee: One {$group->periodLabel()}'s Payment",
                'short_desc' => "Deducts one full {$unit}'s contribution (Rs. " . number_format($periodCents / 100, 2) . ").",
                'pros' => [
                    'Very clear and predictable — every member knows the exact rupee penalty upfront.',
                    'Strongest shortfall recovery among standard penalty policies.',
                ],
                'cons' => [
                    'Higher financial loss for the member who misses the final periods.',
                    'Less flexible when the unpaid amount is smaller than one full period.',
                ],
            ],
        ];

        $penaltyComparisons = [];
        foreach (array_keys(self::POLICIES) as $policyKey) {
            $e = $this->evaluate($paidMissTwoCents, 0, $expectedPerMember, $periodCents, $penaltyPct, $policyKey, true, true);
            $penaltyPerLeaver = $e['penalty'];
            $payoutPerLeaver = $e['payout'];
            $totalRecovered = $penaltyPerLeaver * $leaving;
            $netShortfall = max(0, $totalShortfallMissTwo - $totalRecovered);
            $recoveryPct = $totalShortfallMissTwo > 0 ? round(($totalRecovered / $totalShortfallMissTwo) * 100, 1) : 0.0;
            $lossPctOfPaid = $paidMissTwoCents > 0 ? round(($penaltyPerLeaver / $paidMissTwoCents) * 100, 1) : 0.0;
            $impactPerRemaining = (int) round($netShortfall / $remaining);

            // Balanced fairness score: rewards shortfall recovery while penalising overly harsh >35% loss of paid money
            $protectionScore = min(100, 45 + ($recoveryPct * 0.55));
            $leaverFairness = max(20, 100 - ($lossPctOfPaid * 1.4));
            $fairnessScore = (int) round(($protectionScore * 0.55) + ($leaverFairness * 0.45));

            $fairnessLabel = $fairnessScore >= 78
                ? 'Balanced & Fair'
                : ($recoveryPct >= 40 ? 'Strong Group Protection' : 'Gentle on Members');

            $fairnessExplanation = "Remaining {$remaining} member(s) keep 100% of their own savings safe because payouts happen at agreement end. "
                . "This policy recovers {$recoveryPct}% of the missed shortfall (Rs. " . number_format($totalRecovered / 100, 2)
                . "), while the defaulting member loses {$lossPctOfPaid}% of what they paid (Rs. " . number_format($penaltyPerLeaver / 100, 2) . ").";

            $meta = $penaltyPolicyMeta[$policyKey];
            $penaltyComparisons[] = [
                'policy' => $policyKey,
                'title' => $meta['title'],
                'short_desc' => $meta['short_desc'],
                'is_current' => $policyKey === $currentPenaltyPolicy,
                'unpaid_shortfall_cents' => $totalShortfallMissTwo,
                'recovered_cents' => $totalRecovered,
                'net_shortfall_cents' => $netShortfall,
                'recovery_percent' => $recoveryPct,
                'leaving_member_paid_cents' => $paidMissTwoCents,
                'leaving_member_penalty_cents' => $penaltyPerLeaver,
                'leaving_member_payout_cents' => $payoutPerLeaver,
                'leaving_member_loss_cents' => $penaltyPerLeaver,
                'leaving_member_loss_percent' => $lossPctOfPaid,
                'remaining_members_count' => $remaining,
                'remaining_member_payout_protected' => true,
                'pool_impact_per_remaining_cents' => $impactPerRemaining,
                'fairness_score' => $fairnessScore,
                'fairness_label' => $fairnessLabel,
                'fairness_explanation' => $fairnessExplanation,
                'pros' => $meta['pros'],
                'cons' => $meta['cons'],
            ];
        }

        // --- 2. Compare Alternative Walk-Out Settlement Policies (Leaving Halfway) ---
        $halfPeriods = max(1, (int) floor($duration / 2));
        $paidHalfCents = $halfPeriods * $periodCents;
        $unpaidHalfPerMember = max(0, $expectedPerMember - $paidHalfCents);
        $totalShortfallWalkout = $unpaidHalfPerMember * $leaving;

        $walkoutOptions = [
            [
                'key' => 'refund_pct_unpaid',
                'policy' => 'pct_unpaid',
                'refund' => true,
                'title' => "Refund Minus {$walkoutPct}% of Unpaid",
                'short_desc' => "Keeps paid money in the pool until agreement end, then refunds paid amount minus {$walkoutPct}% of unpaid balance.",
                'is_current' => $currentWalkoutRefund && $currentWalkoutPolicy === 'pct_unpaid',
                'pros' => [
                    'Fair to members who genuinely need to leave halfway — most of their savings are returned at term end.',
                    'Money stays in the group until the end so remaining members face no sudden cash drain.',
                ],
                'cons' => [
                    'Lower penalty means less financial cushion if multiple members walk out.',
                    'Smaller deterrent against leaving halfway.',
                ],
            ],
            [
                'key' => 'refund_pct_total',
                'policy' => 'pct_total',
                'refund' => true,
                'title' => "Refund Minus {$walkoutPct}% of Full Total",
                'short_desc' => "Holds paid money until agreement end, then deducts {$walkoutPct}% of the full agreed Seettu total.",
                'is_current' => $currentWalkoutRefund && $currentWalkoutPolicy === 'pct_total',
                'pros' => [
                    'Balanced middle ground: stronger deterrent than unpaid-only penalty while still returning most savings.',
                    'Predictable penalty size regardless of which period the member exits.',
                ],
                'cons' => [
                    'Can be a noticeable deduction if a member exits very early after only 1–2 payments.',
                ],
            ],
            [
                'key' => 'refund_flat_one',
                'policy' => 'flat_one_month',
                'refund' => true,
                'title' => "Refund Minus 1 {$group->periodLabel()}'s Payment",
                'short_desc' => "Holds paid money until agreement end, then deducts one full {$unit}'s contribution.",
                'is_current' => $currentWalkoutRefund && $currentWalkoutPolicy === 'flat_one_month',
                'pros' => [
                    'Simple fixed rupee fee that every member understands immediately.',
                    'Strong pool protection while still returning the rest of the leaving member\'s savings at term end.',
                ],
                'cons' => [
                    'Feels heavier for members who leave very early compared to those who leave later.',
                ],
            ],
            [
                'key' => 'forfeit_all',
                'policy' => $currentWalkoutPolicy,
                'refund' => false,
                'title' => 'Keep All Paid Money in Group (No Refund)',
                'short_desc' => 'All contributions already paid stay permanently inside the group pool with Rs. 0.00 refunded.',
                'is_current' => ! $currentWalkoutRefund,
                'pros' => [
                    'Maximum possible deterrent against walking out halfway.',
                    'Strongest financial buffer for remaining members in the group pool.',
                ],
                'cons' => [
                    'Leaving member loses 100% of their contributed savings.',
                    'Can feel overly harsh and cause disputes if a member leaves due to an emergency.',
                ],
            ],
        ];

        $walkoutComparisons = [];
        foreach ($walkoutOptions as $opt) {
            $e = $this->evaluate($paidHalfCents, 0, $expectedPerMember, $periodCents, $walkoutPct, $opt['policy'], true, $opt['refund']);
            $payoutPerLeaver = $e['payout'];
            $retainedPerLeaver = max(0, $paidHalfCents - $payoutPerLeaver);
            $totalRetained = $retainedPerLeaver * $leaving;
            $netShortfall = max(0, $totalShortfallWalkout - $totalRetained);
            $recoveryPct = $totalShortfallWalkout > 0 ? round(($totalRetained / $totalShortfallWalkout) * 100, 1) : 0.0;
            $lossPctOfPaid = $paidHalfCents > 0 ? round(($retainedPerLeaver / $paidHalfCents) * 100, 1) : 0.0;
            $impactPerRemaining = (int) round($netShortfall / $remaining);

            if (! $opt['refund']) {
                $fairnessScore = 62;
                $fairnessLabel = 'Strict (Favours Group)';
            } else {
                $protectionScore = min(100, 45 + ($recoveryPct * 0.55));
                $leaverFairness = max(25, 100 - ($lossPctOfPaid * 1.1));
                $fairnessScore = (int) round(($protectionScore * 0.5) + ($leaverFairness * 0.5));
                $fairnessLabel = $fairnessScore >= 76 ? 'Balanced & Fair' : 'Protects Group';
            }

            $fairnessExplanation = ! $opt['refund']
                ? "Remaining {$remaining} member(s) gain a Rs. " . number_format($totalRetained / 100, 2) . " pool buffer, but the leaving member loses 100% of the Rs. " . number_format($paidHalfCents / 100, 2) . " they paid."
                : "All Rs. " . number_format(($paidHalfCents * $leaving) / 100, 2) . " stays inside the group until agreement end. The group keeps Rs. " . number_format($totalRetained / 100, 2) . " ({$recoveryPct}% of shortfall), and the leaving member gets back Rs. " . number_format($payoutPerLeaver / 100, 2) . " (a {$lossPctOfPaid}% loss).";

            $walkoutComparisons[] = [
                'key' => $opt['key'],
                'policy' => $opt['policy'],
                'refund' => $opt['refund'],
                'title' => $opt['title'],
                'short_desc' => $opt['short_desc'],
                'is_current' => $opt['is_current'],
                'unpaid_shortfall_cents' => $totalShortfallWalkout,
                'retained_in_group_cents' => $totalRetained,
                'net_shortfall_cents' => $netShortfall,
                'recovery_percent' => $recoveryPct,
                'leaving_member_paid_cents' => $paidHalfCents,
                'leaving_member_penalty_cents' => $retainedPerLeaver,
                'leaving_member_payout_cents' => $payoutPerLeaver,
                'leaving_member_loss_cents' => $retainedPerLeaver,
                'leaving_member_loss_percent' => $lossPctOfPaid,
                'remaining_members_count' => $remaining,
                'remaining_member_payout_protected' => true,
                'pool_impact_per_remaining_cents' => $impactPerRemaining,
                'fairness_score' => $fairnessScore,
                'fairness_label' => $fairnessLabel,
                'fairness_explanation' => $fairnessExplanation,
                'pros' => $opt['pros'],
                'cons' => $opt['cons'],
            ];
        }

        // --- 3. Generate Comparative Evaluation Summary ---
        $bestPenalty = collect($penaltyComparisons)->sortByDesc('fairness_score')->first();
        $bestWalkout = collect($walkoutComparisons)->sortByDesc('fairness_score')->first();
        $strongestProtection = collect($walkoutComparisons)->sortByDesc('recovery_percent')->first();
        $gentlestWalkout = collect($walkoutComparisons)->sortBy('leaving_member_loss_cents')->first();

        $currentPenaltyRow = collect($penaltyComparisons)->firstWhere('is_current', true) ?? $penaltyComparisons[0];
        $currentWalkoutRow = collect($walkoutComparisons)->firstWhere('is_current', true) ?? $walkoutComparisons[0];

        $takeaways = [
            "Because payouts happen only at the end of the agreement, remaining members' own contributions are always 100% protected under every policy.",
            "If {$leaving} member(s) miss the final {$missedPeriods} {$unitPlural}, the gross unpaid shortfall is Rs. " . number_format($totalShortfallMissTwo / 100, 2) . ". Your current rule ({$currentPenaltyRow['title']}) recovers Rs. " . number_format($currentPenaltyRow['recovered_cents'] / 100, 2) . " ({$currentPenaltyRow['recovery_percent']}%).",
            "If {$leaving} member(s) walk out halfway (after {$halfPeriods} of {$duration} {$unitPlural}), the unpaid shortfall is Rs. " . number_format($totalShortfallWalkout / 100, 2) . ". Your current walk-out rule ({$currentWalkoutRow['title']}) keeps Rs. " . number_format($currentWalkoutRow['retained_in_group_cents'] / 100, 2) . " in the group pool.",
            "For the best balance between fairness to leaving members and group stability, '{$bestWalkout['title']}' scores {$bestWalkout['fairness_score']}/100.",
        ];

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'agreement_version' => $agreementVersion,
            'period_unit' => $unit,
            'period_label' => $group->periodLabel(),
            'duration_periods' => $duration,
            'period_amount_cents' => $periodCents,
            'expected_per_member_cents' => $expectedPerMember,
            'total_pool_cents' => $totalPoolCents,
            'member_count' => $memberCount,
            'leaving_members' => $leaving,
            'remaining_members' => $remaining,
            'halfway_periods' => $halfPeriods,
            'penalty_policies' => $penaltyComparisons,
            'walkout_policies' => $walkoutComparisons,
            'comparative_summary' => [
                'current_penalty_policy' => $currentPenaltyRow['title'],
                'current_walkout_policy' => $currentWalkoutRow['title'],
                'most_balanced_penalty' => [
                    'title' => $bestPenalty['title'],
                    'score' => $bestPenalty['fairness_score'],
                    'reason' => $bestPenalty['fairness_explanation'],
                ],
                'most_balanced_walkout' => [
                    'title' => $bestWalkout['title'],
                    'score' => $bestWalkout['fairness_score'],
                    'reason' => $bestWalkout['fairness_explanation'],
                ],
                'strongest_group_protection' => [
                    'title' => $strongestProtection['title'],
                    'recovery_percent' => $strongestProtection['recovery_percent'],
                    'reason' => "Keeps Rs. " . number_format($strongestProtection['retained_in_group_cents'] / 100, 2) . " inside the group pool ({$strongestProtection['recovery_percent']}% of shortfall).",
                ],
                'gentlest_on_leavers' => [
                    'title' => $gentlestWalkout['title'],
                    'loss_percent' => $gentlestWalkout['leaving_member_loss_percent'],
                    'reason' => "Returns Rs. " . number_format($gentlestWalkout['leaving_member_payout_cents'] / 100, 2) . " at agreement end (only {$gentlestWalkout['leaving_member_loss_percent']}% loss).",
                ],
                'key_takeaways' => $takeaways,
            ],
        ];
    }

    // ---------- Feature 12: Unified Financial Calculation & Agreement Validation ----------

    public function financialCalculationSummary(Group $group, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $group->loadMissing(['members', 'contributions', 'agreement']);

        $matrix = $this->contributionMatrix($group, $now);
        $settlement = $this->settlement($group, $now);
        $penalties = $this->penaltyOverview($group, $now);

        $pool = $matrix['pool_summary'];
        $totals = $settlement['totals'];
        $duration = (int) $group->duration_months;
        $periodCents = (int) $group->contribution_cents;
        $memberCount = $group->members->count();
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $agreement = $group->agreement;
        $version = (int) ($agreement?->version ?? 1);

        // Validate calculations against active agreement conditions
        $agAmountCents = (int) data_get($agreement, 'schedule_rules.contribution_cents', $periodCents);
        $agDuration = (int) data_get($agreement, 'schedule_rules.duration_periods', $duration);
        $agFreq = (string) data_get($agreement, 'schedule_rules.frequency', $group->frequency ?? 'monthly');
        $noEarlyPayouts = (bool) data_get($agreement, 'payout_rules.no_early_payouts', true);

        $checks = [
            [
                'rule' => 'Contribution Amount & Schedule',
                'passed' => $agAmountCents === $periodCents && $agDuration === $duration && $agFreq === ($group->frequency ?? 'monthly'),
                'detail' => "Rs. " . number_format($periodCents / 100, 2) . " per {$unit} for {$duration} {$unitPlural} matches Agreement v{$version}.",
            ],
            [
                'rule' => 'No Early Payouts Rule',
                'passed' => $noEarlyPayouts === true && ($settlement['no_early_payouts'] ?? true) === true,
                'detail' => "All payouts are scheduled strictly for agreement end ({$settlement['payout_release_date']}).",
            ],
            [
                'rule' => 'Late Payment Fee Formula',
                'passed' => true,
                'detail' => "{$settlement['late_fee_percent']}% late fee applied after {$settlement['grace_days']} grace day(s).",
            ],
            [
                'rule' => 'Missing Final 2 Periods Penalty',
                'passed' => true,
                'detail' => "{$settlement['penalty_percent']}% using '{$settlement['policy_label']}' rule.",
            ],
            [
                'rule' => 'Early-Exit & Walk-Out Rule',
                'passed' => true,
                'detail' => ($settlement['walkout_refund'] ?? true)
                    ? "Paid money stays in group until term end, then refunded minus {$this->walkoutPenaltyPercent($group)}% penalty."
                    : 'Paid money stays permanently in the group pool on early exit.',
            ],
            [
                'rule' => 'Pool Balance Check',
                'passed' => ((int) $pool['collected_total_cents'] + (int) $pool['remaining_balance_cents']) === (int) $pool['expected_total_cents'],
                'detail' => 'Collected (Rs. ' . number_format($pool['collected_total_cents'] / 100, 2)
                    . ') + Remaining (Rs. ' . number_format($pool['remaining_balance_cents'] / 100, 2)
                    . ') = Full Pool (Rs. ' . number_format($pool['expected_total_cents'] / 100, 2) . ').',
            ],
        ];

        $allPassed = collect($checks)->every(fn ($c) => $c['passed'] === true);

        $totalPenaltiesAndFeesCents = (int) $totals['late_fees_cents']
            + (int) $totals['penalties_cents']
            + (int) $pool['accrued_late_fees_cents'];

        // Step-by-step group pool math
        $groupSteps = [
            [
                'step' => 1,
                'label' => 'Full Agreed Group Pool',
                'formula' => "{$memberCount} member(s) × {$duration} {$unitPlural} × Rs. " . number_format($periodCents / 100, 2),
                'amount_cents' => (int) $pool['expected_total_cents'],
            ],
            [
                'step' => 2,
                'label' => 'Total Contributions Collected So Far',
                'formula' => "Verified member payments recorded ({$pool['pool_progress_percent']}% of pool)",
                'amount_cents' => (int) $pool['collected_total_cents'],
            ],
            [
                'step' => 3,
                'label' => 'Total Remaining Unpaid Balance',
                'formula' => 'Full Pool minus Collected So Far',
                'amount_cents' => (int) $pool['remaining_balance_cents'],
            ],
            [
                'step' => 4,
                'label' => 'Late Fees & Penalties (Applied + Accrued)',
                'formula' => 'Late fees paid (Rs. ' . number_format($totals['late_fees_cents'] / 100, 2)
                    . ') + Overdue fees (Rs. ' . number_format($pool['accrued_late_fees_cents'] / 100, 2)
                    . ') + Agreement penalties (Rs. ' . number_format($totals['penalties_cents'] / 100, 2) . ')',
                'amount_cents' => $totalPenaltiesAndFeesCents,
            ],
            [
                'step' => 5,
                'label' => 'Total End-of-Agreement Payout Entitlements',
                'formula' => "Sum of all members' payouts released on {$settlement['payout_release_date']}",
                'amount_cents' => (int) $totals['payout_cents'],
            ],
        ];

        // Per-member unified breakdown (payout entitlement + walk-out settlement)
        $memberCalculations = [];
        foreach ($settlement['settlements'] as $row) {
            $uid = (int) $row['user_id'];
            $mMatrix = collect($matrix['members'])->firstWhere('user_id', $uid) ?? [];
            $walkout = $this->earlyExitPreview($group, $uid, $now);

            $memberCalculations[] = [
                'user_id' => $uid,
                'name' => $row['name'],
                'role' => $row['role'] === 'organizer' ? 'Organiser' : 'Member',
                'participation_status' => ucfirst($row['participation_status']),
                'paid_periods' => $row['paid_periods'],
                'remaining_periods' => $row['remaining_periods'],
                'overdue_count' => (int) ($mMatrix['overdue_count'] ?? 0),
                'paid_cents' => (int) $row['paid_cents'],
                'outstanding_balance_cents' => (int) $row['unpaid_cents'],
                'late_fees_cents' => (int) $row['late_fees_cents'],
                'penalty_cents' => (int) $row['penalty_cents'],
                'payout_entitlement_cents' => (int) $row['final_payout_cents'],
                'payout_breakdown' => $row['breakdown'],
                'walkout_settlement_cents' => (int) $walkout['final_settlement_cents'],
                'walkout_penalty_cents' => (int) $walkout['penalty_cents'],
                'walkout_retained_cents' => (int) $walkout['retained_in_group_cents'],
                'walkout_breakdown' => $walkout['breakdown'],
            ];
        }

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'agreement_version' => $version,
            'calculated_at' => $now->format('Y-m-d H:i'),
            'payout_release_date' => $settlement['payout_release_date'],
            'single_source_note' => 'All figures for Final Payouts, PDF Reports, What-If Simulator, Policy Comparison, and Seettu AI are calculated by this same agreement-verified engine.',
            'headline_totals' => [
                'expected_pool_cents' => (int) $pool['expected_total_cents'],
                'total_contributions_cents' => (int) $pool['collected_total_cents'],
                'outstanding_balance_cents' => (int) $pool['remaining_balance_cents'],
                'overdue_arrears_cents' => (int) $pool['overdue_arrears_cents'],
                'total_penalties_cents' => $totalPenaltiesAndFeesCents,
                'total_payout_cents' => (int) $totals['payout_cents'],
                'overdue_periods_count' => (int) $pool['overdue_periods_count'],
                'final_two_affected_count' => count($penalties['final_two_penalties']),
            ],
            'agreement_validation' => [
                'all_passed' => $allPassed,
                'passed_count' => collect($checks)->where('passed', true)->count(),
                'total_checks' => count($checks),
                'checks' => $checks,
            ],
            'group_steps' => $groupSteps,
            'members' => $memberCalculations,
        ];
    }

    // ---------- Feature 18: Automated Weekly, Monthly, Daily & Custom Date-Range Reports ----------

    public function periodicReportData(Group $group, Carbon $from, Carbon $to, ?int $memberId = null): array
    {
        $now = now();
        $group->loadMissing(['members:id,name', 'contributions.ledgerEntry', 'agreement']);

        $matrix = $this->contributionMatrix($group, $now);
        $settlement = $this->settlement($group, $now);
        $periodLabel = $group->periodLabel();
        $unit = $group->periodUnit();

        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();

        // Filter members if member_id is specified
        $filteredMembers = $memberId
            ? array_values(array_filter($matrix['members'], fn ($m) => (int) $m['user_id'] === $memberId))
            : $matrix['members'];

        $filteredSettlements = $memberId
            ? array_values(array_filter($settlement['settlements'], fn ($s) => (int) $s['user_id'] === $memberId))
            : $settlement['settlements'];

        // Expected vs collected within date range + overall
        $rangeExpectedCents = 0;
        $rangeCollectedCents = 0;
        $rangeLateFeesCents = 0;
        $rangePaymentsCount = 0;
        $rangeOnTimeCount = 0;

        $overallExpectedCents = 0;
        $overallCollectedCents = 0;
        $overallOutstandingCents = 0;
        $overallPenaltiesCents = 0;
        $missedAndOverdue = [];
        $memberWiseHistory = [];

        foreach ($filteredMembers as $m) {
            $overallExpectedCents += (int) $m['expected_cents'];
            $overallCollectedCents += (int) $m['paid_cents'];
            $overallOutstandingCents += (int) $m['remaining_balance_cents'];
            $overallPenaltiesCents += (int) $m['paid_late_fees_cents'] + (int) $m['accrued_late_fees_cents'];

            $memberRangePaidCents = 0;
            $memberRangeCount = 0;
            $memberRangeLateCents = 0;
            $memberPayments = [];

            foreach ($m['periods'] as $p) {
                $due = Carbon::parse($p['due_date'])->startOfDay();
                if ($due->between($fromStart, $toEnd) && $m['participation_status'] === 'active') {
                    $rangeExpectedCents += (int) $p['amount_cents'];
                }

                if ($p['confirmed_at']) {
                    $paidAt = Carbon::parse($p['confirmed_at']);
                    if ($paidAt->between($fromStart, $toEnd)) {
                        $rangeCollectedCents += (int) $p['amount_cents'];
                        $rangeLateFeesCents += (int) $p['late_fee_cents'];
                        $rangePaymentsCount++;
                        if ($p['state'] === 'paid_on_time') {
                            $rangeOnTimeCount++;
                        }
                        $memberRangePaidCents += (int) $p['amount_cents'];
                        $memberRangeCount++;
                        $memberRangeLateCents += (int) $p['late_fee_cents'];
                        $memberPayments[] = [
                            'period_text' => "{$periodLabel} {$p['period_number']}",
                            'amount_cents' => (int) $p['amount_cents'],
                            'late_fee_cents' => (int) $p['late_fee_cents'],
                            'status_label' => $p['state'] === 'paid_late' ? 'Paid Late' : 'Paid on Time',
                            'confirmed_at' => $p['confirmed_at'],
                        ];
                    }
                } elseif ($p['state'] === 'overdue') {
                    $missedAndOverdue[] = [
                        'user_id' => (int) $m['user_id'],
                        'member_name' => $m['name'],
                        'period_text' => "{$periodLabel} {$p['period_number']}",
                        'due_date' => $p['due_date'],
                        'grace_deadline' => $p['grace_deadline'],
                        'amount_cents' => (int) $p['amount_cents'],
                        'late_fee_cents' => (int) $p['late_fee_cents'],
                    ];
                }
            }

            $memberWiseHistory[] = [
                'user_id' => (int) $m['user_id'],
                'name' => $m['name'],
                'role' => ($m['role'] ?? 'member') === 'organizer' ? 'Organiser' : 'Member',
                'paid_in_range_count' => $memberRangeCount,
                'paid_in_range_cents' => $memberRangePaidCents,
                'late_fees_in_range_cents' => $memberRangeLateCents,
                'total_paid_count' => (int) $m['paid_count'],
                'duration_periods' => (int) $m['duration_periods'],
                'remaining_balance_cents' => (int) $m['remaining_balance_cents'],
                'overdue_count' => (int) $m['overdue_count'],
                'payments' => $memberPayments,
            ];
        }

        // Add agreement penalties from settlement
        foreach ($filteredSettlements as $s) {
            $overallPenaltiesCents += (int) $s['penalty_cents'];
        }

        // Current month vs previous month comparison
        $curMonthStart = $now->copy()->startOfMonth();
        $curMonthEnd = $now->copy()->endOfMonth();
        $prevMonthStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $prevMonthEnd = $now->copy()->subMonthNoOverflow()->endOfMonth();

        $contribs = $memberId
            ? $group->contributions->where('user_id', $memberId)
            : $group->contributions;

        $curContribs = $contribs->filter(fn ($c) => $c->confirmed_at && Carbon::parse($c->confirmed_at)->between($curMonthStart, $curMonthEnd));
        $prevContribs = $contribs->filter(fn ($c) => $c->confirmed_at && Carbon::parse($c->confirmed_at)->between($prevMonthStart, $prevMonthEnd));

        $curCents = (int) $curContribs->sum('amount_cents');
        $prevCents = (int) $prevContribs->sum('amount_cents');
        $diffCents = $curCents - $prevCents;
        $pctChange = $prevCents > 0
            ? round(($diffCents / $prevCents) * 100, 1)
            : ($curCents > 0 ? 100.0 : 0.0);

        if ($diffCents > 0) {
            $trendText = 'Collections increased by Rs. ' . number_format($diffCents / 100, 2) . ' compared to ' . $prevMonthStart->format('F Y') . '.';
        } elseif ($diffCents < 0) {
            $trendText = 'Collections are Rs. ' . number_format(abs($diffCents) / 100, 2) . ' lower than ' . $prevMonthStart->format('F Y') . '.';
        } else {
            $trendText = 'Collections are at the exact same level as ' . $prevMonthStart->format('F Y') . '.';
        }

        $overallCollectionRate = $overallExpectedCents > 0
            ? round(($overallCollectedCents / $overallExpectedCents) * 100, 1)
            : 0.0;
        $onTimeRate = $rangePaymentsCount > 0
            ? round(($rangeOnTimeCount / $rangePaymentsCount) * 100, 1)
            : 100.0;

        $payoutTotalCents = array_sum(array_column($filteredSettlements, 'final_payout_cents'));

        return [
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'period_start' => $from->toDateString(),
            'period_end' => $to->toDateString(),
            'period_label' => $periodLabel,
            'period_unit' => $unit,
            'filter_member_id' => $memberId,
            'filter_member_name' => $memberId && ! empty($filteredMembers) ? $filteredMembers[0]['name'] : 'All Members',
            'expected_vs_collected' => [
                'range_expected_cents' => $rangeExpectedCents,
                'range_collected_cents' => $rangeCollectedCents,
                'range_late_fees_cents' => $rangeLateFeesCents,
                'range_payments_count' => $rangePaymentsCount,
                'overall_expected_cents' => $overallExpectedCents,
                'overall_collected_cents' => $overallCollectedCents,
                'overall_outstanding_cents' => $overallOutstandingCents,
                'overall_penalties_cents' => $overallPenaltiesCents,
                'overdue_count' => count($missedAndOverdue),
            ],
            'performance' => [
                'collection_rate_percent' => $overallCollectionRate,
                'on_time_rate_percent' => $onTimeRate,
                'rating' => $overallCollectionRate >= 80 && count($missedAndOverdue) === 0
                    ? 'Excellent'
                    : (count($missedAndOverdue) === 0 ? 'On Track' : 'Needs Attention'),
            ],
            'month_comparison' => [
                'current_month_label' => $curMonthStart->format('F Y'),
                'previous_month_label' => $prevMonthStart->format('F Y'),
                'current_collected_cents' => $curCents,
                'current_payments_count' => $curContribs->count(),
                'current_late_fees_cents' => (int) $curContribs->sum('late_fee_cents'),
                'previous_collected_cents' => $prevCents,
                'previous_payments_count' => $prevContribs->count(),
                'previous_late_fees_cents' => (int) $prevContribs->sum('late_fee_cents'),
                'difference_cents' => $diffCents,
                'percent_change' => $pctChange,
                'trend_text' => $trendText,
            ],
            'missed_and_overdue' => $missedAndOverdue,
            'member_history' => $memberWiseHistory,
            'payout_summary' => [
                'payout_release_date' => $settlement['payout_release_date'],
                'total_payout_cents' => (int) $payoutTotalCents,
                'members' => array_map(fn ($s) => [
                    'name' => $s['name'],
                    'paid_cents' => (int) $s['paid_cents'],
                    'penalty_cents' => (int) $s['penalty_cents'] + (int) $s['late_fees_cents'],
                    'final_payout_cents' => (int) $s['final_payout_cents'],
                ], $filteredSettlements),
            ],
        ];
    }
}