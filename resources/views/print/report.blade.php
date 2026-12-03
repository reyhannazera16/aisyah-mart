@php use App\Domain\Reports\ReportExporter as X; $num = ['money', 'qty', 'int', 'pct', 'change', 'auto']; @endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $def['title'] }} · {{ $meta['period'] }}</title>
    <style>
        @page { margin: 12mm; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 10px; color: #111; margin: 0; }
        .wrap { padding: {{ $pdf ? '0' : '16px' }}; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { background: #f1f5f9; text-align: left; padding: 5px; font-size: 9px; text-transform: uppercase; border-bottom: 1px solid #cbd5e1; }
        td { padding: 4px 5px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .r { text-align: right; white-space: nowrap; }
        tfoot td { font-weight: bold; border-top: 2px solid #111; border-bottom: 0; }
        .notes { margin-top: 10px; }
        .noprint { position: fixed; top: 8px; right: 8px; }
        @media print { .noprint { display: none; } }
    </style>
</head>
<body>
<div class="wrap">
    @unless($pdf)
        <button class="noprint" onclick="window.print()">Cetak</button>
    @endunless
    <h1>{{ $def['title'] }}</h1>
    <div class="muted">{{ $meta['business'] }} · {{ $meta['period'] }}@if($meta['filters']) · {{ $meta['filters'] }}@endif</div>
    <div class="muted">Dicetak {{ $meta['printed_at'] }} oleh {{ $meta['user'] }}</div>
    <table>
        <thead><tr>
            @foreach($result['columns'] as $c)
                <th class="{{ in_array($c['type'], $num, true) ? 'r' : '' }}">{{ $c['label'] }}</th>
            @endforeach
        </tr></thead>
        <tbody>
        @forelse($result['rows'] as $row)
            <tr>
                @foreach($result['columns'] as $c)
                    <td class="{{ in_array($c['type'], $num, true) ? 'r' : '' }}">{{ X::display($c, $row) }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($result['columns']) }}" class="muted">Tidak ada data pada periode ini.</td></tr>
        @endforelse
        </tbody>
        @if($result['totals'] && $result['rows'])
            <tfoot><tr>
                @foreach($result['columns'] as $c)
                    <td class="{{ in_array($c['type'], $num, true) ? 'r' : '' }}">{{ X::display($c, $result['totals']) }}</td>
                @endforeach
            </tr></tfoot>
        @endif
    </table>
    @if($result['notes'])
        <div class="notes muted">
            @foreach($result['notes'] as $n)<div>• {{ $n }}</div>@endforeach
        </div>
    @endif
</div>
@unless($pdf)
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
@endunless
</body>
</html>
