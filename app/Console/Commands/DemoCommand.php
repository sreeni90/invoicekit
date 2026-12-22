<?php

namespace App\Console\Commands;

use App\Actions\Billing\ConvertEstimate;
use App\Actions\Billing\CreateDraft;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\RecordEstimateResponse;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\SaveBillingProfile;
use App\Actions\Billing\SaveCatalogEntry;
use App\Actions\Billing\SendEstimate;
use App\Models\Document;
use App\Models\Workspace;
use App\Support\Billing\Money;
use Illuminate\Console\Command;

/**
 * The handbook's demo with synthetic data: a designer estimates two units at
 * $125.00 with 10% off and 8% tax ($243.00), the client accepts, the estimate
 * becomes an invoice and $100.00 is paid, leaving $143.00.
 */
class DemoCommand extends Command
{
    protected $signature = 'invoicekit:demo {workspace : Workspace slug} {--unpaid : Stop after issuing, with no payment}';

    protected $description = 'Add synthetic demo billing data to an empty workspace';

    public function handle(SaveBillingProfile $profiles, SaveCatalogEntry $catalog, CreateDraft $drafts, SendEstimate $send, RecordEstimateResponse $respond, ConvertEstimate $convert, IssueInvoice $issue, RecordPayment $pay): int
    {
        $workspace = Workspace::query()->where('slug', $this->argument('workspace'))->first();
        if (! $workspace) {
            $this->error('No workspace with that slug.');

            return self::FAILURE;
        }
        if ($workspace->documents()->exists() || $workspace->customers()->exists()) {
            $this->error('This workspace already has billing data. The demo only fills an empty workspace.');

            return self::FAILURE;
        }

        $owner = $workspace->owner;
        $profiles->handle($owner, $workspace, [
            'business_name' => 'Lumen Design Studio',
            'address' => "12 Example Lane\nSpringfield 00000",
            'email' => 'billing@example.org',
            'tax_id' => 'DEMO-0000',
            'currency' => 'USD',
            'invoice_prefix' => 'INV-',
            'estimate_prefix' => 'EST-',
            'payment_days' => 14,
            'estimate_days' => 30,
            'default_terms' => 'Pay by bank transfer within 14 days. This is demo data.',
        ]);
        $customer = $catalog->customer($owner, $workspace, ['name' => 'Harbor & Pine Café', 'email' => 'accounts@example.com', 'address' => "4 Sample Street\nRivertown 11111"]);
        $product = $catalog->product($owner, $workspace, ['name' => 'Logo concept (per round)', 'unit_minor' => 12500, 'tax_bps' => 800]);
        $catalog->product($owner, $workspace, ['name' => 'Business card layout', 'unit_minor' => 6000, 'tax_bps' => 800]);

        $estimate = $drafts->handle($owner, $workspace, Document::ESTIMATE, $customer, [[
            'product_id' => $product->id, 'description' => $product->name, 'quantity' => 2,
            'unit_minor' => $product->unit_minor, 'discount_bps' => 1000, 'tax_bps' => $product->tax_bps,
        ]]);
        [$estimate] = $send->handle($owner, $estimate);
        $estimate = $respond->handle($owner, $estimate, 'accept', Document::today($workspace), 'Accepted by email (demo).');
        [$invoice] = $convert->handle($owner, $estimate);
        [$invoice] = $issue->handle($owner, $invoice);

        if (! $this->option('unpaid')) {
            $pay->handle($owner, $invoice, 10000, Document::today($workspace), 'DEMO-TRANSFER-1', 'demo-payment-0000000001');
        }
        $invoice->refresh();

        $this->info('Estimate '.$estimate->number.' accepted and converted to invoice '.$invoice->number.'.');
        $this->info('Total '.Money::format($invoice->total_minor, 'USD').', open balance '.Money::format($invoice->balanceMinor(), 'USD').'.');

        return self::SUCCESS;
    }
}
