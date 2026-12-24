<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\AddCatalogLine;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\SaveCatalogEntry;
use App\Http\Controllers\Billing\InvoiceController;
use App\Models\Document;
use App\Support\Billing\DocumentPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

class MultiCurrencyTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    public function test_new_drafts_use_the_customers_currency_unless_another_is_chosen(): void
    {
        $workspace = $this->billingWorkspace();
        $home = $this->customer($workspace, 'Home Co');
        $euro = app(SaveCatalogEntry::class)->customer($workspace->owner, $workspace, ['name' => 'Euro GmbH', 'currency' => 'EUR']);
        $this->actingAs($workspace->owner);

        $this->post(route('invoices.store', $workspace->slug), ['customer_id' => $home->id])->assertSessionHasNoErrors();
        $this->post(route('invoices.store', $workspace->slug), ['customer_id' => $euro->id])->assertSessionHasNoErrors();
        $this->post(route('estimates.store', $workspace->slug), ['customer_id' => $euro->id, 'currency' => 'GBP'])->assertSessionHasNoErrors();

        $this->assertSame(['USD', 'EUR', 'GBP'], Document::query()->orderBy('id')->pluck('currency')->all());
        $this->post(route('invoices.store', $workspace->slug), ['customer_id' => $home->id, 'currency' => 'XYZ'], ['referer' => route('invoices.index', $workspace->slug)])
            ->assertSessionHasErrorsIn('newDraft', 'currency');
    }

    public function test_products_are_priced_in_one_currency_and_never_cross_currencies(): void
    {
        $workspace = $this->billingWorkspace();
        $euro = app(SaveCatalogEntry::class)->customer($workspace->owner, $workspace, ['name' => 'Euro GmbH', 'currency' => 'EUR']);
        $usdProduct = $this->product($workspace, 'Logo concept', 12500);
        $eurProduct = app(SaveCatalogEntry::class)->product($workspace->owner, $workspace, ['name' => 'Logo (EU)', 'unit_minor' => 11000, 'currency' => 'EUR', 'tax_bps' => 1900]);
        $this->assertSame('USD', $usdProduct->currency); // the workspace default when none is given
        $this->actingAs($workspace->owner);

        $this->post(route('invoices.store', $workspace->slug), ['customer_id' => $euro->id, 'product_id' => $usdProduct->id], ['referer' => route('invoices.index', $workspace->slug)])
            ->assertSessionHasErrorsIn('newDraft', ['product_id' => 'Logo concept is priced in USD, but this draft is in EUR. Choose a product priced in EUR, or another currency.']);
        $this->assertSame(0, Document::query()->count());

        $this->post(route('invoices.store', $workspace->slug), ['customer_id' => $euro->id, 'product_id' => $eurProduct->id, 'quantity' => 2])->assertSessionHasNoErrors();
        $draft = Document::query()->sole();
        $this->assertSame(['EUR', 26180], [$draft->currency, $draft->total_minor]);

        // The draft's catalog list holds only EUR products, and a USD product is refused if posted anyway.
        $this->get(route('documents.show', [$workspace->slug, $draft->id]))->assertOk()->assertSee('Logo (EU) · €110.00')->assertDontSee('Logo concept · ');
        try {
            app(AddCatalogLine::class)->handle($workspace->owner, $draft, $usdProduct, 1);
            $this->fail('A USD product was added to a EUR draft.');
        } catch (ValidationException $e) {
            $this->assertSame('Logo concept is priced in USD, but this invoice is in EUR.', $e->errors()['product_id'][0]);
        }
    }

    public function test_changing_a_drafts_currency_keeps_the_line_prices_and_issued_documents_keep_theirs(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);
        $this->actingAs($workspace->owner);

        $this->put(route('documents.update', [$workspace->slug, $draft->id]), [
            'payment_days' => 14, 'currency' => 'INR',
            'lines' => [['description' => 'Logo concept', 'quantity' => '2', 'unit' => '125', 'discount' => '10', 'tax' => '8']],
        ])->assertSessionHasNoErrors();
        $draft->refresh();
        $this->assertSame(['INR', 24300, '₹243.00'], [$draft->currency, $draft->total_minor, $draft->money($draft->total_minor)]);

        [$invoice] = app(IssueInvoice::class)->handle($workspace->owner, $draft);
        $this->put(route('documents.update', [$workspace->slug, $invoice->id]), ['payment_days' => 1, 'currency' => 'USD', 'lines' => []])->assertSessionHasErrors('document');
        $this->assertSame('INR', $invoice->refresh()->currency);
        $this->assertStringContainsString('Total (INR)', DocumentPdf::html($invoice));
        $this->assertStringContainsString('₹243.00', DocumentPdf::html($invoice));
    }

    public function test_open_balances_are_shown_per_currency_and_never_added_together(): void
    {
        $workspace = $this->billingWorkspace();
        $euro = app(SaveCatalogEntry::class)->customer($workspace->owner, $workspace, ['name' => 'Euro GmbH', 'currency' => 'EUR']);
        $usd = $this->issuedInvoice($workspace);
        $eur = $this->issuedInvoice($workspace, $euro);
        $this->issuedInvoice($workspace, $euro);
        app(RecordPayment::class)->handle($workspace->owner, $usd, 10000, Document::today($workspace), null, $this->key());

        $this->assertSame(['EUR' => 48600, 'USD' => 14300], InvoiceController::openByCurrency($workspace));
        $this->assertSame(['EUR', '€243.00'], [$eur->currency, $eur->money($eur->total_minor)]);
        $this->actingAs($workspace->owner)->get(route('invoices.index', $workspace->slug))->assertOk()
            ->assertSee('€486.00')->assertSee('$143.00')->assertSee('One figure per currency. Amounts are never converted.')
            ->assertDontSee('$629.00');
    }

    public function test_customer_and_product_currencies_are_validated(): void
    {
        $workspace = $this->billingWorkspace();
        $this->actingAs($workspace->owner);

        $this->post(route('customers.store', $workspace->slug), ['name' => 'Bad', 'currency' => 'BTC'])->assertSessionHasErrorsIn('newCustomer', 'currency');
        $this->post(route('customers.store', $workspace->slug), ['name' => 'Kiwi Ltd', 'currency' => 'NZD'])->assertSessionHasNoErrors();
        $this->post(route('customers.store', $workspace->slug), ['name' => 'Default Ltd', 'currency' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['NZD', null], $workspace->customers()->orderBy('id')->pluck('currency')->all());

        $this->post(route('products.store', $workspace->slug), ['name' => 'Bad', 'unit_price' => '1', 'currency' => 'JPY'])->assertSessionHasErrorsIn('newProduct', 'currency');
        $this->post(route('products.store', $workspace->slug), ['name' => 'Hosting', 'unit_price' => '20', 'currency' => 'GBP'])->assertSessionHasNoErrors();
        $this->assertSame('GBP', $workspace->products()->sole()->currency);
        $this->get(route('products.index', $workspace->slug))->assertSee('£20.00 GBP');
    }
}
