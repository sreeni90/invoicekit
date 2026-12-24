<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Void an issued invoice that has no payments or issued credit notes. Its number stays used. */
class VoidInvoice
{
    use LocksDocument;

    public function handle(User $actor, Document $document, string $reason): Document
    {
        return DB::transaction(function () use ($actor, $document, $reason) {
            $document = $this->lock($document);
            abort_unless($document->isInvoice(), 404);
            if ($document->state !== Document::ISSUED) {
                throw ValidationException::withMessages(['reason' => 'Only an issued invoice can be voided.']);
            }
            if ($document->payments()->exists()) {
                throw ValidationException::withMessages(['reason' => 'This invoice has payments, so it cannot be voided.']);
            }
            if ($document->creditNotes()->where('state', Document::ISSUED)->exists()) {
                throw ValidationException::withMessages(['reason' => 'This invoice has an issued credit note, so it cannot be voided.']);
            }

            $document->forceFill(['state' => Document::VOID, 'voided_at' => now(), 'void_reason' => $reason])->save();
            $document->links()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            ActivityLogger::record($document->workspace, $actor, 'billing.invoice.voided', $document, ['number' => $document->number]);

            return $document;
        });
    }
}
