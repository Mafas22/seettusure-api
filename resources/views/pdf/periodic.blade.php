<!DOCTYPE html>
<html>
<head>
    <title>SeettuSure {{ $title }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; }
        h1 { color: #008080; text-align: center; }
        .header { text-align: center; margin-bottom: 20px; }
        .box { border: 1px solid #ccc; padding: 10px; margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        .num { text-align: right; }
        .behind { color: #c62828; font-weight: bold; }
    </style>
</head>
<body>
    <h1>SeettuSure {{ $title }}</h1>
    <div class="header">
        <strong>Group:</strong> {{ $group->name }} <br>
        <strong>Period:</strong> {{ $from }} to {{ $to }} <br>
        <strong>Generated On:</strong> {{ $generated }}
    </div>

    @php
        $unit = $group->periodUnit();
        $unitLabel = $group->periodLabel();
    @endphp
    <div class="box">
        <h3>Summary</h3>
        <p><strong>Group status:</strong> {{ $status }}, {{ $unit }} {{ $currentPeriod }} of {{ $group->duration_months }}</p>
        <p><strong>Payments in this period:</strong> {{ count($payments) }}</p>
        <p><strong>Collected in this period:</strong> Rs. {{ number_format($totalCents / 100, 2) }}</p>
        <p><strong>Late fees in this period:</strong> Rs. {{ number_format($lateCents / 100, 2) }}</p>
    </div>

    <h3>Payments</h3>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Member</th>
                <th>{{ $unitLabel }}</th>
                <th class="num">Amount</th>
                <th class="num">Late Fee</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $p)
                <tr>
                    <td>{{ $p['when'] }}</td>
                    <td>{{ $p['member'] }}</td>
                    <td>{{ $p['period'] }}</td>
                    <td class="num">Rs. {{ number_format($p['amount'] / 100, 2) }}</td>
                    <td class="num">Rs. {{ number_format($p['late_fee'] / 100, 2) }}</td>
                    <td>{{ $p['status'] === 'late' ? 'Paid Late' : 'Paid on Time' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" style="text-align: center;">No payments in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3>Member Standing</h3>
    <table>
        <thead>
            <tr>
                <th>Member</th>
                <th class="num">{{ $unitLabel }}s Paid</th>
                <th class="num">Behind By</th>
            </tr>
        </thead>
        <tbody>
            @foreach($standing as $s)
                <tr>
                    <td>{{ $s['name'] }}</td>
                    <td class="num">{{ $s['paid_months'] }} / {{ $group->duration_months }}</td>
                    <td class="num {{ $s['behind'] > 0 ? 'behind' : '' }}">{{ $s['behind'] }} {{ $unit }}(s)</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>