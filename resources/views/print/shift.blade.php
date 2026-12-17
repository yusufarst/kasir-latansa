@php
    use App\Support\BusinessTime;
    use Carbon\CarbonImmutable;

    // Shift recap (PR-06): plain figures like the receipt, black only, 58 mm.
    $fmt = fn (int $n): string => ($n < 0 ? '-' : '').number_format(abs($n), 0, ',', '.');
    $width = (int) ($paperWidth ?? 58) === 80 ? 80 : 58;
    $diff = (int) $s['difference'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Rekap shift {{ $s['cashier'] }}</title>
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
        .b { font-weight: 700; }
        .note { white-space: pre-line; overflow-wrap: anywhere; }
        .tools { margin-top: 10px; text-align: center; }
        .tools button { font: inherit; min-height: 44px; padding: 0 20px; border: 1px solid #000; background: #fff; border-radius: 6px; }
        @media print { .tools { display: none !important; } }
    </style>
</head>
<body>
    <header class="c">
        <div class="name">{{ $outlet->name }}</div>
        <div class="title">REKAP SHIFT</div>
    </header>
    <hr>
    <div class="row"><span>Kasir</span><span>{{ $s['cashier'] }}</span></div>
    <div class="row"><span>Buka</span><span>{{ BusinessTime::formatCompact(CarbonImmutable::parse($s['openedAt'])) }}</span></div>
    <div class="row"><span>Tutup</span><span>{{ BusinessTime::formatCompact(CarbonImmutable::parse($s['closedAt'])) }}</span></div>
    @if ($s['closedBy'] && $s['closedBy'] !== $s['cashier'])
        <div class="row"><span>Ditutup oleh</span><span>{{ $s['closedBy'] }}</span></div>
    @endif
    <hr>
    <div class="row"><span>Modal awal</span><span>{{ $fmt($s['openingFloat']) }}</span></div>
    <div class="row"><span>Penjualan tunai</span><span>{{ $fmt($s['cashSales']) }}</span></div>
    @if ($s['cashRefunds'] > 0)
        <div class="row"><span>Retur tunai</span><span>{{ $fmt(-$s['cashRefunds']) }}</span></div>
    @endif
    @if ($s['cashIn'] > 0)
        <div class="row"><span>Kas masuk</span><span>{{ $fmt($s['cashIn']) }}</span></div>
    @endif
    @if ($s['cashOut'] > 0)
        <div class="row"><span>Kas keluar</span><span>{{ $fmt(-$s['cashOut']) }}</span></div>
    @endif
    <div class="row b"><span>Seharusnya di laci</span><span>{{ $fmt($s['expectedCash']) }}</span></div>
    <div class="row"><span>Hasil hitung</span><span>{{ $fmt($s['countedCash']) }}</span></div>
    @if ($s['firstCountedCash'] !== null && $s['firstCountedCash'] !== $s['countedCash'])
        <div class="row"><span>Hitungan pertama</span><span>{{ $fmt($s['firstCountedCash']) }}</span></div>
    @endif
    <div class="row b"><span>Selisih</span><span>{{ $diff === 0 ? 'Cocok' : ($diff < 0 ? 'Kurang ' : 'Lebih ').$fmt(abs($diff)) }}</span></div>
    @if (filled($s['note']))
        <div class="note">Catatan: {{ $s['note'] }}</div>
    @endif
    <hr>
    <div class="row"><span>Transaksi</span><span>{{ $s['sales']['completed'] }}</span></div>
    @if ($s['sales']['voided'] > 0)
        <div class="row"><span>Dibatalkan</span><span>{{ $s['sales']['voided'] }}</span></div>
    @endif
    <div class="row"><span>Total penjualan</span><span>{{ $fmt($s['sales']['total']) }}</span></div>
    @foreach ($s['noncash'] as $p)
        <div class="row"><span>{{ $p['method'] }}</span><span>{{ $fmt($p['amount']) }}</span></div>
    @endforeach
    {{-- PRINT-MANUAL: only when this view is opened on its own, never inside the print iframe. --}}
    <div class="tools" id="tools" hidden>
        <button type="button" data-action="PRINT-MANUAL" onclick="window.print()">Cetak</button>
    </div>
    <script>
        if (window.top === window) document.getElementById('tools').hidden = false;
    </script>
</body>
</html>
