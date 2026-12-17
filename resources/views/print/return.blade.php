@php
    use App\Support\BusinessTime;
    use App\Support\Qty;
    use Carbon\CarbonImmutable;

    // Return receipt (PR-02): RETUR, its RT number and the original sale number; black only.
    $fmt = fn (int $n): string => ($n < 0 ? '-' : '').number_format(abs($n), 0, ',', '.');
    $width = (int) ($paperWidth ?? 58) === 80 ? 80 : 58;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Struk retur {{ $return->number }}</title>
    <style>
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
        }
        .c { text-align: center; }
        .name { font-size: 14px; font-weight: 700; text-transform: uppercase; }
        .title { font-size: 13px; font-weight: 700; letter-spacing: .08em; margin-top: 2px; }
        hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .row > span:last-child { text-align: right; white-space: nowrap; }
        .item { overflow-wrap: anywhere; }
        .b { font-weight: 700; }
        .tools { margin-top: 10px; text-align: center; }
        .tools button { font: inherit; min-height: 44px; padding: 0 20px; border: 1px solid #000; background: #fff; border-radius: 6px; }
        @media print { .tools { display: none !important; } }
    </style>
</head>
<body>
    <header class="c">
        <div class="name">{{ $outlet->name }}</div>
        <div class="title">RETUR</div>
    </header>
    <hr>
    <div class="row"><span>No. retur</span><span>{{ $return->number }}</span></div>
    <div class="row"><span>Transaksi asal</span><span>{{ $saleNumber }}</span></div>
    <div class="row"><span>Waktu</span><span>{{ BusinessTime::formatCompact(CarbonImmutable::parse($return->created_at)) }}</span></div>
    <div class="row"><span>Kasir</span><span>{{ $cashier }}</span></div>
    <hr>
    @foreach ($lines as $line)
        <div class="item">{{ $line->product_name }}</div>
        <div class="row"><span>{{ Qty::format((int) $line->qty_milli) }} {{ $line->unit_code }} × {{ $fmt((int) $line->unit_price) }}</span><span>{{ $fmt((int) $line->amount) }}</span></div>
    @endforeach
    <hr>
    <div class="row b"><span>Uang dikembalikan</span><span>{{ $fmt((int) $return->refund_amount) }}</span></div>
    <div class="row"><span>Metode</span><span>{{ $return->refund_method_name }}</span></div>
    {{-- PRINT-MANUAL: only when this view is opened on its own, never inside the print iframe. --}}
    <div class="tools" id="tools" hidden>
        <button type="button" data-action="PRINT-MANUAL" onclick="window.print()">Cetak</button>
    </div>
    <script>
        if (window.top === window) document.getElementById('tools').hidden = false;
    </script>
</body>
</html>
