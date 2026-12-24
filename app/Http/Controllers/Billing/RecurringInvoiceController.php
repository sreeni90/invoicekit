<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SaveRecurringInvoice;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\BillingProfile;
use App\Models\Customer;
use App\Models\Document;
use App\Models\RecurringInvoice;
use App\Models\Workspace;
use App\Support\Billing\LineInput;
use App\Support\Billing\Money;
use App\Support\Billing\RecurringRunner;
use App\Support\CurrentWorkspace;
use App\Support\Scheduler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Recurring invoices. Members see the schedules; managers create and change
 * them, because a schedule can issue and email invoices on its own.
 */
class RecurringInvoiceController extends Controller
{
    use FindsDocuments;

    public function index(CurrentWorkspace $current): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        RecurringRunner::catchUpAfterResponse($workspace);

        return view('billing.recurring', [
            'workspace' => $workspace,
            'schedules' => $workspace->recurringInvoices()->with('customer:id,name')->orderByRaw('ended_at IS NOT NULL')->orderByRaw('next_on IS NULL')->orderBy('next_on')->orderBy('id')->paginate(50),
            'canManage' => $current->role->atLeast(Role::Manager),
            'today' => Document::today($workspace),
            'schedulerRunning' => Scheduler::isRunning(),
            ...$this->formData($workspace),
        ]);
    }

    public function store(Request $request, CurrentWorkspace $current, SaveRecurringInvoice $save): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        [$customer, $data, $lines] = $this->validated($request, $workspace);
        $schedule = $save->handle($request->user(), $workspace, $customer, $data, $lines);

        return redirect()->route('recurring.edit', [$workspace->slug, $schedule->id])
            ->with('status', 'Recurring invoice saved. The first invoice is made on '.$schedule->next_on->toFormattedDateString().'.')->setStatusCode(303);
    }

    public function edit(CurrentWorkspace $current, int $schedule): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $schedule = $workspace->recurringInvoices()->with('customer')->findOrFail($schedule);

        return view('billing.recurring-edit', [
            'workspace' => $workspace,
            'schedule' => $schedule,
            'invoices' => $schedule->invoices()->withPaid()->limit(24)->get(),
            'canManage' => $current->role->atLeast(Role::Manager),
            'today' => Document::today($workspace),
            ...$this->formData($workspace),
        ]);
    }

    public function update(Request $request, CurrentWorkspace $current, SaveRecurringInvoice $save, int $schedule): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $schedule = $workspace->recurringInvoices()->findOrFail($schedule);
        [$customer, $data, $lines] = $this->validated($request, $workspace);
        $schedule = $save->handle($request->user(), $workspace, $customer, $data, $lines, $schedule);

        return $this->backToSchedule($workspace, $schedule, 'Recurring invoice saved. Invoices already made are not changed.');
    }

    public function pause(Request $request, CurrentWorkspace $current, SaveRecurringInvoice $save, int $schedule): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $schedule = $save->pause($request->user(), $workspace->recurringInvoices()->findOrFail($schedule));

        return $this->backToSchedule($workspace, $schedule, 'Paused. No invoices are made until you resume it.');
    }

    public function resume(Request $request, CurrentWorkspace $current, SaveRecurringInvoice $save, int $schedule): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $schedule = $save->resume($request->user(), $workspace->recurringInvoices()->findOrFail($schedule));

        return $this->backToSchedule($workspace, $schedule, $schedule->next_on
            ? 'Resumed. The next invoice is made on '.$schedule->next_on->toFormattedDateString().'. Periods that fell while it was paused were skipped.'
            : 'This schedule has no periods left, so it has ended.');
    }

    /** Make every invoice that is due now, without waiting for the scheduler. */
    public function run(Request $request, CurrentWorkspace $current, RecurringRunner $runner): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $count = $runner->forWorkspace($workspace);

        return redirect()->route('recurring.index', $workspace->slug)
            ->with('status', $count === 0 ? 'No recurring invoices are due today.' : 'Made '.$count.' '.($count === 1 ? 'invoice' : 'invoices').' from recurring schedules.')->setStatusCode(303);
    }

    /** Start a paused monthly schedule from an invoice's lines. */
    public function fromInvoice(Request $request, CurrentWorkspace $current, SaveRecurringInvoice $save, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $invoice = $this->document($workspace, $document, Document::INVOICE);
        $schedule = $this->inBag('repeat', fn () => $save->fromInvoice($request->user(), $invoice));

        return $this->backToSchedule($workspace, $schedule, 'A paused monthly schedule was made from this invoice. Check the dates and lines, then resume it.');
    }

    private function backToSchedule(Workspace $workspace, RecurringInvoice $schedule, string $status): RedirectResponse
    {
        return redirect()->route('recurring.edit', [$workspace->slug, $schedule->id])->with('status', $status)->setStatusCode(303);
    }

    private function formData(Workspace $workspace): array
    {
        $profile = BillingProfile::for($workspace);

        return [
            'paymentDays' => $profile->payment_days,
            'defaultTerms' => $profile->default_terms,
            'extraRows' => max(1, min(20, (int) request()->query('rows', 2))),
            'customers' => $workspace->customers()->active()->orderBy('name')->get(['id', 'name', 'currency']),
            'defaultCurrency' => $profile->currency,
            'units' => RecurringInvoice::UNITS,
        ];
    }

    /** @return array{0: Customer, 1: array, 2: list<array>} */
    private function validated(Request $request, Workspace $workspace): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('workspace_id', $workspace->getKey())->whereNull('archived_at')],
            'currency' => ['nullable', Rule::in(array_keys(Money::CURRENCIES))],
            'interval_count' => ['required', 'integer', 'min:1', 'max:12'],
            'interval_unit' => ['required', Rule::in(array_keys(RecurringInvoice::UNITS))],
            'next_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'max_count' => ['nullable', 'integer', 'min:1', 'max:999'],
            'mode' => ['required', Rule::in([RecurringInvoice::DRAFT, RecurringInvoice::ISSUE])],
            'email_customer' => ['nullable', 'boolean'],
            'payment_days' => ['required', 'integer', 'min:0', 'max:365'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ], [
            'customer_id.exists' => 'Choose one of your active customers.',
            'max_count.min' => 'Allow at least one invoice, or leave the field empty.',
            'interval_count.*' => 'Repeat every 1 to 12 weeks, months or years.',
        ]);
        $lines = LineInput::normalize($workspace, $request->input('lines'));
        $customer = $workspace->customers()->findOrFail($data['customer_id']);

        return [$customer, [
            'name' => $data['name'],
            'currency' => $data['currency'] ?? $customer->billingCurrency(BillingProfile::for($workspace)),
            'interval_unit' => $data['interval_unit'],
            'interval_count' => (int) $data['interval_count'],
            'next_on' => $data['next_on'],
            'ends_on' => $data['ends_on'] ?? null,
            'max_count' => isset($data['max_count']) ? (int) $data['max_count'] : null,
            'mode' => $data['mode'],
            'email_customer' => (bool) ($data['email_customer'] ?? false),
            'payment_days' => (int) $data['payment_days'],
            'terms' => $data['terms'] ?? null,
            'internal_note' => $data['internal_note'] ?? null,
        ], $lines];
    }
}
