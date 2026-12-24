{{-- Create or edit a recurring invoice. $schedule is null when creating. --}}
@php
    use App\Support\Billing\Money;
    use App\Support\Billing\Percent;
    $s = $schedule;
    $old = fn ($key, $default = null) => $errors->any() ? old($key, $default) : $default;
    $nextDefault = $s ? ($s->next_on?->toDateString() ?? max($s->occurrence($s->next_index)->toDateString(), $today)) : $today;
@endphp
<form method="POST" action="{{ $s ? route('recurring.update', [$workspace->slug, $s->id]) : route('recurring.store', $workspace->slug) }}" class="card mb-6" aria-labelledby="recurring-form">
    @csrf
    @if ($s) @method('PUT') @endif
    <h2 id="recurring-form" class="mb-1 text-lg font-semibold">{{ $s ? 'Schedule and lines' : 'New recurring invoice' }}</h2>
    <p class="mb-4 text-sm text-zinc-700 dark:text-zinc-300">Each period makes one invoice with these lines and the customer's details as they are on that day. Changing the schedule never changes invoices already made.</p>

    <div class="grid gap-x-4 sm:grid-cols-2">
        <x-field name="name" label="Name" :value="$s?->name" required maxlength="160" help="For your team, for example Monthly retainer." />
        <div class="mb-4">
            <label for="field-customer_id" class="block text-sm font-medium">Customer</label>
            <select id="field-customer_id" name="customer_id" class="field-input" required @error('customer_id') aria-invalid="true" aria-describedby="field-customer_id-error" @enderror>
                <option value="">Choose a customer</option>
                @foreach ($customers as $customer)
                    <option value="{{ $customer->id }}" @selected((string) $old('customer_id', $s?->customer_id) === (string) $customer->id)>{{ $customer->name }}@if ($customer->currency) ({{ $customer->currency }})@endif</option>
                @endforeach
                @if ($s && $s->customer && $s->customer->isArchived())
                    <option value="{{ $s->customer->id }}" selected disabled>{{ $s->customer->name }} (archived)</option>
                @endif
            </select>
            @error('customer_id') <p id="field-customer_id-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
        </div>
        <x-currency-select :value="$s?->currency" empty-label="The customer's billing currency" help="Prices on the lines are in this currency. They are never converted." />
        <x-field name="payment_days" label="Days to pay" type="number" min="0" max="365" :value="$s?->payment_days ?? $paymentDays" required />
    </div>

    <fieldset class="mb-4">
        <legend class="mb-2 font-semibold">How often</legend>
        <div class="grid gap-x-4 sm:grid-cols-2">
            <x-field name="interval_count" label="Every" type="number" min="1" max="12" :value="$s?->interval_count ?? 1" required />
            <div class="mb-4">
                <label for="field-interval_unit" class="block text-sm font-medium">Period</label>
                <select id="field-interval_unit" name="interval_unit" class="field-input">
                    @foreach ($units as $value => $label)
                        <option value="{{ $value }}" @selected($old('interval_unit', $s?->interval_unit ?? 'month') === $value)>{{ ucfirst($label) }}s</option>
                    @endforeach
                </select>
            </div>
            <x-field name="next_on" :label="$s ? 'Next invoice on' : 'First invoice on'" type="date" :value="$nextDefault" required help="Later invoices fall on the same day of the week, month or year. In a shorter month the last day is used." />
            <x-field name="ends_on" label="Last period starts on (optional)" type="date" :value="$s?->ends_on?->toDateString()" />
            <x-field name="max_count" label="Stop after this many invoices (optional)" type="number" min="1" max="999" :value="$s?->max_count" />
        </div>
    </fieldset>

    <fieldset class="mb-4">
        <legend class="mb-2 font-semibold">When an invoice is made</legend>
        @php($mode = $old('mode', $s?->mode ?? 'draft'))
        <label class="mt-1 flex items-start gap-2"><input type="radio" name="mode" value="draft" class="mt-1" @checked($mode === 'draft')> <span>Leave a draft for a manager to check and issue</span></label>
        <label class="mt-1 flex items-start gap-2"><input type="radio" name="mode" value="issue" class="mt-1" @checked($mode === 'issue')> <span>Issue it at once with the next invoice number</span></label>
        <label class="mt-3 flex items-start gap-2"><input type="checkbox" name="email_customer" value="1" class="mt-1" @checked($errors->any() ? (bool) old('email_customer') : (bool) $s?->email_customer)> <span>Email the PDF to the customer's billing email when it is issued at once</span></label>
    </fieldset>

    <fieldset class="mb-4 min-w-0">
        <legend class="mb-2 font-semibold">Lines</legend>
        @include('billing.partials.line-rows', [
            'rows' => collect($s?->lines ?? [])->map(fn ($l) => [
                'product_id' => $l['product_id'] ?? null, 'description' => $l['description'], 'quantity' => (string) $l['quantity'],
                'unit' => Money::decimal($l['unit_minor']), 'discount' => Percent::format($l['discount_bps']), 'tax' => Percent::format($l['tax_bps']),
            ])->values()->all(),
        ])
        <p class="text-sm"><a class="link" href="{{ ($s ? route('recurring.edit', [$workspace->slug, $s->id, 'rows' => min(20, $extraRows + 3)]) : route('recurring.index', [$workspace->slug, 'rows' => min(20, $extraRows + 3)])).'#recurring-form' }}">Show more empty lines</a></p>
    </fieldset>

    <div class="mb-4">
        <label for="field-terms" class="block text-sm font-medium">Terms</label>
        <textarea id="field-terms" name="terms" rows="2" maxlength="2000" class="field-input">{{ $old('terms', $s?->terms ?? $defaultTerms) }}</textarea>
    </div>
    <div class="mb-4">
        <label for="field-internal_note" class="block text-sm font-medium">Internal note</label>
        <textarea id="field-internal_note" name="internal_note" rows="2" maxlength="2000" class="field-input" aria-describedby="field-internal_note-help">{{ $old('internal_note', $s?->internal_note) }}</textarea>
        <p id="field-internal_note-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">Copied to each invoice for your team only.</p>
    </div>
    <button class="btn-primary">{{ $s ? 'Save recurring invoice' : 'Create recurring invoice' }}</button>
</form>
