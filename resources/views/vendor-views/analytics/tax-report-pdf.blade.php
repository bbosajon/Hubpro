<html>
<head>
    <meta charset="UTF-8">
    <title>{{ $result['title'] }}</title>
    <style>
        body { font-size: 11px; color: #0f172b; }
        h1 { font-size: 16px; margin: 0 0 4px; }
        .caption { color: #62748e; margin-bottom: 12px; }
        .filters td { padding: 2px 12px 2px 0; color: #45556c; }
        .cards { width: 100%; margin: 12px 0; border-collapse: separate; border-spacing: 6px 0; }
        .cards td { border: 1px solid #e2e8f0; padding: 8px; }
        .card-label { color: #62748e; font-size: 9px; text-transform: uppercase; }
        .card-value { font-size: 14px; font-weight: bold; }
        .report { width: 100%; border-collapse: collapse; }
        .report th { background: #f1f5f9; color: #62748e; font-size: 9px; text-transform: uppercase; padding: 6px; text-align: right; }
        .report th:first-child, .report td:first-child { text-align: left; }
        .report td { border-bottom: 1px solid #f1f5f9; padding: 6px; text-align: right; }
        .report .total td { background: #f8fafc; font-weight: bold; }
        .footer { margin-top: 10px; color: #90a1b9; font-size: 9px; }
    </style>
</head>
<body>
    <h1>{{ $result['title'] }}</h1>
    @if($result['caption'])
        <div class="caption">{{ $result['caption'] }}</div>
    @endif
    <table class="filters">
        @foreach($filters as $label => $value)
            <tr><td>{{ $label }}</td><td><strong>{{ $value }}</strong></td></tr>
        @endforeach
    </table>
    <table class="cards">
        <tr>
            @foreach($result['cards'] as $card)
                <td>
                    <div class="card-label">{{ $card['label'] }}</div>
                    <div class="card-value">{{ $card['value'] }}</div>
                </td>
            @endforeach
        </tr>
    </table>
    <table class="report">
        <thead>
            <tr>
                @foreach($result['columns'] as $column)
                    <th>{{ $column }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($result['rows'] as $row)
                <tr>
                    @foreach($row['cells'] as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
            <tr class="total">
                @foreach($result['total']['cells'] as $cell)
                    <td>{{ $cell }}</td>
                @endforeach
            </tr>
        </tbody>
    </table>
    <div class="footer">{{ $result['generatedAt'] }} · {{ translate('Sums the tax already stored on your orders') }}</div>
</body>
</html>
