<?php

namespace App\Support\Billing;

use App\Actions\Billing\RunRecurringInvoice;
use App\Models\Document;
use App\Models\RecurringInvoice;
use App\Models\Workspace;
use App\Support\Scheduler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Finds schedules with a period due and makes their invoices. Cron runs it
 * every hour. Without cron, a visit to the invoice pages runs it for that
 * workspace after the response is sent, at most every ten minutes, so a
 * shared host without a scheduler still bills on time when someone signs in.
 */
class RecurringRunner
{
    public function __construct(private RunRecurringInvoice $run) {}

    /** @return int invoices made */
    public function all(): int
    {
        // Workspaces have their own timezones; "due" is checked per schedule against its workspace's today.
        $horizon = Carbon::now('UTC')->addDay()->toDateString();
        $count = 0;
        RecurringInvoice::query()->due($horizon)->with('workspace')->chunkById(100, function ($schedules) use (&$count) {
            foreach ($schedules as $schedule) {
                $count += $this->runOne($schedule);
            }
        });

        return $count;
    }

    /** @return int invoices made */
    public function forWorkspace(Workspace $workspace): int
    {
        $count = 0;
        foreach ($workspace->recurringInvoices()->due(Document::today($workspace))->get() as $schedule) {
            $count += $this->runOne($schedule);
        }

        return $count;
    }

    /** When the scheduler is not running, catch the workspace up after this response. */
    public static function catchUpAfterResponse(Workspace $workspace): void
    {
        if (Scheduler::isRunning() || ! Cache::add('recurring-catch-up:'.$workspace->getKey(), 1, now()->addMinutes(10))) {
            return;
        }
        defer(fn () => app(self::class)->forWorkspace($workspace));
    }

    private function runOne(RecurringInvoice $schedule): int
    {
        try {
            return count($this->run->handle($schedule));
        } catch (Throwable $e) {
            // One broken schedule must not stop the others; it is retried on the next run.
            report($e);

            return 0;
        }
    }
}
