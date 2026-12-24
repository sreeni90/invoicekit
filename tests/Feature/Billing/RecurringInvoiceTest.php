<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RunRecurringInvoice;
use App\Actions\Billing\SaveCatalogEntry;
use App\Actions\Billing\SaveRecurringInvoice;
use App\Models\Delivery;
use App\Models\Document;
use App\Models\RecurringInvoice;
use App\Support\Billing\DocumentPdf;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

class RecurringInvoiceTest extends TestCase
{
    use BuildsBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-31 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_months_never_overflow_and_keep_the_anchor_day(): void
    {
        $dates = fn (string $anchor, string $unit, int $count) => array_map(fn ($n) => RecurringInvoice::occurrenceOf($anchor, $unit, $count, $n)->toDateString(), range(0, 3));

        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $dates('2027-01-31', 'month', 1));
        $this->assertSame(['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28'], $dates('2028-02-29', 'year', 1));
        $this->assertSame(['2027-01-31', '2027-02-14', '2027-02-28', '2027-03-14'], $dates('2027-01-31', 'week', 2));
        $this->assertSame(['2027-01-15', '2027-04-15', '2027-07-15', '2027-10-15'], $dates('2027-01-15', 'month', 3));
        $this->assertSame('Every 2 weeks', RecurringInvoice::describeInterval('week', 2));
    }

    public function test_a_due_period_makes_one_draft_with_frozen_lines_and_current_customer_details(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $product = $this->product($workspace);
        $schedule = $this->recurring($workspace, '2027-01-31', [], $customer);
        $product->update(['unit_minor' => 99900]); // catalog changes never reach a schedule
        $customer->update(['address' => 'New address 1']);

        $made = app(RunRecurringInvoice::class)->handle($schedule);

        $this->assertCount(1, $made);
        $invoice = $made[0];
        $this->assertSame([Document::INVOICE, Document::DRAFT, null, 24300, 'USD', '2027-01-31', '2027-02-27', 14, 'Monthly terms'], [
            $invoice->kind, $invoice->state, $invoice->number, $invoice->total_minor, $invoice->currency,
            $invoice->period_on->toDateString(), $invoice->period_ends_on->toDateString(), $invoice->payment_days, $invoice->terms,
        ]);
        $this->assertSame('New address 1', $invoice->customer_snapshot['address']);
        $schedule->refresh();
        $this->assertSame(['2027-02-28', 1, 1], [$schedule->next_on->toDateString(), $schedule->next_index, $schedule->generated_count]);

        // Running again the same day makes nothing more.
        $this->assertSame([], app(RunRecurringInvoice::class)->handle($schedule));
        $this->assertSame(1, Document::query()->count());
    }

    public function test_nothing_is_made_before_the_date_and_missed_periods_are_caught_up_in_order(): void
    {
        $workspace = $this->billingWorkspace();
        $schedule = $this->recurring($workspace, '2027-02-15');
        $this->assertSame([], app(RunRecurringInvoice::class)->handle($schedule));

        Carbon::setTestNow('2027-05-20 09:00:00');
        $made = app(RunRecurringInvoice::class)->handle($schedule);

        $this->assertSame(['2027-02-15', '2027-03-15', '2027-04-15', '2027-05-15'], array_map(fn ($d) => $d->period_on->toDateString(), $made));
        $this->assertSame('2027-06-15', $schedule->refresh()->next_on->toDateString());

        // At most MAX_PER_RUN at a time; the next run continues.
        Carbon::setTestNow('2028-12-01 09:00:00');
        $this->assertCount(RecurringInvoice::MAX_PER_RUN, app(RunRecurringInvoice::class)->handle($schedule));
        $this->assertCount(6, app(RunRecurringInvoice::class)->handle($schedule));
        $this->assertSame(22, $schedule->refresh()->generated_count);
    }

    public function test_issue_mode_numbers_and_emails_each_invoice(): void
    {
        $workspace = $this->billingWorkspace();
        $schedule = $this->recurring($workspace, '2027-01-31', ['mode' => RecurringInvoice::ISSUE, 'email_customer' => true]);

        [$invoice] = app(RunRecurringInvoice::class)->handle($schedule);

        $this->assertSame(['INV-0001', Document::ISSUED, '2027-01-31', '2027-02-14', null], [$invoice->number, $invoice->state, $invoice->issued_on->toDateString(), $invoice->due_on->toDateString(), $invoice->issued_by]);
        $this->assertNotNull($invoice->party_snapshot);
        $delivery = Delivery::query()->where('kind', 'document')->sole();
        $this->assertSame(['accounts@example.com', $invoice->id, Delivery::SENT], [$delivery->recipient, (int) $delivery->subject_id, $delivery->state]);
        $this->assertStringContainsString('Period: Jan 31, 2027 to Feb 27, 2027', DocumentPdf::html($invoice));
    }

    public function test_an_end_date_or_count_ends_the_schedule(): void
    {
        $workspace = $this->billingWorkspace();
        $byDate = $this->recurring($workspace, '2027-01-31', ['ends_on' => '2027-03-31']);
        $byCount = $this->recurring($workspace, '2027-01-31', ['max_count' => 2, 'name' => 'Two only']);

        Carbon::setTestNow('2027-12-31 09:00:00');
        $this->assertCount(3, app(RunRecurringInvoice::class)->handle($byDate));
        $this->assertCount(2, app(RunRecurringInvoice::class)->handle($byCount));

        foreach ([$byDate, $byCount] as $schedule) {
            $schedule->refresh();
            $this->assertSame([null, 'Ended'], [$schedule->next_on, $schedule->statusLabel()]);
        }
        $this->assertSame([], app(RunRecurringInvoice::class)->handle($byDate));
    }

    public function test_pausing_stops_it_and_resuming_skips_the_missed_periods(): void
    {
        $workspace = $this->billingWorkspace();
        $schedule = $this->recurring($workspace, '2027-02-10');
        app(SaveRecurringInvoice::class)->pause($workspace->owner, $schedule);

        Carbon::setTestNow('2027-05-01 09:00:00');
        $this->assertSame([], app(RunRecurringInvoice::class)->handle($schedule));

        $schedule = app(SaveRecurringInvoice::class)->resume($workspace->owner, $schedule);
        $this->assertSame(['2027-05-10', null], [$schedule->next_on->toDateString(), $schedule->paused_at]);
        $this->assertSame(0, Document::query()->count());
    }

    public function test_an_archived_customer_pauses_the_schedule(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = $this->customer($workspace);
        $schedule = $this->recurring($workspace, '2027-01-31', [], $customer);
        app(SaveCatalogEntry::class)->archive($workspace->owner, $workspace, $customer);

        $this->assertSame([], app(RunRecurringInvoice::class)->handle($schedule));
        $schedule->refresh();
        $this->assertSame(['Paused', 'The customer is archived.'], [$schedule->statusLabel(), $schedule->pause_reason]);
        $this->expectException(ValidationException::class);
        app(SaveRecurringInvoice::class)->resume($workspace->owner, $schedule);
    }

    public function test_the_command_runs_every_workspace_by_its_own_date(): void
    {
        $ahead = $this->billingWorkspace();
        $ahead->forceFill(['timezone' => 'Pacific/Kiritimati'])->save(); // UTC+14
        $behind = $this->billingWorkspace();
        $behind->forceFill(['timezone' => 'Pacific/Pago_Pago'])->save(); // UTC-11: at 09:00 UTC it is still Jan 30 there
        $this->recurring($ahead->refresh(), '2027-01-31');
        Carbon::setTestNow('2027-01-30 22:30:00');
        $this->recurring($behind->refresh(), '2027-01-30');
        Carbon::setTestNow('2027-01-31 09:00:00');
        $late = $this->recurring($behind, '2027-01-31', ['name' => 'Not yet']);

        $this->artisan('invoicekit:recurring')->expectsOutput('Made 2 invoices from recurring schedules.')->assertSuccessful();

        $this->assertSame(1, $ahead->documents()->count());
        $this->assertSame(1, $behind->documents()->count());
        $this->assertSame('2027-01-31', $late->refresh()->next_on->toDateString());
    }

    public function test_managers_create_and_change_schedules_over_http(): void
    {
        $workspace = $this->billingWorkspace();
        $customer = app(SaveCatalogEntry::class)->customer($workspace->owner, $workspace, ['name' => 'Euro GmbH', 'email' => 'eu@example.com', 'currency' => 'EUR']);
        $form = [
            'name' => 'Hosting', 'customer_id' => $customer->id, 'interval_count' => 1, 'interval_unit' => 'month',
            'next_on' => '2027-02-01', 'mode' => 'issue', 'email_customer' => '1', 'payment_days' => 7,
            'lines' => [['description' => 'Hosting', 'quantity' => '1', 'unit' => '20', 'tax' => '19'], ['description' => '', 'quantity' => '1', 'unit' => '']],
        ];
        $member = $this->memberOf($workspace);
        $this->actingAs($member)->post(route('recurring.store', $workspace->slug), $form)->assertForbidden();
        $this->get(route('recurring.index', $workspace->slug))->assertOk()->assertSee('A manager creates and changes recurring invoices.');

        $this->actingAs($workspace->owner)->post(route('recurring.store', $workspace->slug), $form)->assertSessionHasNoErrors();
        $schedule = RecurringInvoice::query()->sole();
        $this->assertSame(['EUR', 2380, 'issue', true, '2027-02-01'], [$schedule->currency, $schedule->total_minor, $schedule->mode, $schedule->email_customer, $schedule->next_on->toDateString()]);
        $this->get(route('recurring.index', $workspace->slug))->assertOk()->assertSee('Hosting')->assertSee('€23.80 EUR')->assertSee('next Feb 1, 2027');
        $this->get(route('recurring.edit', [$workspace->slug, $schedule->id]))->assertOk()->assertSee('Issued at once and emailed');

        // Changing the interval restarts the schedule from the new date; a past date is refused.
        $this->put(route('recurring.update', [$workspace->slug, $schedule->id]), ['next_on' => '2027-01-01', 'interval_unit' => 'week'] + $form)->assertSessionHasErrors('next_on');
        $this->put(route('recurring.update', [$workspace->slug, $schedule->id]), ['next_on' => '2027-02-03', 'interval_count' => 2, 'interval_unit' => 'week'] + $form)->assertSessionHasNoErrors();
        $schedule->refresh();
        $this->assertSame(['2027-02-03', '2027-02-03', 0, 'Every 2 weeks'], [$schedule->anchor_on->toDateString(), $schedule->next_on->toDateString(), $schedule->next_index, $schedule->intervalLabel()]);
        $this->put(route('recurring.update', [$workspace->slug, $schedule->id]), ['ends_on' => '2027-02-02', 'next_on' => '2027-02-03'] + $form)->assertSessionHasErrors('ends_on');
        $this->put(route('recurring.update', [$workspace->slug, $schedule->id]), ['lines' => []] + $form)->assertSessionHasErrors('lines');

        $this->post(route('recurring.pause', [$workspace->slug, $schedule->id]))->assertRedirect();
        $this->assertTrue($schedule->refresh()->isPaused());
        $this->actingAs($member)->post(route('recurring.resume', [$workspace->slug, $schedule->id]))->assertForbidden();
        $this->actingAs($workspace->owner)->post(route('recurring.resume', [$workspace->slug, $schedule->id]))->assertRedirect();
        $this->assertFalse($schedule->refresh()->isPaused());
    }

    public function test_make_due_invoices_now_and_repeat_an_invoice(): void
    {
        $workspace = $this->billingWorkspace();
        $this->recurring($workspace, '2027-01-31');
        $this->actingAs($workspace->owner);

        $this->post(route('recurring.run', $workspace->slug))->assertSessionHas('status', 'Made 1 invoice from recurring schedules.');
        $this->post(route('recurring.run', $workspace->slug))->assertSessionHas('status', 'No recurring invoices are due today.');
        $this->actingAs($this->memberOf($workspace))->post(route('recurring.run', $workspace->slug))->assertForbidden();

        $invoice = $this->issuedInvoice($workspace);
        $this->actingAs($workspace->owner)->post(route('invoices.repeat', [$workspace->slug, $invoice->id]))->assertSessionHasNoErrors();
        $copy = RecurringInvoice::query()->latest('id')->first();
        $this->assertSame(['2027-02-28', 'Paused', 24300, 'USD'], [$copy->next_on->toDateString(), $copy->statusLabel(), $copy->total_minor, $copy->currency]);
        $this->assertSame([], app(RunRecurringInvoice::class)->handle($copy));
    }

    public function test_without_cron_a_visit_to_the_invoices_page_catches_up(): void
    {
        $workspace = $this->billingWorkspace();
        $this->recurring($workspace, '2027-01-31');
        $this->assertSame(0, Document::query()->count());

        $this->actingAs($workspace->owner)->get(route('invoices.index', $workspace->slug))->assertOk();
        $this->assertSame(1, Document::query()->count());

        // With a running scheduler the page leaves the work to cron.
        app(Settings::class)->set('scheduler_last_run_at', now()->toIso8601String());
        $this->recurring($workspace, '2027-01-31', ['name' => 'Second']);
        cache()->flush();
        $this->get(route('invoices.index', $workspace->slug))->assertOk();
        $this->assertSame(1, Document::query()->count());
    }

    public function test_another_workspace_cannot_reach_schedules(): void
    {
        $workspace = $this->billingWorkspace();
        $schedule = $this->recurring($workspace, '2027-02-10');
        $invoice = $this->issuedInvoice($workspace);
        $intruder = $this->billingWorkspace();
        $this->actingAs($intruder->owner);

        $this->get(route('recurring.edit', [$intruder->slug, $schedule->id]))->assertNotFound();
        $this->put(route('recurring.update', [$intruder->slug, $schedule->id]), ['name' => 'x'])->assertNotFound();
        $this->post(route('recurring.pause', [$intruder->slug, $schedule->id]))->assertNotFound();
        $this->post(route('recurring.resume', [$intruder->slug, $schedule->id]))->assertNotFound();
        $this->post(route('invoices.repeat', [$intruder->slug, $invoice->id]))->assertNotFound();
        $this->post(route('recurring.store', $intruder->slug), ['name' => 'x', 'customer_id' => $schedule->customer_id, 'interval_count' => 1, 'interval_unit' => 'month', 'next_on' => '2027-02-01', 'mode' => 'draft', 'payment_days' => 1, 'lines' => [['description' => 'x', 'quantity' => '1', 'unit' => '1']]])
            ->assertSessionHasErrors('customer_id');
        $this->assertNull($schedule->refresh()->paused_at);
        $this->assertSame(2, RecurringInvoice::query()->count() + 1);
    }
}
