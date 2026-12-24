<?php

namespace App\Actions\Billing;

use App\Models\BillingProfile;
use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\Billing\DocumentNumbers;
use App\Support\Billing\PartySnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issue a draft credit note. The credited invoice is locked first, the same
 * row payments lock, so payments and credit notes together never exceed the
 * invoice total. Issuing twice uses one number. Nothing is refunded: the
 * credit only lowers what the customer owes on that invoice.
 */
class IssueCreditNote
{
    use LocksDocument;

    /** @return array{0: Document, 1: bool} the credit note, and whether this call issued it */
    public function handle(User $actor, Document $note): array
    {
        abort_unless($note->isCreditNote() && $note->credited_invoice_id !== null, 404);

        return DB::transaction(function () use ($actor, $note) {
            // Lock order: the invoice, then the credit note. Payments lock only the invoice. The lock is
            // the transaction's first read, so the sums below see every payment committed before it.
            $invoice = Document::query()->whereKey($note->credited_invoice_id)->where('workspace_id', $note->workspace_id)->lockForUpdate()->firstOrFail();
            $note = $this->lock($note);
            if ($note->state !== Document::DRAFT) {
                return [$note, false];
            }
            if ($invoice->state !== Document::ISSUED) {
                throw ValidationException::withMessages(['document' => 'Invoice '.$invoice->number.' is no longer open, so this credit note cannot be issued.']);
            }
            if (! $note->lines()->exists() || $note->total_minor < 1) {
                throw ValidationException::withMessages(['document' => 'Add at least one line with an amount before issuing the credit note.']);
            }
            $balance = $invoice->balanceMinor();
            if ($note->total_minor > $balance) {
                throw ValidationException::withMessages(['document' => 'This credit note is for '.$note->money($note->total_minor).', but invoice '.$invoice->number.' has only '.$invoice->money($balance).' open. Lower the lines to at most the open balance. Money already paid is not refunded here.']);
            }

            $workspace = $note->workspace;
            $profile = BillingProfile::for($workspace);
            $number = DocumentNumbers::format($profile->prefixFor(Document::CREDIT_NOTE), DocumentNumbers::allocate($workspace, Document::CREDIT_NOTE));
            $note->forceFill([
                'state' => Document::ISSUED,
                'number' => $number,
                'party_snapshot' => PartySnapshot::capture($workspace, $note),
                'issued_on' => Document::today($workspace),
                'issued_by' => $actor->getKey(),
            ])->save();

            ActivityLogger::record($workspace, $actor, 'billing.credit_note.issued', $note, ['number' => $number, 'amount' => $note->money($note->total_minor)]);

            return [$note, true];
        }, attempts: 3);
    }
}
