<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Start a credit note against an issued invoice. The draft copies the
 * invoice's currency, frozen customer details and lines; edit the lines down
 * to what is being credited before issuing it.
 */
class CreateCreditNote
{
    use LocksDocument, WritesLines;

    public function handle(User $actor, Document $invoice): Document
    {
        return DB::transaction(function () use ($actor, $invoice) {
            $invoice = $this->lock($invoice);
            abort_unless($invoice->isInvoice(), 404);
            if ($invoice->state !== Document::ISSUED) {
                throw ValidationException::withMessages(['credit' => 'A credit note can only be written against an issued invoice.']);
            }
            if ($invoice->balanceMinor() < 1) {
                throw ValidationException::withMessages(['credit' => 'This invoice has nothing left to credit. Its open balance is '.$invoice->money(0).'.']);
            }

            $note = new Document;
            $note->forceFill([
                'workspace_id' => $invoice->workspace_id,
                'kind' => Document::CREDIT_NOTE,
                'customer_id' => $invoice->customer_id,
                'credited_invoice_id' => $invoice->getKey(),
                'state' => Document::DRAFT,
                'currency' => $invoice->currency,
                // The customer the invoice was issued to, as it was then.
                'customer_snapshot' => $invoice->party_snapshot['customer'] ?? $invoice->customer_snapshot,
                'payment_days' => 0,
                'terms' => 'Credit for invoice '.$invoice->number.'.',
                'created_by' => $actor->getKey(),
            ])->save();
            $this->writeLines($note, $this->currentLines($invoice));

            ActivityLogger::record($invoice->workspace, $actor, 'billing.credit_note.created', $note, ['number' => $invoice->number]);

            return $note->refresh();
        });
    }
}
