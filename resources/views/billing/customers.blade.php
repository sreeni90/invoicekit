<x-layouts.app title="Customers">
    @unless ($archived)
        <form method="POST" action="{{ route('customers.store', $workspace->slug) }}" class="card mb-6">
            @csrf
            <h2 class="mb-4 text-lg font-semibold">Add a customer</h2>
            <div class="grid gap-x-4 sm:grid-cols-2">
                <x-field name="name" label="Billing name" id="new-customer-name" bag="newCustomer" required maxlength="160" />
                <x-field name="email" label="Billing email" id="new-customer-email" type="email" bag="newCustomer" maxlength="254" />
                <x-currency-select id="new-customer-currency" bag="newCustomer" label="Billing currency" :empty-label="'Workspace default ('.$defaultCurrency.')'" help="New drafts for this customer start in this currency." />
            </div>
            @php($addressError = $errors->newCustomer->first('address'))
            <div class="mb-4">
                <label for="new-customer-address" class="block text-sm font-medium">Billing address</label>
                <textarea id="new-customer-address" name="address" rows="3" maxlength="1000" class="field-input" @if ($addressError) aria-invalid="true" aria-describedby="new-customer-address-error" @endif>{{ $errors->newCustomer->any() ? old('address') : '' }}</textarea>
                @if ($addressError) <p id="new-customer-address-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $addressError }}</p> @endif
            </div>
            <button class="btn-primary">Add customer</button>
        </form>
    @endunless

    <section class="card" aria-labelledby="customer-list">
        <h2 id="customer-list" class="mb-2 text-lg font-semibold">{{ $archived ? 'Archived customers' : 'Customers' }}</h2>
        @include('billing.partials.archive-toggle', ['noun' => 'customers', 'route' => route('customers.index', $workspace->slug)])
        @if ($customers->isEmpty())
            <p>No customers here yet.</p>
        @else
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($customers as $customer)
                    <li class="py-3">
                        <a class="link break-words" href="{{ route('customers.edit', [$workspace->slug, $customer->id]) }}">{{ $customer->name }}</a>
                        @if ($customer->email || $customer->currency)<p class="break-all text-sm text-zinc-600 dark:text-zinc-400">{{ $customer->email }}@if ($customer->email && $customer->currency) · @endif{{ $customer->currency ? 'Billed in '.$customer->currency : '' }}</p>@endif
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $customers->links() }}</div>
        @endif
    </section>
</x-layouts.app>
