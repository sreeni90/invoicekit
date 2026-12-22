<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\SendEstimate;
use App\Models\Document;
use App\Models\NumberSequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** A08-02 and A08-03: estimates, acceptance, conversion and issue numbering. */
class EstimateAndIssueTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    public function test_the_designer_estimate_is_sent_accepted_and_converted_once(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $product = $this->product($workspace);
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner);

        $this->post(route('estimates.store', $ws), ['customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 2, 'expires_on' => Carbon::today()->addDays(10)->toDateString()])->assertStatus(303);
        $estimate = $workspace->documents()->estimates()->firstOrFail();
        $this->put(route('documents.update', [$ws, $estimate->id]), ['expires_on' => Carbon::today()->addDays(10)->toDateString(), 'lines' => [
            ['product_id' => $product->id, 'description' => 'Logo concept', 'quantity' => '2', 'unit' => '125', 'discount' => '10', 'tax' => '8'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(24300, $estimate->refresh()->total_minor);

        // Acceptance and conversion need a sent estimate.
        $this->post(route('estimates.convert', [$ws, $estimate->id]))->assertSessionHasErrors('document');
        $this->post(route('estimates.respond', [$ws, $estimate->id]), ['response' => 'accept', 'responded_on' => Carbon::today()->toDateString()])->assertSessionHasErrors('response');

        $this->post(route('estimates.send', [$ws, $estimate->id]))->assertStatus(303);
        $this->post(route('estimates.send', [$ws, $estimate->id]))->assertSessionHas('status', 'This estimate was already sent as EST-0001.');
        $estimate->refresh();
        $this->assertSame([Document::SENT, 'EST-0001'], [$estimate->state, $estimate->number]);
        $this->assertSame('Harbor & Pine Café', $estimate->party_snapshot['customer']['name']);

        $this->post(route('estimates.respond', [$ws, $estimate->id]), ['response' => 'accept', 'responded_on' => Carbon::tomorrow()->toDateString()])->assertSessionHasErrors('responded_on');
        $this->post(route('estimates.respond', [$ws, $estimate->id]), ['response' => 'accept', 'responded_on' => Carbon::today()->toDateString(), 'response_note' => 'Yes by email'])->assertStatus(303);
        $this->assertSame([Document::ACCEPTED, 'Yes by email'], [$estimate->refresh()->state, $estimate->response_note]);

        $this->post(route('estimates.convert', [$ws, $estimate->id]))->assertStatus(303);
        $this->post(route('estimates.convert', [$ws, $estimate->id]))->assertSessionHas('status', 'This estimate was already converted. Here is its invoice.');
        $invoices = $workspace->documents()->invoices()->get();
        $this->assertCount(1, $invoices);
        $invoice = $invoices->first();
        $this->assertSame([$estimate->id, Document::DRAFT, null, 24300], [$invoice->source_estimate_id, $invoice->state, $invoice->number, $invoice->total_minor]);
        $this->assertSame($estimate->lines()->get(['description', 'quantity', 'unit_minor', 'discount_bps', 'tax_bps', 'total_minor'])->toArray(), $invoice->lines()->get(['description', 'quantity', 'unit_minor', 'discount_bps', 'tax_bps', 'total_minor'])->toArray());
    }

    public function test_declined_and_expired_estimates_cannot_be_accepted_or_converted(): void
    {
        $workspace = $this->billingWorkspace();
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner);

        [$declined] = app(SendEstimate::class)->handle($workspace->owner, $this->draft($workspace, Document::ESTIMATE));
        $this->post(route('estimates.respond', [$ws, $declined->id]), ['response' => 'decline', 'responded_on' => Carbon::today()->toDateString()])->assertStatus(303);
        $this->post(route('estimates.convert', [$ws, $declined->id]))->assertSessionHasErrors('document');
        $this->assertSame(Document::DECLINED, $declined->refresh()->state);

        [$expiring] = app(SendEstimate::class)->handle($workspace->owner, $this->draft($workspace, Document::ESTIMATE));
        $this->travel(31)->days();
        $this->assertTrue($expiring->refresh()->isExpired(Document::today($workspace)));
        $this->post(route('estimates.respond', [$ws, $expiring->id]), ['response' => 'accept', 'responded_on' => Carbon::today()->toDateString()])->assertSessionHasErrors('response');
        $this->get(route('estimates.index', [$ws, 'state' => 'expired']))->assertOk()->assertSee($expiring->number);

        // An expiration date in the past blocks sending.
        $late = $this->draft($workspace, Document::ESTIMATE);
        $late->forceFill(['expires_on' => Carbon::yesterday()])->save();
        $this->post(route('estimates.send', [$ws, $late->id]))->assertSessionHasErrors('expires_on');
    }

    /** A08-T03 (sequential): issuing the same draft twice consumes one number. */
    public function test_issuing_the_same_draft_from_two_tabs_uses_one_number(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner);

        $this->post(route('invoices.issue', [$ws, $draft->id]))->assertSessionHas('status', 'Invoice INV-0001 issued. Its details are now frozen.');
        $this->post(route('invoices.issue', [$ws, $draft->id]))->assertSessionHas('status', 'This invoice was already issued as INV-0001. No new number was used.');

        $this->assertSame(2, NumberSequence::query()->where('workspace_id', $workspace->id)->where('series', 'invoice')->value('next_value'));
        $draft->refresh();
        $this->assertSame([Document::ISSUED, 'INV-0001'], [$draft->state, $draft->number]);
        $this->assertSame(Carbon::today()->addDays(14)->toDateString(), $draft->due_on->toDateString());
        $this->assertSame('INV-0002', $this->issuedInvoice($workspace)->number);
    }

    public function test_numbers_are_per_workspace_and_never_reused_after_void(): void
    {
        $a = $this->billingWorkspace();
        $b = $this->billingWorkspace();
        $first = $this->issuedInvoice($a);
        $this->assertSame('INV-0001', $this->issuedInvoice($b)->number);

        $this->actingAs($a->owner)->post(route('invoices.void', [$a->slug, $first->id]), ['reason' => 'Issued to the wrong customer'])->assertStatus(303);
        $this->assertSame([Document::VOID, 'INV-0001'], [$first->refresh()->state, $first->number]);
        $this->assertSame('INV-0002', $this->issuedInvoice($a)->number);
        $this->get(route('invoices.index', [$a->slug, 'status' => 'void']))->assertSee('INV-0001');

        // A failed issue gives no number away: the transaction rolls back.
        $empty = $this->draft($a, Document::INVOICE, lines: []);
        $this->post(route('invoices.issue', [$a->slug, $empty->id]))->assertSessionHasErrors('document');
        $this->assertSame('INV-0003', $this->issuedInvoice($a)->number);
    }

    public function test_members_prepare_but_only_managers_send_issue_convert_or_void(): void
    {
        $workspace = $this->billingWorkspace();
        $member = $this->memberOf($workspace);
        $ws = $workspace->slug;
        $invoiceDraft = $this->draft($workspace);
        $estimateDraft = $this->draft($workspace, Document::ESTIMATE);
        $accepted = $this->acceptedEstimate($workspace);
        $issued = $this->issuedInvoice($workspace);
        $this->actingAs($member);

        $this->post(route('invoices.issue', [$ws, $invoiceDraft->id]))->assertForbidden();
        $this->post(route('estimates.send', [$ws, $estimateDraft->id]))->assertForbidden();
        $this->post(route('estimates.respond', [$ws, $estimateDraft->id]), ['response' => 'accept', 'responded_on' => Carbon::today()->toDateString()])->assertForbidden();
        $this->post(route('estimates.convert', [$ws, $accepted->id]))->assertForbidden();
        $this->post(route('invoices.void', [$ws, $issued->id]), ['reason' => 'x'])->assertForbidden();
        $this->post(route('invoices.payments.store', [$ws, $issued->id]), ['amount' => '1', 'paid_on' => Carbon::today()->toDateString(), 'request_key' => $this->key()])->assertForbidden();
        $this->post(route('documents.email', [$ws, $issued->id]), ['recipient' => 'a@example.com', 'request_key' => $this->key()])->assertForbidden();
        $this->post(route('documents.links.store', [$ws, $issued->id]), ['days' => 5])->assertForbidden();

        $this->get(route('documents.show', [$ws, $issued->id]))->assertOk()->assertDontSee('Record a payment');
        $this->get(route('documents.pdf', [$ws, $issued->id]))->assertOk();
        $this->assertSame(Document::DRAFT, $invoiceDraft->refresh()->state);
    }

    public function test_issuing_needs_a_line_and_the_kind_must_match_the_route(): void
    {
        $workspace = $this->billingWorkspace();
        $estimate = $this->draft($workspace, Document::ESTIMATE);
        $invoice = $this->draft($workspace);
        $this->actingAs($workspace->owner);

        $this->post(route('invoices.issue', [$workspace->slug, $estimate->id]))->assertNotFound();
        $this->post(route('estimates.send', [$workspace->slug, $invoice->id]))->assertNotFound();
        $this->expectException(HttpException::class);
        app(IssueInvoice::class)->handle($workspace->owner, $estimate);
    }
}
