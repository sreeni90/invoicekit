<?php

namespace App\Actions\Billing;

use App\Models\BillingProfile;
use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turn an accepted estimate into an invoice draft. An estimate converts at
 * most once: a retry, or a second tab, gets the draft that already exists.
 */
class ConvertEstimate
{
    use LocksDocument, WritesLines;

    /** @return array{0: Document, 1: bool} the invoice, and whether this call created it */
    public function handle(User $actor, Document $estimate): array
    {
        try {
            return DB::transaction(function () use ($actor, $estimate) {
                $estimate = $this->lock($estimate);
                abort_unless($estimate->isEstimate(), 404);

                if ($existing = $estimate->convertedInvoice()->first()) {
                    return [$existing, false];
                }
                if ($estimate->state !== Document::ACCEPTED) {
                    throw ValidationException::withMessages(['document' => 'Record the customer\'s acceptance before converting the estimate.']);
                }

                $workspace = $estimate->workspace;
                $profile = BillingProfile::for($workspace);
                $invoice = new Document;
                $invoice->forceFill([
                    'workspace_id' => $workspace->getKey(),
                    'kind' => Document::INVOICE,
                    'customer_id' => $estimate->customer_id,
                    'source_estimate_id' => $estimate->getKey(),
                    'state' => Document::DRAFT,
                    'currency' => $estimate->currency,
                    // The customer details the estimate was sent with.
                    'customer_snapshot' => $estimate->party_snapshot['customer'] ?? $estimate->customer_snapshot,
                    'payment_days' => $profile->payment_days,
                    'terms' => $estimate->terms,
                    'created_by' => $actor->getKey(),
                ])->save();
                $this->writeLines($invoice, $this->currentLines($estimate));

                ActivityLogger::record($workspace, $actor, 'billing.estimate.converted', $estimate, ['number' => $estimate->number]);

                return [$invoice->refresh(), true];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Another request converted it between our checks: hand back that draft.
            return [Document::query()->where('source_estimate_id', $estimate->getKey())->firstOrFail(), false];
        }
    }
}
