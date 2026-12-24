<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\IssueCreditNote;
use App\Actions\Billing\ManageDocumentLinks;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidInvoice;
use App\Http\Controllers\Billing\InvoiceController;
use App\Models\Document;
use App\Support\Billing\DocumentPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

class CreditNoteTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    public function test_a_draft_copies_the_invoice_lines_currency_and_frozen_customer(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $invoice = $this->issuedInvoice($workspace, $customer);
        $customer->update(['name' => 'Renamed after issue']);

        $note = $this->creditNoteDraft($invoice);

        $this->assertSame([Document::CREDIT_NOTE, Document::DRAFT, $invoice->id, 'USD', 24300, null], [$note->kind, $note->state, $note->credited_invoice_id, $note->currency, $note->total_minor, $note->number]);
        $this->assertSame('Harbor & Pine Café', $note->customer_snapshot['name']);
        $this->assertSame(1, $note->lines()->count());
        // A draft credit note changes nothing yet.
        $this->assertSame(24300, $invoice->refresh()->balanceMinor());
    }

    public function test_issuing_lowers_the_open_balance_and_uses_its_own_series(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        [$note, $issued] = app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice, 4300));

        $this->assertTrue($issued);
        $this->assertSame(['CN-0001', Document::ISSUED, Document::today($workspace)], [$note->number, $note->state, $note->issued_on->toDateString()]);
        $this->assertNotNull($note->party_snapshot);
        $invoice->refresh();
        $this->assertSame([4300, 20000, 'partial', 'Partly credited'], [$invoice->creditedMinor(), $invoice->balanceMinor(), $invoice->paymentStatus(), $invoice->statusLabel(Document::today($workspace))]);
        // The invoice series is untouched.
        $this->assertSame('INV-0002', $this->issuedInvoice($workspace)->number);

        [$again, $issuedAgain] = app(IssueCreditNote::class)->handle($workspace->owner, $note);
        $this->assertSame([false, 'CN-0001'], [$issuedAgain, $again->number]);
        [$second] = app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice, 100));
        $this->assertSame('CN-0002', $second->number);
    }

    public function test_a_full_credit_settles_the_invoice(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice));
        $invoice->refresh();
        $today = Document::today($workspace);

        $this->assertSame([0, 'credited', 'Credited'], [$invoice->balanceMinor(), $invoice->paymentStatus(), $invoice->statusLabel($today)]);
        $this->assertTrue(Document::query()->paymentStatus('paid', $today)->whereKey($invoice->id)->exists());
        $this->assertFalse(Document::query()->paymentStatus('unpaid', $today)->whereKey($invoice->id)->exists());
        $this->assertSame(['USD' => 0], InvoiceController::openByCurrency($workspace));
    }

    public function test_a_credit_cannot_exceed_what_is_still_open(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        app(RecordPayment::class)->handle($workspace->owner, $invoice, 10000, Document::today($workspace), null, $this->key());

        try {
            app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice));
            $this->fail('A credit above the open balance was issued.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has only $143.00 open', $e->errors()['document'][0]);
        }
        [$note] = app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice, 14300));
        $this->assertSame([0, 'paid'], [$invoice->refresh()->balanceMinor(), $invoice->paymentStatus()]);

        // Once credited in full, no payment and no further credit fits.
        $this->expectException(ValidationException::class);
        app(RecordPayment::class)->handle($workspace->owner, $invoice, 1, Document::today($workspace), null, $this->key('2'));
    }

    public function test_a_payment_after_a_credit_cannot_overpay(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice, 4300));

        try {
            app(RecordPayment::class)->handle($workspace->owner, $invoice, 24300, Document::today($workspace), null, $this->key());
            $this->fail('An overpayment was recorded.');
        } catch (ValidationException $e) {
            $this->assertSame('This payment would overpay the invoice. The open balance is $200.00.', $e->errors()['amount'][0]);
        }
    }

    public function test_only_issued_invoices_take_credit_notes_and_credited_invoices_cannot_be_voided(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);
        $this->assertCreditRefused(fn () => $this->creditNoteDraft($draft));

        $voided = app(VoidInvoice::class)->handle($workspace->owner, $this->issuedInvoice($workspace), 'Mistake');
        $this->assertCreditRefused(fn () => $this->creditNoteDraft($voided));

        $invoice = $this->issuedInvoice($workspace);
        $pending = $this->creditNoteDraft($invoice, 100);
        app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice, 100));
        try {
            app(VoidInvoice::class)->handle($workspace->owner, $invoice->refresh(), 'Mistake');
            $this->fail('A credited invoice was voided.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('issued credit note', $e->errors()['reason'][0]);
        }

        // A draft credit note against an invoice voided since cannot be issued.
        $other = $this->issuedInvoice($workspace);
        $stale = $this->creditNoteDraft($other, 100);
        app(VoidInvoice::class)->handle($workspace->owner, $other, 'Mistake');
        $this->expectException(ValidationException::class);
        app(IssueCreditNote::class)->handle($workspace->owner, $stale);
        $this->assertSame(Document::DRAFT, $pending->refresh()->state);
    }

    public function test_members_prepare_credit_notes_and_managers_issue_them(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $member = $this->memberOf($workspace);

        $this->actingAs($member)->post(route('invoices.credit-notes.store', [$workspace->slug, $invoice->id]))->assertRedirect();
        $note = Document::query()->creditNotes()->sole();
        $this->put(route('documents.update', [$workspace->slug, $note->id]), ['lines' => [['description' => 'Returned item', 'quantity' => '1', 'unit' => '20', 'tax' => '8']]])->assertSessionHasNoErrors();
        $this->assertSame(2160, $note->refresh()->total_minor);
        $this->post(route('credit-notes.issue', [$workspace->slug, $note->id]))->assertForbidden();

        $this->actingAs($workspace->owner)->get(route('documents.show', [$workspace->slug, $note->id]))->assertOk()
            ->assertSee('Issue the credit note')->assertSee('has $243.00 open');
        $this->post(route('credit-notes.issue', [$workspace->slug, $note->id]))->assertRedirect(route('documents.show', [$workspace->slug, $note->id]));
        $this->assertSame('CN-0001', $note->refresh()->number);

        $this->get(route('documents.show', [$workspace->slug, $invoice->id]))->assertOk()->assertSee('CN-0001')->assertSee('credited $21.60');
        $this->get(route('invoices.index', [$workspace->slug, 'status' => 'credit_notes']))->assertOk()->assertSee('CN-0001')->assertSee('credits '.$invoice->number);
        // The credit note route only takes credit notes, and the invoice route only invoices.
        $this->post(route('credit-notes.issue', [$workspace->slug, $invoice->id]))->assertNotFound();
        $this->post(route('invoices.issue', [$workspace->slug, $note->id]))->assertNotFound();
        $this->post(route('invoices.payments.store', [$workspace->slug, $note->id]), ['amount' => '1', 'paid_on' => Carbon::today()->toDateString(), 'request_key' => $this->key()])->assertNotFound();
    }

    public function test_the_pdf_and_customer_link_show_the_credit(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        [$note] = app(IssueCreditNote::class)->handle($workspace->owner, $this->creditNoteDraft($invoice, 5000));

        $html = DocumentPdf::html($note);
        $this->assertStringContainsString('Credit note', $html);
        $this->assertStringContainsString('Credits invoice: '.$invoice->number, $html);
        $this->assertStringContainsString('Total credit (USD)', $html);
        $this->assertStringStartsWith('%PDF', DocumentPdf::render($note));

        [, $token] = app(ManageDocumentLinks::class)->create($workspace->owner, $note, 5);
        $this->get(route('public.documents.show', $token))->assertOk()->assertSee('Credit note CN-0001')->assertSee('Credits invoice')->assertDontSee('Amount due');
    }

    public function test_another_workspace_cannot_reach_credit_notes(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $note = $this->creditNoteDraft($invoice, 100);
        $intruder = $this->billingWorkspace();

        $this->actingAs($intruder->owner);
        $this->post(route('invoices.credit-notes.store', [$intruder->slug, $invoice->id]))->assertNotFound();
        $this->post(route('credit-notes.issue', [$intruder->slug, $note->id]))->assertNotFound();
        $this->get(route('documents.show', [$intruder->slug, $note->id]))->assertNotFound();
        $this->assertSame(Document::DRAFT, $note->refresh()->state);
        $this->assertSame(1, Document::query()->creditNotes()->count());
    }

    private function assertCreditRefused(\Closure $action): void
    {
        try {
            $action();
            $this->fail('A credit note was started against an invoice that is not issued.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('credit', $e->errors());
        }
    }
}
