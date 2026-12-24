<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CreateCreditNote;
use App\Actions\Billing\IssueCreditNote;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Members prepare credit note drafts; managers issue them. */
class CreditNoteController extends Controller
{
    use FindsDocuments;

    public function store(Request $request, CurrentWorkspace $current, CreateCreditNote $create, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.prepare', $workspace);
        $invoice = $this->document($workspace, $document, Document::INVOICE);
        $note = $this->inBag('credit', fn () => $create->handle($request->user(), $invoice));

        return $this->backTo($workspace, $note, 'Draft credit note created with the invoice\'s lines. Change or remove lines so it covers only what you are crediting.');
    }

    /** Issuing the same draft twice, from two tabs or a retry, uses one number. */
    public function issue(Request $request, CurrentWorkspace $current, IssueCreditNote $issue, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        [$note, $issued] = $issue->handle($request->user(), $this->document($workspace, $document, Document::CREDIT_NOTE));

        return $this->backTo($workspace, $note, $issued
            ? 'Credit note '.$note->number.' issued. The invoice\'s open balance is lower by '.$note->money($note->total_minor).'.'
            : 'This credit note was already issued as '.$note->number.'. No new number was used.');
    }
}
