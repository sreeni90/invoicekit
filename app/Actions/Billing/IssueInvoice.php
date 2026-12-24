<?php

namespace App\Actions\Billing;

use App\Models\BillingProfile;
use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\Billing\DocumentNumbers;
use App\Support\Billing\PartySnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issue a draft invoice. The draft row and the number sequence are locked
 * together, so the same draft issued from two tabs consumes one number. The
 * parties, lines and totals are frozen with it.
 */
class IssueInvoice
{
    use LocksDocument;

    /** @return array{0: Document, 1: bool} the invoice, and whether this call issued it */
    public function handle(?User $actor, Document $document): array
    {
        return DB::transaction(function () use ($actor, $document) {
            $document = $this->lock($document);
            abort_unless($document->isInvoice(), 404);
            if ($document->state !== Document::DRAFT) {
                return [$document, false];
            }
            if (! $document->lines()->exists()) {
                throw ValidationException::withMessages(['document' => 'Add at least one line before issuing the invoice.']);
            }

            $workspace = $document->workspace;
            $profile = BillingProfile::for($workspace);
            $today = Document::today($workspace);
            $number = DocumentNumbers::format($profile->invoice_prefix, DocumentNumbers::allocate($workspace, 'invoice'));

            $document->forceFill([
                'state' => Document::ISSUED,
                'number' => $number,
                'party_snapshot' => PartySnapshot::capture($workspace, $document),
                'issued_on' => $today,
                'due_on' => Carbon::parse($today)->addDays($document->payment_days)->toDateString(),
                'issued_by' => $actor?->getKey(), // null when a recurring invoice issued it
            ])->save();

            ActivityLogger::record($workspace, $actor, 'billing.invoice.issued', $document, ['number' => $number]);

            return [$document, true];
        }, attempts: 3);
    }
}
