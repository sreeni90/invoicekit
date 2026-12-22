<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Copy the customer's current details into a draft again. */
class RefreshCustomerDetails
{
    use LocksDocument;

    public function handle(User $actor, Document $document): Document
    {
        return DB::transaction(function () use ($document) {
            $document = $this->lock($document);
            $this->requireDraft($document);
            $document->forceFill(['customer_snapshot' => $document->customer()->firstOrFail()->snapshot()])->save();

            return $document;
        });
    }
}
