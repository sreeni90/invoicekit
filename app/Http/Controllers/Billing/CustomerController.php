<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SaveCatalogEntry;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerController extends Controller
{
    private const RULES = [
        'name' => ['required', 'string', 'max:160'],
        'email' => ['nullable', 'email', 'max:254'],
        'address' => ['nullable', 'string', 'max:1000'],
    ];

    public function index(Request $request, CurrentWorkspace $current): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $archived = $request->boolean('archived');

        return view('billing.customers', [
            'workspace' => $workspace,
            'archived' => $archived,
            'customers' => $workspace->customers()->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))->orderBy('name')->paginate(50)->withQueryString(),
        ]);
    }

    public function store(Request $request, CurrentWorkspace $current, SaveCatalogEntry $save): RedirectResponse
    {
        $this->authorize('billing.prepare', $current->workspace);
        $customer = $save->customer($request->user(), $current->workspace, $request->validateWithBag('newCustomer', self::RULES));

        return redirect()->route('customers.index', $current->workspace->slug)->with('status', 'Customer '.$customer->name.' added.')->setStatusCode(303);
    }

    public function edit(CurrentWorkspace $current, int $customer): View
    {
        $this->authorize('billing.prepare', $current->workspace);

        return view('billing.customer-edit', [
            'workspace' => $current->workspace,
            'customer' => $current->workspace->customers()->findOrFail($customer),
            'canManage' => $current->role->atLeast(Role::Manager),
        ]);
    }

    public function update(Request $request, CurrentWorkspace $current, SaveCatalogEntry $save, int $customer): RedirectResponse
    {
        $this->authorize('billing.prepare', $current->workspace);
        $customer = $current->workspace->customers()->findOrFail($customer);
        $save->customer($request->user(), $current->workspace, $request->validate(self::RULES), $customer);

        return redirect()->route('customers.edit', [$current->workspace->slug, $customer->id])->with('status', 'Customer saved. Drafts keep the details they copied until you refresh them; sent and issued documents never change.')->setStatusCode(303);
    }

    public function archive(Request $request, CurrentWorkspace $current, SaveCatalogEntry $save, int $customer): RedirectResponse
    {
        $this->authorize('billing.manage', $current->workspace);
        $customer = $current->workspace->customers()->findOrFail($customer);
        $restore = $request->boolean('restore');
        $save->archive($request->user(), $current->workspace, $customer, ! $restore);

        return redirect()->route('customers.index', $current->workspace->slug)->with('status', $restore ? 'Customer restored.' : 'Customer archived. Their documents are kept.')->setStatusCode(303);
    }
}
