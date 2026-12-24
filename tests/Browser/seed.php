<?php

// Demo data for the browser pass (tests/Browser/run.mjs): the handbook demo
// (estimate 1 accepted and converted to invoice 2 with a $100 payment) plus a
// draft invoice 3 for a customer with a long name and long lines, and a
// customer link to invoice 2. Since 0.2.0 also: credit note 4 ($20.00 against
// invoice 2), a EUR draft invoice 5, recurring invoice 1 (issued at once,
// which made invoice 6) and recurring invoice 2 (paused, from invoice 2).
// Run after `starter:install`:
//   php tests/Browser/seed.php

use App\Actions\Billing\CreateCreditNote;
use App\Actions\Billing\CreateDraft;
use App\Actions\Billing\IssueCreditNote;
use App\Actions\Billing\ManageDocumentLinks;
use App\Actions\Billing\RunRecurringInvoice;
use App\Actions\Billing\SaveCatalogEntry;
use App\Actions\Billing\SaveDraft;
use App\Actions\Billing\SaveRecurringInvoice;
use App\Models\Document;
use App\Models\RecurringInvoice;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$owner = User::query()->where('email', 'owner@example.org')->firstOrFail();
$workspace = $owner->workspaces()->firstOrFail();
Artisan::call('invoicekit:demo', ['workspace' => $workspace->slug]);

$catalog = app(SaveCatalogEntry::class);
$customer = $catalog->customer($owner, $workspace, [
    'name' => 'Northern Hemisphere Community Gardening Cooperative and Seed Library Volunteers',
    'email' => 'treasurer.of.the.seed.library.volunteers@example.org',
    'address' => "Unit 4, The Old Glasshouse Workshops\nLong Meadow Lane Industrial Estate\nSpringfield 00000",
]);
$catalog->product($owner, $workspace, ['name' => 'Illustrated seed packet artwork with botanical lettering and colour separations', 'unit_minor' => 18_000, 'tax_bps' => 825]);

$draft = app(CreateDraft::class)->handle($owner, $workspace, Document::INVOICE, $customer, [
    ['product_id' => null, 'description' => 'Illustrated seed packet artwork with botanical lettering, colour separations and print-ready files for the spring catalogue', 'quantity' => 12, 'unit_minor' => 18_000, 'discount_bps' => 1250, 'tax_bps' => 825],
    ['product_id' => null, 'description' => 'Rush fee', 'quantity' => 1, 'unit_minor' => 5, 'discount_bps' => 0, 'tax_bps' => 1000],
]);

$invoice = $workspace->documents()->invoices()->where('number', 'INV-0001')->firstOrFail();
[, $token] = app(ManageDocumentLinks::class)->create($owner, $invoice, 30);

// Credit note 4: $20.00 off invoice 2.
$note = app(CreateCreditNote::class)->handle($owner, $invoice);
$note = app(SaveDraft::class)->handle($owner, $note, ['terms' => 'Credit for one revision round not used.'], [
    ['product_id' => null, 'description' => 'Unused revision round', 'quantity' => 1, 'unit_minor' => 2000, 'discount_bps' => 0, 'tax_bps' => 0],
]);
app(IssueCreditNote::class)->handle($owner, $note);

// Draft invoice 5 in euros, for a customer billed in EUR, with a EUR product.
$euro = $catalog->customer($owner, $workspace, ['name' => 'Atelier Nord GmbH', 'email' => 'buchhaltung@example.com', 'currency' => 'EUR']);
$catalog->product($owner, $workspace, ['name' => 'Logo concept (EU)', 'unit_minor' => 11_500, 'currency' => 'EUR', 'tax_bps' => 1900]);
app(CreateDraft::class)->handle($owner, $workspace, Document::INVOICE, $euro, [
    ['product_id' => null, 'description' => 'Brand workshop', 'quantity' => 1, 'unit_minor' => 45_000, 'discount_bps' => 0, 'tax_bps' => 1900],
]);

// Recurring invoice 1: issued at once each month for the long-named customer; its first period makes invoice 6.
$schedule = app(SaveRecurringInvoice::class)->handle($owner, $workspace, $customer, [
    'name' => 'Monthly seed packet artwork retainer for the spring and autumn catalogues',
    'currency' => 'USD', 'interval_unit' => 'month', 'interval_count' => 1, 'next_on' => Document::today($workspace),
    'ends_on' => null, 'max_count' => 12, 'mode' => RecurringInvoice::ISSUE, 'email_customer' => false, 'payment_days' => 14,
    'terms' => 'Pay by bank transfer within 14 days. This is demo data.', 'internal_note' => null,
], [['product_id' => null, 'description' => 'Monthly retainer', 'quantity' => 1, 'unit_minor' => 60_000, 'discount_bps' => 0, 'tax_bps' => 825]]);
app(RunRecurringInvoice::class)->handle($schedule);

// Recurring invoice 2: paused, made from invoice 2.
app(SaveRecurringInvoice::class)->fromInvoice($owner, $invoice);

file_put_contents(storage_path('app/browser-pass.json'), json_encode([
    'guestPaths' => ['/d/'.$token],
], JSON_PRETTY_PRINT));

$last = $workspace->documents()->max('id');
echo "Seeded documents 1 to {$last}, two recurring invoices and a customer link.\n";
