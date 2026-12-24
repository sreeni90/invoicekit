<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $document->title() }} · {{ $business['name'] ?? '' }}</title>
    <x-theme-script />
    <x-assets />
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-900 dark:text-zinc-100">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:left-2 focus:top-2 focus:z-50 focus:rounded focus:bg-white focus:px-3 focus:py-2 focus:text-zinc-900">Skip to main content</a>
    <main id="main" class="mx-auto max-w-3xl px-4 py-8">
        <p class="break-words text-sm text-zinc-600 dark:text-zinc-400">{{ $business['name'] ?? '' }}</p>
        <h1 class="mb-4 text-2xl font-semibold break-words">{{ $document->title() }}</h1>

        <section class="card mb-6" aria-labelledby="parties">
            <h2 id="parties" class="sr-only">Details</h2>
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div class="min-w-0"><dt class="text-zinc-600 dark:text-zinc-400">From</dt>
                    <dd class="whitespace-pre-line break-words">{{ $business['name'] ?? '' }}@if (! empty($business['address']))
{{ $business['address'] }}@endif @if (! empty($business['email']))
{{ $business['email'] }}@endif</dd></div>
                <div class="min-w-0"><dt class="text-zinc-600 dark:text-zinc-400">{{ $document->isCreditNote() ? 'Credit to' : 'Bill to' }}</dt>
                    <dd class="whitespace-pre-line break-words">{{ $customer['name'] ?? '' }}@if (! empty($customer['address']))
{{ $customer['address'] }}@endif</dd></div>
                <div><dt class="text-zinc-600 dark:text-zinc-400">{{ $document->isEstimate() ? 'Date' : 'Issued' }}</dt><dd>{{ $document->issued_on?->toFormattedDateString() }}</dd></div>
                @if ($document->isCreditNote())
                    <div><dt class="text-zinc-600 dark:text-zinc-400">Credits invoice</dt><dd>{{ $document->creditedInvoice?->number }}</dd></div>
                @else
                    <div><dt class="text-zinc-600 dark:text-zinc-400">{{ $document->isEstimate() ? 'Valid until' : 'Due' }}</dt><dd>{{ ($document->isEstimate() ? $document->expires_on : $document->due_on)?->toFormattedDateString() }}</dd></div>
                @endif
                @if ($document->period_on)
                    <div class="sm:col-span-2"><dt class="text-zinc-600 dark:text-zinc-400">Period</dt><dd>{{ $document->period_on->toFormattedDateString() }} to {{ $document->period_ends_on?->toFormattedDateString() }}</dd></div>
                @endif
            </dl>
        </section>

        <section class="card mb-6" aria-labelledby="lines">
            <h2 id="lines" class="mb-3 text-lg font-semibold">Lines</h2>
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($lines as $line)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-2">
                        <div class="min-w-0">
                            <p class="break-words">{{ $line->description }}</p>
                            <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $line->quantity }} × {{ $document->money($line->unit_minor) }}@if ($line->discount_bps) · {{ \App\Support\Billing\Percent::format($line->discount_bps) }}% off @endif @if ($line->tax_bps) · {{ \App\Support\Billing\Percent::format($line->tax_bps) }}% tax @endif</p>
                        </div>
                        <span class="font-medium">{{ $document->money($line->total_minor) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>

        @include('billing.partials.totals')

        @if ($document->isIssued())
            <p class="mb-4">Amount due: <strong>{{ $document->money($balanceMinor) }}</strong></p>
        @endif
        @if ($document->terms)
            <section class="card mb-6" aria-labelledby="terms"><h2 id="terms" class="mb-1 text-lg font-semibold">Terms</h2><p class="whitespace-pre-line break-words text-sm">{{ $document->terms }}</p></section>
        @endif
        <p><a class="btn-primary" href="{{ route('public.documents.pdf', $token) }}">Download PDF</a></p>
    </main>
</body>
</html>
