<!DOCTYPE html>
<html>
<head>
    <title>SeettuSure Policy Comparison Summary</title>
    <style>
        body { font-family: sans-serif; font-size: 11.5px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; }
        h3 { color: #00695c; margin-top: 16px; margin-bottom: 6px; }
        .sub { text-align: center; color: #555; margin-bottom: 16px; }
        .box { border: 1px solid #ccc; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; }
        .highlight { background: #e6f4f1; border: 1px solid #80cbc4; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        th, td { border: 1px solid #ddd; padding: 7px; text-align: left; vertical-align: top; }
        th { background-color: #f4f4f4; }
        .num { text-align: right; }
        .current { background: #f0faf8; font-weight: bold; }
        ul { margin: 4px 0 0 16px; padding: 0; }
        li { margin-bottom: 3px; }
    </style>
</head>
<body>
    <h1>SeettuSure Policy Comparison Summary</h1>
    <div class="sub">
        <strong>Group:</strong> {{ $report['group_name'] }} &nbsp;&bull;&nbsp;
        <strong>Rules Version:</strong> v{{ $report['agreement_version'] }} &nbsp;&bull;&nbsp;
        <strong>Scenario:</strong> {{ $report['leaving_members'] }} member(s) leaving &nbsp;&bull;&nbsp;
        <strong>Generated:</strong> {{ $generatedAt }}
    </div>

    <div class="highlight">
        <strong>Key Takeaways</strong>
        <ul>
            @foreach($report['comparative_summary']['key_takeaways'] as $tip)
                <li>{{ $tip }}</li>
            @endforeach
        </ul>
    </div>

    <h3>1. Penalty Policies Comparison (Missing the Final 2 {{ ucfirst($report['period_unit']) }}s)</h3>
    <table>
        <thead>
            <tr>
                <th>Policy</th>
                <th class="num">Unpaid Shortfall</th>
                <th class="num">Penalty Recovered</th>
                <th class="num">Leaver Payout</th>
                <th class="num">Leaver Loss</th>
                <th>Fairness Rating</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['penalty_policies'] as $p)
                <tr class="{{ $p['is_current'] ? 'current' : '' }}">
                    <td>{{ $p['title'] }} {{ $p['is_current'] ? '(Current)' : '' }}</td>
                    <td class="num">Rs. {{ number_format($p['unpaid_shortfall_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($p['recovered_cents'] / 100, 2) }} ({{ $p['recovery_percent'] }}%)</td>
                    <td class="num">Rs. {{ number_format($p['leaving_member_payout_cents'] / 100, 2) }}</td>
                    <td class="num">{{ $p['leaving_member_loss_percent'] }}%</td>
                    <td>{{ $p['fairness_label'] }} ({{ $p['fairness_score'] }}/100)</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3>2. Walk-Out Settlement Policies Comparison (Leaving Halfway after {{ $report['halfway_periods'] }} {{ $report['period_unit'] }}s)</h3>
    <table>
        <thead>
            <tr>
                <th>Walk-Out Policy</th>
                <th class="num">Unpaid Shortfall</th>
                <th class="num">Kept in Group</th>
                <th class="num">Leaver Payout (at End)</th>
                <th class="num">Leaver Loss</th>
                <th>Fairness Rating</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['walkout_policies'] as $w)
                <tr class="{{ $w['is_current'] ? 'current' : '' }}">
                    <td>{{ $w['title'] }} {{ $w['is_current'] ? '(Current)' : '' }}</td>
                    <td class="num">Rs. {{ number_format($w['unpaid_shortfall_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($w['retained_in_group_cents'] / 100, 2) }} ({{ $w['recovery_percent'] }}%)</td>
                    <td class="num">Rs. {{ number_format($w['leaving_member_payout_cents'] / 100, 2) }}</td>
                    <td class="num">{{ $w['leaving_member_loss_percent'] }}%</td>
                    <td>{{ $w['fairness_label'] }} ({{ $w['fairness_score'] }}/100)</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="box">
        <strong>Summary Recommendations</strong>
        <p style="margin: 6px 0 4px 0;"><strong>Most Balanced Walk-Out Rule:</strong> {{ $report['comparative_summary']['most_balanced_walkout']['title'] }} ({{ $report['comparative_summary']['most_balanced_walkout']['score'] }}/100) &mdash; {{ $report['comparative_summary']['most_balanced_walkout']['reason'] }}</p>
        <p style="margin: 4px 0;"><strong>Strongest Group Protection:</strong> {{ $report['comparative_summary']['strongest_group_protection']['title'] }} &mdash; {{ $report['comparative_summary']['strongest_group_protection']['reason'] }}</p>
        <p style="margin: 4px 0 0 0;"><strong>Gentlest on Leaving Members:</strong> {{ $report['comparative_summary']['gentlest_on_leavers']['title'] }} &mdash; {{ $report['comparative_summary']['gentlest_on_leavers']['reason'] }}</p>
    </div>
</body>
</html>
