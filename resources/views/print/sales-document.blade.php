@php
    $fmt = fn ($v) => number_format((float) $v, 0, ',', '.');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $title = ['quotation' => 'PENAWARAN HARGA', 'order' => 'SALES ORDER', 'delivery' => 'SURAT JALAN / DELIVERY ORDER'][$type];
    $isDelivery = $type === 'delivery';
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $doc->number }}</title>
    <style>
        @page { margin: 14mm; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #111; margin: 0; }
        .head { display: flex; justify-content: space-between; gap: 16px; border-bottom: 2px solid #1d4ed8; padding-bottom: 10px; }
        .title { font-size: 18px; font-weight: bold; color: #1d4ed8; text-align: right; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 14px; }
        th { background: #f1f5f9; text-align: left; padding: 6px; font-size: 10px; text-transform: uppercase; }
        td { padding: 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .r { text-align: right; white-space: nowrap; }
        .tot { width: 300px; margin-left: auto; }
        .tot td { border: 0; padding: 3px 6px; }
        .grand td { font-weight: bold; font-size: 13px; border-top: 2px solid #111; }
        .sign { display: flex; justify-content: space-between; margin-top: 50px; text-align: center; }
        .sign div { width: 30%; }
        .noprint { position: fixed; top: 8px; right: 8px; }
        @media print { .noprint { display: none; } }
    </style>
</head>
<body>
<button class="noprint" onclick="window.print()">Cetak / simpan PDF</button>
<div class="head">
    <div>
        <div style="font-size:16px;font-weight:bold">{{ $business?->name }}</div>
        <div class="muted">{{ $business?->address }} {{ $business?->city }}</div>
        <div class="muted">{{ $business?->phone }}</div>
    </div>
    <div>
        <div class="title">{{ $title }}</div>
        <div class="r">No. <b>{{ $doc->number }}</b></div>
        <div class="r">Tanggal {{ \Illuminate\Support\Carbon::parse($doc->date)->format('d/m/Y') }}</div>
        @if($type === 'quotation' && $doc->valid_until)<div class="r">Berlaku s/d {{ $doc->valid_until->format('d/m/Y') }}</div>@endif
        @if($isDelivery)<div class="r">Ref. SO {{ $doc->order?->number }}</div>@endif
    </div>
</div>
<p><span class="muted">Kepada:</span><br><b>{{ $doc->customer?->name }}</b><br>
    {{ $isDelivery ? ($doc->ship_to ?: $doc->customer?->address) : $doc->customer?->address }} {{ $doc->customer?->city }}<br>{{ $doc->customer?->phone }}</p>
@if($isDelivery && ($doc->courier || $doc->tracking_number))<p class="muted">Kurir: {{ $doc->courier }} · No. resi: {{ $doc->tracking_number }}</p>@endif
<table>
    <thead><tr><th>#</th><th>Barang</th><th class="r">Qty</th><th>Satuan</th>@unless($isDelivery)<th class="r">Harga</th><th class="r">Diskon</th><th class="r">Jumlah</th>@endunless</tr></thead>
    <tbody>
    @foreach($doc->items as $i => $it)
        <tr>
            <td>{{ $i + 1 }}</td>
            <td>{{ $it->product?->name }}<br><span class="muted">{{ $it->product?->sku }}</span></td>
            <td class="r">{{ $qty($it->qty) }}</td>
            <td>{{ $it->unit?->code }}</td>
            @unless($isDelivery)
                <td class="r">{{ $fmt($it->unit_price) }}</td>
                <td class="r">{{ (float) $it->discount ? $fmt($it->discount) : '–' }}</td>
                <td class="r">{{ $fmt($it->subtotal) }}</td>
            @endunless
        </tr>
    @endforeach
    </tbody>
</table>
@unless($isDelivery)
    <table class="tot">
        <tr><td>Subtotal</td><td class="r">Rp{{ $fmt($doc->subtotal) }}</td></tr>
        @if((float) $doc->discount_amount)<tr><td>Diskon</td><td class="r">−Rp{{ $fmt($doc->discount_amount) }}</td></tr>@endif
        @if((float) $doc->tax_amount)<tr><td>PPN</td><td class="r">Rp{{ $fmt($doc->tax_amount) }}</td></tr>@endif
        <tr class="grand"><td>Total</td><td class="r">Rp{{ $fmt($doc->total) }}</td></tr>
    </table>
@endunless
@if($doc->notes)<p><span class="muted">Catatan:</span> {{ $doc->notes }}</p>@endif
@if(! $isDelivery && $doc->terms)<p><span class="muted">Syarat & ketentuan:</span><br>{!! nl2br(e($doc->terms)) !!}</p>@endif
<div class="sign">
    @if($isDelivery)
        <div>Pengirim<br><br><br><br>(..........................)</div>
        <div>Kurir<br><br><br><br>(..........................)</div>
        <div>Penerima<br><br><br><br>(..........................)</div>
    @else
        <div></div><div></div>
        <div>Hormat kami,<br><br><br><br>{{ $doc->salesman?->name ?? $business?->name }}</div>
    @endif
</div>
</body>
</html>
