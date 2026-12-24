<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CreateDraft;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\VoidInvoice;
use App\Http\Controllers\Controller;
use App\Models\BillingProfile;
use App\Models\Document;
use App\Models\Workspace;
use App\Support\Billing\RecurringRunner;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    use CreatesDrafts, FindsDocuments;

    public const FILTERS = ['all' => 'All', 'draft' => 'Drafts', 'unpaid' => 'Unpaid', 'partial' => 'Partly paid', 'paid' => 'Paid', 'overdue' => 'Overdue', 'void' => 'Void', 'credit_notes' => 'Credit notes'];

    public function index(Request $request, CurrentWorkspace $current): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        RecurringRunner::catchUpAfterResponse($workspace);
        $filter = array_key_exists((string) $request->query('status'), self::FILTERS) ? (string) $request->query('status') : 'all';
        $today = Document::today($workspace);

        $query = $filter === 'credit_notes'
            ? $workspace->documents()->creditNotes()->with('creditedInvoice:id,number')
            : $workspace->documents()->invoices()->withPaid();
        match ($filter) {
            'all', 'credit_notes' => null,
            'draft' => $query->where('state', Document::DRAFT),
            'void' => $query->where('state', Document::VOID),
            default => $query->paymentStatus($filter, $today),
        };

        return view('billing.invoices', [
            'workspace' => $workspace,
            'invoices' => $query->latest('id')->paginate(50)->withQueryString(),
            'filter' => $filter,
            'filters' => self::FILTERS,
            'today' => $today,
            'openByCurrency' => self::openByCurrency($workspace),
            'overdueCount' => $workspace->documents()->paymentStatus('overdue', $today)->count(),
            'currency' => BillingProfile::for($workspace)->currency,
            ...$this->newDraftFormData($workspace),
        ]);
    }

    /**
     * The open balance of issued invoices, one figure per currency. Amounts in
     * different currencies are never added together or converted.
     *
     * @return array<string, int> currency code => open minor units, largest first
     */
    public static function openByCurrency(Workspace $workspace): array
    {
        $paid = '(SELECT COALESCE(SUM(p.amount_minor), 0) FROM payments p WHERE p.document_id = documents.id)';
        $open = Document::query()->where('workspace_id', $workspace->getKey())->invoices()->where('state', Document::ISSUED)
            ->selectRaw('currency, total_minor - '.$paid.' - '.Document::creditedSql().' AS open_minor');

        return DB::query()->fromSub($open, 'o')->selectRaw('currency, SUM(open_minor) AS open_minor')->groupBy('currency')
            ->orderByDesc('open_minor')->orderBy('currency')->pluck('open_minor', 'currency')
            ->map(fn ($minor) => (int) $minor)->all();
    }

    public function store(Request $request, CurrentWorkspace $current, CreateDraft $create): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        [$customer, $lines, $currency] = $this->draftInput($request, $workspace);
        $document = $create->handle($request->user(), $workspace, Document::INVOICE, $customer, $lines, null, $currency);

        return $this->backTo($workspace, $document, 'Draft invoice created.');
    }

    /** Issuing the same draft twice, from two tabs or a retry, uses one number. */
    public function issue(Request $request, CurrentWorkspace $current, IssueInvoice $issue, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        [$invoice, $issued] = $issue->handle($request->user(), $this->document($workspace, $document, Document::INVOICE));

        return $this->backTo($workspace, $invoice, $issued ? 'Invoice '.$invoice->number.' issued. Its details are now frozen.' : 'This invoice was already issued as '.$invoice->number.'. No new number was used.');
    }

    public function void(Request $request, CurrentWorkspace $current, VoidInvoice $void, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $invoice = $this->document($workspace, $document, Document::INVOICE);
        $data = $request->validateWithBag('void', ['reason' => ['required', 'string', 'max:500']]);
        $invoice = $this->inBag('void', fn () => $void->handle($request->user(), $invoice, $data['reason']));

        return $this->backTo($workspace, $invoice, 'Invoice '.$invoice->number.' is void. Its number will not be used again.');
    }
}
