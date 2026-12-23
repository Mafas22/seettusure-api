<!DOCTYPE html>
<html>
<head>
    <title>SeettuSure Report</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; }
        h1 { color: #008080; text-align: center; }
        .header { text-align: center; margin-bottom: 20px; }
        .box { border: 1px solid #ccc; padding: 10px; margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        .num { text-align: right; }
        .hash { font-family: monospace; font-size: 10px; word-break: break-all; }
    </style>
</head>
<body>
    <h1>SeettuSure Financial Report</h1>
    <div class="header">
        <strong>Group:</strong> {{ $group->name }} <br>
        <strong>Generated On:</strong> {{ $date }} <br>
        <strong>Join Code:</strong> {{ $group->join_code }}
    </div>

    @php
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $freqTitle = match ($group->frequency ?? 'monthly') {
            'daily' => 'Daily',
            'weekly' => 'Weekly',
            default => 'Monthly',
        };
    @endphp
    <div class="box">
        <h3>Financial Summary</h3>
        <p><strong>{{ $freqTitle }} Contribution:</strong> Rs. {{ number_format($group->contribution_cents / 100, 2) }}</p>
        <p><strong>Duration:</strong> {{ $group->duration_months }} {{ $unitPlural }} ({{ $settlement['term_start'] }} to {{ $settlement['term_end'] }})</p>
        <p><strong>Status:</strong> {{ ucfirst($settlement['status']) }}, {{ $unit }} {{ $settlement['current_period'] }} of {{ $group->duration_months }}</p>
        <p><strong>Total Collected So Far:</strong> Rs. {{ number_format($totalCollected, 2) }}</p>
        <p><strong>Digital Agreement:</strong> Version {{ $settlement['agreement_version'] ?? 1 }} &mdash; Late Fee: {{ $settlement['late_fee_percent'] ?? 2 }}% after {{ $settlement['grace_days'] ?? 5 }} grace day(s)</p>
        <p><strong>Penalty Rule:</strong> {{ $settlement['penalty_percent'] }}% &mdash; {{ $policyLabel }} (Walk-out refund: {{ ($settlement['walkout_refund'] ?? true) ? 'Paid minus penalty at term end' : 'Forfeited to group' }})</p>
    </div>

    <div class="box">
        <h3>Group Members</h3>
        <ul>
            @foreach($group->members as $member)
                <li>{{ $member->name }} ({{ $member->pivot->role }}, {{ $member->pivot->participation_status ?? 'active' }})</li>
            @endforeach
        </ul>
    </div>

    <h3>Settlement {{ $settlement['status'] === 'active' ? '(projected, assuming every member finishes)' : '' }}</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th class="num">Paid</th>
                <th class="num">Unpaid</th>
                <th class="num">Late Fees</th>
                <th class="num">Penalty</th>
                <th class="num">Final Payout</th>
            </tr>
        </thead>
        <tbody>
            @foreach($settlement['settlements'] as $row)
                <tr>
                    <td>{{ $row['name'] }}</td>
                    <td class="num">Rs. {{ number_format($row['paid_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($row['unpaid_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($row['late_fees_cents'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($row['penalty_cents'] / 100, 2) }}</td>
                    <td class="num"><strong>Rs. {{ number_format($row['final_payout_cents'] / 100, 2) }}</strong></td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3>Cryptographic Ledger</h3>
    <table>
        <thead>
            <tr>
                <th>Block #</th>
                <th>Record Hash</th>
                <th>Previous Hash</th>
            </tr>
        </thead>
        <tbody>
            @forelse($group->ledgerEntries as $entry)
                <tr>
                    <td>{{ $entry->sequence }}</td>
                    <td class="hash">{{ $entry->record_hash }}</td>
                    <td class="hash">{{ $entry->prev_hash }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="3" style="text-align: center;">No ledger entries yet.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>