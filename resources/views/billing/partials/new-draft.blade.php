{{-- $kind: estimate or invoice; $action: form URL --}}
<section class="card mb-6" aria-labelledby="new-draft">
    <h2 id="new-draft" class="mb-1 text-lg font-semibold">New {{ $kind }}</h2>
    @if ($customers->isEmpty())
        <p class="text-sm">Add a customer first. <a class="link" href="{{ route('customers.index', $workspace->slug) }}">Add a customer</a></p>
    @else
        <p class="mb-4 text-sm text-zinc-700 dark:text-zinc-300">The draft copies the customer's details and the product's current price, in the customer's billing currency unless you choose another. You can add more lines next.</p>
        @php($bag = $errors->newDraft)
        <form method="POST" action="{{ $action }}" class="grid gap-x-4 sm:grid-cols-2">
            @csrf
            <div class="mb-4">
                <label for="new-draft-customer" class="block text-sm font-medium">Customer</label>
                <select id="new-draft-customer" name="customer_id" class="field-input" required @if ($bag->has('customer_id')) aria-invalid="true" aria-describedby="new-draft-customer-error" @endif>
                    <option value="">Choose a customer</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}" @selected($bag->any() && old('customer_id') == $customer->id)>{{ $customer->name }}</option>
                    @endforeach
                </select>
                @if ($bag->has('customer_id')) <p id="new-draft-customer-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $bag->first('customer_id') }}</p> @endif
            </div>
            <div class="mb-4">
                <label for="new-draft-product" class="block text-sm font-medium">First line from the catalog (optional)</label>
                <select id="new-draft-product" name="product_id" class="field-input" @if ($bag->has('product_id')) aria-invalid="true" aria-describedby="new-draft-product-error" @endif>
                    <option value="">No line yet</option>
                    @foreach ($products as $product)
                        <option value="{{ $product->id }}" @selected($bag->any() && old('product_id') == $product->id)>{{ $product->name }} ({{ $product->currency }})</option>
                    @endforeach
                </select>
                @if ($bag->has('product_id')) <p id="new-draft-product-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $bag->first('product_id') }}</p> @endif
            </div>
            <x-field name="quantity" label="Quantity" id="new-draft-quantity" type="number" min="1" max="100000" value="1" bag="newDraft" />
            <x-currency-select id="new-draft-currency" bag="newDraft" empty-label="The customer's billing currency" help="The default is {{ $defaultCurrency }} unless the customer has its own." />
            @if ($kind === 'estimate')
                <x-field name="expires_on" label="Valid until (optional)" id="new-draft-expires" type="date" bag="newDraft" help="Leave empty to use the default from Billing settings." />
            @endif
            <div><button class="btn-primary">Create draft {{ $kind }}</button></div>
        </form>
    @endif
</section>
