<?php

namespace App\Actions\Billing;

use App\Models\Document;
use Illuminate\Validation\ValidationException;

trait LocksDocument
{
    /** Re-read the document with a row lock. Call inside a transaction. */
    protected function lock(Document $document): Document
    {
        return Document::query()->whereKey($document->getKey())->where('workspace_id', $document->workspace_id)->lockForUpdate()->firstOrFail();
    }

    protected function requireDraft(Document $document): void
    {
        if (! $document->isDraft()) {
            throw ValidationException::withMessages(['document' => 'This '.strtolower($document->kindLabel()).' is no longer a draft, so it cannot be changed.']);
        }
    }
}
