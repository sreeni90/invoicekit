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

/** Mark a draft estimate as sent: give it a number and freeze its parties and lines. */
class SendEstimate
{
    use LocksDocument;

    /** @return array{0: Document, 1: bool} the estimate, and whether this call sent it */
    public function handle(User $actor, Document $document): array
    {
        return DB::transaction(function () use ($actor, $document) {
            $document = $this->lock($document);
            abort_unless($document->isEstimate(), 404);
            if ($document->state !== Document::DRAFT) {
                return [$document, false]; // a retry from another tab: nothing more to do
            }

            $workspace = $document->workspace;
            $today = Document::today($workspace);
            if (! $document->lines()->exists()) {
                throw ValidationException::withMessages(['document' => 'Add at least one line before sending the estimate.']);
            }
            if ($document->expires_on === null || $document->expires_on->toDateString() < $today) {
                throw ValidationException::withMessages(['expires_on' => 'Choose an expiration date from today onwards before sending.']);
            }

            $profile = BillingProfile::for($workspace);
            $number = DocumentNumbers::format($profile->estimate_prefix, DocumentNumbers::allocate($workspace, 'estimate'));
            $document->forceFill([
                'state' => Document::SENT,
                'number' => $number,
                'party_snapshot' => PartySnapshot::capture($workspace, $document),
                'issued_on' => $today,
                'issued_by' => $actor->getKey(),
            ])->save();

            ActivityLogger::record($workspace, $actor, 'billing.estimate.sent', $document, ['number' => $number]);

            return [$document, true];
        }, attempts: 3);
    }
}
