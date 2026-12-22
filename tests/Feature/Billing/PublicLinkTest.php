<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\ManageDocumentLinks;
use App\Models\DocumentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** Customer links: revocable, expiring, read-only access to one frozen document. */
class PublicLinkTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    public function test_a_link_shows_the_frozen_document_without_internal_details(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->draft($workspace);
        $invoice->forceFill(['internal_note' => 'SECRET margin note'])->save();
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner)->post(route('invoices.issue', [$ws, $invoice->id]));
        $this->post(route('invoices.payments.store', [$ws, $invoice->id]), ['amount' => '100', 'paid_on' => now()->toDateString(), 'reference' => 'BANK-REF-SECRET', 'request_key' => $this->key()]);

        $response = $this->post(route('documents.links.store', [$ws, $invoice->id]), ['days' => 7])->assertStatus(303);
        $token = session('new_link_token');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{48}$/', $token);
        $this->assertSame(DocumentLink::hash($token), DocumentLink::query()->value('token_hash'));
        $this->assertDatabaseMissing('document_links', ['token_hash' => $token]);
        $this->get(route('documents.show', [$ws, $invoice->id]))->assertSee(route('public.documents.show', $token));
        $this->get(route('documents.show', [$ws, $invoice->id]))->assertSee('SECRET margin note');

        auth()->logout();
        $page = $this->get(route('public.documents.show', $token))->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('INV-0001')->assertSee('Harbor &amp; Pine Café', false)->assertSee('$243.00')->assertSeeInOrder(['Amount due', '$143.00'])
            ->assertDontSee('SECRET margin note')->assertDontSee('BANK-REF-SECRET')->assertDontSee('Record a payment');
        $this->assertStringNotContainsString(route('documents.show', [$ws, $invoice->id]), $page->getContent());
        $this->get(route('public.documents.pdf', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull(DocumentLink::query()->value('last_viewed_at'));
    }

    public function test_expired_revoked_unknown_and_void_links_return_404(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $links = app(ManageDocumentLinks::class);
        [$expiring, $expiringToken] = $links->create($workspace->owner, $invoice, 1);
        [$revoked, $revokedToken] = $links->create($workspace->owner, $invoice, 30);
        [, $voidToken] = $links->create($workspace->owner, $other = $this->issuedInvoice($workspace), 30);

        $this->get(route('public.documents.show', $expiringToken))->assertOk();
        $this->actingAs($workspace->owner)->delete(route('documents.links.destroy', [$workspace->slug, $invoice->id, $revoked->id]))->assertStatus(303);
        $this->post(route('invoices.void', [$workspace->slug, $other->id]), ['reason' => 'duplicate'])->assertStatus(303);
        auth()->logout();

        $this->get(route('public.documents.show', $revokedToken))->assertNotFound();
        $this->get(route('public.documents.pdf', $revokedToken))->assertNotFound();
        $this->get(route('public.documents.show', $voidToken))->assertNotFound();
        $this->get(route('public.documents.show', str_repeat('A', 48)))->assertNotFound();
        $this->get('/d/short')->assertNotFound();

        $this->travel(2)->days();
        $this->get(route('public.documents.show', $expiringToken))->assertNotFound();
    }

    public function test_drafts_cannot_be_shared_and_links_are_rate_limited(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);
        $this->actingAs($workspace->owner)->post(route('documents.links.store', [$workspace->slug, $draft->id]), ['days' => 7])->assertSessionHasErrors('days', null, 'link');
        $this->post(route('documents.links.store', [$workspace->slug, $draft->id]), ['days' => 91])->assertSessionHasErrors('days', null, 'link');
        $this->assertSame(0, DocumentLink::query()->count());

        auth()->logout();
        foreach (range(1, 30) as $i) {
            $this->get('/d/'.str_repeat('B', 48));
        }
        $this->get('/d/'.str_repeat('B', 48))->assertStatus(429);
    }
}
