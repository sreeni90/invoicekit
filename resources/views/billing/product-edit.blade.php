<x-layouts.app :title="$product->name">
    <p class="mb-4"><a class="link" href="{{ route('products.index', $workspace->slug) }}">All products</a></p>
    <form method="POST" action="{{ route('products.update', [$workspace->slug, $product->id]) }}" class="card mb-6">
        @csrf @method('PUT')
        <h2 class="mb-1 text-lg font-semibold">Product details</h2>
        <p class="mb-4 text-sm text-zinc-700 dark:text-zinc-300">Existing lines keep the price they were added with. Changing the currency does not convert the price.</p>
        <div class="grid gap-x-4 sm:grid-cols-4">
            <x-field name="name" label="Name" :value="$product->name" required maxlength="160" />
            <x-field name="unit_price" label="Unit price" :value="\App\Support\Billing\Money::decimal($product->unit_minor)" inputmode="decimal" required />
            <x-currency-select :value="$product->currency" />
            <x-field name="tax_rate" label="Tax rate (%)" :value="\App\Support\Billing\Percent::format($product->tax_bps)" inputmode="decimal" />
        </div>
        <button class="btn-primary">Save product</button>
    </form>
    @if ($canManage)
        <form method="POST" action="{{ route('products.archive', [$workspace->slug, $product->id]) }}" class="card">
            @csrf
            @if ($product->isArchived())
                <input type="hidden" name="restore" value="1">
                <p class="mb-3 text-sm">This product is archived and hidden from new lines.</p>
                <button class="btn-secondary">Restore product</button>
            @else
                <p class="mb-3 text-sm">Archiving hides the product from new lines. Lines that already use it are kept.</p>
                <button class="btn-secondary">Archive product</button>
            @endif
        </form>
    @endif
</x-layouts.app>
