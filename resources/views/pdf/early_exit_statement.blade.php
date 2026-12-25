<!DOCTYPE html>
<html>
<head>
    <title>SeettuSure Early-Exit Settlement Statement</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; }
        .sub { text-align: center; color: #555; margin-bottom: 18px; }
        .box { border: 1px solid #ccc; padding: 12px; margin-bottom: 14px; border-radius: 4px; }
        .notice { background: #fff8e1; border: 1px solid #ffe082; padding: 10px; margin-bottom: 14px; font-size: 11.5px; color: #6d4c00; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; margin-bottom: 14px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f4f4f4; }
        .num { text-align: right; }
        .total-row { background: #e6f4f1; font-weight: bold; color: #004d40; }
        .debit { color: #c62828; }
        .credit { color: #00695c; }
    </style>
</head>
<body>
    <h1>Early-Exit Settlement Statement</h1>
    <div class="sub">
        <strong>Group:</strong> {{ $group->name }} &nbsp;&bull;&nbsp;
        <strong>Statement #:</strong> EX-{{ $exit->id }} &nbsp;&bull;&nbsp;
        <strong>Generated:</strong> {{ $generatedAt }}
    </div>

    @php
        $statusText = match ($exit->status) {
            'approved' => 'Approved',
            'rejected' => 'Declined',
            'cancelled' => 'Cancelled',
            default => 'Waiting for Review',
        };
    @endphp

    <div class="box">
        <p style="margin-top: 0;"><strong>Member:</strong> {{ $exit->user?->name ?? 'Member' }} ({{ $exit->user?->email ?? '' }})</p>
        <p><strong>Request Status:</strong> {{ $statusText }}</p>
        <p><strong>Submitted On:</strong> {{ $exit->created_at?->format('Y-m-d H:i') }}</p>
        <p><strong>Member's Reason:</strong> {{ $exit->reason }}</p>
        @if($exit->reviewed_at)
            <p><strong>Reviewed By:</strong> {{ $exit->reviewer?->name ?? 'Organiser' }} on {{ $exit->reviewed_at->format('Y-m-d H:i') }}</p>
        @endif
        @if($exit->organizer_note)
            <p style="margin-bottom: 0;"><strong>Organiser Note:</strong> {{ $exit->organizer_note }}</p>
        @endif
    </div>

    <div class="notice">
        <strong>No Early Payout Rule:</strong>
        All money already contributed remains inside the group pool according to the agreed rules (Version {{ $exit->agreement_version }}).
        @if($exit->walkout_refund_allowed)
            Any remaining settlement balance is released at the end of the agreement on <strong>{{ $exit->payout_release_date }}</strong>.
        @else
            Under this group's agreement, contributions made before an early exit stay permanently inside the group pool.
        @endif
    </div>

    <h3>Settlement Calculation Breakdown</h3>
    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach(($exit->breakdown ?? []) as $line)
                @php
                    $amt = (int) ($line['amount_cents'] ?? 0);
                    $type = $line['type'] ?? 'info';
                    $rowClass = $type === 'total' ? 'total-row' : '';
                    $valClass = $type === 'debit' ? 'num debit' : ($type === 'credit' ? 'num credit' : 'num');
                    $prefix = $amt < 0 ? '- Rs. ' : 'Rs. ';
                @endphp
                <tr class="{{ $rowClass }}">
                    <td>{{ $line['label'] }}</td>
                    <td class="{{ $valClass }}">{{ $prefix }}{{ number_format(abs($amt) / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="box">
        <p style="margin-top: 0;"><strong>Agreement Rule Applied:</strong> {{ $exit->rule_applied }}</p>
        <p style="margin-bottom: 0;"><strong>Explanation:</strong> {{ $exit->explanation }}</p>
    </div>
</body>
</html>
