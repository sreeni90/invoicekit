<x-layouts.app title="Estimates">
    @include('billing.partials.new-draft', ['kind' => 'estimate', 'action' => route('estimates.store', $workspace->slug)])

    <section class="card" aria-labelledby="estimate-list">
        <h2 id="estimate-list" class="mb-2 text-lg font-semibold">Estimates</h2>
        <nav aria-label="Filter estimates" class="mb-3 flex flex-wrap gap-1 text-sm">
            @foreach (['' => 'All', 'draft' => 'Drafts', 'sent' => 'Sent', 'accepted' => 'Accepted', 'declined' => 'Declined', 'expired' => 'Expired'] as $value => $label)
                <a href="{{ route('estimates.index', [$workspace->slug] + ($value ? ['state' => $value] : [])) }}" class="rounded px-3 py-2 {{ (string) $state === $value ? 'bg-zinc-100 font-semibold dark:bg-zinc-700' : '' }}" @if ((string) $state === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        @if ($estimates->isEmpty())
            <p>No estimates here.</p>
        @else
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($estimates as $estimate)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-3">
                        <div class="min-w-0">
                            <a class="link" href="{{ route('documents.show', [$workspace->slug, $estimate->id]) }}">{{ $estimate->number ?? 'Draft #'.$estimate->id }}</a>
                            <span class="break-words text-sm text-zinc-700 dark:text-zinc-300">· {{ $estimate->customer_snapshot['name'] ?? '' }}</span>
                        </div>
                        <span class="text-sm">{{ $estimate->money($estimate->total_minor) }} · {{ $estimate->statusLabel($today) }}@if ($estimate->convertedInvoice) · invoiced @endif</span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $estimates->links() }}</div>
        @endif
    </section>
</x-layouts.app>
