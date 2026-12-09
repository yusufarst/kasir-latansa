@php
    use App\Support\Catalog\ProductLabels;

    // Product labels (CAP-16, PR-07, IS-21): physical sizes, black only, printed at 100 % scale.
    $isSheet = $size === 'a4';
    $page = ProductLabels::pageMm($size);
    $content = ProductLabels::contentMm($size);
    $side = $isSheet ? 2 : intdiv(($page * 1000 - (int) round((float) $content * 1000)), 2000);
    $inner = $barcode === null ? '' : '<div class="nm">'.e($product->name).'</div>'.$barcode['svg'].'<div class="cd">'.e($barcode['caption']).'</div>';
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Label {{ $product->name }}</title>
    <style>
        /* Black only, weight 500 or more, 11 px. Rolls: one label per row, each label its own page; A4: 3 x 8 cells of 70 x 37 mm. */
        @if ($isSheet)
        @page { size: A4; margin: 0; }
        @else
        @page { size: {{ $page }}mm auto; margin: 0; }
        @endif
        * { box-sizing: border-box; color: #000 !important; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body {
            font-family: Inter, 'Inter Variable', system-ui, 'Segoe UI', Roboto, Arial, sans-serif;
            font-size: 11px;
            line-height: 1.2;
            font-weight: 500;
            font-variant-numeric: tabular-nums;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .label { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1mm; text-align: center; overflow: hidden; break-inside: avoid; }
        .nm { width: 100%; font-weight: 700; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
        .cd { width: 100%; font-weight: 600; letter-spacing: .04em; overflow-wrap: anywhere; }
        svg.barcode { display: block; max-width: none; flex: none; }
        @if ($isSheet)
        body { width: 210mm; }
        .sheet { width: 210mm; height: 296mm; display: grid; grid-template-columns: repeat(3, 70mm); grid-auto-rows: 37mm; break-after: page; }
        .sheet:last-of-type { break-after: auto; }
        .label { width: 70mm; height: 37mm; padding: 2mm; }
        @else
        body { width: {{ $page }}mm; }
        .label { width: {{ $page }}mm; padding: 2mm {{ $side }}mm; }
        .label + .label { break-before: page; }
        @endif
        .msg { padding: 4mm; font-size: 13px; }
        .tools { margin: 10px 0; text-align: center; }
        .tools button { font: inherit; min-height: 44px; padding: 0 20px; border: 1px solid #000; background: #fff; border-radius: 6px; }
        @media print { .tools { display: none !important; } }
    </style>
</head>
<body>
@if ($error)
    <p class="msg" role="alert">{{ $error }}</p>
@elseif ($isSheet)
    @foreach (array_chunk(range(1, $labels), ProductLabels::PER_SHEET) as $sheet)
        <section class="sheet">
            @foreach ($sheet as $n)
                <div class="label">{!! $inner !!}</div>
            @endforeach
        </section>
    @endforeach
@else
    @for ($n = 0; $n < $labels; $n++)
        <div class="label">{!! $inner !!}</div>
    @endfor
@endif

    {{-- PRINT-MANUAL: only when this view is opened on its own (the "Buka label" fallback), never inside the print iframe. --}}
    <div class="tools" id="tools" hidden>
        <button type="button" data-action="PRINT-MANUAL" onclick="window.print()">Cetak</button>
    </div>
    <script>
        if (window.top === window) document.getElementById('tools').hidden = false;
    </script>
</body>
</html>
