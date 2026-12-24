<?php

namespace App\Models;

use App\Support\Billing\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A recurring invoice: a customer, a currency, a frozen set of lines and a
 * schedule. Each period makes one invoice, as a draft to review or issued
 * at once. Occurrence n falls on anchor_on plus n intervals; months never
 * overflow, so a schedule that starts on the 31st bills on the last day of
 * shorter months and on the 31st again when the month has one.
 */
class RecurringInvoice extends Model
{
    public const UNITS = ['week' => 'week', 'month' => 'month', 'year' => 'year'];

    public const DRAFT = 'draft';

    public const ISSUE = 'issue';

    /** At most this many periods are made in one run; the next run continues. */
    public const MAX_PER_RUN = 12;

    // Schedule state (anchor, index, counts, pause) changes only through the recurring actions.
    protected $fillable = ['name', 'mode', 'email_customer', 'payment_days', 'terms', 'internal_note'];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'anchor_on' => 'date',
            'next_on' => 'date',
            'ends_on' => 'date',
            'interval_count' => 'integer',
            'next_index' => 'integer',
            'max_count' => 'integer',
            'generated_count' => 'integer',
            'payment_days' => 'integer',
            'total_minor' => 'integer',
            'email_customer' => 'boolean',
            'paused_at' => 'datetime',
            'ended_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The invoices this schedule made, newest first. */
    public function invoices(): HasMany
    {
        return $this->hasMany(Document::class)->latest('period_on')->latest('id');
    }

    /** Schedules with a period due on or before the given date. */
    public function scopeDue(Builder $query, string $date): void
    {
        $query->whereNull('paused_at')->whereNull('ended_at')->whereNotNull('next_on')->whereDate('next_on', '<=', $date);
    }

    /** The date of occurrence $n (0 is the anchor). */
    public function occurrence(int $n): Carbon
    {
        return self::occurrenceOf($this->anchor_on->toDateString(), $this->interval_unit, $this->interval_count, $n);
    }

    public static function occurrenceOf(string $anchor, string $unit, int $count, int $n): Carbon
    {
        $date = Carbon::parse($anchor)->startOfDay();
        $steps = $count * $n;

        return match ($unit) {
            'week' => $date->addWeeks($steps),
            'month' => $date->addMonthsNoOverflow($steps),
            'year' => $date->addYearsNoOverflow($steps),
        };
    }

    /** Whether a period starting on $date falls after the end date, or the schedule has made all its invoices. */
    public function isPastEnd(string $date): bool
    {
        return ($this->ends_on !== null && $date > $this->ends_on->toDateString())
            || ($this->max_count !== null && $this->generated_count >= $this->max_count);
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    public function isEnded(): bool
    {
        return $this->ended_at !== null;
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->isEnded() => 'Ended',
            $this->isPaused() => 'Paused',
            default => 'Active',
        };
    }

    /** "Every month", "Every 2 weeks". */
    public function intervalLabel(): string
    {
        return self::describeInterval($this->interval_unit, $this->interval_count);
    }

    public static function describeInterval(string $unit, int $count): string
    {
        return $count === 1 ? 'Every '.$unit : 'Every '.$count.' '.$unit.'s';
    }

    public function money(int $minor): string
    {
        return Money::format($minor, $this->currency);
    }
}
