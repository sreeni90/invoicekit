<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPayment;
use App\Models\Document;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/** A08-05, A08-T05 and A08-T06: payments, balances and derived status. */
class PaymentTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    private function pay(Document $invoice, string $amount, string $key)
    {
        return $this->post(route('invoices.payments.store', [$invoice->workspace->slug, $invoice->id]), [
            'amount' => $amount, 'paid_on' => Carbon::today()->toDateString(), 'reference' => 'Transfer', 'request_key' => $key,
        ]);
    }

    /** A08-T05: a retried $100 payment with one request key posts once. */
    public function test_retrying_a_payment_with_the_same_key_posts_it_once(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $this->actingAs($workspace->owner);

        $this->pay($invoice, '100.00', $this->key('a'))->assertSessionHas('status', 'Payment of $100.00 recorded. Open balance: $143.00.');
        $this->pay($invoice, '100.00', $this->key('a'))->assertSessionHas('status', 'This payment was already recorded. Nothing was added. Open balance: $143.00.');
        $this->pay($invoice, '100', $this->key('a'))->assertSessionHasNoErrors();

        $this->assertSame(1, Payment::query()->count());
        $invoice->refresh();
        $this->assertSame([24300, 10000, 14300, 'partial'], [$invoice->total_minor, $invoice->paidMinor(), $invoice->balanceMinor(), $invoice->paymentStatus()]);
    }

    /** A08-T06 (sequential part): two $100 payments against $143 left: only one commits. */
    public function test_a_payment_that_would_overpay_is_refused(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $this->actingAs($workspace->owner);
        $this->pay($invoice, '100', $this->key('a'));

        $this->pay($invoice, '100', $this->key('b'))->assertStatus(303)->assertSessionHasNoErrors('default');
        $this->pay($invoice, '100', $this->key('c'))->assertSessionHasErrors(['amount' => 'This payment would overpay the invoice. The open balance is $43.00.'], null, 'payment');

        $this->assertSame(2, Payment::query()->count());
        $this->assertSame(4300, $invoice->refresh()->balanceMinor());
        $this->pay($invoice, '43.01', $this->key('d'))->assertSessionHasErrors('amount', null, 'payment');
        $this->pay($invoice, '43.00', $this->key('e'))->assertSessionHasNoErrors();
        $this->assertSame(['paid', 0], [$invoice->refresh()->paymentStatus(), $invoice->balanceMinor()]);
        $this->pay($invoice, '0.01', $this->key('f'))->assertSessionHasErrors(['amount' => 'This invoice is already paid in full.'], null, 'payment');
    }

    public function test_the_handbook_demo_posts_100_then_143_and_shows_paid(): void
    {
        $workspace = $this->billingWorkspace();
        $estimate = $this->acceptedEstimate($workspace);
        $invoice = $this->convertedInvoice($estimate);
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner)->post(route('invoices.issue', [$ws, $invoice->id]));
        $invoice->refresh();

        $this->pay($invoice, '100.00', $this->key('1'));
        $this->get(route('invoices.index', [$ws, 'status' => 'partial']))->assertSee($invoice->number);
        $this->get(route('invoices.index', [$ws, 'status' => 'paid']))->assertDontSee($invoice->number);
        $this->pay($invoice, '143.00', $this->key('2'));
        $this->get(route('invoices.index', [$ws, 'status' => 'paid']))->assertSee($invoice->number);
        $this->get(route('invoices.index', [$ws, 'status' => 'unpaid']))->assertDontSee($invoice->number);
        $this->get(route('documents.show', [$ws, $invoice->id]))->assertSee('Paid $243.00 of $243.00.')->assertDontSee('Record a payment');
    }

    public function test_payments_need_an_issued_invoice_a_positive_amount_and_a_past_date(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);
        $issued = $this->issuedInvoice($workspace);
        $this->actingAs($workspace->owner);

        $this->pay($draft, '1', $this->key('1'))->assertSessionHasErrors('amount', null, 'payment');
        $this->pay($issued, '0', $this->key('2'))->assertSessionHasErrors('amount', null, 'payment');
        $this->pay($issued, '-5', $this->key('3'))->assertSessionHasErrors('amount', null, 'payment');
        $this->pay($issued, '1.005', $this->key('4'))->assertSessionHasErrors('amount', null, 'payment');
        $this->post(route('invoices.payments.store', [$workspace->slug, $issued->id]), ['amount' => '1', 'paid_on' => Carbon::tomorrow()->toDateString(), 'request_key' => $this->key('5')])
            ->assertSessionHasErrors('paid_on', null, 'payment');
        $this->post(route('invoices.payments.store', [$workspace->slug, $issued->id]), ['amount' => '1', 'paid_on' => Carbon::today()->toDateString()])
            ->assertSessionHasErrors('request_key', null, 'payment');
        $this->assertSame(0, Payment::query()->count());

        // An invoice with payments cannot be voided.
        $this->pay($issued, '1', $this->key('6'));
        $this->post(route('invoices.void', [$workspace->slug, $issued->id]), ['reason' => 'mistake'])->assertSessionHasErrors('reason', null, 'void');
        $this->assertSame(Document::ISSUED, $issued->refresh()->state);
    }

    public function test_overdue_is_derived_from_the_due_date_and_the_open_balance(): void
    {
        $workspace = $this->billingWorkspace();
        $open = $this->issuedInvoice($workspace);
        $paid = $this->issuedInvoice($workspace);
        app(RecordPayment::class)->handle($workspace->owner, $paid, 24300, Carbon::today()->toDateString(), null, $this->key('p'));
        $ws = $workspace->slug;
        $this->actingAs($workspace->owner);

        $this->get(route('invoices.index', [$ws, 'status' => 'overdue']))->assertDontSee($open->number);
        $this->travel(15)->days();
        $today = Document::today($workspace);
        $this->assertTrue($open->refresh()->isOverdue($today));
        $this->assertFalse($paid->refresh()->isOverdue($today));
        $this->assertSame('Unpaid, overdue', $open->statusLabel($today));
        $this->get(route('invoices.index', [$ws, 'status' => 'overdue']))->assertSee($open->number)->assertDontSee($paid->number);

        // A partial payment keeps it overdue; settling it clears the flag without any scheduled job.
        app(RecordPayment::class)->handle($workspace->owner, $open, 100, $today, null, $this->key('q'));
        $this->assertSame('Partial, overdue', $open->refresh()->statusLabel($today));
        app(RecordPayment::class)->handle($workspace->owner, $open, 24200, $today, null, $this->key('r'));
        $this->get(route('invoices.index', [$ws, 'status' => 'overdue']))->assertDontSee($open->number);
        $this->assertSame(0, Document::query()->paymentStatus('overdue', $today)->count());
    }

    /** Balances reconcile: totals minus payments, for many invoices and retried submissions. */
    public function test_open_balance_reconciles_under_retries(): void
    {
        $workspace = $this->billingWorkspace();
        $expectedOpen = 0;
        foreach (range(1, 5) as $i) {
            $invoice = $this->issuedInvoice($workspace);
            $amount = 1000 * $i;
            foreach (range(1, 3) as $attempt) {
                app(RecordPayment::class)->handle($workspace->owner, $invoice, $amount, Carbon::today()->toDateString(), null, $this->key('inv'.$i));
            }
            $expectedOpen += 24300 - $amount;
        }

        $this->assertSame(5, Payment::query()->count());
        $this->assertSame(15000, (int) Payment::query()->sum('amount_minor'));
        $this->actingAs($workspace->owner)->get(route('invoices.index', $workspace->slug))
            ->assertSee('$'.number_format($expectedOpen / 100, 2));
    }
}
