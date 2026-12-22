<?php

namespace App\Http\Controllers\Billing;

use App\Models\Document;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

trait FindsDocuments
{
    /** A document of this workspace, or 404. Ids from other workspaces are never found. */
    protected function document(Workspace $workspace, int $id, ?string $kind = null): Document
    {
        return $workspace->documents()->when($kind, fn ($q) => $q->where('kind', $kind))->findOrFail($id);
    }

    protected function backTo(Workspace $workspace, Document $document, string $status): RedirectResponse
    {
        return redirect()->route('documents.show', [$workspace->slug, $document->id])->with('status', $status)->setStatusCode(303);
    }

    /** Run an action and report its validation errors in the form's own error bag. */
    protected function inBag(string $bag, \Closure $action): mixed
    {
        try {
            return $action();
        } catch (ValidationException $e) {
            throw $e->errorBag($bag);
        }
    }

    /** Rules for the one-time key each form carries, so a retried submission is recognised. */
    protected static function requestKeyRules(): array
    {
        return ['required', 'string', 'regex:/^[A-Za-z0-9-]{16,64}$/'];
    }
}
