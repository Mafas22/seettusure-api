<!DOCTYPE html>
<html>
<head>
    <title>{{ $title }}</title>
    <style>
        body { font-family: sans-serif; font-size: 11.5px; color: #222; }
        h1 { color: #008080; text-align: center; margin-bottom: 4px; font-size: 20px; }
        h3 { color: #00695c; margin-top: 16px; margin-bottom: 6px; font-size: 13.5px; }
        .sub { text-align: center; color: #555; margin-bottom: 16px; font-size: 11px; }
        .box { border: 1px solid #ccc; padding: 10px 12px; margin-bottom: 12px; border-radius: 4px; }
        .highlight { background: #e6f4f1; border: 1px solid #80cbc4; padding: 10px 12px; margin-bottom: 14px; border-radius: 4px; color: #004d40; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        th, td { border: 1px solid #ddd; padding: 7px; text-align: left; vertical-align: top; }
        th { background-color: #f4f4f4; font-weight: bold; }
        .num { text-align: right; }
        .footer { margin-top: 14px; padding: 9px 11px; background: #f8f9fa; border: 1px solid #dee2e6; font-size: 10.5px; color: #555; }
        .summary-grid { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .summary-grid td { border: 1px solid #d0e2df; padding: 8px; background: #f5fbfa; }
        .k { font-size: 10px; color: #555; display: block; }
        .v { font-size: 13px; font-weight: bold; color: #004d40; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <div class="sub">
        <strong>Group:</strong> {{ $group->name }} &nbsp;&bull;&nbsp;
        @if(!empty($subtitle))
            {{ $subtitle }} &nbsp;&bull;&nbsp;
        @endif
        <strong>Generated:</strong> {{ $generatedAt }}
    </div>

    @if(!empty($highlights))
        <table class="summary-grid">
            <tr>
                @foreach($highlights as $item)
                    <td>
                        <span class="k">{{ $item['label'] }}</span>
                        <span class="v">{{ $item['value'] }}</span>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    @if(!empty($introNote))
        <div class="highlight">{{ $introNote }}</div>
    @endif

    @foreach($sections as $section)
        <h3>{{ $section['heading'] }}</h3>
        @if(!empty($section['note']))
            <p style="margin: 0 0 8px 0; color: #444;">{{ $section['note'] }}</p>
        @endif
        <table>
            <thead>
                <tr>
                    @foreach($section['columns'] as $col)
                        <th class="{{ ($col['align'] ?? 'left') === 'right' ? 'num' : '' }}">{{ $col['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($section['rows'] as $row)
                    <tr>
                        @foreach($section['columns'] as $i => $col)
                            <td class="{{ ($col['align'] ?? 'left') === 'right' ? 'num' : '' }}">
                                {{ $row[$i] ?? '-' }}
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($section['columns']) }}" style="text-align: center; color: #666;">
                            {{ $section['empty'] ?? 'No records to display.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @endforeach

    <div class="footer">
        <strong>SeettuSure Verified Report:</strong>
        All figures in this report are generated directly from the group's agreed rules and verified payment records.
        No early payouts are issued; all payouts are released at the end of the agreement.
    </div>
</body>
</html>
