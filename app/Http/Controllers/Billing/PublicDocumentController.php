<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentLink;
use Illuminate\Http\Response;

/**
 * What a customer sees through a link: one frozen document, read-only,
 * without internal notes, payment references or anything else of the team's.
 */
class PublicDocumentController extends Controller
{
    public function show(string $token): Response
    {
        $document = $this->resolve($token);

        return $this->private(response()->view('billing.public-document', [
            'document' => $document,
            'business' => $document->party_snapshot['business'] ?? [],
            'customer' => $document->party_snapshot['customer'] ?? [],
            'lines' => $document->lines()->get(),
            'balanceMinor' => $document->balanceMinor(),
            'token' => $token,
        ]));
    }

    public function pdf(string $token): Response
    {
        return $this->private(DocumentController::pdfResponse($this->resolve($token)));
    }

    private function resolve(string $token): Document
    {
        $link = DocumentLink::query()->with('document')->where('token_hash', DocumentLink::hash($token))->first();
        abort_unless($link && $link->isUsable() && $link->document && $link->document->isFrozen() && $link->document->state !== Document::VOID, 404);

        if ($link->last_viewed_at === null || $link->last_viewed_at->lt(now()->subMinutes(5))) {
            $link->forceFill(['last_viewed_at' => now()])->saveQuietly();
        }

        return $link->document;
    }

    /** The address holds the grant, so it must not leak through referrers, caches or search engines. */
    private function private(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
