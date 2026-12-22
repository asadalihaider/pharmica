@php
    $day = fn (string $date) => \Illuminate\Support\Carbon::parse($date)->format('j M Y');
    $time = fn (string $at) => \Illuminate\Support\Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Controlled register</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        body { font: 11px/1.4 system-ui, sans-serif; color: #111; margin: 16px; }
        h1 { font-size: 18px; margin: 0; }
        p { margin: 4px 0; }
        .notice { border: 1px solid #111; padding: 4px 8px; font-weight: 600; }
        .scroll { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; margin-top: 10px; }
        th, td { border: 1px solid #999; padding: 3px 5px; text-align: left; vertical-align: top; }
        th { background: #eee; }
        td.n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        button { font: inherit; padding: 6px 14px; margin-bottom: 12px; }
        @media print { body { margin: 0; } button { display: none; } }
    </style>
</head>
<body>
    <button type="button" onclick="window.print()">Print</button>
    <h1>Controlled register</h1>
    <p>{{ $store->name }}, branch {{ $store->code }}. {{ $medicine }}. {{ $from === $to ? $day($from) : $day($from).' to '.$day($to) }}.</p>
    <p>Printed {{ $now->format('j M Y, g:i a') }} by {{ $printedBy }}. Your paper register stays the legal record. Quantities are in single units.</p>
    @if ($to === $now->toDateString())
        <p class="notice">{{ $day($to) }} is not over: entries may still be added to it.</p>
    @endif
    @if (collect($entries)->contains('reissued', true))
        <p class="notice">Reissued after a server restore: the marked entries may have had other numbers on an earlier printout.</p>
    @endif
    <div class="scroll">
    <table>
        <thead>
            <tr>
                <th>No.</th><th>Date</th><th>Medicine</th><th>Batch</th><th>Entry</th><th>Supplier or prescriber</th><th>Patient</th>
                <th>In</th><th>Out</th><th>Balance</th><th>Dispensed by</th><th>Paper register or prescription reference</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($entries as $e)
                <tr>
                    <td class="n">{{ $e->number }}</td>
                    <td>
                        {{ $time($e->occurred_at) }}
                        @if ($e->late)<br><strong>Late</strong>, entered {{ $time($e->numbered_at) }}@endif
                        @if ($e->reissued)<br><strong>Reissued</strong>@endif
                    </td>
                    <td>{{ $e->medicine }}@if ($e->manufacturer)<br>{{ $e->manufacturer }}@endif</td>
                    <td>{{ $e->batch ?? '—' }}</td>
                    <td>{{ $e->what }}@if ($e->receipt_number)<br>{{ $e->receipt_number }}@endif</td>
                    <td>
                        @if ($e->supplier){{ $e->supplier }}@if ($e->invoice_number)<br>Invoice {{ $e->invoice_number }}@endif
                        @elseif ($e->prescriber){{ $e->prescriber }}@if ($e->registration_number)<br>Reg. {{ $e->registration_number }}@endif
                        @else — @endif
                    </td>
                    <td>@if ($e->patient_name){{ $e->patient_name }}<br>{{ $e->patient_address }}@else — @endif</td>
                    <td class="n">{{ $e->quantity_base_units > 0 ? $e->quantity_base_units : '' }}</td>
                    <td class="n">{{ $e->quantity_base_units < 0 ? -$e->quantity_base_units : '' }}</td>
                    <td class="n">{{ $e->balance_base_units }}@unless ($e->counted)<br>not counted @endunless</td>
                    <td>{{ $e->dispensed_by ?? '—' }}</td>
                    <td>{{ $e->original_reference ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="12">No entries on these days.</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>
</body>
</html>
