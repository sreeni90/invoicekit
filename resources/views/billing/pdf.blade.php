<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $document->title() }}</title>
{{-- Self-contained: no external stylesheet, font or image. --}}
<style>
    @page { margin: 32px 40px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #18181b; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    .muted { color: #52525b; }
    .head td { vertical-align: top; }
    .logo { max-height: 64px; max-width: 200px; }
    table { width: 100%; border-collapse: collapse; }
    .lines th { text-align: left; border-bottom: 1.5px solid #18181b; padding: 6px 4px; font-size: 9.5px; }
    .lines td { border-bottom: 1px solid #d4d4d8; padding: 6px 4px; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; }
    .totals { width: 46%; margin-left: 54%; margin-top: 12px; }
    .totals td { padding: 3px 4px; }
    .grand td { border-top: 1.5px solid #18181b; font-weight: bold; font-size: 12px; padding-top: 6px; }
    .void { position: fixed; top: 300px; left: 120px; font-size: 96px; color: #dc2626; opacity: 0.25; transform: rotate(-30deg); }
    .pre { white-space: pre-line; }
</style>
</head>
<body>
@if ($document->state === \App\Models\Document::VOID)
    <div class="void">VOID</div>
@endif
<table class="head">
    <tr>
        <td style="width: 55%">
            @if ($logo)<img class="logo" src="{{ $logo }}" alt=""><br>@endif
            <strong>{{ $business['name'] ?? '' }}</strong><br>
            @if (! empty($business['address']))<span class="pre">{{ $business['address'] }}</span><br>@endif
            @if (! empty($business['email'])){{ $business['email'] }}<br>@endif
            @if (! empty($business['tax_id']))Tax ID: {{ $business['tax_id'] }}@endif
        </td>
        <td style="width: 45%; text-align: right">
            <h1>{{ $document->kindLabel() }}</h1>
            <div><strong>{{ $document->number }}</strong></div>
            <div class="muted">{{ $document->isEstimate() ? 'Date' : 'Issued' }}: {{ $document->issued_on?->toFormattedDateString() }}</div>
            @if ($document->isInvoice())
                <div class="muted">Due: {{ $document->due_on?->toFormattedDateString() }}</div>
                @if ($document->period_on)
                    <div class="muted">Period: {{ $document->period_on->toFormattedDateString() }} to {{ $document->period_ends_on?->toFormattedDateString() }}</div>
                @endif
            @elseif ($document->isCreditNote())
                <div class="muted">Credits invoice: {{ $document->creditedInvoice?->number }}</div>
            @else
                <div class="muted">Valid until: {{ $document->expires_on?->toFormattedDateString() }}</div>
            @endif
        </td>
    </tr>
</table>

<p style="margin-top: 20px"><span class="muted">{{ $document->isCreditNote() ? 'Credit to' : 'Bill to' }}</span><br>
    <strong>{{ $customer['name'] ?? '' }}</strong><br>
    @if (! empty($customer['address']))<span class="pre">{{ $customer['address'] }}</span><br>@endif
    @if (! empty($customer['email'])){{ $customer['email'] }}@endif
</p>

<table class="lines" style="margin-top: 12px">
    <thead>
        <tr><th>Description</th><th class="num">Qty</th><th class="num">Unit</th><th class="num">Discount</th><th class="num">Tax</th><th class="num">Amount</th></tr>
    </thead>
    <tbody>
        @foreach ($lines as $line)
            <tr>
                <td>{{ $line->description }}</td>
                <td class="num">{{ $line->quantity }}</td>
                <td class="num">{{ $document->money($line->unit_minor) }}</td>
                <td class="num">{{ $line->discount_bps ? \App\Support\Billing\Percent::format($line->discount_bps).'%' : '' }}</td>
                <td class="num">{{ $line->tax_bps ? \App\Support\Billing\Percent::format($line->tax_bps).'%' : '' }}</td>
                <td class="num">{{ $document->money($line->total_minor) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td>Subtotal</td><td class="num">{{ $document->money($document->subtotal_minor) }}</td></tr>
    @if ($document->discount_minor)<tr><td>Discount</td><td class="num">−{{ $document->money($document->discount_minor) }}</td></tr>@endif
    <tr><td>Tax</td><td class="num">{{ $document->money($document->tax_minor) }}</td></tr>
    <tr class="grand"><td>{{ $document->isCreditNote() ? 'Total credit' : 'Total' }} ({{ $document->currency }})</td><td class="num">{{ $document->money($document->total_minor) }}</td></tr>
</table>

@if ($document->terms)
    <p style="margin-top: 24px"><span class="muted">Terms</span><br><span class="pre">{{ $document->terms }}</span></p>
@endif
@if ($document->state === \App\Models\Document::VOID)
    <p><strong>Voided</strong> on {{ $document->voided_at?->toFormattedDateString() }}.</p>
@endif
</body>
</html>
