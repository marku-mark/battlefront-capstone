<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales Transaction {{ $reference }}</title>
    <style nonce="{{ Vite::cspNonce() }}">
        @page { size: A4; margin: 14mm; }

        body {
            background: #faf7f4;
            color: #26211f;
            font: 14px/1.5 system-ui, sans-serif;
            margin: 0;
            padding: 1rem;
        }
        main {
            background: #fff;
            box-sizing: border-box;
            max-width: 185mm;
            margin: auto;
            padding: clamp(0.75rem, 4vw, 2rem);
        }
        h1 { margin: 0; font-size: 1.75rem; }
        header p { margin: 0 0 0.25rem; }
        dl { margin: 1.5rem 0; display: flex; flex-wrap: wrap; gap: 0.75rem 1.5rem; }
        dt { font-weight: 600; }
        dd { margin: 0; overflow-wrap: anywhere; }
        table { border-collapse: collapse; width: 100%; }
        th, td {
            padding: 0.45rem 0.35rem;
            border-bottom: 1px solid #d6d3d1;
            text-align: left;
            vertical-align: top;
        }
        td:first-child { overflow-wrap: anywhere; }
        .number { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .totals { width: auto; max-width: 100%; margin: 1.25rem 0 0 auto; }
        .totals td { padding-left: 1.25rem; }
        .print-controls { margin-bottom: 1rem; text-align: right; }
        button {
            border: 1px solid currentColor;
            border-radius: 0.25rem;
            background: #fff;
            color: inherit;
            cursor: pointer;
            font: inherit;
            padding: 0.4rem 0.85rem;
        }
        @media print {
            body { background: #fff; color: #000; padding: 0; font-size: 10pt; }
            main { padding: 0; max-width: none; }
            .print-controls { display: none; }
            thead { display: table-header-group; }
            header, dl, tr, .totals { break-inside: avoid; }
        }
    </style>
</head>
<body>
    @php($money = fn (string $amount): string => '₱'.number_format((float) $amount, 2))
    <main>
        <div class="print-controls">
            <button type="button" data-print-document>Print</button>
        </div>
        <header>
            <p>Battlefront Computer Trading</p>
            <h1>Sales Transaction</h1>
        </header>
        <dl>
            <div><dt>Order reference</dt><dd>{{ $reference }}</dd></div>
            <div><dt>Sale date</dt><dd>{{ $saleDate }}</dd></div>
            <div><dt>Fulfillment</dt><dd>{{ $fulfillmentMethod }}</dd></div>
            <div><dt>Payment method</dt><dd>{{ $paymentMethod }}</dd></div>
        </dl>

        @if ($items === [])
            <p>Item details unavailable for this sale.</p>
        @else
            <table aria-label="Items purchased">
                <thead>
                    <tr>
                        <th scope="col">Item</th>
                        <th scope="col" class="number">Qty</th>
                        <th scope="col" class="number">Unit price</th>
                        <th scope="col" class="number">Line total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr>
                            <td>{{ $item['name'] }}</td>
                            <td class="number">{{ $item['quantity'] }}</td>
                            <td class="number">{{ $money($item['unitPrice']) }}</td>
                            <td class="number">{{ $money($item['lineTotal']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <table class="totals" aria-label="Sale totals">
            <tbody>
                <tr><th scope="row">Product subtotal</th><td class="number">{{ $money($productSubtotal) }}</td></tr>
                @if (bccomp($deliveryFee, '0', 2) > 0)
                    <tr><th scope="row">Delivery fee</th><td class="number">{{ $money($deliveryFee) }}</td></tr>
                @endif
                <tr><th scope="row">Original total paid</th><td class="number">{{ $money($totalPaid) }}</td></tr>
            </tbody>
        </table>
    </main>
    <x-print-document-script />
</body>
</html>
