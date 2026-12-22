<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Read-only customer links. The token is shown once; only its hash is kept. */
class ManageDocumentLinks
{
    /** @return array{0: DocumentLink, 1: string} the link and its token */
    public function create(User $actor, Document $document, int $days): array
    {
        if (! $document->isFrozen() || $document->state === Document::VOID) {
            throw ValidationException::withMessages(['days' => 'Only a sent estimate or an issued invoice can be shared.']);
        }

        $token = Str::random(48);
        $link = $document->links()->create([
            'workspace_id' => $document->workspace_id,
            'token_hash' => DocumentLink::hash($token),
            'expires_at' => now()->addDays($days),
            'created_by' => $actor->getKey(),
        ]);
        ActivityLogger::record($document->workspace, $actor, 'billing.link.created', $document, ['number' => $document->number]);

        return [$link, $token];
    }

    public function revoke(User $actor, DocumentLink $link): void
    {
        if ($link->revoked_at === null) {
            $link->forceFill(['revoked_at' => now()])->save();
            ActivityLogger::record($link->document->workspace, $actor, 'billing.link.revoked', $link->document, ['number' => $link->document->number]);
        }
    }
}
