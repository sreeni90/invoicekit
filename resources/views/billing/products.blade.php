<x-layouts.app title="Products">
    @unless ($archived)
        <form method="POST" action="{{ route('products.store', $workspace->slug) }}" class="card mb-6">
            @csrf
            <h2 class="mb-1 text-lg font-semibold">Add a product or service</h2>
            <p class="mb-4 text-sm text-zinc-700 dark:text-zinc-300">Each product has one price in one currency. A document offers the products priced in its own currency. A line copies the price when it is added, so later changes do not reach existing documents.</p>
            <div class="grid gap-x-4 sm:grid-cols-4">
                <x-field name="name" label="Name" id="new-product-name" bag="newProduct" required maxlength="160" />
                <x-field name="unit_price" label="Unit price" id="new-product-price" bag="newProduct" inputmode="decimal" required placeholder="125.00" />
                <x-currency-select id="new-product-currency" bag="newProduct" :value="$currency" />
                <x-field name="tax_rate" label="Tax rate (%)" id="new-product-tax" bag="newProduct" inputmode="decimal" placeholder="0" />
            </div>
            <button class="btn-primary">Add product</button>
        </form>
    @endunless

    <section class="card" aria-labelledby="product-list">
        <h2 id="product-list" class="mb-2 text-lg font-semibold">{{ $archived ? 'Archived products' : 'Catalog' }}</h2>
        @include('billing.partials.archive-toggle', ['noun' => 'products', 'route' => route('products.index', $workspace->slug)])
        @if ($products->isEmpty())
            <p>No products here yet.</p>
        @else
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($products as $product)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-3">
                        <a class="link break-words" href="{{ route('products.edit', [$workspace->slug, $product->id]) }}">{{ $product->name }}</a>
                        <span class="text-sm text-zinc-700 dark:text-zinc-300">{{ \App\Support\Billing\Money::format($product->unit_minor, $product->currency) }} {{ $product->currency }}@if ($product->tax_bps) · tax {{ \App\Support\Billing\Percent::format($product->tax_bps) }}%@endif</span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $products->links() }}</div>
        @endif
    </section>
</x-layouts.app>
