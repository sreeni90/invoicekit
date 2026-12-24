<?php

namespace Tests\Concerns;

use App\Actions\Billing\ConvertEstimate;
use App\Actions\Billing\CreateCreditNote;
use App\Actions\Billing\CreateDraft;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\RecordEstimateResponse;
use App\Actions\Billing\SaveBillingProfile;
use App\Actions\Billing\SaveCatalogEntry;
use App\Actions\Billing\SaveDraft;
use App\Actions\Billing\SaveRecurringInvoice;
use App\Actions\Billing\SendEstimate;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Product;
use App\Models\RecurringInvoice;
use App\Models\Workspace;

/** Builds the handbook fixture: 2 × $125.00, 10% off, 8% tax = $243.00. */
trait BuildsBilling
{
    protected function billingWorkspace(array $profile = []): Workspace
    {
        $workspace = Workspace::factory()->create();
        app(SaveBillingProfile::class)->handle($workspace->owner, $workspace, $profile + [
            'business_name' => 'Lumen Design Studio', 'address' => '12 Example Lane', 'email' => 'billing@example.org',
            'currency' => 'USD', 'invoice_prefix' => 'INV-', 'estimate_prefix' => 'EST-', 'payment_days' => 14, 'estimate_days' => 30,
        ]);

        return $workspace->refresh();
    }

    protected function customer(Workspace $workspace, string $name = 'Harbor & Pine Café', string $email = 'accounts@example.com'): Customer
    {
        return app(SaveCatalogEntry::class)->customer($workspace->owner, $workspace, ['name' => $name, 'email' => $email, 'address' => '4 Sample Street']);
    }

    protected function product(Workspace $workspace, string $name = 'Logo concept', int $unitMinor = 12500, int $taxBps = 800): Product
    {
        return app(SaveCatalogEntry::class)->product($workspace->owner, $workspace, ['name' => $name, 'unit_minor' => $unitMinor, 'tax_bps' => $taxBps]);
    }

    protected function designerLine(?Product $product = null): array
    {
        return ['product_id' => $product?->id, 'description' => 'Logo concept', 'quantity' => 2, 'unit_minor' => 12500, 'discount_bps' => 1000, 'tax_bps' => 800];
    }

    protected function draft(Workspace $workspace, string $kind = Document::INVOICE, ?Customer $customer = null, ?array $lines = null): Document
    {
        return app(CreateDraft::class)->handle($workspace->owner, $workspace, $kind, $customer ?? $this->customer($workspace), $lines ?? [$this->designerLine()]);
    }

    protected function issuedInvoice(Workspace $workspace, ?Customer $customer = null): Document
    {
        [$invoice] = app(IssueInvoice::class)->handle($workspace->owner, $this->draft($workspace, Document::INVOICE, $customer));

        return $invoice->refresh();
    }

    protected function acceptedEstimate(Workspace $workspace): Document
    {
        [$estimate] = app(SendEstimate::class)->handle($workspace->owner, $this->draft($workspace, Document::ESTIMATE));

        return app(RecordEstimateResponse::class)->handle($workspace->owner, $estimate, 'accept', Document::today($workspace), 'Yes by email');
    }

    protected function convertedInvoice(Document $estimate): Document
    {
        [$invoice] = app(ConvertEstimate::class)->handle($estimate->workspace->owner, $estimate);

        return $invoice;
    }

    /** A draft credit note against $invoice whose lines are replaced by one untaxed line for $amountMinor. */
    protected function creditNoteDraft(Document $invoice, ?int $amountMinor = null): Document
    {
        $note = app(CreateCreditNote::class)->handle($invoice->workspace->owner, $invoice);
        if ($amountMinor !== null) {
            $note = app(SaveDraft::class)->handle($invoice->workspace->owner, $note, [], [
                ['product_id' => null, 'description' => 'Credit', 'quantity' => 1, 'unit_minor' => $amountMinor, 'discount_bps' => 0, 'tax_bps' => 0],
            ]);
        }

        return $note;
    }

    /** A monthly recurring invoice with the designer line, first due on $nextOn. */
    protected function recurring(Workspace $workspace, string $nextOn, array $overrides = [], ?Customer $customer = null): RecurringInvoice
    {
        return app(SaveRecurringInvoice::class)->handle($workspace->owner, $workspace, $customer ?? $this->customer($workspace), $overrides + [
            'name' => 'Monthly retainer', 'currency' => 'USD', 'interval_unit' => 'month', 'interval_count' => 1,
            'next_on' => $nextOn, 'ends_on' => null, 'max_count' => null, 'mode' => RecurringInvoice::DRAFT,
            'email_customer' => false, 'payment_days' => 14, 'terms' => 'Monthly terms', 'internal_note' => null,
        ], [$this->designerLine()]);
    }

    protected function key(string $suffix = '1'): string
    {
        return 'test-request-key-'.str_pad($suffix, 8, '0', STR_PAD_LEFT);
    }
}
