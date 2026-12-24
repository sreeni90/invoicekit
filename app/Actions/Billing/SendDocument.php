<?php

namespace App\Actions\Billing;

use App\Models\Delivery;
use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\Outbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Email a frozen document's PDF. Sending again never issues a new number;
 * the form's request key keeps a double click to one email.
 */
class SendDocument
{
    /** @return array{0: Delivery, 1: bool} */
    public function handle(?User $actor, Document $document, string $recipient, string $requestKey): array
    {
        if (! $document->isFrozen() || $document->state === Document::VOID) {
            throw ValidationException::withMessages(['recipient' => 'Only a sent estimate or an issued invoice can be emailed.']);
        }

        return DB::transaction(function () use ($actor, $document, $recipient, $requestKey) {
            $delivery = Outbox::record($document->workspace, 'document:'.$document->getKey().':'.$requestKey, $recipient, 'document', $document);
            $created = $delivery->wasRecentlyCreated;
            if ($created) {
                ActivityLogger::record($document->workspace, $actor, 'billing.document.emailed', $document, ['number' => $document->number, 'email' => $delivery->recipient]);
                Outbox::sendAfterCommit($delivery);
            }

            return [$delivery, $created];
        });
    }
}
