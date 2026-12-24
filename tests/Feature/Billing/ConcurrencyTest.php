<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\ConvertEstimate;
use App\Actions\Billing\IssueCreditNote;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\RunRecurringInvoice;
use App\Models\Document;
use App\Models\NumberSequence;
use App\Models\Payment;
use App\Models\RecurringInvoice;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsBilling;
use Tests\TestCase;

/**
 * A08-T03 and A08-T06 under real concurrency, on MySQL or MariaDB: two
 * processes act on the same invoice at the same moment. Each child waits on
 * a row the parent holds, then both are released together.
 */
class ConcurrencyTest extends TestCase
{
    use BuildsBilling;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL or MariaDB and the pcntl extension.');
        }
        // Children see only committed rows, so these tests commit fixtures and clean up after themselves.
        Artisan::call('migrate:fresh');
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Artisan::call('migrate:fresh');
        }
        parent::tearDown();
    }

    /** A08-T03: the same draft issued from two tabs consumes exactly one number. */
    public function test_two_simultaneous_issues_of_one_draft_use_one_number(): void
    {
        $workspace = $this->billingWorkspace();
        $draft = $this->draft($workspace);
        $owner = $workspace->owner;

        $outcomes = $this->race('documents', $draft->id, 2, function () use ($owner, $draft) {
            [$invoice, $issued] = app(IssueInvoice::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($draft->id));

            return ($issued ? 'issued ' : 'already ').$invoice->number;
        });

        $this->assertSame(['already INV-0001', 'issued INV-0001'], $outcomes);
        $this->assertSame(2, NumberSequence::query()->where('workspace_id', $workspace->id)->where('series', 'invoice')->value('next_value'));
        $this->assertSame('INV-0002', $this->issuedInvoice($workspace)->number);
    }

    /** Two different drafts issued at the same moment get two different, consecutive numbers. */
    public function test_two_drafts_issued_at_once_get_distinct_numbers(): void
    {
        $workspace = $this->billingWorkspace();
        $drafts = [$this->draft($workspace), $this->draft($workspace)];
        $owner = $workspace->owner;

        $outcomes = $this->race('number_sequences', null, 2, function (int $i) use ($owner, $drafts) {
            [$invoice] = app(IssueInvoice::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($drafts[$i]->id));

            return $invoice->number;
        }, prime: fn () => DB::table('number_sequences')->insert(['workspace_id' => $workspace->id, 'series' => 'invoice', 'next_value' => 1, 'created_at' => now(), 'updated_at' => now()]));

        $this->assertSame(['INV-0001', 'INV-0002'], $outcomes);
    }

    /** The very first numbers of a series, taken at the same moment, are still distinct (a deadlock is retried). */
    public function test_the_first_two_numbers_of_a_series_taken_at_once_are_distinct(): void
    {
        $workspace = $this->billingWorkspace();
        $drafts = [$this->draft($workspace), $this->draft($workspace)];
        $owner = $workspace->owner;
        $this->assertSame(0, NumberSequence::query()->count());

        $outcomes = $this->race('documents', null, 2, function (int $i) use ($owner, $drafts) {
            [$invoice] = app(IssueInvoice::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($drafts[$i]->id));

            return $invoice->number;
        });

        $this->assertSame(['INV-0001', 'INV-0002'], $outcomes);
        $this->assertSame(3, NumberSequence::query()->sole()->next_value);
    }

    /** A08-T06: two $100 payments against $143 open: only one commits. */
    public function test_two_simultaneous_payments_cannot_overpay(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        app(RecordPayment::class)->handle($workspace->owner, $invoice, 10000, Carbon::today()->toDateString(), null, $this->key('first'));
        $owner = $workspace->owner;

        $outcomes = $this->race('documents', $invoice->id, 2, function (int $i) use ($owner, $invoice) {
            try {
                app(RecordPayment::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($invoice->id), 10000, Carbon::today()->toDateString(), null, 'race-key-'.$i.'-00000000');

                return 'paid';
            } catch (ValidationException $e) {
                return 'refused: '.$e->errors()['amount'][0];
            }
        });

        $this->assertSame(['paid', 'refused: This payment would overpay the invoice. The open balance is $43.00.'], $outcomes);
        $this->assertSame(20000, (int) Payment::query()->where('document_id', $invoice->id)->sum('amount_minor'));
        $this->assertSame(4300, $invoice->refresh()->balanceMinor());
    }

    /** A08-T05 under concurrency: the same request key sent twice at once records one payment. */
    public function test_a_payment_retried_concurrently_with_one_key_posts_once(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $owner = $workspace->owner;

        $outcomes = $this->race('documents', $invoice->id, 2, function () use ($owner, $invoice) {
            [, $created] = app(RecordPayment::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($invoice->id), 10000, Carbon::today()->toDateString(), null, 'same-key-000000000');

            return $created ? 'recorded' : 'found';
        });

        $this->assertSame(['found', 'recorded'], $outcomes);
        $this->assertSame(14300, $invoice->refresh()->balanceMinor());
    }

    /** An estimate converted from two tabs at once yields one invoice draft. */
    public function test_two_simultaneous_conversions_create_one_invoice(): void
    {
        $workspace = $this->billingWorkspace();
        $estimate = $this->acceptedEstimate($workspace);
        $owner = $workspace->owner;

        $outcomes = $this->race('documents', $estimate->id, 2, function () use ($owner, $estimate) {
            [$invoice, $created] = app(ConvertEstimate::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($estimate->id));

            return ($created ? 'created ' : 'found ').$invoice->id;
        });

        $invoiceId = Document::query()->where('source_estimate_id', $estimate->id)->sole()->id;
        $this->assertSame(['created '.$invoiceId, 'found '.$invoiceId], $outcomes);
    }

    /** A credit note and a payment against the same open balance at once: together they never exceed it. */
    public function test_a_credit_note_and_a_payment_at_once_cannot_overpay(): void
    {
        $workspace = $this->billingWorkspace();
        $invoice = $this->issuedInvoice($workspace);
        $note = $this->creditNoteDraft($invoice, 20000);
        $owner = $workspace->owner;

        $outcomes = $this->race('documents', $invoice->id, 2, function (int $i) use ($owner, $invoice, $note) {
            try {
                if ($i === 0) {
                    app(IssueCreditNote::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($note->id));

                    return 'credited';
                }
                app(RecordPayment::class)->handle(User::query()->findOrFail($owner->id), Document::query()->findOrFail($invoice->id), 20000, Carbon::today()->toDateString(), null, 'race-key-credit-000000');

                return 'paid';
            } catch (ValidationException) {
                return 'refused';
            }
        });

        $this->assertContains($outcomes, [['credited', 'refused'], ['paid', 'refused']]);
        $invoice->refresh();
        $this->assertSame(4300, $invoice->balanceMinor());
        $this->assertSame(20000, $invoice->paidMinor() + $invoice->creditedMinor());
    }

    /** A recurring schedule run by cron and a page visit at the same moment makes one invoice for the period. */
    public function test_two_runs_of_one_schedule_at_once_make_one_invoice(): void
    {
        $workspace = $this->billingWorkspace();
        $schedule = $this->recurring($workspace, Document::today($workspace), ['mode' => RecurringInvoice::ISSUE]);

        $outcomes = $this->race('recurring_invoices', $schedule->id, 2, function () use ($schedule) {
            return (string) count(app(RunRecurringInvoice::class)->handle(RecurringInvoice::query()->findOrFail($schedule->id)));
        });

        $this->assertSame(['0', '1'], $outcomes);
        $this->assertSame(1, Document::query()->where('recurring_invoice_id', $schedule->id)->count());
        $this->assertSame(['INV-0001', 1], [Document::query()->where('recurring_invoice_id', $schedule->id)->value('number'), $schedule->refresh()->generated_count]);
    }

    /**
     * Hold a row lock, fork $count children that each run $work, release the
     * lock so they contend, and return their sorted outcomes.
     *
     * @return list<string>
     */
    private function race(string $table, ?int $id, int $count, \Closure $work, ?\Closure $prime = null): array
    {
        $prime?->__invoke();
        $results = sys_get_temp_dir().'/invoicekit-race-'.getmypid();
        @mkdir($results);

        $holder = $this->freshConnection('race_holder');
        $holder->beginTransaction();
        $id === null
            ? $holder->select("SELECT id FROM $table FOR UPDATE")
            : $holder->select("SELECT id FROM $table WHERE id = ? FOR UPDATE", [$id]);

        $children = [];
        for ($i = 0; $i < $count; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $this->runChild($i, $work, $results);
            }
            $children[] = $pid;
        }

        usleep(500_000);
        $holder->commit();
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::purge('race_holder');

        $outcomes = [];
        for ($i = 0; $i < $count; $i++) {
            $outcomes[] = trim((string) @file_get_contents("$results/$i"));
            @unlink("$results/$i");
        }
        @rmdir($results);
        sort($outcomes);

        return $outcomes;
    }

    private function runChild(int $index, \Closure $work, string $results): never
    {
        // The child must not touch the parent's connection: use a new one, then exit without cleanup.
        $connection = $this->freshConnection('race_child_'.$index);
        DB::setDefaultConnection($connection->getName());

        try {
            $outcome = (string) $work($index);
        } catch (\Throwable $e) {
            $outcome = 'error: '.get_class($e).': '.$e->getMessage();
        }

        file_put_contents("$results/$index", $outcome);
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    private function freshConnection(string $name): Connection
    {
        config(["database.connections.$name" => config('database.connections.'.config('database.default'))]);

        return DB::connection($name);
    }
}
