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

    <div class="box">
        <h3>Financial Summary</h3>
        <p><strong>Monthly Contribution:</strong> Rs. {{ number_format($group->contribution_cents / 100, 2) }}</p>
        <p><strong>Duration:</strong> {{ $group->duration_months }} months</p>
        <p><strong>Total Collected So Far:</strong> Rs. {{ number_format($totalCollected, 2) }}</p>
    </div>

    <div class="box">
        <h3>Group Members</h3>
        <ul>
            @foreach($group->members as $member)
                <li>{{ $member->name }} ({{ $member->pivot->role }})</li>
            @endforeach
        </ul>
    </div>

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