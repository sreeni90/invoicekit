<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Record, by hand, that the customer accepted or declined a sent estimate. */
class RecordEstimateResponse
{
    use LocksDocument;

    public function handle(User $actor, Document $document, string $response, string $on, ?string $note): Document
    {
        return DB::transaction(function () use ($actor, $document, $response, $on, $note) {
            $document = $this->lock($document);
            abort_unless($document->isEstimate(), 404);
            $today = Document::today($document->workspace);

            if ($document->state !== Document::SENT) {
                throw ValidationException::withMessages(['response' => 'Only a sent estimate can be accepted or declined.']);
            }
            if ($document->isExpired($today)) {
                throw ValidationException::withMessages(['response' => 'This estimate expired on '.$document->expires_on->toFormattedDateString().'. Send a new estimate instead.']);
            }
            if ($on > $today || $on < $document->issued_on->toDateString()) {
                throw ValidationException::withMessages(['responded_on' => 'The date must be between the day the estimate was sent and today.']);
            }

            $document->forceFill([
                'state' => $response === 'accept' ? Document::ACCEPTED : Document::DECLINED,
                'responded_on' => $on,
                'response_note' => $note,
            ])->save();

            ActivityLogger::record($document->workspace, $actor, 'billing.estimate.'.$document->state, $document, ['number' => $document->number]);

            return $document;
        });
    }
}
