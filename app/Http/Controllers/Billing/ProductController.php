<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SaveCatalogEntry;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\BillingProfile;
use App\Support\Billing\Money;
use App\Support\Billing\Percent;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(Request $request, CurrentWorkspace $current): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $archived = $request->boolean('archived');

        return view('billing.products', [
            'workspace' => $workspace,
            'archived' => $archived,
            'currency' => BillingProfile::for($workspace)->currency,
            'currencies' => array_keys(Money::CURRENCIES),
            'products' => $workspace->products()->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))->orderBy('name')->paginate(50)->withQueryString(),
        ]);
    }

    public function store(Request $request, CurrentWorkspace $current, SaveCatalogEntry $save): RedirectResponse
    {
        $this->authorize('billing.prepare', $current->workspace);
        $product = $save->product($request->user(), $current->workspace, $this->validated($request, 'newProduct'));

        return redirect()->route('products.index', $current->workspace->slug)->with('status', 'Product '.$product->name.' added.')->setStatusCode(303);
    }

    public function edit(CurrentWorkspace $current, int $product): View
    {
        $this->authorize('billing.prepare', $current->workspace);

        return view('billing.product-edit', [
            'workspace' => $current->workspace,
            'product' => $current->workspace->products()->findOrFail($product),
            'currency' => BillingProfile::for($current->workspace)->currency,
            'currencies' => array_keys(Money::CURRENCIES),
            'canManage' => $current->role->atLeast(Role::Manager),
        ]);
    }

    public function update(Request $request, CurrentWorkspace $current, SaveCatalogEntry $save, int $product): RedirectResponse
    {
        $this->authorize('billing.prepare', $current->workspace);
        $product = $current->workspace->products()->findOrFail($product);
        $save->product($request->user(), $current->workspace, $this->validated($request), $product);

        return redirect()->route('products.edit', [$current->workspace->slug, $product->id])->with('status', 'Product saved. New lines use the new price; existing lines keep theirs.')->setStatusCode(303);
    }

    public function archive(Request $request, CurrentWorkspace $current, SaveCatalogEntry $save, int $product): RedirectResponse
    {
        $this->authorize('billing.manage', $current->workspace);
        $product = $current->workspace->products()->findOrFail($product);
        $restore = $request->boolean('restore');
        $save->archive($request->user(), $current->workspace, $product, ! $restore);

        return redirect()->route('products.index', $current->workspace->slug)->with('status', $restore ? 'Product restored.' : 'Product archived. Lines that used it are kept.')->setStatusCode(303);
    }

    /** Price and tax arrive as text and are parsed to minor units and basis points without floats. */
    private function validated(Request $request, string $bag = 'default'): array
    {
        $data = $request->validateWithBag($bag, [
            'name' => ['required', 'string', 'max:160'],
            'unit_price' => ['required', 'string', 'regex:'.Money::PATTERN],
            'currency' => ['sometimes', 'required', Rule::in(array_keys(Money::CURRENCIES))],
            'tax_rate' => ['nullable', 'string', 'regex:'.Percent::PATTERN],
        ], [
            'unit_price.regex' => 'Enter the unit price as an amount like 125 or 125.00.',
            'tax_rate.regex' => 'Enter the tax rate as a percentage like 8 or 8.25.',
        ]);

        $unit = Money::parse($data['unit_price']);
        $errors = [];
        try {
            $tax = Percent::parse($data['tax_rate'] ?? '');
        } catch (\InvalidArgumentException) {
            $tax = 0;
            $errors['tax_rate'] = 'The tax rate can be at most 100%.';
        }
        if ($unit > Money::MAX_UNIT_MINOR) {
            $errors['unit_price'] = 'The unit price can be at most 9,999,999.99.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag($bag);
        }

        return ['name' => $data['name'], 'unit_minor' => $unit, 'tax_bps' => $tax] + array_intersect_key($data, ['currency' => true]);
    }
}
