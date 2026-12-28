<?php

namespace App\Http\Controllers;

use App\Models\EarlyExitRequest;
use App\Models\PenaltyRecord;
use App\Services\PdfLocalizer;
use App\Services\SeettuCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function generatePdf(Request $request, $id, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'ledgerEntries', 'agreement'])
            ->findOrFail($id);

        $settlement = $calculator->settlement($group);

        $data = [
            'group' => $group,
            'totalCollected' => $group->contributions->sum('amount_cents') / 100,
            'date' => now()->format('Y-m-d H:i:s'),
            'settlement' => $settlement,
            'policyLabel' => SeettuCalculator::POLICIES[$settlement['penalty_policy']]['label'],
        ];

        $pdf = PdfLocalizer::loadView($request, 'pdf.report', $data);

        return $pdf->download('SeettuSure_Report_' . $group->name . '.pdf');
    }

    public function periodic(Request $request, $id, $type, SeettuCalculator $calculator)
    {
        $group = $request->user()->groups()
            ->with(['members', 'contributions', 'agreement'])
            ->findOrFail($id);

        $now = now();
        $from = match ($type) {
            'daily' => $now->copy()->startOfDay(),
            'weekly' => $now->copy()->startOfWeek(),
            default => $now->copy()->startOfMonth(),
        };
        $title = match ($type) {
            'daily' => 'Daily Report',
            'weekly' => 'Weekly Report',
            default => 'Monthly Report',
        };

        $names = $group->members->pluck('name', 'id');

        $payments = $group->contributions
            ->filter(fn ($c) => $c->confirmed_at && Carbon::parse($c->confirmed_at)->between($from, $now))
            ->sortBy('confirmed_at')
            ->values()
            ->map(fn ($c) => [
                'member' => $names[$c->user_id] ?? 'Unknown',
                'period' => $c->period_number,
                'amount' => $c->amount_cents,
                'late_fee' => $c->late_fee_cents,
                'status' => $c->status,
                'when' => Carbon::parse($c->confirmed_at)->format('Y-m-d H:i'),
            ]);

        $time = $calculator->timeState($group);

        $standing = $group->members->map(function ($m) use ($group, $time) {
            $paid = $group->contributions->where('user_id', $m->id)->count();
            return [
                'name' => $m->name,
                'paid_months' => $paid,
                'behind' => max(0, $time['current_period'] - $paid),
            ];
        });

        $data = [
            'group' => $group,
            'title' => $title,
            'from' => $from->format('Y-m-d'),
            'to' => $now->format('Y-m-d'),
            'generated' => $now->format('Y-m-d H:i:s'),
            'payments' => $payments,
            'totalCents' => $payments->sum('amount'),
            'lateCents' => $payments->sum('late_fee'),
            'standing' => $standing,
            'currentPeriod' => $time['current_period'],
            'status' => $time['ended'] ? 'Ended' : 'Active',
        ];

        $pdf = PdfLocalizer::loadView($request, 'pdf.periodic', $data);

        return $pdf->download('SeettuSure_' . ucfirst($type) . '_Report_' . $group->id . '.pdf');
    }

    /**
     * Unified plain-English PDF generator for Feature 17 report types:
     * member-contributions | outstanding-payments | late-payments | penalties | payouts | settlements | agreement-completion
     */
    public function customReport(Request $request, $id, string $reportType, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement', 'agreements.acceptances.user:id,name'])
            ->findOrFail($id);

        $rs = fn (int $cents) => 'Rs. ' . number_format($cents / 100, 2);
        $now = now();
        $generatedAt = $now->format('Y-m-d H:i');
        $periodLabel = $group->periodLabel();
        $unit = $group->periodUnit();

        switch ($reportType) {
            case 'member-contributions':
                $targetUserId = (int) $request->query('member_id', $user->id);
                if (! $group->isOrganizedBy($user->id) && $targetUserId !== (int) $user->id) {
                    return response()->json(['message' => 'You can only download your own contribution report.'], 403);
                }
                $matrix = $calculator->contributionMatrix($group, $now);
                $member = collect($matrix['members'])->firstWhere('user_id', $targetUserId);
                if (! $member) {
                    return response()->json(['message' => 'Member not found in this group.'], 404);
                }

                $rows = [];
                foreach ($member['periods'] as $p) {
                    $statusText = match ($p['state']) {
                        'paid_on_time' => 'Paid on Time',
                        'paid_late' => 'Paid Late',
                        'overdue' => 'Overdue',
                        'due_now' => 'Due Now',
                        'inactive' => 'Inactive',
                        default => 'Upcoming',
                    };
                    $rows[] = [
                        "{$periodLabel} {$p['period_number']}",
                        $p['due_date'],
                        $rs((int) $p['amount_cents']),
                        $rs((int) $p['late_fee_cents']),
                        $statusText,
                        $p['confirmed_at'] ?? '-',
                    ];
                }

                $viewData = [
                    'title' => 'Individual Member Contribution Report',
                    'subtitle' => "Member: {$member['name']}",
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Paid So Far', 'value' => $rs((int) $member['paid_cents'])],
                        ['label' => 'Balance Left', 'value' => $rs((int) $member['remaining_balance_cents'])],
                        ['label' => 'Late Fees Paid', 'value' => $rs((int) $member['paid_late_fees_cents'])],
                        ['label' => 'Progress', 'value' => "{$member['paid_count']} / {$member['duration_periods']} ({$member['progress_percent']}%)"],
                    ],
                    'introNote' => "Complete payment schedule and verified contribution history for {$member['name']} under Group Rules v" . ($group->agreement?->version ?? 1) . '.',
                    'sections' => [[
                        'heading' => 'Contribution Schedule & Payment History',
                        'columns' => [
                            ['label' => $periodLabel],
                            ['label' => 'Due Date'],
                            ['label' => 'Amount', 'align' => 'right'],
                            ['label' => 'Late Fee', 'align' => 'right'],
                            ['label' => 'Status'],
                            ['label' => 'Paid On'],
                        ],
                        'rows' => $rows,
                    ]],
                ];
                break;

            case 'outstanding-payments':
                $matrix = $calculator->contributionMatrix($group, $now);
                $pool = $matrix['pool_summary'];
                $memberRows = [];
                $overdueRows = [];

                foreach ($matrix['members'] as $m) {
                    $memberRows[] = [
                        $m['name'],
                        ucfirst($m['participation_status']),
                        "{$m['paid_count']} / {$m['duration_periods']}",
                        $rs((int) $m['paid_cents']),
                        $rs((int) $m['remaining_balance_cents']),
                        $rs((int) $m['overdue_cents']),
                    ];
                    foreach ($m['periods'] as $p) {
                        if (in_array($p['state'], ['overdue', 'due_now'], true)) {
                            $overdueRows[] = [
                                $m['name'],
                                "{$periodLabel} {$p['period_number']}",
                                $p['due_date'],
                                $p['grace_deadline'],
                                $rs((int) $p['amount_cents']),
                                $p['state'] === 'overdue' ? 'Overdue' : 'Due Now',
                            ];
                        }
                    }
                }

                $viewData = [
                    'title' => 'Outstanding Payments Report',
                    'subtitle' => "Rules v" . ($group->agreement?->version ?? 1),
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Total Balance Left', 'value' => $rs((int) $pool['remaining_balance_cents'])],
                        ['label' => 'Overdue Arrears', 'value' => $rs((int) $pool['overdue_arrears_cents'])],
                        ['label' => 'Due Now', 'value' => $rs((int) $pool['due_now_cents'])],
                        ['label' => 'Members Behind', 'value' => (string) $pool['overdue_members_count']],
                    ],
                    'introNote' => 'Summary of all unpaid balances and immediately due or overdue contributions across the group.',
                    'sections' => [
                        [
                            'heading' => 'Due & Overdue Payments Requiring Action',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => $periodLabel],
                                ['label' => 'Due Date'],
                                ['label' => 'Grace Ends'],
                                ['label' => 'Amount', 'align' => 'right'],
                                ['label' => 'Status'],
                            ],
                            'rows' => $overdueRows,
                            'empty' => 'Great news! No payments are currently due or overdue.',
                        ],
                        [
                            'heading' => 'Member Remaining Balances',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => 'Status'],
                                ['label' => 'Paid'],
                                ['label' => 'Paid Amount', 'align' => 'right'],
                                ['label' => 'Balance Left', 'align' => 'right'],
                                ['label' => 'Overdue', 'align' => 'right'],
                            ],
                            'rows' => $memberRows,
                        ],
                    ],
                ];
                break;

            case 'late-payments':
                $matrix = $calculator->contributionMatrix($group, $now);
                $overview = $calculator->penaltyOverview($group, $now);

                $paidLateRows = [];
                foreach ($matrix['payment_records'] as $pr) {
                    if ($pr['status'] === 'late' || (int) $pr['late_fee_cents'] > 0) {
                        $paidLateRows[] = [
                            $pr['member_name'],
                            "{$periodLabel} {$pr['period_number']}",
                            $pr['due_date'],
                            $pr['confirmed_at'] ?? '-',
                            $rs((int) $pr['amount_cents']),
                            $rs((int) $pr['late_fee_cents']),
                        ];
                    }
                }

                $unpaidLateRows = [];
                foreach ($overview['overdue_contributions'] as $o) {
                    $unpaidLateRows[] = [
                        $o['member_name'],
                        $o['period_text'],
                        $o['due_date'],
                        $o['days_overdue'] . ' day(s)',
                        $rs((int) $o['amount_cents']),
                        $rs((int) $o['late_fee_cents']),
                    ];
                }

                $viewData = [
                    'title' => 'Late-Payment Report',
                    'subtitle' => "Grace: {$overview['rules_summary']['grace_days']} day(s) • Fee: {$overview['rules_summary']['late_fee_percent']}%",
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Paid Late Count', 'value' => (string) count($paidLateRows)],
                        ['label' => 'Still Overdue', 'value' => (string) count($unpaidLateRows)],
                        ['label' => 'Late Fees Collected', 'value' => $rs((int) $matrix['pool_summary']['late_fees_collected_cents'])],
                        ['label' => 'Accrued Overdue Fees', 'value' => $rs((int) $matrix['pool_summary']['accrued_late_fees_cents'])],
                    ],
                    'introNote' => $overview['rules_summary']['late_fee_explanation'],
                    'sections' => [
                        [
                            'heading' => 'Currently Overdue Unpaid Payments',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => $periodLabel],
                                ['label' => 'Due Date'],
                                ['label' => 'Days Late'],
                                ['label' => 'Amount', 'align' => 'right'],
                                ['label' => 'Est. Late Fee', 'align' => 'right'],
                            ],
                            'rows' => $unpaidLateRows,
                            'empty' => 'No overdue unpaid payments right now.',
                        ],
                        [
                            'heading' => 'Past Payments Made After Grace Period',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => $periodLabel],
                                ['label' => 'Due Date'],
                                ['label' => 'Paid On'],
                                ['label' => 'Amount', 'align' => 'right'],
                                ['label' => 'Late Fee', 'align' => 'right'],
                            ],
                            'rows' => $paidLateRows,
                            'empty' => 'No late payments have been recorded.',
                        ],
                    ],
                ];
                break;

            case 'penalties':
                $overview = $calculator->penaltyOverview($group, $now);
                $records = PenaltyRecord::where('group_id', $group->id)
                    ->with('user:id,name')
                    ->orderByDesc('applied_at')
                    ->get();

                $rows = [];
                foreach ($records as $r) {
                    $typeLabel = match ($r->penalty_type) {
                        'late_fee' => 'Late Payment Fee',
                        'overdue_fee' => 'Overdue Fee',
                        'final_two_missed' => 'Missing Final 2 Periods',
                        'early_exit' => 'Early Exit Penalty',
                        default => 'Penalty',
                    };
                    $statusLabel = match ($r->status) {
                        'settled' => 'Paid / Cleared',
                        'waived' => 'Waived',
                        default => 'Unpaid',
                    };
                    $rows[] = [
                        $r->user?->name ?? 'Member',
                        $typeLabel,
                        $r->period_number ? "{$periodLabel} {$r->period_number}" : '-',
                        $rs((int) $r->amount_cents),
                        $statusLabel,
                        $r->rule_applied,
                    ];
                }

                $viewData = [
                    'title' => 'Penalty Report',
                    'subtitle' => "Rules v{$overview['agreement_version']}",
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Total Records', 'value' => (string) $records->count()],
                        ['label' => 'Unpaid Penalties', 'value' => $rs((int) $records->where('status', 'outstanding')->sum('amount_cents'))],
                        ['label' => 'Paid / Cleared', 'value' => $rs((int) $records->where('status', 'settled')->sum('amount_cents'))],
                        ['label' => 'Waived', 'value' => $rs((int) $records->where('status', 'waived')->sum('amount_cents'))],
                    ],
                    'introNote' => $overview['rules_summary']['final_two_explanation'],
                    'sections' => [[
                        'heading' => 'Penalty History & Status',
                        'columns' => [
                            ['label' => 'Member'],
                            ['label' => 'Type'],
                            ['label' => $periodLabel],
                            ['label' => 'Amount', 'align' => 'right'],
                            ['label' => 'Status'],
                            ['label' => 'Rule Applied'],
                        ],
                        'rows' => $rows,
                        'empty' => 'No penalties have been recorded in this group.',
                    ]],
                ];
                break;

            case 'payouts':
                $settlement = $calculator->settlement($group, $now);
                $rows = [];
                foreach ($settlement['settlements'] as $s) {
                    $rows[] = [
                        $s['name'],
                        ucfirst($s['participation_status']),
                        "{$s['paid_periods']} / {$settlement['duration_months']}",
                        $rs((int) $s['paid_cents']),
                        $rs((int) $s['late_fees_cents'] + (int) $s['penalty_cents']),
                        $rs((int) $s['final_payout_cents']),
                    ];
                }

                $viewData = [
                    'title' => 'End-of-Agreement Payout Report',
                    'subtitle' => "Release Date: {$settlement['payout_release_date']}",
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Total Collected', 'value' => $rs((int) $settlement['totals']['paid_cents'])],
                        ['label' => 'Late Fees Deducted', 'value' => $rs((int) $settlement['totals']['late_fees_cents'])],
                        ['label' => 'Penalties Deducted', 'value' => $rs((int) $settlement['totals']['penalties_cents'])],
                        ['label' => 'Total Final Payouts', 'value' => $rs((int) $settlement['totals']['payout_cents'])],
                    ],
                    'introNote' => "No member receives an early payout. All final payouts are released at the end of the agreement on {$settlement['payout_release_date']}.",
                    'sections' => [[
                        'heading' => 'Member Payout Entitlements',
                        'columns' => [
                            ['label' => 'Member'],
                            ['label' => 'Status'],
                            ['label' => 'Paid'],
                            ['label' => 'Paid Amount', 'align' => 'right'],
                            ['label' => 'Deductions', 'align' => 'right'],
                            ['label' => 'Final Payout', 'align' => 'right'],
                        ],
                        'rows' => $rows,
                    ]],
                ];
                break;

            case 'settlements':
                $settlement = $calculator->settlement($group, $now);
                $exits = EarlyExitRequest::where('group_id', $group->id)
                    ->with('user:id,name')
                    ->orderByDesc('created_at')
                    ->get();

                $settleRows = [];
                foreach ($settlement['settlements'] as $s) {
                    $settleRows[] = [
                        $s['name'],
                        ucfirst($s['participation_status']),
                        $rs((int) $s['paid_cents']),
                        $rs((int) $s['unpaid_cents']),
                        $rs((int) $s['penalty_cents']),
                        $rs((int) $s['final_payout_cents']),
                    ];
                }

                $exitRows = [];
                foreach ($exits as $e) {
                    $exitRows[] = [
                        $e->user?->name ?? 'Member',
                        ucfirst($e->status),
                        $rs((int) $e->paid_cents),
                        $rs((int) $e->penalty_cents),
                        $rs((int) $e->retained_in_group_cents),
                        $rs((int) $e->final_settlement_cents),
                    ];
                }

                $viewData = [
                    'title' => 'Group Settlement Report',
                    'subtitle' => "Rules v{$settlement['agreement_version']} • Policy: {$settlement['policy_label']}",
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Expected Pool', 'value' => $rs((int) $settlement['totals']['expected_cents'])],
                        ['label' => 'Collected', 'value' => $rs((int) $settlement['totals']['paid_cents'])],
                        ['label' => 'Early Exits', 'value' => (string) $exits->count()],
                        ['label' => 'Total Settlement', 'value' => $rs((int) $settlement['totals']['payout_cents'])],
                    ],
                    'introNote' => 'Complete settlement summary covering both regular end-of-agreement payouts and early-exit settlements.',
                    'sections' => [
                        [
                            'heading' => 'End-of-Agreement Member Settlements',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => 'Status'],
                                ['label' => 'Paid', 'align' => 'right'],
                                ['label' => 'Unpaid', 'align' => 'right'],
                                ['label' => 'Penalty', 'align' => 'right'],
                                ['label' => 'Final Payout', 'align' => 'right'],
                            ],
                            'rows' => $settleRows,
                        ],
                        [
                            'heading' => 'Early-Exit Settlement Records',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => 'Status'],
                                ['label' => 'Paid', 'align' => 'right'],
                                ['label' => 'Penalty', 'align' => 'right'],
                                ['label' => 'Kept in Pool', 'align' => 'right'],
                                ['label' => 'Final Settlement', 'align' => 'right'],
                            ],
                            'rows' => $exitRows,
                            'empty' => 'No early-exit settlements recorded.',
                        ],
                    ],
                ];
                break;

            case 'agreement-completion':
                $matrix = $calculator->contributionMatrix($group, $now);
                $settlement = $calculator->settlement($group, $now);
                $pool = $matrix['pool_summary'];

                $verRows = [];
                foreach ($group->agreements as $ag) {
                    $statusLabel = match ($ag->status) {
                        'active' => 'Active',
                        'pending_approval' => 'Waiting Approval',
                        'rejected' => 'Rejected',
                        default => 'Replaced',
                    };
                    $verRows[] = [
                        'v' . $ag->version,
                        $ag->title ?? "Agreement v{$ag->version}",
                        $statusLabel,
                        $ag->acceptances->where('decision', 'accepted')->count() . ' accepted',
                        $ag->effective_at?->format('Y-m-d') ?? $ag->created_at?->format('Y-m-d') ?? '-',
                    ];
                }

                $compRows = [];
                foreach ($matrix['members'] as $m) {
                    $compRows[] = [
                        $m['name'],
                        ucfirst($m['participation_status']),
                        "{$m['paid_count']} / {$m['duration_periods']} {$unit}s",
                        "{$m['progress_percent']}%",
                        $m['remaining_balance_cents'] === 0 ? 'Completed' : 'In Progress',
                    ];
                }

                $viewData = [
                    'title' => 'Agreement Completion Report',
                    'subtitle' => "Term: {$settlement['term_start']} to {$settlement['term_end']}",
                    'group' => $group,
                    'generatedAt' => $generatedAt,
                    'highlights' => [
                        ['label' => 'Active Rules', 'value' => 'v' . ($settlement['agreement_version'] ?? 1)],
                        ['label' => 'Pool Progress', 'value' => $pool['pool_progress_percent'] . '%'],
                        ['label' => 'Current Period', 'value' => "{$settlement['current_period']} / {$settlement['duration_months']}"],
                        ['label' => 'Payout Release', 'value' => $settlement['payout_release_date']],
                    ],
                    'introNote' => "Tracks agreement versions, member approvals, contribution completion progress, and payout release readiness for '{$group->name}'.",
                    'sections' => [
                        [
                            'heading' => 'Member Completion Status',
                            'columns' => [
                                ['label' => 'Member'],
                                ['label' => 'Standing'],
                                ['label' => 'Payments Completed'],
                                ['label' => 'Progress', 'align' => 'right'],
                                ['label' => 'Completion'],
                            ],
                            'rows' => $compRows,
                        ],
                        [
                            'heading' => 'Agreement Version & Approval History',
                            'columns' => [
                                ['label' => 'Version'],
                                ['label' => 'Title'],
                                ['label' => 'Status'],
                                ['label' => 'Approvals'],
                                ['label' => 'Date'],
                            ],
                            'rows' => $verRows,
                        ],
                    ],
                ];
                break;

            default:
                return response()->json(['message' => 'Unknown report type.'], 404);
        }

        $pdf = PdfLocalizer::loadView($request, 'pdf.standard_report', $viewData);
        $safeSlug = str_replace('-', '_', $reportType);

        return $pdf->download("SeettuSure_{$safeSlug}_{$group->id}.pdf");
    }
}