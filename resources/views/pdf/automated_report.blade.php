<!DOCTYPE html>
<html>
<head>
    <title>{{ $reportTypeLabel }}</title>
    <style>
        body { font-family: sans-serif; font-size: 11.5px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; font-size: 20px; }
        h3 { color: #00695c; margin-top: 15px; margin-bottom: 6px; font-size: 13.5px; }
        .sub { text-align: center; color: #555; margin-bottom: 14px; font-size: 11px; }
        .box { border: 1px solid #ccc; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; }
        .highlight { background: #e6f4f1; border: 1px solid #80cbc4; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; color: #004d40; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        th, td { border: 1px solid #ddd; padding: 7px; text-align: left; }
        th { background-color: #f4f4f4; }
        .num { text-align: right; }
        .summary-grid td { border: 1px solid #d0e2df; padding: 8px; background: #f5fbfa; }
        .k { font-size: 10px; color: #555; display: block; }
        .v { font-size: 13px; font-weight: bold; color: #004d40; }
    </style>
</head>
<body>
    @php
        $evc = $report['expected_vs_collected'];
        $perf = $report['performance'];
        $mc = $report['month_comparison'];
        $rs = fn ($c) => 'Rs. ' . number_format(((int) $c) / 100, 2);
    @endphp

    <h1>{{ $reportTypeLabel }}</h1>
    <div class="sub">
        <strong>Group:</strong> {{ $group->name }} &nbsp;&bull;&nbsp;
        <strong>Period:</strong> {{ $report['period_start'] }} to {{ $report['period_end'] }} &nbsp;&bull;&nbsp;
        <strong>Member Filter:</strong> {{ $report['filter_member_name'] }} &nbsp;&bull;&nbsp;
        <strong>Generated:</strong> {{ $generatedAt }}
    </div>

    <table class="summary-grid">
        <tr>
            <td><span class="k">Expected Pool</span><span class="v">{{ $rs($evc['overall_expected_cents']) }}</span></td>
            <td><span class="k">Collected So Far</span><span class="v">{{ $rs($evc['overall_collected_cents']) }}</span></td>
            <td><span class="k">Balance Left</span><span class="v">{{ $rs($evc['overall_outstanding_cents']) }}</span></td>
            <td><span class="k">Penalties &amp; Fees</span><span class="v">{{ $rs($evc['overall_penalties_cents']) }}</span></td>
        </tr>
    </table>

    <div class="highlight">
        <strong>Group Financial Performance:</strong> {{ $perf['rating'] }} &mdash;
        Collection Rate: <strong>{{ $perf['collection_rate_percent'] }}%</strong> &nbsp;|&nbsp;
        On-Time Rate (Selected Period): <strong>{{ $perf['on_time_rate_percent'] }}%</strong> &nbsp;|&nbsp;
        Collected in Period: <strong>{{ $rs($evc['range_collected_cents']) }}</strong> ({{ $evc['range_payments_count'] }} payment(s))
    </div>

    <h3>Current Month vs. Previous Month Comparison</h3>
    <table>
        <thead>
            <tr>
                <th>Month</th>
                <th class="num">Payments</th>
                <th class="num">Collected</th>
                <th class="num">Late Fees</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $mc['current_month_label'] }} (Current)</td>
                <td class="num">{{ $mc['current_payments_count'] }}</td>
                <td class="num"><strong>{{ $rs($mc['current_collected_cents']) }}</strong></td>
                <td class="num">{{ $rs($mc['current_late_fees_cents']) }}</td>
            </tr>
            <tr>
                <td>{{ $mc['previous_month_label'] }} (Previous)</td>
                <td class="num">{{ $mc['previous_payments_count'] }}</td>
                <td class="num">{{ $rs($mc['previous_collected_cents']) }}</td>
                <td class="num">{{ $rs($mc['previous_late_fees_cents']) }}</td>
            </tr>
        </tbody>
    </table>
    <p style="margin-top: -6px; margin-bottom: 12px; color: #444;">{{ $mc['trend_text'] }}</p>

    <h3>Member-Wise Payment Summary</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th class="num">Paid in Period</th>
                <th class="num">Total Progress</th>
                <th class="num">Balance Left</th>
                <th class="num">Overdue</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['member_history'] as $m)
                <tr>
                    <td>{{ $m['name'] }} ({{ $m['role'] }})</td>
                    <td class="num">{{ $rs($m['paid_in_range_cents']) }} ({{ $m['paid_in_range_count'] }})</td>
                    <td class="num">{{ $m['total_paid_count'] }} / {{ $m['duration_periods'] }}</td>
                    <td class="num">{{ $rs($m['remaining_balance_cents']) }}</td>
                    <td class="num">{{ $m['overdue_count'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3>Missed &amp; Overdue Contributions</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th>{{ $report['period_label'] }}</th>
                <th>Due Date</th>
                <th class="num">Unpaid Amount</th>
                <th class="num">Late Fee</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['missed_and_overdue'] as $o)
                <tr>
                    <td>{{ $o['member_name'] }}</td>
                    <td>{{ $o['period_text'] }}</td>
                    <td>{{ $o['due_date'] }}</td>
                    <td class="num">{{ $rs($o['amount_cents']) }}</td>
                    <td class="num">{{ $rs($o['late_fee_cents']) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" style="text-align: center; color: #666;">No missed or overdue contributions.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3>Payout &amp; Settlement Summary (Release Date: {{ $report['payout_summary']['payout_release_date'] }})</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th class="num">Paid So Far</th>
                <th class="num">Penalties / Fees</th>
                <th class="num">End-of-Term Payout</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['payout_summary']['members'] as $pm)
                <tr>
                    <td>{{ $pm['name'] }}</td>
                    <td class="num">{{ $rs($pm['paid_cents']) }}</td>
                    <td class="num">{{ $rs($pm['penalty_cents']) }}</td>
                    <td class="num"><strong>{{ $rs($pm['final_payout_cents']) }}</strong></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
