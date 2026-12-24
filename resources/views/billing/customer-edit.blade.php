<x-layouts.app :title="$customer->name">
    <p class="mb-4"><a class="link" href="{{ route('customers.index', $workspace->slug) }}">All customers</a></p>
    <form method="POST" action="{{ route('customers.update', [$workspace->slug, $customer->id]) }}" class="card mb-6">
        @csrf @method('PUT')
        <h2 class="mb-1 text-lg font-semibold">Customer details</h2>
        <p class="mb-4 text-sm text-zinc-700 dark:text-zinc-300">Sent and issued documents keep the details they were sent with.</p>
        <div class="grid gap-x-4 sm:grid-cols-2">
            <x-field name="name" label="Billing name" :value="$customer->name" required maxlength="160" />
            <x-field name="email" label="Billing email" type="email" :value="$customer->email" maxlength="254" />
            <x-currency-select label="Billing currency" :value="$customer->currency" :empty-label="'Workspace default ('.$defaultCurrency.')'" help="New drafts and recurring invoices for this customer start in this currency. Existing documents keep theirs." />
        </div>
        <div class="mb-4">
            <label for="field-address" class="block text-sm font-medium">Billing address</label>
            <textarea id="field-address" name="address" rows="3" maxlength="1000" class="field-input" @error('address') aria-invalid="true" aria-describedby="field-address-error" @enderror>{{ old('address', $customer->address) }}</textarea>
            @error('address') <p id="field-address-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
        </div>
        <button class="btn-primary">Save customer</button>
    </form>
    @if ($canManage)
        <form method="POST" action="{{ route('customers.archive', [$workspace->slug, $customer->id]) }}" class="card">
            @csrf
            @if ($customer->isArchived())
                <input type="hidden" name="restore" value="1">
                <p class="mb-3 text-sm">This customer is archived and hidden from new drafts.</p>
                <button class="btn-secondary">Restore customer</button>
            @else
                <p class="mb-3 text-sm">Archiving hides the customer from new drafts. Their documents and payments are kept.</p>
                <button class="btn-secondary">Archive customer</button>
            @endif
        </form>
    @endif
</x-layouts.app>
