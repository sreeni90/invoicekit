<?php

namespace App\Models;

use App\Support\Billing\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * An estimate or an invoice. Drafts are editable; once an estimate is sent or
 * an invoice issued, its number, parties and lines are frozen. Payment status
 * and overdue are derived from posted payments and the due date, never stored.
 */
class Document extends Model
{
    public const ESTIMATE = 'estimate';

    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    public const DRAFT = 'draft';

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const ISSUED = 'issued';

    public const VOID = 'void';

    // Kind, state, number, snapshots and totals change only through the InvoiceKit actions.
    protected $fillable = ['expires_on', 'payment_days', 'terms', 'internal_note'];

    protected function casts(): array
    {
        return [
            'customer_snapshot' => 'array',
            'party_snapshot' => 'array',
            'issued_on' => 'date',
            'period_on' => 'date',
            'period_ends_on' => 'date',
            'due_on' => 'date',
            'expires_on' => 'date',
            'responded_on' => 'date',
            'voided_at' => 'datetime',
            'payment_days' => 'integer',
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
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

    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class)->orderBy('position');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('paid_on')->orderBy('id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(DocumentLink::class)->latest('id');
    }

    public function sourceEstimate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_estimate_id');
    }

    public function convertedInvoice(): HasOne
    {
        return $this->hasOne(self::class, 'source_estimate_id');
    }

    /** Credit notes written against this invoice, drafts included. */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'credited_invoice_id')->latest('id');
    }

    public function creditedInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'credited_invoice_id');
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeEstimates(Builder $query): void
    {
        $query->where('kind', self::ESTIMATE);
    }

    public function scopeInvoices(Builder $query): void
    {
        $query->where('kind', self::INVOICE);
    }

    public function scopeCreditNotes(Builder $query): void
    {
        $query->where('kind', self::CREDIT_NOTE);
    }

    /** Adds paid_minor (posted payments) and credited_minor (issued credit notes). */
    public function scopeWithPaid(Builder $query): void
    {
        $query->withSum('payments as paid_minor', 'amount_minor')
            ->selectSub(self::creditedSql(), 'credited_minor');
    }

    /** SQL for the sum of issued credit notes against the outer documents row. */
    public static function creditedSql(): string
    {
        return "(SELECT COALESCE(SUM(c.total_minor), 0) FROM documents c WHERE c.credited_invoice_id = documents.id AND c.kind = 'credit_note' AND c.state = 'issued')";
    }

    /**
     * Filter issued invoices by derived payment status. Credit notes count
     * towards settling an invoice, like payments.
     * unpaid: nothing paid or credited yet; partial: some settled, some open;
     * paid: nothing open; overdue: something open and the due date has passed.
     */
    public function scopePaymentStatus(Builder $query, string $status, string $today): void
    {
        $paid = '(SELECT COALESCE(SUM(p.amount_minor), 0) FROM payments p WHERE p.document_id = documents.id)';
        $settled = '('.$paid.' + '.self::creditedSql().')';
        $query->where('kind', self::INVOICE)->where('state', self::ISSUED);

        match ($status) {
            'unpaid' => $query->whereRaw("$settled = 0"),
            'partial' => $query->whereRaw("$settled > 0")->whereRaw("$settled < documents.total_minor"),
            'paid' => $query->whereRaw("$settled >= documents.total_minor"),
            'overdue' => $query->whereRaw("$settled < documents.total_minor")->whereDate('due_on', '<', $today),
        };
    }

    public function isEstimate(): bool
    {
        return $this->kind === self::ESTIMATE;
    }

    public function isInvoice(): bool
    {
        return $this->kind === self::INVOICE;
    }

    public function isCreditNote(): bool
    {
        return $this->kind === self::CREDIT_NOTE;
    }

    public function isDraft(): bool
    {
        return $this->state === self::DRAFT;
    }

    /** Sent estimates and issued (or voided) invoices and credit notes are frozen. */
    public function isFrozen(): bool
    {
        return $this->party_snapshot !== null;
    }

    public function isIssued(): bool
    {
        return $this->isInvoice() && $this->state === self::ISSUED;
    }

    public function kindLabel(): string
    {
        return match ($this->kind) {
            self::ESTIMATE => 'Estimate',
            self::CREDIT_NOTE => 'Credit note',
            default => 'Invoice',
        };
    }

    /** The number series a kind draws from. */
    public static function seriesFor(string $kind): string
    {
        return $kind;
    }

    public function title(): string
    {
        return $this->kindLabel().' '.($this->number ?? 'draft #'.$this->getKey());
    }

    public function paidMinor(): int
    {
        if (array_key_exists('paid_minor', $this->attributes)) {
            return (int) $this->attributes['paid_minor'];
        }

        return (int) $this->payments()->sum('amount_minor');
    }

    /** The sum of issued credit notes against this invoice. */
    public function creditedMinor(): int
    {
        if (array_key_exists('credited_minor', $this->attributes)) {
            return (int) $this->attributes['credited_minor'];
        }
        if (! $this->isInvoice()) {
            return 0;
        }

        return (int) self::query()->creditNotes()->where('credited_invoice_id', $this->getKey())->where('state', self::ISSUED)->sum('total_minor');
    }

    /** What the customer still owes: the total less payments and issued credit notes. */
    public function balanceMinor(): int
    {
        if (! $this->isIssued()) {
            return 0;
        }

        return max(0, $this->total_minor - $this->paidMinor() - $this->creditedMinor());
    }

    /** A sent estimate whose expiration date has passed is expired. */
    public function isExpired(string $today): bool
    {
        return $this->isEstimate() && $this->state === self::SENT && $this->expires_on !== null && $this->expires_on->toDateString() < $today;
    }

    public function isOverdue(string $today): bool
    {
        return $this->isIssued() && $this->balanceMinor() > 0 && $this->due_on !== null && $this->due_on->toDateString() < $today;
    }

    /** unpaid, partial, paid or credited for issued invoices; null otherwise. */
    public function paymentStatus(): ?string
    {
        if (! $this->isIssued()) {
            return null;
        }
        $paid = $this->paidMinor();
        $settled = $paid + $this->creditedMinor();

        return match (true) {
            $settled <= 0 => 'unpaid',
            $settled < $this->total_minor => 'partial',
            $paid <= 0 => 'credited',
            default => 'paid',
        };
    }

    /** The label shown in lists and on the document page. */
    public function statusLabel(string $today): string
    {
        if ($this->isExpired($today)) {
            return 'Expired';
        }
        if ($this->isIssued()) {
            $label = match ($this->paymentStatus()) {
                'partial' => $this->paidMinor() > 0 ? 'Partial' : 'Partly credited',
                default => ucfirst($this->paymentStatus()),
            };

            return $this->isOverdue($today) ? $label.', overdue' : $label;
        }

        return ucfirst($this->state);
    }

    public function money(int $minor): string
    {
        return Money::format($minor, $this->currency);
    }

    /** Today's date in the workspace's timezone. */
    public static function today(Workspace $workspace): string
    {
        return Carbon::now($workspace->timezone ?: 'UTC')->toDateString();
    }
}
