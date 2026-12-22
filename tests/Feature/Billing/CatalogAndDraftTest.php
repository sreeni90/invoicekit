<?php

namespace Tests\Feature\Billing;

use App\Enums\Role;
use App\Models\BillingProfile;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** A08-01: settings, catalog and parties; a draft copies products and customer details. */
class CatalogAndDraftTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    public function test_members_build_the_catalog_and_a_draft_copies_product_and_customer(): void
    {
        $workspace = $this->billingWorkspace();
        $member = $this->memberOf($workspace);
        $ws = $workspace->slug;

        $this->actingAs($member)->post(route('customers.store', $ws), ['name' => 'Harbor & Pine Café', 'email' => 'accounts@example.com', 'address' => '4 Sample Street'])->assertStatus(303);
        $this->post(route('products.store', $ws), ['name' => 'Logo concept', 'unit_price' => '125.00', 'tax_rate' => '8'])->assertStatus(303);
        $customer = $workspace->customers()->firstOrFail();
        $product = $workspace->products()->firstOrFail();
        $this->assertSame(12500, $product->unit_minor);
        $this->assertSame(800, $product->tax_bps);

        $this->post(route('invoices.store', $ws), ['customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 2])->assertStatus(303);
        $draft = $workspace->documents()->firstOrFail();
        $line = $draft->lines()->firstOrFail();

        $this->assertSame(['name' => 'Harbor & Pine Café', 'email' => 'accounts@example.com', 'address' => '4 Sample Street'], $draft->customer_snapshot);
        $this->assertSame(['Logo concept', 2, 12500, 800], [$line->description, $line->quantity, $line->unit_minor, $line->tax_bps]);
        $this->assertSame('USD', $draft->currency);
        $this->assertSame(14, $draft->payment_days);

        // Later catalog and customer changes do not reach the draft until asked.
        $this->put(route('products.update', [$ws, $product->id]), ['name' => 'Logo concept v2', 'unit_price' => '150', 'tax_rate' => '10'])->assertStatus(303);
        $this->put(route('customers.update', [$ws, $customer->id]), ['name' => 'Harbor and Pine Ltd', 'email' => 'new@example.com'])->assertStatus(303);
        $draft->refresh();
        $this->assertSame('Harbor & Pine Café', $draft->customer_snapshot['name']);
        $this->assertSame(12500, $draft->lines()->firstOrFail()->unit_minor);

        $this->post(route('documents.customer.refresh', [$ws, $draft->id]))->assertStatus(303);
        $this->assertSame('Harbor and Pine Ltd', $draft->refresh()->customer_snapshot['name']);

        // Adding from the catalog copies today's price.
        $this->post(route('documents.lines.store', [$ws, $draft->id]), ['product_id' => $product->id, 'quantity' => 1])->assertStatus(303);
        $this->assertSame([12500, 15000], $draft->lines()->pluck('unit_minor')->all());
    }

    public function test_the_editor_recalculates_on_the_server_and_ignores_sent_totals(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace, Document::INVOICE, lines: []);

        $this->actingAs($this->memberOf($workspace))->put(route('documents.update', [$workspace->slug, $draft->id]), [
            'payment_days' => 30,
            'total_minor' => 1, 'subtotal_minor' => 1, 'tax_minor' => 0,
            'lines' => [
                ['description' => 'Logo concept', 'quantity' => '2', 'unit' => '125.00', 'discount' => '10', 'tax' => '8', 'total_minor' => 5],
                ['description' => 'Five cent sticker', 'quantity' => '1', 'unit' => '0.05', 'discount' => '', 'tax' => '10'],
                ['description' => '', 'quantity' => '1', 'unit' => '', 'discount' => '', 'tax' => ''],
            ],
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertSame([25005, 2500, 1801, 24306], [$draft->subtotal_minor, $draft->discount_minor, $draft->tax_minor, $draft->total_minor]);
        $this->assertSame(2, $draft->lines()->count());
        $this->assertSame(30, $draft->payment_days);
    }

    public function test_invalid_lines_are_rejected_with_messages_tied_to_their_field(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace, Document::INVOICE, lines: []);
        $url = route('documents.show', [$workspace->slug, $draft->id]);

        $this->actingAs($workspace->owner)->from($url)->put(route('documents.update', [$workspace->slug, $draft->id]), [
            'payment_days' => 30,
            'lines' => [
                ['description' => 'A', 'quantity' => '1.5', 'unit' => '1.234', 'discount' => '101', 'tax' => '-1'],
                ['description' => '', 'quantity' => '0', 'unit' => '10'],
            ],
        ])->assertRedirect($url)->assertSessionHasErrors(['lines.0.quantity', 'lines.0.unit', 'lines.0.discount', 'lines.0.tax', 'lines.1.description', 'lines.1.quantity']);

        $this->assertSame(0, $draft->lines()->count());
        $html = $this->followingRedirects()->from($url)->put(route('documents.update', [$workspace->slug, $draft->id]), ['payment_days' => 30, 'lines' => [['description' => 'A', 'quantity' => 'x', 'unit' => '1']]])->getContent();
        $this->assertStringContainsString('aria-describedby="lines-0-quantity-error"', $html);
    }

    public function test_only_managers_change_billing_settings_and_settings_never_reach_issued_documents(): void
    {
        $workspace = $this->billingWorkspace();
        $member = $this->memberOf($workspace);
        $ws = $workspace->slug;
        $settings = ['business_name' => 'Other', 'currency' => 'EUR', 'invoice_prefix' => 'X-', 'estimate_prefix' => 'Q-', 'payment_days' => 7, 'estimate_days' => 10];

        $this->actingAs($member)->get(route('billing.settings', $ws))->assertOk()->assertSee('A manager can change these settings.');
        $this->put(route('billing.settings.update', $ws), $settings)->assertForbidden();

        $invoice = $this->issuedInvoice($workspace);
        $this->actingAs($workspace->owner)->put(route('billing.settings.update', $ws), $settings)->assertStatus(303);
        $this->assertSame('EUR', BillingProfile::for($workspace)->currency);

        $invoice->refresh();
        $this->assertSame(['INV-0001', 'USD', 'Lumen Design Studio'], [$invoice->number, $invoice->currency, $invoice->party_snapshot['business']['name']]);
        $this->assertSame('X-0002', $this->issuedInvoice($workspace)->number);
    }

    /** S-T07 for the logo: only PNG or JPEG images; served only to members. */
    public function test_logo_upload_accepts_images_only_and_is_private(): void
    {
        $workspace = $this->billingWorkspace();
        $ws = $workspace->slug;
        $base = ['business_name' => 'Lumen', 'currency' => 'USD', 'invoice_prefix' => 'INV-', 'estimate_prefix' => 'EST-', 'payment_days' => 14, 'estimate_days' => 30];
        $this->actingAs($workspace->owner);

        $fake = UploadedFile::fake()->createWithContent('logo.png', '<?php echo "hi"; ?>');
        $this->put(route('billing.settings.update', $ws), $base + ['logo' => $fake])->assertSessionHasErrors('logo');
        $svg = UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');
        $this->put(route('billing.settings.update', $ws), $base + ['logo' => $svg])->assertSessionHasErrors('logo');
        $this->assertNull(BillingProfile::for($workspace)->logo_path);

        $png = UploadedFile::fake()->image('logo.png', 120, 40);
        $this->put(route('billing.settings.update', $ws), $base + ['logo' => $png])->assertSessionHasNoErrors();
        $path = BillingProfile::for($workspace)->logo_path;
        $this->assertMatchesRegularExpression('#^workspaces/'.$workspace->id.'/logos/[0-9a-f]{64}\.png$#', $path);
        Storage::disk('local')->assertExists($path);

        $this->get(route('billing.logo', $ws))->assertOk()->assertHeader('Content-Type', 'image/png');
        $outsider = $this->billingWorkspace()->owner;
        $this->actingAs($outsider)->get(route('billing.logo', $ws))->assertNotFound();
        auth()->logout();
        $this->get(route('billing.logo', $ws))->assertRedirect(route('login'));
    }

    public function test_archived_customers_and_products_leave_new_drafts_but_keep_their_documents(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $product = $this->product($workspace);
        $invoice = $this->issuedInvoice($workspace, $customer);
        $ws = $workspace->slug;
        $member = $this->memberOf($workspace);

        $this->actingAs($member)->post(route('customers.archive', [$ws, $customer->id]))->assertForbidden();
        $this->actingAs($workspace->owner)->post(route('customers.archive', [$ws, $customer->id]))->assertStatus(303);
        $this->post(route('products.archive', [$ws, $product->id]))->assertStatus(303);

        $this->post(route('invoices.store', $ws), ['customer_id' => $customer->id])->assertSessionHasErrors('customer_id', null, 'newDraft');
        $this->get(route('documents.show', [$ws, $invoice->id]))->assertOk()->assertSee('Harbor &amp; Pine Café', false);
        $this->get(route('customers.index', [$ws, 'archived' => 1]))->assertOk()->assertSee('Harbor &amp; Pine Café', false);

        $this->post(route('customers.archive', [$ws, $customer->id]), ['restore' => 1])->assertStatus(303);
        $this->post(route('invoices.store', $ws), ['customer_id' => $customer->id])->assertStatus(303)->assertSessionHasNoErrors();
    }

    public function test_drafts_can_be_saved_by_members_but_frozen_documents_cannot_change(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $member = $this->memberOf($workspace, Role::Member);

        $this->actingAs($member)->put(route('documents.update', [$workspace->slug, $invoice->id]), ['payment_days' => 1, 'lines' => [['description' => 'X', 'quantity' => '1', 'unit' => '1']]])
            ->assertSessionHasErrors('document');
        $this->post(route('documents.lines.store', [$workspace->slug, $invoice->id]), ['product_id' => $this->product($workspace)->id, 'quantity' => 1])->assertSessionHasErrors('document', null, 'catalog');
        $this->post(route('documents.customer.refresh', [$workspace->slug, $invoice->id]))->assertSessionHasErrors('document');

        $invoice->refresh();
        $this->assertSame(24300, $invoice->total_minor);
        $this->assertSame(1, $invoice->lines()->count());
    }
}
