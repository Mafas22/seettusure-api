<!DOCTYPE html>
<html>
<head>
    <title>SeettuSure Risk Simulation Summary</title>
    <style>
        body { font-family: sans-serif; font-size: 11.5px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; }
        h3 { color: #00695c; margin-top: 16px; margin-bottom: 6px; }
        .sub { text-align: center; color: #555; margin-bottom: 16px; }
        .box { border: 1px solid #ccc; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; }
        .highlight { background: #fff8e1; border: 1px solid #ffe082; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        th, td { border: 1px solid #ddd; padding: 7px; text-align: left; }
        th { background-color: #f4f4f4; }
        .num { text-align: right; }
        .risk-high { color: #c62828; font-weight: bold; }
        .risk-med { color: #e65100; font-weight: bold; }
        .risk-low { color: #2e7d32; font-weight: bold; }
    </style>
</head>
<body>
    <h1>SeettuSure Risk Simulation Summary</h1>
    <div class="sub">
        <strong>Group:</strong> {{ $sim['group_name'] }} &nbsp;&bull;&nbsp;
        <strong>Scenario:</strong> {{ $sim['scenario'] }} &nbsp;&bull;&nbsp;
        <strong>Generated:</strong> {{ $generatedAt }}
    </div>

    @php
        $gs = $sim['group_shortage_summary'];
        $riskClass = str_contains($gs['risk_level'], 'High') ? 'risk-high' : (str_contains($gs['risk_level'], 'Medium') ? 'risk-med' : 'risk-low');
    @endphp

    <div class="highlight">
        <p style="margin: 0 0 6px 0;"><strong>Risk Level:</strong> <span class="{{ $riskClass }}">{{ $gs['risk_level'] }}</span></p>
        <p style="margin: 0;">{{ $gs['summary_text'] }}</p>
    </div>

    <div class="box">
        <p style="margin: 0 0 4px 0;"><strong>Expected Full Pool:</strong> Rs. {{ number_format($gs['expected_pool_cents'] / 100, 2) }}</p>
        <p style="margin: 0 0 4px 0;"><strong>Projected Collected Pool:</strong> Rs. {{ number_format($gs['simulated_collected_cents'] / 100, 2) }}</p>
        <p style="margin: 0 0 4px 0;"><strong>Gross Unpaid Shortage:</strong> Rs. {{ number_format($gs['gross_shortage_cents'] / 100, 2) }} ({{ $gs['shortage_percent'] }}%)</p>
        <p style="margin: 0 0 4px 0;"><strong>Penalties / Late Fees Recovered:</strong> Rs. {{ number_format($gs['penalty_and_fees_cents'] / 100, 2) }}</p>
        <p style="margin: 0;"><strong>Net Pool Shortage:</strong> Rs. {{ number_format($gs['net_shortage_cents'] / 100, 2) }}</p>
    </div>

    <h3>Impact on Individual Member Entitlements</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th>Status in Scenario</th>
                <th class="num">Normal Payout</th>
                <th class="num">Penalty / Fees</th>
                <th class="num">Simulated Payout</th>
                <th class="num">Difference</th>
            </tr>
        </thead>
        <tbody>
            @foreach($sim['simulated_state'] as $m)
                <tr>
                    <td>{{ $m['name'] }}</td>
                    <td>{{ $m['is_affected'] ? 'Affected' : 'Unaffected (Protected)' }}</td>
                    <td class="num">Rs. {{ number_format($m['baseline_payout_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format(($m['simulated_penalty_cents'] + ($m['simulated_late_fees_cents'] ?? 0)) / 100, 2) }}</td>
                    <td class="num"><strong>Rs. {{ number_format($m['simulated_final_payout_cents'] / 100, 2) }}</strong></td>
                    <td class="num">- Rs. {{ number_format($m['payout_difference_cents'] / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3>All 5 Risk Scenarios Compared</h3>
    <table>
        <thead>
            <tr>
                <th>Scenario</th>
                <th>Risk Level</th>
                <th class="num">Gross Shortage</th>
                <th class="num">Penalty / Fees</th>
                <th class="num">Net Shortage</th>
                <th class="num">Affected Member Loss</th>
            </tr>
        </thead>
        <tbody>
            @foreach($comparison['scenarios'] as $row)
                <tr>
                    <td>{{ $row['title'] }}</td>
                    <td>{{ $row['risk_level'] }}</td>
                    <td class="num">Rs. {{ number_format($row['gross_shortage_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($row['penalty_and_fees_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($row['net_shortage_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($row['affected_member_loss_cents'] / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
