<section class="card mb-6" aria-labelledby="totals">
    <h2 id="totals" class="mb-3 text-lg font-semibold">Totals</h2>
    <dl class="ml-auto grid max-w-sm grid-cols-2 gap-y-1 text-sm">
        <dt>Subtotal</dt><dd class="text-right">{{ $document->money($document->subtotal_minor) }}</dd>
        <dt>Discount</dt><dd class="text-right">−{{ $document->money($document->discount_minor) }}</dd>
        <dt>Tax</dt><dd class="text-right">{{ $document->money($document->tax_minor) }}</dd>
        <dt class="border-t border-zinc-300 pt-1 font-semibold dark:border-zinc-600">{{ $document->isCreditNote() ? 'Total credit' : 'Total' }} ({{ $document->currency }})</dt>
        <dd class="border-t border-zinc-300 pt-1 text-right font-semibold dark:border-zinc-600">{{ $document->money($document->total_minor) }}</dd>
    </dl>
</section>
