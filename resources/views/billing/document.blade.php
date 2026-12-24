@php
    use App\Support\Billing\Money;
    use App\Support\Billing\Percent;
    $isEstimate = $document->isEstimate();
    $isCredit = $document->isCreditNote();
    $noun = strtolower($document->kindLabel());
    $party = $document->party_snapshot;
    $customer = $party['customer'] ?? $document->customer_snapshot;
    $status = $document->statusLabel($today);
@endphp
<x-layouts.app :title="$document->title()">
    <p class="mb-4 text-sm">
        <a class="link" href="{{ $isEstimate ? route('estimates.index', $workspace->slug) : route('invoices.index', [$workspace->slug] + ($isCredit ? ['status' => 'credit_notes'] : [])) }}">All {{ $noun }}s</a>
        @if ($document->sourceEstimate)
            · From estimate <a class="link" href="{{ route('documents.show', [$workspace->slug, $document->sourceEstimate->id]) }}">{{ $document->sourceEstimate->number }}</a>
        @endif
        @if ($document->creditedInvoice)
            · Credits invoice <a class="link" href="{{ route('documents.show', [$workspace->slug, $document->creditedInvoice->id]) }}">{{ $document->creditedInvoice->number }}</a>
        @endif
        @if ($document->recurringInvoice)
            · Made by the recurring invoice <a class="link" href="{{ route('recurring.edit', [$workspace->slug, $document->recurringInvoice->id]) }}">{{ $document->recurringInvoice->name }}</a>
        @endif
    </p>

    @if ($newLinkUrl)
        <div role="status" class="mb-4 rounded-md border border-indigo-300 bg-indigo-50 p-3 text-sm text-indigo-950 dark:border-indigo-700 dark:bg-indigo-950 dark:text-indigo-100">
            <label for="new-link-url" class="block font-semibold">Customer link (shown once)</label>
            <input id="new-link-url" class="field-input font-mono text-xs" readonly value="{{ $newLinkUrl }}">
        </div>
    @endif

    <section class="card mb-6" aria-labelledby="summary">
        <h2 id="summary" class="sr-only">Summary</h2>
        <dl class="grid gap-3 text-sm sm:grid-cols-4">
            <div><dt class="text-zinc-600 dark:text-zinc-400">Status</dt><dd class="font-semibold">{{ $status }}</dd></div>
            <div class="min-w-0"><dt class="text-zinc-600 dark:text-zinc-400">Customer</dt><dd class="break-words">{{ $customer['name'] ?? '' }}</dd></div>
            <div><dt class="text-zinc-600 dark:text-zinc-400">Total</dt><dd class="font-semibold">{{ $document->money($document->total_minor) }}</dd></div>
            @if ($document->isIssued())
                <div><dt class="text-zinc-600 dark:text-zinc-400">Open balance</dt><dd class="font-semibold">{{ $document->money($document->balanceMinor()) }}</dd></div>
                @if ($document->creditedMinor() > 0)
                    <div><dt class="text-zinc-600 dark:text-zinc-400">Credited</dt><dd>{{ $document->money($document->creditedMinor()) }}</dd></div>
                @endif
            @elseif ($isEstimate)
                <div><dt class="text-zinc-600 dark:text-zinc-400">Valid until</dt><dd>{{ $document->expires_on?->toFormattedDateString() ?? 'Not set' }}</dd></div>
            @endif
            @if ($document->issued_on)
                <div><dt class="text-zinc-600 dark:text-zinc-400">{{ $isEstimate ? 'Sent' : 'Issued' }}</dt><dd>{{ $document->issued_on->toFormattedDateString() }}</dd></div>
            @endif
            @if ($document->due_on)
                <div><dt class="text-zinc-600 dark:text-zinc-400">Due</dt><dd>{{ $document->due_on->toFormattedDateString() }}</dd></div>
            @endif
            @if ($document->period_on)
                <div class="sm:col-span-2"><dt class="text-zinc-600 dark:text-zinc-400">Period</dt><dd>{{ $document->period_on->toFormattedDateString() }} to {{ $document->period_ends_on?->toFormattedDateString() }}</dd></div>
            @endif
            @if ($document->responded_on)
                <div class="sm:col-span-2"><dt class="text-zinc-600 dark:text-zinc-400">Customer {{ $document->state }}</dt><dd class="break-words">{{ $document->responded_on->toFormattedDateString() }}@if ($document->response_note): {{ $document->response_note }}@endif</dd></div>
            @endif
            @if ($document->state === \App\Models\Document::VOID)
                <div class="sm:col-span-2"><dt class="text-zinc-600 dark:text-zinc-400">Voided</dt><dd class="break-words">{{ $document->voided_at->toFormattedDateString() }}: {{ $document->void_reason }}</dd></div>
            @endif
        </dl>
        @if ($document->isFrozen())
            <p class="mt-4"><a class="btn-secondary" href="{{ route('documents.pdf', [$workspace->slug, $document->id]) }}">Open PDF</a></p>
        @endif
    </section>

    @if ($document->isDraft())
        {{-- Draft editor. Amounts are recalculated on the server from these fields. --}}
        <form method="POST" action="{{ route('documents.update', [$workspace->slug, $document->id]) }}" class="card mb-6" aria-labelledby="editor">
            @csrf @method('PUT')
            <h2 id="editor" class="mb-1 text-lg font-semibold">Draft {{ $noun }}</h2>
            <p class="mb-4 break-words text-sm text-zinc-700 dark:text-zinc-300">Billed to <strong>{{ $customer['name'] ?? '' }}</strong>@if (! empty($customer['email'])), <span class="break-all">{{ $customer['email'] }}</span>@endif. Quantities are whole numbers; discount and tax are percentages of the line.</p>

            <div class="grid gap-x-4 sm:grid-cols-2">
                @if ($isEstimate)
                    <x-field name="expires_on" label="Valid until" type="date" :value="$document->expires_on?->toDateString()" required />
                @elseif ($document->isInvoice())
                    <x-field name="payment_days" label="Days to pay" type="number" min="0" max="365" :value="$document->payment_days" required help="The due date is set when the invoice is issued." />
                @endif
                @unless ($document->isCreditNote())
                    <x-currency-select :value="$document->currency" help="Line prices are kept as entered. Changing the currency does not convert them." />
                @endunless
            </div>

            <fieldset class="mb-4 min-w-0">
                <legend class="mb-2 font-semibold">Lines</legend>
                @include('billing.partials.line-rows', [
                    'rows' => $document->lines->map(fn ($l) => [
                        'product_id' => $l->product_id, 'description' => $l->description, 'quantity' => (string) $l->quantity,
                        'unit' => Money::decimal($l->unit_minor), 'discount' => Percent::format($l->discount_bps), 'tax' => Percent::format($l->tax_bps),
                        'total' => $document->money($l->total_minor),
                    ])->values()->all(),
                ])
                <p class="text-sm"><a class="link" href="{{ route('documents.show', [$workspace->slug, $document->id, 'rows' => min(20, $extraRows + 3)]) }}">Show more empty lines</a></p>
            </fieldset>

            <div class="mb-4">
                <label for="field-terms" class="block text-sm font-medium">Terms</label>
                <textarea id="field-terms" name="terms" rows="2" maxlength="2000" class="field-input" aria-describedby="field-terms-help">{{ old('terms', $document->terms) }}</textarea>
                <p id="field-terms-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">Printed on the document.</p>
            </div>
            <div class="mb-4">
                <label for="field-internal_note" class="block text-sm font-medium">Internal note</label>
                <textarea id="field-internal_note" name="internal_note" rows="2" maxlength="2000" class="field-input" aria-describedby="field-internal_note-help">{{ old('internal_note', $document->internal_note) }}</textarea>
                <p id="field-internal_note-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">Only your team sees this. It never appears on the PDF or the customer link.</p>
            </div>
            <button class="btn-primary">Save draft</button>
        </form>

        @include('billing.partials.totals')

        <div class="mb-6 grid gap-6 sm:grid-cols-2">
            @if ($products->isEmpty())
                <section class="card" aria-labelledby="catalog">
                    <h2 id="catalog" class="mb-1 text-lg font-semibold">Add from the catalog</h2>
                    <p class="text-sm text-zinc-700 dark:text-zinc-300">No active product is priced in {{ $document->currency }}. Add one on the <a class="link" href="{{ route('products.index', $workspace->slug) }}">Products</a> page, or type the line above.</p>
                </section>
            @else
                <form method="POST" action="{{ route('documents.lines.store', [$workspace->slug, $document->id]) }}" class="card">
                    @csrf
                    <h2 class="mb-3 text-lg font-semibold">Add from the catalog</h2>
                    <div class="mb-4">
                        <label for="catalog-product" class="block text-sm font-medium">Product</label>
                        <select id="catalog-product" name="product_id" class="field-input" required @if ($errors->catalog->has('product_id')) aria-invalid="true" aria-describedby="catalog-product-error" @endif>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }} · {{ Money::format($product->unit_minor, $document->currency) }}</option>
                            @endforeach
                        </select>
                        @if ($errors->catalog->has('product_id')) <p id="catalog-product-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $errors->catalog->first('product_id') }}</p> @endif
                    </div>
                    <x-field name="quantity" label="Quantity" id="catalog-quantity" type="number" min="1" max="100000" value="1" bag="catalog" required />
                    <button class="btn-secondary">Add line</button>
                </form>
            @endif
            <form method="POST" action="{{ route('documents.customer.refresh', [$workspace->slug, $document->id]) }}" class="card">
                @csrf
                <h2 class="mb-1 text-lg font-semibold">Customer details</h2>
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">The draft holds the details copied when it was created. Copy them again if the customer record changed.</p>
                <button class="btn-secondary">Copy current customer details</button>
            </form>
        </div>

        <section class="card mb-6" aria-labelledby="issue">
            <h2 id="issue" class="mb-1 text-lg font-semibold">{{ match (true) { $isEstimate => 'Send the estimate', $isCredit => 'Issue the credit note', default => 'Issue the invoice' } }}</h2>
            @if ($isCredit && $document->creditedInvoice)
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">Invoice {{ $document->creditedInvoice->number }} has {{ $document->creditedInvoice->money($document->creditedInvoice->balanceMinor()) }} open. A credit note can cover at most that. It lowers what the customer owes; money already paid is not refunded here.</p>
            @endif
            @if ($canManage)
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">{{ match (true) { $isEstimate => 'Gives the estimate its number and freezes it. Email it or share a link afterwards.', $isCredit => 'Gives the credit note its own number and freezes it. Save the draft first.', default => 'Gives the invoice its permanent number, sets the due date and freezes the business, customer and amounts. Save the draft first.' } }}</p>
                <form method="POST" action="{{ match (true) { $isEstimate => route('estimates.send', [$workspace->slug, $document->id]), $isCredit => route('credit-notes.issue', [$workspace->slug, $document->id]), default => route('invoices.issue', [$workspace->slug, $document->id]) } }}">
                    @csrf
                    <button class="btn-primary">{{ match (true) { $isEstimate => 'Mark as sent', $isCredit => 'Issue credit note', default => 'Issue invoice' } }}</button>
                </form>
            @else
                <p class="text-sm text-zinc-700 dark:text-zinc-300">A manager {{ match (true) { $isEstimate => 'sends estimates', $isCredit => 'issues credit notes', default => 'issues invoices' } }}. Save the draft when it is ready.</p>
            @endif
        </section>
    @else
        <section class="card mb-6" aria-labelledby="lines">
            <h2 id="lines" class="mb-3 text-lg font-semibold">Lines</h2>
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($document->lines as $line)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 py-2">
                        <div class="min-w-0">
                            <p class="break-words">{{ $line->description }}</p>
                            <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $line->quantity }} × {{ $document->money($line->unit_minor) }}@if ($line->discount_bps) · {{ Percent::format($line->discount_bps) }}% off @endif @if ($line->tax_bps) · {{ Percent::format($line->tax_bps) }}% tax @endif</p>
                        </div>
                        <span class="font-medium">{{ $document->money($line->total_minor) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
        @include('billing.partials.totals')
        @if ($document->internal_note)
            <section class="card mb-6" aria-labelledby="note">
                <h2 id="note" class="mb-1 text-lg font-semibold">Internal note</h2>
                <p class="whitespace-pre-line break-words text-sm">{{ $document->internal_note }}</p>
            </section>
        @endif
    @endif

    @if ($isEstimate && $document->state === \App\Models\Document::SENT && $canManage && ! $document->isExpired($today))
        <form method="POST" action="{{ route('estimates.respond', [$workspace->slug, $document->id]) }}" class="card mb-6">
            @csrf
            <h2 class="mb-1 text-lg font-semibold">Record the customer's answer</h2>
            <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">Record what the customer told you, with the date and a note.</p>
            <fieldset class="mb-4">
                <legend class="text-sm font-medium">Answer</legend>
                <label class="mt-1 flex items-center gap-2"><input type="radio" name="response" value="accept" @checked(old('response', 'accept') === 'accept')> Accepted</label>
                <label class="mt-1 flex items-center gap-2"><input type="radio" name="response" value="decline" @checked(old('response') === 'decline')> Declined</label>
            </fieldset>
            <x-field name="responded_on" label="Date of the answer" type="date" :value="$today" required />
            <x-field name="response_note" label="Note" maxlength="500" help="For example: accepted by email from the client." />
            <button class="btn-primary">Record answer</button>
        </form>
    @endif

    @if ($isEstimate && $document->state === \App\Models\Document::ACCEPTED)
        <section class="card mb-6" aria-labelledby="convert">
            <h2 id="convert" class="mb-1 text-lg font-semibold">Invoice</h2>
            @if ($document->convertedInvoice)
                <p class="text-sm">Converted to <a class="link" href="{{ route('documents.show', [$workspace->slug, $document->convertedInvoice->id]) }}">{{ $document->convertedInvoice->number ?? 'invoice draft #'.$document->convertedInvoice->id }}</a>. An estimate converts only once.</p>
            @elseif ($canManage)
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">Creates an invoice draft with the same customer and lines. Converting again opens the same draft.</p>
                <form method="POST" action="{{ route('estimates.convert', [$workspace->slug, $document->id]) }}">@csrf<button class="btn-primary">Convert to invoice</button></form>
            @else
                <p class="text-sm">A manager converts accepted estimates to invoices.</p>
            @endif
        </section>
    @endif

    @if ($document->isInvoice() && $document->isFrozen())
        <section class="card mb-6" aria-labelledby="payments">
            <h2 id="payments" class="mb-3 text-lg font-semibold">Payments</h2>
            @if ($document->payments->isEmpty())
                <p class="text-sm">No payments recorded.</p>
            @else
                <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($document->payments as $payment)
                        <li class="flex flex-wrap items-baseline justify-between gap-2 py-2 text-sm">
                            <span class="min-w-0 break-words">{{ $payment->paid_on->toFormattedDateString() }}@if ($payment->reference) · {{ $payment->reference }}@endif · recorded by {{ $payment->recorder?->name ?? 'a former member' }}</span>
                            <span class="font-medium">{{ $document->money($payment->amount_minor) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="mt-3 text-sm">Paid {{ $document->money($document->paidMinor()) }}@if ($document->creditedMinor() > 0), credited {{ $document->money($document->creditedMinor()) }},@endif of {{ $document->money($document->total_minor) }}. Open balance <strong>{{ $document->money($document->balanceMinor()) }}</strong>.</p>

            @if ($canManage && $document->isIssued() && $document->balanceMinor() > 0)
                <form method="POST" action="{{ route('invoices.payments.store', [$workspace->slug, $document->id]) }}" class="mt-4 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    @csrf
                    <h3 class="mb-3 font-semibold">Record a payment</h3>
                    <input type="hidden" name="request_key" value="{{ $errors->payment->any() ? old('request_key', $requestKey) : $requestKey }}">
                    <div class="grid gap-x-4 sm:grid-cols-3">
                        <x-field name="amount" label="Amount ({{ $document->currency }})" id="payment-amount" bag="payment" inputmode="decimal" required :value="Money::decimal($document->balanceMinor())" />
                        <x-field name="paid_on" label="Paid on" id="payment-date" type="date" bag="payment" required :value="$today" />
                        <x-field name="reference" label="Reference" id="payment-reference" bag="payment" maxlength="120" help="Bank transfer id, cheque number…" />
                    </div>
                    <button class="btn-primary">Record payment</button>
                </form>
            @endif
        </section>

        <section class="card mb-6" aria-labelledby="credit-notes">
            <h2 id="credit-notes" class="mb-1 text-lg font-semibold">Credit notes</h2>
            @if ($document->creditNotes->isEmpty())
                <p class="mb-3 text-sm">No credit notes.</p>
            @else
                <ul class="mb-3 divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($document->creditNotes as $note)
                        <li class="flex flex-wrap items-baseline justify-between gap-2 py-2 text-sm">
                            <a class="link" href="{{ route('documents.show', [$workspace->slug, $note->id]) }}">{{ $note->number ?? 'Draft credit note #'.$note->id }}</a>
                            <span>{{ $note->money($note->total_minor) }} · {{ ucfirst($note->state) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($document->isIssued() && $document->balanceMinor() > 0)
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">A credit note lowers what the customer owes on this invoice, for example for a returned item or a price agreed after issue. It has its own number. The invoice itself never changes.</p>
                <form method="POST" action="{{ route('invoices.credit-notes.store', [$workspace->slug, $document->id]) }}">
                    @csrf
                    <button class="btn-secondary">Write a credit note</button>
                </form>
            @endif
        </section>

        @if ($canManage && ! $document->recurring_invoice_id && $document->state !== \App\Models\Document::VOID)
            <form method="POST" action="{{ route('invoices.repeat', [$workspace->slug, $document->id]) }}" class="card mb-6">
                @csrf
                <h2 class="mb-1 text-lg font-semibold">Repeat this invoice</h2>
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">Makes a paused monthly schedule with these lines, starting a month after this invoice. Nothing is made until you check it and resume it.</p>
                <button class="btn-secondary">Repeat monthly</button>
            </form>
        @endif

        @if ($canManage && $document->isIssued() && $document->payments->isEmpty() && $document->creditNotes->where('state', \App\Models\Document::ISSUED)->isEmpty())
            <form method="POST" action="{{ route('invoices.void', [$workspace->slug, $document->id]) }}" class="card mb-6">
                @csrf
                <h2 class="mb-1 text-lg font-semibold">Void this invoice</h2>
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">For an unpaid invoice issued by mistake. The number stays used and is never given to another invoice. Check your local rules before voiding.</p>
                <x-field name="reason" label="Reason" id="void-reason" bag="void" required maxlength="500" />
                <button class="btn-danger">Void invoice</button>
            </form>
        @endif
    @endif

    @if ($document->isFrozen() && $document->state !== \App\Models\Document::VOID && $canManage)
        <div class="mb-6 grid gap-6 sm:grid-cols-2">
            <form method="POST" action="{{ route('documents.email', [$workspace->slug, $document->id]) }}" class="card">
                @csrf
                <h2 class="mb-1 text-lg font-semibold">Email the PDF</h2>
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">Sending again uses the same number and the same frozen details.</p>
                <input type="hidden" name="request_key" value="{{ $requestKey }}">
                <x-field name="recipient" label="Send to" id="email-recipient" type="email" bag="email" required maxlength="254" :value="$customer['email'] ?? ''" />
                <button class="btn-primary">Email {{ $noun }}</button>
                @if ($deliveries->isNotEmpty())
                    <h3 class="mb-1 mt-4 text-sm font-semibold">Recent emails</h3>
                    <ul class="text-sm">
                        @foreach ($deliveries as $delivery)
                            <li class="break-all">{{ $delivery->recipient }} · {{ ucfirst($delivery->state) }} · {{ $delivery->created_at->toDayDateTimeString() }} UTC</li>
                        @endforeach
                    </ul>
                @endif
            </form>
            @if ($deliveries->contains(fn ($d) => $d->isOutstanding() && $d->state !== \App\Models\Delivery::SENDING))
                {{-- Kept apart from the email form: forms cannot be nested. --}}
                <section class="card" aria-labelledby="waiting">
                    <h2 id="waiting" class="mb-2 text-lg font-semibold">Emails waiting</h2>
                    @foreach ($deliveries->filter(fn ($d) => $d->isOutstanding() && $d->state !== \App\Models\Delivery::SENDING) as $delivery)
                        <form method="POST" action="{{ route('deliveries.retry', [$workspace->slug, $delivery->id]) }}" class="mb-2 flex flex-wrap items-center gap-2 text-sm">
                            @csrf
                            <span class="break-all">{{ $delivery->recipient }}: {{ $delivery->state }}</span>
                            <button class="btn-secondary">Retry now</button>
                        </form>
                    @endforeach
                </section>
            @endif

            <section class="card" aria-labelledby="links">
                <h2 id="links" class="mb-1 text-lg font-semibold">Customer links</h2>
                <p class="mb-3 text-sm text-zinc-700 dark:text-zinc-300">A read-only page with this {{ $noun }} and its PDF. Anyone with the link can open it until it expires or you revoke it.</p>
                <form method="POST" action="{{ route('documents.links.store', [$workspace->slug, $document->id]) }}">
                    @csrf
                    <x-field name="days" label="Expires after (days)" id="link-days" type="number" min="1" max="90" value="30" bag="link" required />
                    <button class="btn-secondary">Create link</button>
                </form>
                @if ($document->links->isNotEmpty())
                    <ul class="mt-4 divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
                        @foreach ($document->links as $link)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span>Link {{ $link->id }}: {{ $link->stateLabel() }}@if ($link->last_viewed_at) · last opened {{ $link->last_viewed_at->toDayDateTimeString() }} UTC @endif</span>
                                @if ($link->isUsable())
                                    <form method="POST" action="{{ route('documents.links.destroy', [$workspace->slug, $document->id, $link->id]) }}">
                                        @csrf @method('DELETE')
                                        <button class="btn-secondary">Revoke link {{ $link->id }}</button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    @endif
</x-layouts.app>
