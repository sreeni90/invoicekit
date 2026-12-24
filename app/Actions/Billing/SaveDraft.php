<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Save a draft's details and lines. Totals are recalculated from the lines. */
class SaveDraft
{
    use LocksDocument, WritesLines;

    public function handle(User $actor, Document $document, array $details, array $lines): Document
    {
        return DB::transaction(function () use ($actor, $document, $details, $lines) {
            $document = $this->lock($document);
            $this->requireDraft($document);

            $document->fill(array_intersect_key($details, array_flip(match ($document->kind) {
                Document::ESTIMATE => ['expires_on', 'terms', 'internal_note'],
                Document::INVOICE => ['payment_days', 'terms', 'internal_note'],
                default => ['terms', 'internal_note'],
            })));
            // A credit note stays in its invoice's currency. Otherwise the currency may change while a draft;
            // line prices are kept as entered and never converted.
            if (isset($details['currency']) && ! $document->isCreditNote()) {
                $document->currency = $details['currency'];
            }
            $document->save();
            $this->writeLines($document, $lines);

            ActivityLogger::record($document->workspace, $actor, 'billing.draft.saved', $document);

            return $document->refresh();
        });
    }
}
