<?php

namespace App\Actions\Billing;

use App\Models\Customer;
use App\Models\Document;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ActivityLogger;
use App\Support\Billing\LineCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create or change a recurring invoice. Changing the interval or the next
 * date restarts the schedule from that date. Invoices already made are
 * never touched.
 */
class SaveRecurringInvoice
{
    /**
     * @param  array{name: string, currency: string, interval_unit: string, interval_count: int, next_on: string, ends_on: ?string, max_count: ?int, mode: string, email_customer: bool, payment_days: int, terms: ?string, internal_note: ?string}  $data
     * @param  list<array>  $lines  normalized by LineInput
     */
    public function handle(User $actor, Workspace $workspace, Customer $customer, array $data, array $lines, ?RecurringInvoice $schedule = null): RecurringInvoice
    {
        abort_unless((int) $customer->workspace_id === (int) $workspace->getKey(), 404);
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line. Each invoice copies these lines.']);
        }
        $amounts = array_map(fn ($l) => LineCalculator::line($l['quantity'], $l['unit_minor'], $l['discount_bps'], $l['tax_bps']), $lines);
        $total = LineCalculator::totals($amounts)['total_minor'];
        $today = Document::today($workspace);

        return DB::transaction(function () use ($actor, $workspace, $customer, $data, $lines, $schedule, $total, $today) {
            if ($schedule === null) {
                $schedule = new RecurringInvoice;
                $schedule->forceFill(['workspace_id' => $workspace->getKey(), 'created_by' => $actor->getKey(), 'generated_count' => 0]);
                $restart = true;
            } else {
                $schedule = RecurringInvoice::query()->whereKey($schedule->getKey())->where('workspace_id', $workspace->getKey())->lockForUpdate()->firstOrFail();
                $restart = $schedule->interval_unit !== $data['interval_unit']
                    || $schedule->interval_count !== (int) $data['interval_count']
                    || $schedule->next_on?->toDateString() !== $data['next_on'];
            }

            if ($restart && $data['next_on'] < $today) {
                throw ValidationException::withMessages(['next_on' => 'Choose today or a later date for the next invoice.']);
            }
            $lastPeriod = $schedule->exists ? $schedule->invoices()->max('period_on') : null;
            if ($restart && $lastPeriod !== null && $data['next_on'] <= substr((string) $lastPeriod, 0, 10)) {
                throw ValidationException::withMessages(['next_on' => 'An invoice for '.substr((string) $lastPeriod, 0, 10).' was already made. Choose a later date.']);
            }
            if ($data['ends_on'] !== null && $data['ends_on'] < $data['next_on']) {
                throw ValidationException::withMessages(['ends_on' => 'The end date must be on or after the next invoice date.']);
            }
            if ($data['max_count'] !== null && $data['max_count'] <= $schedule->generated_count) {
                throw ValidationException::withMessages(['max_count' => 'This schedule has already made '.$schedule->generated_count.' invoices. Allow more, or leave the field empty.']);
            }

            $schedule->fill([
                'name' => $data['name'],
                'mode' => $data['mode'],
                'email_customer' => $data['mode'] === RecurringInvoice::ISSUE && $data['email_customer'],
                'payment_days' => $data['payment_days'],
                'terms' => $data['terms'],
                'internal_note' => $data['internal_note'],
            ]);
            $schedule->forceFill([
                'customer_id' => $customer->getKey(),
                'currency' => $data['currency'],
                'interval_unit' => $data['interval_unit'],
                'interval_count' => (int) $data['interval_count'],
                'ends_on' => $data['ends_on'],
                'max_count' => $data['max_count'],
                'lines' => array_values($lines),
                'total_minor' => $total,
            ]);
            if ($restart) {
                $schedule->forceFill(['anchor_on' => $data['next_on'], 'next_index' => 0, 'next_on' => $data['next_on']]);
            }
            // A schedule that had ended runs again when its new end allows another period.
            if ($schedule->next_on !== null || $schedule->isEnded()) {
                $next = $schedule->next_on?->toDateString() ?? $schedule->occurrence($schedule->next_index)->toDateString();
                $schedule->forceFill($schedule->isPastEnd($next)
                    ? ['next_on' => null, 'ended_at' => $schedule->ended_at ?? now()]
                    : ['next_on' => $next, 'ended_at' => null]);
            }
            $fields = array_keys($schedule->getDirty());
            $schedule->save();

            ActivityLogger::record($workspace, $actor, 'billing.recurring.saved', $schedule, ['name' => $schedule->name, 'fields' => $fields]);

            return $schedule;
        });
    }

    /** Pause a schedule: nothing is made until it resumes. */
    public function pause(User $actor, RecurringInvoice $schedule): RecurringInvoice
    {
        return DB::transaction(function () use ($actor, $schedule) {
            $schedule = RecurringInvoice::query()->whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
            if (! $schedule->isPaused() && ! $schedule->isEnded()) {
                $schedule->forceFill(['paused_at' => now(), 'pause_reason' => null])->save();
                ActivityLogger::record($schedule->workspace, $actor, 'billing.recurring.paused', $schedule, ['name' => $schedule->name]);
            }

            return $schedule;
        });
    }

    /**
     * Resume a paused schedule. Periods that fell while it was paused are
     * skipped, so resuming never sends a pile of back invoices.
     */
    public function resume(User $actor, RecurringInvoice $schedule): RecurringInvoice
    {
        return DB::transaction(function () use ($actor, $schedule) {
            $schedule = RecurringInvoice::query()->whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
            if (! $schedule->isPaused() || $schedule->isEnded()) {
                return $schedule;
            }
            $customer = $schedule->customer;
            if ($customer === null || $customer->isArchived()) {
                throw ValidationException::withMessages(['schedule' => 'Restore the customer before resuming this schedule.']);
            }

            $today = Document::today($schedule->workspace);
            $index = $schedule->next_index;
            // Every interval is at least a week, so this stays short even after years.
            while ($schedule->occurrence($index)->toDateString() < $today) {
                $index++;
            }
            $next = $schedule->occurrence($index)->toDateString();
            $schedule->forceFill(['paused_at' => null, 'pause_reason' => null, 'next_index' => $index]);
            $schedule->forceFill($schedule->isPastEnd($next) ? ['next_on' => null, 'ended_at' => now()] : ['next_on' => $next])->save();
            ActivityLogger::record($schedule->workspace, $actor, 'billing.recurring.resumed', $schedule, ['name' => $schedule->name]);

            return $schedule;
        });
    }

    /**
     * A paused schedule that repeats an invoice's lines every month, from a
     * month after it was issued. It makes nothing until it is reviewed and
     * resumed.
     */
    public function fromInvoice(User $actor, Document $invoice): RecurringInvoice
    {
        abort_unless($invoice->isInvoice() && $invoice->customer !== null, 404);
        $workspace = $invoice->workspace;
        $base = $invoice->issued_on?->toDateString() ?? Document::today($workspace);
        $next = RecurringInvoice::occurrenceOf($base, 'month', 1, 1)->toDateString();
        $today = Document::today($workspace);
        while ($next < $today) {
            $next = RecurringInvoice::occurrenceOf($next, 'month', 1, 1)->toDateString();
        }
        $lines = $invoice->lines()->get()->map(fn ($l) => $l->only(['product_id', 'description', 'quantity', 'unit_minor', 'discount_bps', 'tax_bps']))->all();
        if ($lines === []) {
            throw ValidationException::withMessages(['schedule' => 'Add lines to the invoice before repeating it.']);
        }

        return DB::transaction(function () use ($actor, $workspace, $invoice, $next, $lines) {
            $schedule = $this->handle($actor, $workspace, $invoice->customer, [
                'name' => Str::limit('Repeat of '.($invoice->number ?? 'draft #'.$invoice->id).' for '.($invoice->customer_snapshot['name'] ?? ''), 157),
                'currency' => $invoice->currency,
                'interval_unit' => 'month',
                'interval_count' => 1,
                'next_on' => $next,
                'ends_on' => null,
                'max_count' => null,
                'mode' => RecurringInvoice::DRAFT,
                'email_customer' => false,
                'payment_days' => $invoice->payment_days,
                'terms' => $invoice->terms,
                'internal_note' => null,
            ], $lines);
            $schedule->forceFill(['paused_at' => now(), 'pause_reason' => 'New: review the schedule, then resume it.'])->save();

            return $schedule;
        });
    }
}
