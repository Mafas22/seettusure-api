<!DOCTYPE html>
<html>
<head>
    <title>SeettuSure Financial Report</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; }
        .header { text-align: center; margin-bottom: 18px; color: #444; }
        .box { border: 1px solid #ccc; padding: 12px; margin-bottom: 16px; border-radius: 4px; }
        .safe-box { background: #e6f4f1; border: 1px solid #80cbc4; padding: 10px; margin-top: 14px; font-size: 11px; color: #004d40; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; margin-bottom: 16px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f4f4f4; }
        .num { text-align: right; }
        .ok { color: #00695c; font-weight: bold; }
        .late { color: #c62828; font-weight: bold; }
    </style>
</head>
<body>
    <h1>SeettuSure Financial Report</h1>
    <div class="header">
        <strong>Group:</strong> {{ $group->name }} &nbsp;&bull;&nbsp;
        <strong>Invite Code:</strong> {{ $group->join_code }} <br>
        <strong>Generated On:</strong> {{ $date }}
    </div>

    @php
        $unit = $group->periodUnit();
        $unitPlural = $unit . 's';
        $periodLabel = $group->periodLabel();
        $freqTitle = match ($group->frequency ?? 'monthly') {
            'daily' => 'Daily',
            'weekly' => 'Weekly',
            default => 'Monthly',
        };
        $memberNames = $group->members->pluck('name', 'id');
        $sortedContributions = $group->contributions->sortBy('confirmed_at')->values();
        $entrySeqByContribution = $group->ledgerEntries->whereNotNull('contribution_id')->pluck('sequence', 'contribution_id');
    @endphp

    <div class="box">
        <h3 style="margin-top: 0;">Group Summary</h3>
        <p><strong>{{ $freqTitle }} Payment:</strong> Rs. {{ number_format($group->contribution_cents / 100, 2) }}</p>
        <p><strong>Duration:</strong> {{ $group->duration_months }} {{ $unitPlural }} ({{ $settlement['term_start'] }} to {{ $settlement['term_end'] }})</p>
        <p><strong>Status:</strong> {{ ucfirst($settlement['status']) }} &mdash; {{ $periodLabel }} {{ $settlement['current_period'] }} of {{ $group->duration_months }}</p>
        <p><strong>Total Collected So Far:</strong> Rs. {{ number_format($totalCollected, 2) }}</p>
        <p><strong>Group Rules (Version {{ $settlement['agreement_version'] ?? 1 }}):</strong> Late fee {{ $settlement['late_fee_percent'] ?? 2 }}% after {{ $settlement['grace_days'] ?? 5 }} grace day(s)</p>
        <p><strong>Penalty Rule:</strong> {{ $settlement['penalty_percent'] }}% &mdash; {{ $policyLabel }} (Early exit: {{ ($settlement['walkout_refund'] ?? true) ? 'Paid money refunded minus penalty at term end' : 'Paid money kept by group' }})</p>
    </div>

    <div class="box">
        <h3 style="margin-top: 0;">Group Members ({{ $group->members->count() }})</h3>
        <ul style="margin-bottom: 0;">
            @foreach($group->members as $member)
                @php
                    $roleText = ($member->pivot->role ?? 'member') === 'organizer' ? 'Organiser' : 'Member';
                    $statusText = ucfirst($member->pivot->participation_status ?? 'active');
                @endphp
                <li>{{ $member->name }} &mdash; {{ $roleText }} ({{ $statusText }})</li>
            @endforeach
        </ul>
    </div>

    <h3>{{ $settlement['status'] === 'active' ? 'Expected Final Payouts (if every member finishes all payments)' : 'Final End-of-Agreement Payouts' }}</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th class="num">Paid</th>
                <th class="num">Remaining Unpaid</th>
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

    <h3>Verified Payment Records</h3>
    <table>
        <thead>
            <tr>
                <th>Receipt #</th>
                <th>Date</th>
                <th>Member</th>
                <th>{{ $periodLabel }}</th>
                <th class="num">Amount</th>
                <th class="num">Late Fee</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($sortedContributions as $c)
                @php
                    $receiptNo = $entrySeqByContribution[$c->id] ?? '-';
                    $isLate = $c->status === 'late' || $c->late_fee_cents > 0;
                @endphp
                <tr>
                    <td>#{{ $receiptNo }}</td>
                    <td>{{ $c->confirmed_at ? \Carbon\Carbon::parse($c->confirmed_at)->format('Y-m-d H:i') : '-' }}</td>
                    <td>{{ $memberNames[$c->user_id] ?? 'Member' }}</td>
                    <td>{{ $periodLabel }} {{ $c->period_number }}</td>
                    <td class="num">Rs. {{ number_format($c->amount_cents / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($c->late_fee_cents / 100, 2) }}</td>
                    <td class="{{ $isLate ? 'late' : 'ok' }}">{{ $isLate ? 'Paid Late (Verified)' : 'Paid on Time (Verified)' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" style="text-align: center;">No payments recorded yet.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="safe-box">
        <strong>Payment Protection:</strong> Every payment receipt above is digitally signed on the member's phone and protected against unauthorised edits or deletion
        ({{ $group->ledgerEntries->count() }} protected record(s) on file). No early payouts are issued; all payouts are released at the end of the agreement.
    </div>
</body>
</html>
