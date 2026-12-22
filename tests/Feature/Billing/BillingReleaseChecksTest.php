<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\ManageDocumentLinks;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\SendEstimate;
use App\Enums\Role;
use App\Mail\DocumentMail;
use App\Models\Delivery;
use App\Models\Document;
use App\Models\Workspace;
use App\Support\Backup;
use App\Support\Billing\DocumentPdf;
use App\Support\Outbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** InvoiceKit parts of the shared checks: S-T05, S-T06, S-T08 (markup) and S-T09, plus the demo. */
class BillingReleaseChecksTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    private function assertAccessibleMarkup(string $html, string $page): void
    {
        $this->assertStringContainsString('href="#main"', $html, "$page has a skip link");
        $this->assertStringContainsString('id="main"', $html, "$page has a main landmark");
        $this->assertStringContainsString('name="viewport" content="width=device-width, initial-scale=1"', $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $node) {
            $ids[] = $node->getAttribute('id');
        }
        $this->assertSame(array_values(array_unique($ids)), $ids, "$page has unique ids");
        foreach ($xpath->query('//input[not(@type="hidden") and not(@type="submit")] | //select | //textarea') as $control) {
            $id = $control->getAttribute('id');
            $wrapped = $xpath->query('ancestor::label', $control)->length > 0;
            $this->assertTrue($wrapped || ($id !== '' && $xpath->query("//label[@for='$id']")->length > 0), "$page: control {$control->getAttribute('name')} has a label");
        }
        foreach ($xpath->query('//button') as $button) {
            $this->assertNotSame('', trim($button->textContent), "$page: buttons have visible text");
        }
        foreach ($xpath->query('//*[@aria-describedby]') as $node) {
            foreach (explode(' ', $node->getAttribute('aria-describedby')) as $ref) {
                $this->assertContains($ref, $ids, "$page: aria-describedby $ref points at an element");
            }
        }
        $this->assertSame(1, $xpath->query('//h1')->length, "$page has one h1");
    }

    /** S-T08 markup part, with long names everywhere. */
    public function test_billing_pages_are_labelled_with_long_names(): void
    {
        $long = trim(str_repeat('Extraordinarily long business name ', 4));
        $workspace = $this->billingWorkspace(['business_name' => $long, 'address' => str_repeat('Long street name ', 8)]);
        $customer = $this->customer($workspace, trim(str_repeat('Customer with a very long legal name ', 3)), str_repeat('a', 60).'@example.com');
        $product = $this->product($workspace, trim(str_repeat('Product with a long descriptive name ', 3)));
        $draft = $this->draft($workspace, Document::INVOICE, $customer, [['product_id' => null, 'description' => str_repeat('Long line description ', 10), 'quantity' => 3, 'unit_minor' => 999_999_999, 'discount_bps' => 1250, 'tax_bps' => 1975]]);
        $issued = $this->issuedInvoice($workspace, $customer);
        app(RecordPayment::class)->handle($workspace->owner, $issued, 100, Carbon::today()->toDateString(), str_repeat('REF', 30), $this->key());
        $estimate = $this->acceptedEstimate($workspace);
        [$sent] = app(SendEstimate::class)->handle($workspace->owner, $this->draft($workspace, Document::ESTIMATE));
        [, $token] = app(ManageDocumentLinks::class)->create($workspace->owner, $issued, 5);
        $ws = $workspace->slug;
        $member = $this->memberOf($workspace, Role::Member);

        $pages = [
            route('invoices.index', $ws), route('invoices.index', [$ws, 'status' => 'partial']), route('estimates.index', $ws),
            route('customers.index', $ws), route('customers.edit', [$ws, $customer->id]), route('products.index', $ws), route('products.edit', [$ws, $product->id]),
            route('billing.settings', $ws), route('documents.show', [$ws, $draft->id]), route('documents.show', [$ws, $draft->id, 'rows' => 4]),
            route('documents.show', [$ws, $issued->id]), route('documents.show', [$ws, $estimate->id]), route('documents.show', [$ws, $sent->id]),
        ];
        foreach ([$workspace->owner, $member] as $user) {
            foreach ($pages as $url) {
                $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
                $this->assertAccessibleMarkup($html, $url);
                $this->assertStringContainsString('break-words', $html);
            }
        }

        // Errors in one form show beside its own fields.
        $html = $this->actingAs($workspace->owner)->followingRedirects()->from(route('documents.show', [$ws, $issued->id]))
            ->post(route('invoices.payments.store', [$ws, $issued->id]), ['amount' => '999999', 'paid_on' => Carbon::today()->toDateString(), 'request_key' => $this->key('x')])->getContent();
        $this->assertAccessibleMarkup($html, 'payment error');
        $this->assertStringContainsString('aria-describedby="payment-amount-error"', $html);
        $this->assertStringNotContainsString('id="email-recipient-error"', $html);

        auth()->logout();
        $this->assertAccessibleMarkup($this->get(route('public.documents.show', $token))->assertOk()->getContent(), 'customer link');
    }

    /** S-T06: with SMTP down, issuing and payments still work, the email waits visibly and a resend uses the same number. */
    public function test_documents_survive_a_mail_outage_and_resending_keeps_the_number(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 1]);
        Mail::purge('smtp');
        $workspace = $this->billingWorkspace();
        $invoice = $this->draft($workspace);
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner);

        $this->post(route('invoices.issue', [$ws, $invoice->id]))->assertStatus(303);
        $this->post(route('documents.email', [$ws, $invoice->id]), ['recipient' => 'accounts@example.com', 'request_key' => $this->key('1')])
            ->assertSessionHas('status', 'The email to accounts@example.com could not be sent yet. It is listed below and will be retried.');
        $delivery = Delivery::query()->firstOrFail();
        $this->assertSame([Delivery::PENDING, 'document'], [$delivery->state, $delivery->kind]);
        $this->get(route('documents.show', [$ws, $invoice->id]))->assertSee('Emails waiting')->assertSee('Retry now');

        $this->post(route('invoices.payments.store', [$ws, $invoice->id]), ['amount' => '100', 'paid_on' => Carbon::today()->toDateString(), 'request_key' => $this->key('2')])->assertSessionHasNoErrors();
        $this->assertSame(14300, $invoice->refresh()->balanceMinor());

        // A double click is one email; a deliberate resend is another email with the same number.
        Mail::fake();
        $this->post(route('documents.email', [$ws, $invoice->id]), ['recipient' => 'accounts@example.com', 'request_key' => $this->key('1')])
            ->assertSessionHas('status', 'This email was already queued. No second copy was sent.');
        $this->post(route('deliveries.retry', [$ws, $delivery->id]))->assertSessionHas('status', 'Email sent.');
        $this->post(route('documents.email', [$ws, $invoice->id]), ['recipient' => 'other@example.com', 'request_key' => $this->key('3')])->assertSessionHasNoErrors();
        Mail::assertSent(DocumentMail::class, 2);
        Mail::assertSent(DocumentMail::class, fn (DocumentMail $mail) => $mail->hasTo('other@example.com') && $mail->document->number === 'INV-0001');
        $this->assertSame(['INV-0001', 2], [$invoice->refresh()->number, DB::table('number_sequences')->where('series', 'invoice')->value('next_value')]);

        // The mail carries the PDF built from the frozen document.
        $mail = new DocumentMail($invoice);
        $attachments = $mail->attachments();
        $this->assertCount(1, $attachments);
        $this->assertStringContainsString('Invoice INV-0001 from Lumen Design Studio', $mail->envelope()->subject);
    }

    /** A void document's queued email is cancelled when it is retried. */
    public function test_a_queued_email_for_a_voided_invoice_is_cancelled(): void
    {
        Mail::fake();
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $delivery = Outbox::record($workspace, 'document:'.$invoice->id.':manual', 'a@example.com', 'document', $invoice);
        $this->actingAs($workspace->owner)->post(route('invoices.void', [$workspace->slug, $invoice->id]), ['reason' => 'Duplicate'])->assertStatus(303);

        $this->assertSame(Delivery::CANCELLED, Outbox::attempt($delivery));
        Mail::assertNothingSent();
    }

    /** S-T09: billing data, numbering and logos survive backup and restore into a separate database. */
    public function test_billing_data_survives_backup_and_restore(): void
    {
        $default = config('database.default');
        if ($default === 'sqlite') {
            $file = $this->privateRoot.'/restore.sqlite';
            touch($file);
            config(['database.connections.restore_target' => array_merge(config('database.connections.sqlite'), ['database' => $file])]);
        } elseif ($database = getenv('RESTORE_TEST_DB_DATABASE')) {
            config(['database.connections.restore_target' => array_merge(config('database.connections.'.$default), ['database' => $database])]);
            Schema::connection('restore_target')->dropAllTables();
        } else {
            $this->markTestSkipped('Set RESTORE_TEST_DB_DATABASE to an empty database on the same server.');
        }

        $workspace = $this->billingWorkspace();
        $this->actingAs($workspace->owner)->put(route('billing.settings.update', $workspace->slug), ['business_name' => 'Lumen Design Studio', 'currency' => 'USD', 'invoice_prefix' => 'INV-', 'estimate_prefix' => 'EST-', 'payment_days' => 14, 'estimate_days' => 30, 'logo' => UploadedFile::fake()->image('l.png', 40, 20)]);
        $invoice = $this->convertedInvoice($this->acceptedEstimate($workspace));
        [$invoice] = app(IssueInvoice::class)->handle($workspace->owner, $invoice);
        app(RecordPayment::class)->handle($workspace->owner, $invoice, 10000, Carbon::today()->toDateString(), 'T-1', $this->key());
        [, $token] = app(ManageDocumentLinks::class)->create($workspace->owner, $invoice, 5);
        $html = DocumentPdf::html($invoice);

        $zip = $this->privateRoot.'/billing-backup.zip';
        $result = Backup::create($zip, 'backup-pass-123');
        foreach (['billing_profiles', 'customers', 'documents', 'document_lines', 'number_sequences', 'payments', 'document_links'] as $table) {
            $this->assertGreaterThan(0, $result['manifest']['tables'][$table] ?? 0, "$table is in the backup");
        }
        $this->assertGreaterThan(0, $result['manifest']['files']);

        try {
            $restored = Backup::restore($zip, 'backup-pass-123', 'restore_target');
            $this->assertSame($result['manifest']['tables'], $restored['counts']);

            config(['database.default' => 'restore_target']);
            $copy = Document::query()->where('number', 'INV-0001')->firstOrFail();
            $this->assertSame([24300, 14300], [$copy->total_minor, $copy->balanceMinor()]);
            $this->assertSame($html, DocumentPdf::html($copy));
            auth()->logout();
            $this->get(route('public.documents.show', $token))->assertOk()->assertSee('INV-0001');
            $this->assertSame('INV-0002', $this->issuedInvoice(Workspace::query()->findOrFail($workspace->id))->number);
        } finally {
            config(['database.default' => $default]);
            if ($default !== 'sqlite') {
                Schema::connection('restore_target')->dropAllTables();
            }
            DB::purge('restore_target');
        }
    }

    public function test_the_demo_command_reproduces_the_handbook_figures(): void
    {
        $workspace = Workspace::factory()->create();

        $this->assertSame(0, Artisan::call('invoicekit:demo', ['workspace' => $workspace->slug]));
        $this->assertStringContainsString('Total $243.00, open balance $143.00.', Artisan::output());
        $invoice = $workspace->documents()->invoices()->firstOrFail();
        $estimate = $workspace->documents()->estimates()->firstOrFail();
        $this->assertSame([Document::ACCEPTED, 'EST-0001', $estimate->id, 'INV-0001'], [$estimate->state, $estimate->number, $invoice->source_estimate_id, $invoice->number]);
        $this->assertSame(1, Artisan::call('invoicekit:demo', ['workspace' => $workspace->slug]));
        $this->assertSame(1, Artisan::call('invoicekit:demo', ['workspace' => 'missing']));
    }
}
