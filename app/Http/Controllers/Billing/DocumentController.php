<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\AddCatalogLine;
use App\Actions\Billing\ManageDocumentLinks;
use App\Actions\Billing\RefreshCustomerDetails;
use App\Actions\Billing\SaveDraft;
use App\Actions\Billing\SendDocument;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Document;
use App\Support\Billing\DocumentPdf;
use App\Support\Billing\LineInput;
use App\Support\Billing\Money;
use App\Support\Billing\Percent;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DocumentController extends Controller
{
    use FindsDocuments;

    public function show(Request $request, CurrentWorkspace $current, int $document): View
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $document = $this->document($workspace, $document);
        $document->load(['lines', 'payments.recorder:id,name', 'sourceEstimate:id,number', 'convertedInvoice:id,source_estimate_id,number,state', 'links', 'creditNotes', 'creditedInvoice', 'recurringInvoice:id,name']);
        $extraRows = max(1, min(20, (int) $request->query('rows', 1)));
        view()->share('currentDocumentKind', $document->kind);

        return view('billing.document', [
            'workspace' => $workspace,
            'document' => $document,
            'canManage' => $current->role->atLeast(Role::Manager),
            'today' => Document::today($workspace),
            'products' => $document->isDraft() ? $workspace->products()->active()->inCurrency($document->currency)->orderBy('name')->get(['id', 'name', 'unit_minor']) : collect(),
            'extraRows' => $extraRows,
            'deliveries' => Delivery::query()->where('workspace_id', $workspace->id)->where('kind', 'document')->where('subject_id', $document->id)->latest('id')->limit(10)->get(),
            'requestKey' => (string) Str::uuid(),
            'newLinkUrl' => session('new_link_token') ? route('public.documents.show', session('new_link_token')) : null,
        ]);
    }

    /** Save a draft's details and lines. Amounts are recalculated on the server; any totals sent are ignored. */
    public function update(Request $request, CurrentWorkspace $current, SaveDraft $save, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $document = $this->document($workspace, $document);

        $details = $request->validate([
            'expires_on' => [Rule::requiredIf($document->isEstimate()), 'nullable', 'date_format:Y-m-d'],
            'payment_days' => [Rule::requiredIf($document->isInvoice()), 'nullable', 'integer', 'min:0', 'max:365'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'currency' => ['sometimes', 'required', Rule::in(array_keys(Money::CURRENCIES))],
        ]);
        $lines = LineInput::normalize($workspace, $request->input('lines'));
        $save->handle($request->user(), $document, $details, $lines);

        return $this->backTo($workspace, $document, 'Draft saved.');
    }

    /** Copy a catalog product into the draft at its current price. */
    public function addLine(Request $request, CurrentWorkspace $current, AddCatalogLine $add, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $document = $this->document($workspace, $document);
        $data = $request->validateWithBag('catalog', [
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        $this->inBag('catalog', fn () => $add->handle($request->user(), $document, $workspace->products()->findOrFail($data['product_id']), (int) $data['quantity']));

        return $this->backTo($workspace, $document, 'Line added from the catalog.');
    }

    public function refreshCustomer(Request $request, CurrentWorkspace $current, RefreshCustomerDetails $refresh, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $refresh->handle($request->user(), $document = $this->document($workspace, $document));

        return $this->backTo($workspace, $document, 'Customer details copied again from the customer record.');
    }

    /** The PDF is drawn from the frozen snapshot, so later edits never change it. */
    public function pdf(CurrentWorkspace $current, int $document): Response
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $document = $this->document($workspace, $document);
        abort_unless($document->isFrozen(), 404);

        return $this->pdfResponse($document);
    }

    public function email(Request $request, CurrentWorkspace $current, SendDocument $send, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $document = $this->document($workspace, $document);
        $data = $request->validateWithBag('email', [
            'recipient' => ['required', 'email', 'max:254'],
            'request_key' => self::requestKeyRules(),
        ]);
        [$delivery, $created] = $this->inBag('email', fn () => $send->handle($request->user(), $document, $data['recipient'], $data['request_key']));

        $state = $delivery->fresh()->state;
        $message = match (true) {
            ! $created => 'This email was already queued. No second copy was sent.',
            $state === Delivery::SENT => 'Emailed '.$document->number.' to '.$delivery->recipient.'. The number did not change.',
            default => 'The email to '.$delivery->recipient.' could not be sent yet. It is listed below and will be retried.',
        };

        return $this->backTo($workspace, $document, $message);
    }

    public function createLink(Request $request, CurrentWorkspace $current, ManageDocumentLinks $links, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $document = $this->document($workspace, $document);
        $data = $request->validateWithBag('link', ['days' => ['required', 'integer', 'min:1', 'max:90']]);
        [, $token] = $this->inBag('link', fn () => $links->create($request->user(), $document, (int) $data['days']));

        return redirect()->route('documents.show', [$workspace->slug, $document->id])
            ->with('status', 'Customer link created. Copy it now: it is shown only once.')
            ->with('new_link_token', $token)->setStatusCode(303);
    }

    public function revokeLink(Request $request, CurrentWorkspace $current, ManageDocumentLinks $links, int $document, int $link): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $document = $this->document($workspace, $document);
        $links->revoke($request->user(), $document->links()->findOrFail($link));

        return $this->backTo($workspace, $document, 'Customer link revoked. It no longer opens the document.');
    }

    public static function pdfResponse(Document $document): Response
    {
        return response(DocumentPdf::render($document), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.DocumentPdf::filename($document).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Text for an amount input, e.g. 12500 → "125.00". */
    public static function amountInput(int $minor): string
    {
        return Money::decimal($minor);
    }

    public static function rateInput(int $bps): string
    {
        return Percent::format($bps);
    }
}
