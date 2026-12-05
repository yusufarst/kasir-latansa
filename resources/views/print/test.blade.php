@php
    use App\Support\BusinessTime;

    // Test receipt (PR-01, HW-03): the saved receipt text and sample lines at the chosen width, black only.
    $fmt = fn (int $n): string => ($n < 0 ? '-' : '').number_format(abs($n), 0, ',', '.');
    $width = (int) ($paperWidth ?? 58) === 80 ? 80 : 58;
    $chars = $width === 80 ? 48 : 32;
    $lines = [['Contoh barang A', 3, 4500], ['Contoh barang B', 1, 9500]];
    $total = array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines));
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Struk uji {{ $width }} mm</title>
    <style>
        /* PR-01: black only, weight 500 or more, 11-12 px, tabular figures, no gray. */
        @page { size: {{ $width }}mm auto; margin: 0; }
        * { box-sizing: border-box; color: #000 !important; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body {
            width: {{ $width }}mm;
            padding: 3mm 2mm 6mm;
            font-family: Inter, 'Inter Variable', system-ui, 'Segoe UI', Roboto, Arial, sans-serif;
            font-size: 12px;
            line-height: 1.35;
            font-weight: 500;
            font-variant-numeric: tabular-nums;
            -webkit-print-color-adjust: exact;
        }
        .c { text-align: center; }
        .b { font-weight: 700; }
        .name { font-size: 14px; font-weight: 700; text-transform: uppercase; }
        .title { margin: 3px 0; font-size: 13px; font-weight: 700; letter-spacing: .12em; }
        hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .row > span:last-child { text-align: right; white-space: nowrap; }
        .lbl { display: inline-block; min-width: 11mm; }
        .item { margin-bottom: 3px; }
        .item .calc { padding-left: 8px; }
        .total { font-size: 14px; font-weight: 700; }
        .foot { white-space: pre-line; overflow-wrap: anywhere; }
        .edge { border-left: 2px solid #000; border-right: 2px solid #000; padding: 2px 0; text-align: center; font-weight: 700; }
        .tools { margin-top: 10px; text-align: center; }
        .tools button { font: inherit; min-height: 44px; padding: 0 20px; border: 1px solid #000; background: #fff; border-radius: 6px; }
        @media print { .tools { display: none !important; } }
    </style>
</head>
<body>
    <header class="c">
        <div class="name">{{ $outlet?->name ?? config('app.name') }}</div>
        @if (filled($outlet?->address))<div>{{ $outlet->address }}</div>@endif
        @if (filled($outlet?->phone))<div>Telp. {{ $outlet->phone }}</div>@endif
        @if (filled($outlet?->receipt_header))<div class="foot">{{ $outlet->receipt_header }}</div>@endif
        <div class="title">STRUK UJI</div>
    </header>
    <hr>
    <div><span class="lbl">Lebar</span> {{ $width }} mm, sekitar {{ $chars }} karakter</div>
    <div><span class="lbl">Tgl</span> {{ BusinessTime::formatCompact(now()) }}</div>
    <div><span class="lbl">Oleh</span> {{ $user->name }}</div>
    <div class="edge">&lt; {{ $width }} mm &gt;</div>
    <hr>
    @foreach ($lines as [$product, $qty, $price])
        <div class="item">
            <div>{{ $product }}</div>
            <div class="row calc"><span>{{ $qty }} pcs x {{ $fmt($price) }}</span><span>{{ $fmt($qty * $price) }}</span></div>
        </div>
    @endforeach
    <hr>
    <div class="row total"><span>TOTAL</span><span>{{ $fmt($total) }}</span></div>
    <hr>
    <footer class="c foot">{{ filled($outlet?->receipt_footer) ? $outlet->receipt_footer : 'Terima kasih atas kunjungan Anda' }}</footer>
    <div class="c">Contoh saja, bukan transaksi.</div>

    {{-- PRINT-MANUAL: only when this view is opened on its own (the "Buka struk" fallback), never inside the print iframe. --}}
    <div class="tools" id="tools" hidden>
        <button type="button" data-action="PRINT-MANUAL" onclick="window.print()">Cetak</button>
    </div>
    <script>
        if (window.top === window) document.getElementById('tools').hidden = false;
    </script>
</body>
</html>
