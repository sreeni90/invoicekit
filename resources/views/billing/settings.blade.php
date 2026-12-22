<x-layouts.app title="Billing settings">
    <p class="mb-4 text-zinc-700 dark:text-zinc-300">These details are copied into new drafts and frozen on every estimate you send and every invoice you issue. Changing them later never alters a document that has already gone out.</p>

    @if ($canManage)
        <form method="POST" action="{{ route('billing.settings.update', $workspace->slug) }}" enctype="multipart/form-data" class="card">
            @csrf @method('PUT')
            <h2 class="mb-4 text-lg font-semibold">Business identity</h2>
            <div class="grid gap-x-4 sm:grid-cols-2">
                <x-field name="business_name" label="Business name" :value="$profile->business_name" required maxlength="160" />
                <x-field name="email" label="Billing email" type="email" :value="$profile->email" maxlength="254" help="Customers reply to this address." />
                <x-field name="tax_id" label="Tax or registration number" :value="$profile->tax_id" maxlength="64" />
                <div class="mb-4">
                    <label for="field-currency" class="block text-sm font-medium">Currency</label>
                    <select id="field-currency" name="currency" class="field-input" aria-describedby="field-currency-help">
                        @foreach ($currencies as $code)
                            <option value="{{ $code }}" @selected(old('currency', $profile->currency) === $code)>{{ $code }}</option>
                        @endforeach
                    </select>
                    <p id="field-currency-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">One currency with two decimals. Existing documents keep theirs.</p>
                </div>
            </div>
            <div class="mb-4">
                <label for="field-address" class="block text-sm font-medium">Business address</label>
                <textarea id="field-address" name="address" rows="3" maxlength="1000" class="field-input" @error('address') aria-invalid="true" aria-describedby="field-address-error" @enderror>{{ old('address', $profile->address) }}</textarea>
                @error('address') <p id="field-address-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
            </div>
            <div class="mb-4">
                <label for="field-logo" class="block text-sm font-medium">Logo</label>
                <input id="field-logo" name="logo" type="file" accept=".png,.jpg,.jpeg" class="field-input" aria-describedby="field-logo-help{{ $errors->has('logo') ? ' field-logo-error' : '' }}" @error('logo') aria-invalid="true" @enderror>
                <p id="field-logo-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">PNG or JPEG, at most 512 KB and 2000 × 2000 pixels. Printed on PDFs; never loaded from another site.</p>
                @error('logo') <p id="field-logo-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
                @if ($profile->logo_path)
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        <img src="{{ route('billing.logo', $workspace->slug) }}" alt="Current logo" class="max-h-16 max-w-48">
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="remove_logo" value="1"> Remove the logo from new documents</label>
                    </div>
                @endif
            </div>

            <h2 class="mb-4 mt-6 text-lg font-semibold">Numbering and defaults</h2>
            <div class="grid gap-x-4 sm:grid-cols-2">
                <x-field name="invoice_prefix" label="Invoice number prefix" :value="$profile->invoice_prefix" required maxlength="12" help="For example INV- gives INV-0001. Numbers are never reused." />
                <x-field name="estimate_prefix" label="Estimate number prefix" :value="$profile->estimate_prefix" required maxlength="12" />
                <x-field name="payment_days" label="Days to pay an invoice" type="number" min="0" max="365" :value="$profile->payment_days" required help="The due date is the issue date plus this many days." />
                <x-field name="estimate_days" label="Days an estimate stays valid" type="number" min="1" max="365" :value="$profile->estimate_days" required />
            </div>
            <div class="mb-4">
                <label for="field-default_terms" class="block text-sm font-medium">Default terms</label>
                <textarea id="field-default_terms" name="default_terms" rows="3" maxlength="2000" class="field-input" aria-describedby="field-default_terms-help">{{ old('default_terms', $profile->default_terms) }}</textarea>
                <p id="field-default_terms-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">Printed under the totals, for example how to pay. Copied into each new draft.</p>
            </div>
            <button class="btn-primary">Save billing settings</button>
        </form>
    @else
        <section class="card" aria-labelledby="identity">
            <h2 id="identity" class="mb-2 text-lg font-semibold">Business identity</h2>
            <dl class="grid gap-2 text-sm sm:grid-cols-2">
                <div><dt class="text-zinc-600 dark:text-zinc-400">Business name</dt><dd class="break-words">{{ $profile->business_name }}</dd></div>
                <div><dt class="text-zinc-600 dark:text-zinc-400">Currency</dt><dd>{{ $profile->currency }}</dd></div>
                <div><dt class="text-zinc-600 dark:text-zinc-400">Invoice numbers</dt><dd>{{ $profile->invoice_prefix }}0001</dd></div>
                <div><dt class="text-zinc-600 dark:text-zinc-400">Days to pay</dt><dd>{{ $profile->payment_days }}</dd></div>
            </dl>
            <p class="mt-3 text-sm text-zinc-700 dark:text-zinc-300">A manager can change these settings.</p>
        </section>
    @endif
</x-layouts.app>
