<!DOCTYPE html>
<html>
<head>
    <title>Individual Payout Statement</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; }
        .subtitle { text-align: center; color: #555; margin-bottom: 18px; font-size: 11px; }
        .rule-box { background: #e6f4f1; border: 1px solid #80cbc4; padding: 10px; margin-bottom: 16px; border-radius: 4px; }
        .box { border: 1px solid #ccc; padding: 10px; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; margin-bottom: 16px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f4f4f4; }
        .num { text-align: right; }
        .total-row { background-color: #e6f4f1; font-weight: bold; font-size: 13px; }
        .debit { color: #c62828; }
    </style>
</head>
<body>
    <h1>SeettuSure Individual Payout Statement</h1>
    <div class="subtitle">
        Generated on {{ $generatedAt }} &bull; Group: {{ $group->name }}
    </div>

    <div class="rule-box">
        <strong>End-of-Agreement Payout Rule:</strong> No early payouts are issued. Every member receives their final payout at the end of the agreement term
        (term ends <strong>{{ $settlement['term_end'] }}</strong>; payout release date: <strong>{{ $settlement['payout_release_date'] }}</strong>).
    </div>

    <div class="box">
        <strong>Member:</strong> {{ $member['name'] }} ({{ $member['role'] === 'organizer' ? 'Organiser' : 'Member' }})<br>
        <strong>Participation Status:</strong> {{ ucfirst($member['participation_status']) }}<br>
        <strong>Group Rules:</strong> Version {{ $settlement['agreement_version'] }} ({{ $settlement['penalty_percent'] }}% &mdash; {{ $settlement['policy_label'] }})<br>
        <strong>Group Term:</strong> {{ $settlement['term_start'] }} to {{ $settlement['term_end'] }} ({{ $settlement['duration_months'] }} {{ $settlement['period_unit'] }}s)<br>
        <strong>Statement Type:</strong> {{ $settlement['status'] === 'ended' ? 'Final End-of-Agreement Payout Statement' : 'Expected Payout Statement' }}
    </div>

    <h3>Payout Calculation Breakdown</h3>
    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($member['breakdown'] as $line)
                <tr class="{{ $line['type'] === 'total' ? 'total-row' : '' }}">
                    <td>{{ $line['label'] }}</td>
                    <td class="num {{ $line['type'] === 'debit' ? 'debit' : '' }}">
                        {{ $line['amount_cents'] < 0 ? '- ' : '' }}Rs. {{ number_format(abs($line['amount_cents']) / 100, 2) }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3>Completed Contributions ({{ count($payments) }} of {{ $settlement['duration_months'] }})</h3>
    <table>
        <thead>
            <tr>
                <th>{{ ucfirst($settlement['period_unit']) }} #</th>
                <th>Due Date</th>
                <th>Paid Date</th>
                <th class="num">Amount</th>
                <th class="num">Late Fee</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $p)
                <tr>
                    <td>{{ $p['period'] }}</td>
                    <td>{{ $p['due_date'] }}</td>
                    <td>{{ $p['confirmed_at'] }}</td>
                    <td class="num">Rs. {{ number_format($p['amount_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($p['late_fee_cents'] / 100, 2) }}</td>
                    <td>{{ $p['status'] === 'late' ? 'Paid Late' : 'Paid on Time' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" style="text-align: center;">No contributions recorded yet.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
