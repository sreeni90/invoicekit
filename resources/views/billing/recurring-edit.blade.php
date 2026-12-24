<x-layouts.app :title="$schedule->name">
    <p class="mb-4 text-sm"><a class="link" href="{{ route('recurring.index', $workspace->slug) }}">All recurring invoices</a></p>

    <section class="card mb-6" aria-labelledby="summary">
        <h2 id="summary" class="sr-only">Summary</h2>
        <dl class="grid gap-3 text-sm sm:grid-cols-4">
            <div><dt class="text-zinc-600 dark:text-zinc-400">Status</dt><dd class="font-semibold">{{ $schedule->statusLabel() }}</dd></div>
            <div class="min-w-0"><dt class="text-zinc-600 dark:text-zinc-400">Customer</dt><dd class="break-words">{{ $schedule->customer?->name }}</dd></div>
            <div><dt class="text-zinc-600 dark:text-zinc-400">Each invoice</dt><dd class="font-semibold">{{ $schedule->money($schedule->total_minor) }} {{ $schedule->currency }}</dd></div>
            <div><dt class="text-zinc-600 dark:text-zinc-400">How often</dt><dd>{{ $schedule->intervalLabel() }}</dd></div>
            <div><dt class="text-zinc-600 dark:text-zinc-400">Next invoice</dt><dd>{{ $schedule->next_on && ! $schedule->isPaused() ? $schedule->next_on->toFormattedDateString() : 'None' }}</dd></div>
            <div><dt class="text-zinc-600 dark:text-zinc-400">Made so far</dt><dd>{{ $schedule->generated_count }}@if ($schedule->max_count) of {{ $schedule->max_count }}@endif</dd></div>
            @if ($schedule->ends_on)
                <div><dt class="text-zinc-600 dark:text-zinc-400">Last period starts</dt><dd>{{ $schedule->ends_on->toFormattedDateString() }}</dd></div>
            @endif
            <div><dt class="text-zinc-600 dark:text-zinc-400">New invoices</dt><dd>{{ $schedule->mode === 'issue' ? 'Issued at once'.($schedule->email_customer ? ' and emailed' : '') : 'Drafts for review' }}</dd></div>
            @if ($schedule->pause_reason)
                <div class="sm:col-span-4"><dt class="text-zinc-600 dark:text-zinc-400">Paused because</dt><dd class="break-words">{{ $schedule->pause_reason }}</dd></div>
            @endif
        </dl>
        @if ($canManage && ! $schedule->isEnded())
            <form method="POST" action="{{ $schedule->isPaused() ? route('recurring.resume', [$workspace->slug, $schedule->id]) : route('recurring.pause', [$workspace->slug, $schedule->id]) }}" class="mt-4">
                @csrf
                <button class="{{ $schedule->isPaused() ? 'btn-primary' : 'btn-secondary' }}">{{ $schedule->isPaused() ? 'Resume' : 'Pause' }}</button>
                @if ($schedule->isPaused())
                    <span class="ml-2 text-sm text-zinc-700 dark:text-zinc-300">Periods that fell while it was paused are skipped.</span>
                @endif
            </form>
        @endif
    </section>

    @if ($canManage)
        @include('billing.partials.recurring-form', ['schedule' => $schedule])
    @else
        <section class="card mb-6" aria-labelledby="lines">
            <h2 id="lines" class="mb-3 text-lg font-semibold">Lines</h2>
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($schedule->lines as $line)
                    <li class="py-2 text-sm"><span class="break-words">{{ $line['description'] }}</span> · {{ $line['quantity'] }} × {{ $schedule->money($line['unit_minor']) }}</li>
                @endforeach
            </ul>
            <p class="mt-3 text-sm">A manager changes recurring invoices.</p>
        </section>
    @endif

    <section class="card mb-6" aria-labelledby="made">
        <h2 id="made" class="mb-2 text-lg font-semibold">Invoices made</h2>
        @if ($invoices->isEmpty())
            <p class="text-sm">None yet.</p>
        @else
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($invoices as $invoice)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-2 text-sm">
                        <a class="link" href="{{ route('documents.show', [$workspace->slug, $invoice->id]) }}">{{ $invoice->number ?? 'Draft #'.$invoice->id }}</a>
                        <span>Period from {{ $invoice->period_on->toFormattedDateString() }} · {{ $invoice->money($invoice->total_minor) }} · {{ $invoice->statusLabel($today) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layouts.app>
