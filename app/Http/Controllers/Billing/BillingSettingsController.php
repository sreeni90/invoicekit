<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SaveBillingProfile;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\BillingProfile;
use App\Support\Billing\Money;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillingSettingsController extends Controller
{
    public function edit(CurrentWorkspace $current): View
    {
        $this->authorize('billing.prepare', $current->workspace);

        return view('billing.settings', [
            'workspace' => $current->workspace,
            'profile' => BillingProfile::for($current->workspace),
            'canManage' => $current->role->atLeast(Role::Manager),
            'currencies' => array_keys(Money::CURRENCIES),
        ]);
    }

    public function update(Request $request, CurrentWorkspace $current, SaveBillingProfile $save): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);

        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:1000'],
            'email' => ['nullable', 'email', 'max:254'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'currency' => ['required', Rule::in(array_keys(Money::CURRENCIES))],
            'invoice_prefix' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9\/._-]+$/'],
            'estimate_prefix' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9\/._-]+$/'],
            'credit_note_prefix' => ['sometimes', 'required', 'string', 'max:12', 'regex:/^[A-Za-z0-9\/._-]+$/'],
            'payment_days' => ['required', 'integer', 'min:0', 'max:365'],
            'estimate_days' => ['required', 'integer', 'min:1', 'max:365'],
            'default_terms' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'file', 'max:512'],
            'remove_logo' => ['nullable', 'boolean'],
        ], [
            'invoice_prefix.regex' => 'Use letters, numbers, dashes, dots, underscores or slashes in the invoice prefix.',
            'estimate_prefix.regex' => 'Use letters, numbers, dashes, dots, underscores or slashes in the estimate prefix.',
            'credit_note_prefix.regex' => 'Use letters, numbers, dashes, dots, underscores or slashes in the credit note prefix.',
        ]);

        $save->handle($request->user(), $workspace, collect($data)->except(['logo', 'remove_logo'])->all(), $request->file('logo'), $request->boolean('remove_logo'));

        return redirect()->route('billing.settings', $workspace->slug)->with('status', 'Billing settings saved. Documents already sent or issued keep their details.')->setStatusCode(303);
    }

    /** The current logo, for the settings page. Private: only workspace members reach it. */
    public function logo(CurrentWorkspace $current): StreamedResponse
    {
        $this->authorize('billing.prepare', $current->workspace);
        $path = BillingProfile::for($current->workspace)->logo_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'logo', [
            'Content-Type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
