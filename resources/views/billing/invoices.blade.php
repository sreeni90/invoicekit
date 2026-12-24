<x-layouts.app title="Invoices">
    <dl class="mb-6 grid gap-4 sm:grid-cols-2">
        <div class="card">
            <dt class="text-sm text-zinc-600 dark:text-zinc-400">Open balance</dt>
            @forelse ($openByCurrency as $code => $minor)
                <dd class="text-2xl font-semibold">{{ \App\Support\Billing\Money::format($minor, $code) }} <span class="text-sm font-normal">{{ $code }}</span></dd>
            @empty
                <dd class="text-2xl font-semibold">{{ \App\Support\Billing\Money::format(0, $currency) }} <span class="text-sm font-normal">{{ $currency }}</span></dd>
            @endforelse
            @if (count($openByCurrency) > 1)
                <dd class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">One figure per currency. Amounts are never converted.</dd>
            @endif
        </div>
        <div class="card"><dt class="text-sm text-zinc-600 dark:text-zinc-400">Overdue invoices</dt><dd class="text-2xl font-semibold">{{ $overdueCount }}</dd></div>
    </dl>

    @include('billing.partials.new-draft', ['kind' => 'invoice', 'action' => route('invoices.store', $workspace->slug)])

    <section class="card" aria-labelledby="invoice-list">
        <h2 id="invoice-list" class="mb-2 text-lg font-semibold">Invoices</h2>
        <nav aria-label="Filter invoices" class="mb-3 flex flex-wrap gap-1 text-sm">
            @foreach ($filters as $value => $label)
                <a href="{{ route('invoices.index', [$workspace->slug] + ($value === 'all' ? [] : ['status' => $value])) }}" class="rounded px-3 py-2 {{ $filter === $value ? 'bg-zinc-100 font-semibold dark:bg-zinc-700' : '' }}" @if ($filter === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        @if ($invoices->isEmpty())
            <p>{{ $filter === 'credit_notes' ? 'No credit notes yet. Write one from an issued invoice.' : 'No invoices here.' }}</p>
        @else
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($invoices as $invoice)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-3">
                        <div class="min-w-0">
                            <a class="link" href="{{ route('documents.show', [$workspace->slug, $invoice->id]) }}">{{ $invoice->number ?? 'Draft #'.$invoice->id }}</a>
                            <span class="break-words text-sm text-zinc-700 dark:text-zinc-300">· {{ $invoice->customer_snapshot['name'] ?? '' }}@if ($invoice->isCreditNote() && $invoice->creditedInvoice) · credits {{ $invoice->creditedInvoice->number }}@endif</span>
                        </div>
                        <span class="text-sm">
                            {{ $invoice->money($invoice->total_minor) }}@if ($invoice->currency !== $currency) {{ $invoice->currency }}@endif
                            @if ($invoice->isIssued() && $invoice->balanceMinor() > 0 && $invoice->balanceMinor() < $invoice->total_minor) · {{ $invoice->money($invoice->balanceMinor()) }} open @endif
                            · {{ $invoice->statusLabel($today) }}
                            @if ($invoice->isIssued()) · due {{ $invoice->due_on->toFormattedDateString() }} @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $invoices->links() }}</div>
        @endif
    </section>
</x-layouts.app>
