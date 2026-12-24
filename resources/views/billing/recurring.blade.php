<x-layouts.app title="Recurring invoices">
    @if (! $schedulerRunning && $canManage)
        <div role="status" class="mb-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
            Scheduled tasks are not running on this server. Due invoices are made when someone opens Invoices or this page, or when you press Make due invoices now.
        </div>
    @endif

    <section class="card mb-6" aria-labelledby="schedule-list">
        <h2 id="schedule-list" class="mb-2 text-lg font-semibold">Recurring invoices</h2>
        @if ($schedules->isEmpty())
            <p class="text-sm">No recurring invoices yet. Create one below, or open an invoice and choose Repeat monthly.</p>
        @else
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($schedules as $schedule)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-3">
                        <div class="min-w-0">
                            <a class="link break-words" href="{{ route('recurring.edit', [$workspace->slug, $schedule->id]) }}">{{ $schedule->name }}</a>
                            <p class="break-words text-sm text-zinc-600 dark:text-zinc-400">{{ $schedule->customer?->name }} · {{ $schedule->intervalLabel() }} · {{ $schedule->mode === 'issue' ? 'issued at once' : 'draft for review' }}</p>
                        </div>
                        <span class="text-sm">
                            {{ $schedule->money($schedule->total_minor) }} {{ $schedule->currency }}
                            · {{ $schedule->statusLabel() }}
                            @if ($schedule->next_on && ! $schedule->isPaused()) · next {{ $schedule->next_on->toFormattedDateString() }} @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $schedules->links() }}</div>
        @endif
        @if ($canManage)
            <form method="POST" action="{{ route('recurring.run', $workspace->slug) }}" class="mt-4">
                @csrf
                <button class="btn-secondary">Make due invoices now</button>
            </form>
        @endif
    </section>

    @if ($canManage)
        @if ($customers->isEmpty())
            <p class="card">Add a customer first. <a class="link" href="{{ route('customers.index', $workspace->slug) }}">Add a customer</a></p>
        @else
            @include('billing.partials.recurring-form', ['schedule' => null])
        @endif
    @else
        <p class="card text-sm">A manager creates and changes recurring invoices.</p>
    @endif
</x-layouts.app>
