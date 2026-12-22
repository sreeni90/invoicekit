<?php

namespace Tests\Feature\Billing;

use App\Models\Document;
use App\Support\Billing\DocumentPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** A08-04 and A08-T04: PDFs come from frozen details, with no external fetching. */
class PdfTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    public function test_changing_the_customer_catalog_and_business_after_issue_leaves_the_pdf_unchanged(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $product = $this->product($workspace);
        $invoice = $this->issuedInvoice($workspace, $customer);
        $ws = $workspace->slug;
        $before = DocumentPdf::html($invoice);

        $this->actingAs($workspace->owner);
        $this->put(route('customers.update', [$ws, $customer->id]), ['name' => 'Renamed Customer LLC', 'email' => 'x@example.com'])->assertStatus(303);
        $this->put(route('products.update', [$ws, $product->id]), ['name' => 'Logo concept', 'unit_price' => '999', 'tax_rate' => '20'])->assertStatus(303);
        $this->put(route('billing.settings.update', $ws), ['business_name' => 'New Business Name', 'currency' => 'EUR', 'invoice_prefix' => 'N-', 'estimate_prefix' => 'Q-', 'payment_days' => 1, 'estimate_days' => 1])->assertStatus(303);

        $after = DocumentPdf::html($invoice->refresh());
        $this->assertSame($before, $after);
        $this->assertStringContainsString('Harbor &amp; Pine Café', $after);
        $this->assertStringContainsString('Lumen Design Studio', $after);
        $this->assertStringContainsString('$243.00', $after);
        $this->assertStringNotContainsString('Renamed Customer LLC', $after);
        $this->assertStringNotContainsString('New Business Name', $after);

        $pdf = $this->get(route('documents.pdf', [$ws, $invoice->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('INV-0001.pdf', $pdf->headers->get('Content-Disposition'));

        // The document page also shows the frozen customer.
        $this->get(route('documents.show', [$ws, $invoice->id]))->assertSee('Harbor &amp; Pine Café', false)->assertDontSee('Renamed Customer LLC');
    }

    public function test_the_pdf_fetches_nothing_external_and_escapes_text(): void
    {
        $workspace = $this->billingWorkspace(['business_name' => '<img src="https://tracker.example/pixel.png"> Studio', 'address' => '<link rel="stylesheet" href="http://evil.example/x.css">']);
        $customer = $this->customer($workspace, '<script>alert(1)</script> Client');
        $invoice = $this->issuedInvoice($workspace, $customer);

        $html = DocumentPdf::html($invoice);
        $this->assertStringNotContainsString('<img src="https://', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;img src=', $html);
        $this->assertDoesNotMatchRegularExpression('#(src|href)="(https?:|file:|/)#i', $html);

        $options = DocumentPdf::options();
        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertFalse($options->getIsJavascriptEnabled());
        $this->assertSame(['data://'], array_keys($options->getAllowedProtocols()));
        $this->assertStringStartsWith('%PDF-', DocumentPdf::render($invoice));
    }

    public function test_the_logo_is_frozen_with_the_document_and_inlined(): void
    {
        $workspace = $this->billingWorkspace();
        $base = ['business_name' => 'Lumen Design Studio', 'currency' => 'USD', 'invoice_prefix' => 'INV-', 'estimate_prefix' => 'EST-', 'payment_days' => 14, 'estimate_days' => 30];
        $this->actingAs($workspace->owner)->put(route('billing.settings.update', $workspace->slug), $base + ['logo' => UploadedFile::fake()->image('a.png', 50, 20)])->assertSessionHasNoErrors();
        $invoice = $this->issuedInvoice($workspace);
        $first = $invoice->party_snapshot['business']['logo_path'];
        $html = DocumentPdf::html($invoice);
        $this->assertStringContainsString('src="data:image/png;base64,', $html);

        $this->put(route('billing.settings.update', $workspace->slug), $base + ['logo' => UploadedFile::fake()->image('b.png', 80, 30)])->assertSessionHasNoErrors();
        $this->assertSame($html, DocumentPdf::html($invoice->refresh()));
        $this->assertNotSame($first, $workspace->billingProfile()->value('logo_path'));
        $this->assertStringStartsWith('%PDF-', DocumentPdf::render($invoice));
    }

    public function test_drafts_have_no_pdf(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);

        $this->actingAs($workspace->owner)->get(route('documents.pdf', [$workspace->slug, $draft->id]))->assertNotFound();
        $this->assertFalse($draft->isFrozen());
        $this->assertSame(Document::DRAFT, $draft->state);
    }
}
