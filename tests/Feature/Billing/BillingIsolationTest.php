<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\ManageDocumentLinks;
use App\Actions\Workspaces\RevokeMembership;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** S-T02, S-T03 and S-T04 for InvoiceKit. */
class BillingIsolationTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    /** S-T02: every InvoiceKit route replayed against another workspace's records returns 404 and changes nothing. */
    public function test_replayed_requests_against_another_workspace_return_404_and_change_nothing(): void
    {
        $mine = $this->billingWorkspace();
        $target = $this->billingWorkspace();
        $draft = $this->draft($target);
        $issued = $this->issuedInvoice($target);
        $estimate = $this->acceptedEstimate($target);
        $customer = $target->customers()->firstOrFail();
        $product = $this->product($target);
        [$link] = app(ManageDocumentLinks::class)->create($target->owner, $issued, 5);
        $snapshot = fn () => [
            DB::table('documents')->orderBy('id')->get()->toJson(),
            DB::table('document_lines')->count(), DB::table('payments')->count(), DB::table('document_links')->whereNull('revoked_at')->count(),
            DB::table('customers')->orderBy('id')->get()->toJson(), DB::table('products')->orderBy('id')->get()->toJson(),
            DB::table('number_sequences')->orderBy('id')->get()->toJson(), DB::table('deliveries')->count(),
            ActivityLog::query()->where('workspace_id', $target->id)->count(),
        ];
        $before = $snapshot();
        $today = Carbon::today()->toDateString();
        $key = $this->key();

        $requests = [
            ['get', 'documents.show', $draft->id, []],
            ['put', 'documents.update', $draft->id, ['payment_days' => 1, 'lines' => [['description' => 'X', 'quantity' => '1', 'unit' => '1']]]],
            ['post', 'documents.lines.store', $draft->id, ['product_id' => $product->id, 'quantity' => 1]],
            ['post', 'documents.customer.refresh', $draft->id, []],
            ['get', 'documents.pdf', $issued->id, []],
            ['post', 'documents.email', $issued->id, ['recipient' => 'a@example.com', 'request_key' => $key]],
            ['post', 'documents.links.store', $issued->id, ['days' => 5]],
            ['post', 'invoices.issue', $draft->id, []],
            ['post', 'invoices.void', $issued->id, ['reason' => 'x']],
            ['post', 'invoices.payments.store', $issued->id, ['amount' => '1', 'paid_on' => $today, 'request_key' => $key]],
            ['post', 'estimates.convert', $estimate->id, []],
            ['post', 'estimates.send', $estimate->id, []],
            ['post', 'estimates.respond', $estimate->id, ['response' => 'decline', 'responded_on' => $today]],
            ['get', 'customers.edit', $customer->id, []],
            ['put', 'customers.update', $customer->id, ['name' => 'Hijacked']],
            ['post', 'customers.archive', $customer->id, []],
            ['get', 'products.edit', $product->id, []],
            ['put', 'products.update', $product->id, ['name' => 'Hijacked', 'unit_price' => '1']],
            ['post', 'products.archive', $product->id, []],
        ];

        $this->actingAs($mine->owner);
        foreach ([$mine->slug, $target->slug] as $slug) {
            foreach ($requests as [$method, $route, $id, $data]) {
                $this->{$method}(route($route, [$slug, $id]), $data)->assertNotFound();
            }
            $this->delete(route('documents.links.destroy', [$slug, $issued->id, $link->id]))->assertNotFound();
        }
        // A draft cannot be created for another workspace's customer or product.
        $this->post(route('invoices.store', $mine->slug), ['customer_id' => $customer->id])->assertSessionHasErrors('customer_id', null, 'newDraft');
        $this->assertSame($before, $snapshot());
        $own = $this->customer($mine);
        $this->post(route('estimates.store', $mine->slug), ['customer_id' => $own->id, 'product_id' => $product->id])->assertSessionHasErrors('product_id', null, 'newDraft');
        // Another workspace's product id inside a line is not linked.
        $mineDraft = $this->draft($mine, Document::INVOICE, $own, []);
        $this->put(route('documents.update', [$mine->slug, $mineDraft->id]), ['payment_days' => 1, 'lines' => [['product_id' => $product->id, 'description' => 'X', 'quantity' => '1', 'unit' => '1']]])->assertSessionHasNoErrors();
        $this->assertNull($mineDraft->lines()->firstOrFail()->product_id);
        $this->get(route('invoices.index', $mine->slug))->assertDontSee($issued->number.' ', false);
    }

    /** S-T03: a removed member's open screen loses access on the next action. */
    public function test_a_removed_member_loses_access_on_the_next_request(): void
    {
        $workspace = $this->billingWorkspace();
        $member = $this->memberOf($workspace);
        $draft = $this->draft($workspace);
        $issued = $this->issuedInvoice($workspace);

        $this->actingAs($member)->get(route('documents.show', [$workspace->slug, $draft->id]))->assertOk();
        app(RevokeMembership::class)->handle($workspace->owner, $workspace, $member->activeMembershipFor($workspace)->id);

        $this->put(route('documents.update', [$workspace->slug, $draft->id]), ['payment_days' => 1, 'lines' => [['description' => 'X', 'quantity' => '1', 'unit' => '1']]])->assertNotFound();
        $this->get(route('documents.pdf', [$workspace->slug, $issued->id]))->assertNotFound();
        $this->get(route('invoices.index', $workspace->slug))->assertNotFound();
        $this->assertSame(24300, $draft->refresh()->total_minor);
    }

    /** S-T04: hidden fields cannot set state, numbers, totals or ownership. */
    public function test_extra_fields_are_ignored(): void
    {
        $workspace = $this->billingWorkspace();
        $other = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $draft = $this->draft($workspace, Document::INVOICE, $customer);
        $member = $this->memberOf($workspace);
        $this->actingAs($member);
        $evil = [
            'state' => 'issued', 'number' => 'INV-9999', 'total_minor' => 1, 'subtotal_minor' => 1, 'tax_minor' => 0,
            'workspace_id' => $other->id, 'kind' => 'estimate', 'party_snapshot' => ['x' => 1], 'customer_snapshot' => ['name' => 'Evil'],
            // Since 0.2.0 a draft's currency is an editable field, so it is not part of this list.
            'source_estimate_id' => 1, 'issued_by' => $member->id, 'created_by' => 1, 'role' => 'owner',
            'voided_at' => now()->toDateTimeString(), 'due_on' => '2000-01-01',
        ];

        $this->put(route('documents.update', [$workspace->slug, $draft->id]), $evil + ['payment_days' => 10, 'lines' => [['description' => 'Logo concept', 'quantity' => '2', 'unit' => '125', 'discount' => '10', 'tax' => '8', 'total_minor' => 1]]])->assertSessionHasNoErrors();
        $this->put(route('customers.update', [$workspace->slug, $customer->id]), $evil + ['name' => 'Renamed', 'archived_at' => now()->toDateTimeString()])->assertSessionHasNoErrors();
        $this->post(route('products.store', $workspace->slug), $evil + ['name' => 'P', 'unit_price' => '5', 'unit_minor' => 1, 'archived_at' => now()->toDateTimeString()]);

        $draft->refresh();
        $this->assertSame([Document::DRAFT, null, 24300, $workspace->id, Document::INVOICE, null, 'USD', null, null], [
            $draft->state, $draft->number, $draft->total_minor, $draft->workspace_id, $draft->kind, $draft->party_snapshot, $draft->currency, $draft->source_estimate_id, $draft->due_on,
        ]);
        $this->assertSame('Harbor & Pine Café', $draft->customer_snapshot['name']);
        $this->assertNull($customer->refresh()->archived_at);
        $product = $workspace->products()->where('name', 'P')->firstOrFail();
        $this->assertSame([500, null], [$product->unit_minor, $product->archived_at]);
        $this->assertSame('member', $member->activeMembershipFor($workspace)->role);
        $this->assertSame(0, Payment::query()->count());
    }
}
