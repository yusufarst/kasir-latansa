@php
    use App\Support\BusinessTime;
    use App\Support\Qty;

    // Plain figures like the receipt in docs/04 §9.8 (no "Rp"): 13.500, -1.500.
    $fmt = fn (int $n): string => ($n < 0 ? '-' : '').number_format(abs($n), 0, ',', '.');
    $outlet = $sale->outlet;
    $cash = $sale->payments->firstWhere('kind', 'cash');
    $noncash = $sale->payments->where('kind', '!=', 'cash');
    $width = (int) ($paperWidth ?? 58) === 80 ? 80 : 58;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Struk {{ $sale->number }}</title>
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
        .copy { margin: 3px 0; font-size: 13px; font-weight: 700; letter-spacing: .12em; }
        .void { border: 2px solid #000; padding: 2px 0; }
        hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .row > span:last-child { text-align: right; white-space: nowrap; }
        .lbl { display: inline-block; min-width: 11mm; }
        .item { margin-bottom: 3px; }
        .item .name2 { overflow-wrap: anywhere; }
        .item .calc { padding-left: 8px; }
        .total { font-size: 14px; font-weight: 700; }
        .foot { white-space: pre-line; overflow-wrap: anywhere; }
        .rcode { margin-top: 6px; text-align: center; break-inside: avoid; }
        .rcode svg { display: block; margin: 0 auto; max-width: none; }
        .rcode .num { margin-top: 2px; letter-spacing: .04em; }
        .tools { margin-top: 10px; text-align: center; }
        .tools button { font: inherit; min-height: 44px; padding: 0 20px; border: 1px solid #000; background: #fff; border-radius: 6px; }
        @media print { .tools { display: none !important; } }
    </style>
</head>
<body>
    <header class="c">
        <div class="name">{{ $outlet->name }}</div>
        @if (filled($outlet->address))<div>{{ $outlet->address }}</div>@endif
        @if (filled($outlet->phone))<div>Telp. {{ $outlet->phone }}</div>@endif
        @if (filled($outlet->receipt_header))<div class="foot">{{ $outlet->receipt_header }}</div>@endif
        @if ($copy)<div class="copy">SALINAN</div>@endif
        {{-- KASIR-DEF-003: a voided sale is never handed out as a valid receipt. --}}
        @if ($voided ?? false)<div class="copy void">DIBATALKAN</div>@endif
    </header>
    <hr>
    <div><span class="lbl">No</span> {{ $sale->number }}</div>
    <div><span class="lbl">Tgl</span> {{ BusinessTime::formatCompact($sale->created_at) }}</div>
    <div><span class="lbl">Kasir</span> {{ $sale->user?->name }}</div>
    <hr>
    @foreach ($sale->lines as $line)
        <div class="item">
            <div class="name2">{{ $line->product_name }}</div>
            <div class="row calc">
                <span>{{ Qty::format($line->qty_milli) }} {{ $line->unit_code }} x {{ $fmt($line->unit_price) }}</span>
                <span>{{ $fmt($line->line_amount) }}</span>
            </div>
        </div>
    @endforeach
    <hr>
    <div class="row"><span>Subtotal</span><span>{{ $fmt($sale->subtotal) }}</span></div>
    @if ($sale->discount_amount > 0)
        <div class="row"><span>Diskon</span><span>{{ $fmt(-$sale->discount_amount) }}</span></div>
    @endif
    <div class="row total"><span>TOTAL</span><span>{{ $fmt($sale->grand_total) }}</span></div>
    @if ($cash)
        <div class="row"><span>{{ $cash->method_name }}</span><span>{{ $fmt($sale->cash_tendered ?? $cash->amount) }}</span></div>
    @endif
    @foreach ($noncash as $payment)
        <div class="row"><span>{{ $payment->method_name }}</span><span>{{ $fmt($payment->amount) }}</span></div>
        @if (filled($payment->reference))<div>Ref {{ $payment->reference }}</div>@endif
    @endforeach
    @if ($cash)
        <div class="row"><span>Kembalian</span><span>{{ $fmt($sale->change_amount) }}</span></div>
    @endif
    @if ($voided ?? false)
        <hr>
        <div class="c b">TRANSAKSI DIBATALKAN</div>
        <div class="c">{{ BusinessTime::formatCompact($sale->voided_at) }}. Struk ini tidak berlaku sebagai bukti pembayaran.</div>
    @endif
    <hr>
    <footer class="c foot">{{ filled($outlet->receipt_footer) ? $outlet->receipt_footer : 'Terima kasih atas kunjungan Anda' }}</footer>
    {{-- PR-02 receipt code (CAP-25): the sale number without dashes as Code 128, module 0.25 mm, bars 10 mm, quiet zones of 10 modules; the number with dashes underneath. --}}
    @if (filled($code = \App\Support\Barcode\ReceiptCode::svg($sale->number)))
        <div class="rcode">{!! $code !!}<div class="num">{{ $sale->number }}</div></div>
    @endif

    {{-- PRINT-MANUAL: only when this view is opened on its own (the "Buka struk" fallback), never inside the print iframe. --}}
    <div class="tools" id="tools" hidden>
        <button type="button" data-action="PRINT-MANUAL" onclick="window.print()">Cetak</button>
    </div>
    <script>
        if (window.top === window) document.getElementById('tools').hidden = false;
    </script>
</body>
</html>
