@php
    $fmt = fn ($v) => number_format((float) $v, 0, ',', '.');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $thermal = $paper !== 'A4';
    $width = $paper === '58mm' ? '48mm' : ($paper === '80mm' ? '72mm' : 'auto');
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $sale->number }}</title>
    <style>
        @page { margin: {{ $thermal ? '0' : '14mm' }}; {{ $thermal ? 'size: '.$paper.' auto;' : '' }} }
        * { box-sizing: border-box; }
        body { font-family: {{ $thermal ? "'Courier New', monospace" : 'DejaVu Sans, Arial, sans-serif' }}; font-size: {{ $paper === '58mm' ? '10px' : ($thermal ? '11px' : '11px') }}; color: #111; margin: 0; }
        .wrap { width: {{ $width }}; margin: 0 auto; padding: {{ $thermal ? '3mm 2mm' : '0' }}; }
        .c { text-align: center; } .r { text-align: right; } .b { font-weight: bold; }
        .muted { color: #555; }
        hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 1px 0; vertical-align: top; }
        .a4 th { background: #f1f5f9; text-align: left; padding: 6px; font-size: 10px; text-transform: uppercase; }
        .a4 td { padding: 6px; border-bottom: 1px solid #e5e7eb; }
        .head { display: table; width: 100%; } .head > div { display: table-cell; vertical-align: top; }
        .title { font-size: 20px; font-weight: bold; color: #1d4ed8; }
        .tot td { padding: 2px 0; }
        .grand { font-size: {{ $thermal ? '13px' : '14px' }}; font-weight: bold; }
        .qr svg { width: {{ $thermal ? '26mm' : '28mm' }}; height: auto; }
        @media print { .noprint { display: none; } }
        .noprint { position: fixed; top: 8px; right: 8px; }
        .noprint button { padding: 6px 12px; font-size: 13px; }
    </style>
</head>
<body>
@unless($pdf)
    <div class="noprint"><button onclick="window.print()">Cetak</button></div>
@endunless
<div class="wrap {{ $thermal ? '' : 'a4' }}">
@if($thermal)
    <div class="c">
        @if($logo)<img src="{{ $logo }}" style="max-width:30mm;max-height:15mm"><br>@endif
        <div class="b" style="font-size:13px">{{ $business->name }}</div>
        @if($business->address)<div>{{ $business->address }}</div>@endif
        @if($business->phone)<div>Telp {{ $business->phone }}</div>@endif
        @if($settings['receipt_header'])<div>{{ $settings['receipt_header'] }}</div>@endif
    </div>
    <hr>
    <table>
        <tr><td>No</td><td class="r">{{ $sale->number }}</td></tr>
        @if($sale->receipt)<tr><td>Resi</td><td class="r">{{ $sale->receipt->number }}</td></tr>@endif
        <tr><td>Tgl</td><td class="r">{{ $sale->date->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</td></tr>
        <tr><td>Kasir</td><td class="r">{{ $sale->creator?->name }}</td></tr>
        <tr><td>Plgn</td><td class="r">{{ $sale->customer?->name ?? 'Umum' }}</td></tr>
    </table>
    <hr>
    <table>
        @foreach($sale->items as $item)
            <tr><td colspan="2">{{ $item->product->name }}</td></tr>
            <tr>
                <td>&nbsp;{{ $qty($item->qty) }} {{ $item->unit->code }} x {{ $fmt($item->unit_price) }}</td>
                <td class="r">{{ $fmt($item->qty * $item->unit_price) }}</td>
            </tr>
            @if($item->discount > 0 || $item->promo_discount > 0)
                <tr><td class="muted">&nbsp;Diskon{{ $item->promo_discount > 0 ? ' promo' : '' }}</td><td class="r">-{{ $fmt($item->discount + $item->promo_discount) }}</td></tr>
            @endif
        @endforeach
    </table>
    <hr>
    <table class="tot">
        <tr><td>Subtotal</td><td class="r">{{ $fmt($sale->gross_amount - $sale->line_discount) }}</td></tr>
        @if($sale->discount_amount - $sale->points_value > 0)<tr><td>Diskon</td><td class="r">-{{ $fmt($sale->discount_amount - $sale->points_value) }}</td></tr>@endif
        @if($sale->points_value > 0)<tr><td>Poin ({{ $sale->points_redeemed }})</td><td class="r">-{{ $fmt($sale->points_value) }}</td></tr>@endif
        @if($sale->tax_amount > 0)<tr><td>PPN{{ $sale->price_includes_tax ? ' (termasuk)' : '' }}</td><td class="r">{{ $sale->price_includes_tax ? '' : '' }}{{ $fmt($sale->tax_amount) }}</td></tr>@endif
        @if($sale->rounding != 0)<tr><td>Pembulatan</td><td class="r">{{ $fmt($sale->rounding) }}</td></tr>@endif
        <tr class="grand"><td>TOTAL</td><td class="r">{{ $fmt($sale->total) }}</td></tr>
        @foreach($sale->payments->where('kind', 'sale') as $p)
            <tr><td>{{ $p->method->name }}</td><td class="r">{{ $fmt($p->amount + ($p->method->type === 'cash' ? $sale->change_amount : 0)) }}</td></tr>
        @endforeach
        @if($sale->change_amount > 0)<tr><td>Kembali</td><td class="r">{{ $fmt($sale->change_amount) }}</td></tr>@endif
        @if($sale->balance_due > 0)<tr class="b"><td>Sisa tagihan</td><td class="r">{{ $fmt($sale->balance_due) }}</td></tr>@endif
    </table>
    <hr>
    @if($sale->customer && ($sale->points_earned > 0 || $sale->points_redeemed > 0))
        <div class="c">Poin didapat: {{ $sale->points_earned }} · Sisa poin: {{ $sale->customer->points }}</div>
        <hr>
    @endif
    @if($qr)<div class="c qr">{!! $qr !!}</div>@endif
    @if(request('reprint'))<div class="c b">*** CETAK ULANG ***</div>@endif
    @if($sale->offline_id)<div class="c muted">Transaksi offline · {{ $sale->offline_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</div>@endif
    @if($sale->status === 'void')<div class="c b">*** DIBATALKAN ***</div>@endif
    @if($sale->notes)<div class="c">{{ $sale->notes }}</div>@endif
    <div class="c">{{ $settings['receipt_footer'] }}</div>
@else
    <div class="head">
        <div>
            @if($logo)<img src="{{ $logo }}" style="max-height:18mm;margin-bottom:6px"><br>@endif
            <div class="b" style="font-size:15px">{{ $business->name }}</div>
            <div class="muted">{{ $business->address }} {{ $business->city }}</div>
            <div class="muted">{{ $business->phone }} {{ $business->email }}</div>
            @if($business->tax_number)<div class="muted">NPWP {{ $business->tax_number }}</div>@endif
        </div>
        <div class="r">
            <div class="title">INVOICE</div>
            <div class="b">{{ $sale->number }}</div>
            <div>Tanggal: {{ $sale->date->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</div>
            @if($sale->due_date)<div>Jatuh tempo: {{ $sale->due_date->format('d/m/Y') }}</div>@endif
            @if($sale->receipt)<div>No. resi: {{ $sale->receipt->number }}</div>@endif
        </div>
    </div>
    <div style="margin:14px 0">
        <div class="muted">Kepada:</div>
        <div class="b">{{ $sale->customer?->name ?? 'Pelanggan umum' }}</div>
        @if($sale->customer?->address)<div>{{ $sale->customer->address }}</div>@endif
        @if($sale->customer?->phone)<div>{{ $sale->customer->phone }}</div>@endif
    </div>
    <table>
        <thead><tr><th>Barang</th><th class="r">Qty</th><th class="r">Harga</th><th class="r">Diskon</th><th class="r">Jumlah</th></tr></thead>
        <tbody>
        @foreach($sale->items as $item)
            <tr>
                <td>{{ $item->product->name }}<br><span class="muted">{{ $item->product->sku }}</span></td>
                <td class="r">{{ $qty($item->qty) }} {{ $item->unit->code }}</td>
                <td class="r">{{ $fmt($item->unit_price) }}</td>
                <td class="r">{{ $fmt($item->discount + $item->promo_discount) }}</td>
                <td class="r">{{ $fmt($item->subtotal) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="head" style="margin-top:12px">
        <div>@if($qr)<div class="qr">{!! $qr !!}</div><div class="muted">Pindai untuk cek transaksi</div>@endif</div>
        <div>
            <table class="tot">
                <tr><td>Subtotal</td><td class="r">{{ $fmt($sale->gross_amount - $sale->line_discount) }}</td></tr>
                @if($sale->discount_amount - $sale->points_value > 0)<tr><td>Diskon</td><td class="r">-{{ $fmt($sale->discount_amount - $sale->points_value) }}</td></tr>@endif
        @if($sale->points_value > 0)<tr><td>Poin ({{ $sale->points_redeemed }})</td><td class="r">-{{ $fmt($sale->points_value) }}</td></tr>@endif
                <tr><td>DPP</td><td class="r">{{ $fmt($sale->net_amount) }}</td></tr>
                @if($sale->tax_amount > 0)<tr><td>PPN</td><td class="r">{{ $fmt($sale->tax_amount) }}</td></tr>@endif
                @if($sale->rounding != 0)<tr><td>Pembulatan</td><td class="r">{{ $fmt($sale->rounding) }}</td></tr>@endif
                <tr class="grand"><td>Total</td><td class="r">Rp{{ $fmt($sale->total) }}</td></tr>
                <tr><td>Dibayar</td><td class="r">{{ $fmt($sale->paid_amount) }}</td></tr>
                <tr class="b"><td>Sisa tagihan</td><td class="r">Rp{{ $fmt($sale->balance_due) }}</td></tr>
            </table>
        </div>
    </div>
    @if($sale->status === 'void')<p class="b" style="color:#b91c1c">DOKUMEN INI DIBATALKAN: {{ $sale->void_reason }}</p>@endif
    @if($sale->notes)<p>Catatan: {{ $sale->notes }}</p>@endif
    <p class="muted">{{ $settings['receipt_footer'] }}</p>
@endif
</div>
@if(! $pdf && request('autoprint'))
<script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
@endif
</body>
</html>
