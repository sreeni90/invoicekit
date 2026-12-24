<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\RecurringInvoice;
use App\Support\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Make the invoices a schedule owes up to today, one transaction per period.
 * The schedule row is locked while a period is made and the schedule moves
 * on, and each invoice records its period under a unique key, so two runs at
 * the same moment (cron and a page visit, or two servers) make one invoice
 * per period. Missed periods are caught up in order, at most MAX_PER_RUN at
 * a time. Lines are copied from the schedule as saved: catalog changes do
 * not reach it.
 */
class RunRecurringInvoice
{
    use WritesLines;

    public function __construct(private IssueInvoice $issue, private SendDocument $send) {}

    /** @return list<Document> the invoices made by this call */
    public function handle(RecurringInvoice $schedule, ?string $today = null, int $limit = RecurringInvoice::MAX_PER_RUN): array
    {
        $made = [];
        $collisions = 0;
        while (count($made) < $limit) {
            try {
                $invoice = DB::transaction(fn () => $this->nextPeriod($schedule, $today), attempts: 3);
            } catch (UniqueConstraintViolationException) {
                // Another run made this period between our checks and moved the schedule on: look again, once.
                if (++$collisions > 1) {
                    break;
                }

                continue;
            }
            if ($invoice === null) {
                break;
            }
            $made[] = $invoice;
        }

        return $made;
    }

    private function nextPeriod(RecurringInvoice $schedule, ?string $today): ?Document
    {
        $schedule = RecurringInvoice::query()->whereKey($schedule->getKey())->lockForUpdate()->first();
        if ($schedule === null || $schedule->isPaused() || $schedule->isEnded() || $schedule->next_on === null) {
            return null;
        }
        $workspace = $schedule->workspace;
        $today ??= Document::today($workspace);
        $periodOn = $schedule->next_on->toDateString();
        if ($periodOn > $today) {
            return null;
        }
        $schedule->forceFill(['last_run_at' => now()]);

        if ($schedule->isPastEnd($periodOn)) {
            $schedule->forceFill(['next_on' => null, 'ended_at' => now()])->save();

            return null;
        }
        $customer = $schedule->customer;
        if ($customer === null || $customer->isArchived()) {
            $schedule->forceFill(['paused_at' => now(), 'pause_reason' => 'The customer is archived.'])->save();
            ActivityLogger::record($workspace, null, 'billing.recurring.paused', $schedule, ['name' => $schedule->name]);

            return null;
        }
        if ($schedule->lines === []) {
            $schedule->forceFill(['paused_at' => now(), 'pause_reason' => 'The schedule has no lines.'])->save();

            return null;
        }

        $invoice = new Document;
        $invoice->forceFill([
            'workspace_id' => $workspace->getKey(),
            'kind' => Document::INVOICE,
            'customer_id' => $customer->getKey(),
            'recurring_invoice_id' => $schedule->getKey(),
            'period_on' => $periodOn,
            'period_ends_on' => $schedule->occurrence($schedule->next_index + 1)->subDay()->toDateString(),
            'state' => Document::DRAFT,
            'currency' => $schedule->currency,
            // The customer's details as they are now, so an address change reaches the next invoice.
            'customer_snapshot' => $customer->snapshot(),
            'payment_days' => $schedule->payment_days,
            'terms' => $schedule->terms,
            'internal_note' => $schedule->internal_note,
            'created_by' => $schedule->created_by,
        ])->save();
        $this->writeLines($invoice, $schedule->lines);
        ActivityLogger::record($workspace, null, 'billing.recurring.invoice_created', $invoice, ['name' => $schedule->name]);

        if ($schedule->mode === RecurringInvoice::ISSUE) {
            [$invoice] = $this->issue->handle(null, $invoice);
            if ($schedule->email_customer && $customer->email) {
                $this->send->handle(null, $invoice, $customer->email, 'recurring-'.$invoice->getKey());
            }
        }

        // Move on to the next period, or end the schedule if it has none left.
        $nextIndex = $schedule->next_index + 1;
        $schedule->forceFill(['next_index' => $nextIndex, 'generated_count' => $schedule->generated_count + 1]);
        $nextOn = $schedule->occurrence($nextIndex)->toDateString();
        $schedule->forceFill($schedule->isPastEnd($nextOn)
            ? ['next_on' => null, 'ended_at' => now()]
            : ['next_on' => $nextOn])->save();

        return $invoice->refresh();
    }
}
