<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ConvertEstimate;
use App\Actions\Billing\CreateDraft;
use App\Actions\Billing\RecordEstimateResponse;
use App\Actions\Billing\SendEstimate;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EstimateController extends Controller
{
    use CreatesDrafts, FindsDocuments;

    public function index(Request $request, CurrentWorkspace $current): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $state = $request->query('state');
        $states = [Document::DRAFT, Document::SENT, Document::ACCEPTED, Document::DECLINED];
        $today = Document::today($workspace);

        $estimates = $workspace->documents()->estimates()->with('convertedInvoice:id,source_estimate_id,number')
            ->when(in_array($state, $states, true), fn ($q) => $q->where('state', $state))
            ->when($state === 'expired', fn ($q) => $q->where('state', Document::SENT)->whereDate('expires_on', '<', $today))
            ->latest('id')->paginate(50)->withQueryString();

        return view('billing.estimates', [
            'workspace' => $workspace,
            'estimates' => $estimates,
            'state' => $state,
            'today' => $today,
            ...$this->newDraftFormData($workspace),
        ]);
    }

    /** Create a draft estimate. Lines are calculated on the server. */
    public function store(Request $request, CurrentWorkspace $current, CreateDraft $create): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $request->validateWithBag('newDraft', ['expires_on' => ['nullable', 'date_format:Y-m-d']]);
        [$customer, $lines, $currency] = $this->draftInput($request, $workspace);

        $document = $create->handle($request->user(), $workspace, Document::ESTIMATE, $customer, $lines, $request->input('expires_on') ?: null, $currency);

        return $this->backTo($workspace, $document, 'Draft estimate created.');
    }

    public function send(Request $request, CurrentWorkspace $current, SendEstimate $send, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        [$estimate, $changed] = $send->handle($request->user(), $this->document($workspace, $document, Document::ESTIMATE));

        return $this->backTo($workspace, $estimate, $changed ? 'Estimate '.$estimate->number.' is marked as sent. Its details are now frozen.' : 'This estimate was already sent as '.$estimate->number.'.');
    }

    public function respond(Request $request, CurrentWorkspace $current, RecordEstimateResponse $record, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $estimate = $this->document($workspace, $document, Document::ESTIMATE);
        $data = $request->validate([
            'response' => ['required', Rule::in(['accept', 'decline'])],
            'responded_on' => ['required', 'date_format:Y-m-d'],
            'response_note' => ['nullable', 'string', 'max:500'],
        ]);

        $estimate = $record->handle($request->user(), $estimate, $data['response'], $data['responded_on'], $data['response_note'] ?? null);

        return $this->backTo($workspace, $estimate, 'Recorded: the customer '.$estimate->state.' estimate '.$estimate->number.'.');
    }

    /** Converting twice, or from two tabs, returns the same invoice draft. */
    public function convert(Request $request, CurrentWorkspace $current, ConvertEstimate $convert, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        [$invoice, $created] = $convert->handle($request->user(), $this->document($workspace, $document, Document::ESTIMATE));

        return $this->backTo($workspace, $invoice, $created ? 'Invoice draft created from the estimate.' : 'This estimate was already converted. Here is its invoice.');
    }
}
