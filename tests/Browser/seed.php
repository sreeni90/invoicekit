<?php

// Demo data for the browser pass (tests/Browser/run.mjs): the handbook demo
// (estimate 1 accepted and converted to invoice 2 with a $100 payment) plus a
// draft invoice 3 for a customer with a long name and long lines, and a
// customer link to invoice 2. Run after `starter:install`:
//   php tests/Browser/seed.php

use App\Actions\Billing\CreateDraft;
use App\Actions\Billing\ManageDocumentLinks;
use App\Actions\Billing\SaveCatalogEntry;
use App\Models\Document;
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

file_put_contents(storage_path('app/browser-pass.json'), json_encode([
    'guestPaths' => ['/d/'.$token],
], JSON_PRETTY_PRINT));

echo "Seeded invoices 1 to {$draft->id} and a customer link.\n";
