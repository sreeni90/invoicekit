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

    /** Adds paid_minor: the sum of posted payments. */
    public function scopeWithPaid(Builder $query): void
    {
        $query->withSum('payments as paid_minor', 'amount_minor');
    }

    /**
     * Filter issued invoices by derived payment status.
     * unpaid: nothing paid yet; partial: some paid, some open; paid: nothing open;
     * overdue: something open and the due date has passed.
     */
    public function scopePaymentStatus(Builder $query, string $status, string $today): void
    {
        $paid = '(SELECT COALESCE(SUM(p.amount_minor), 0) FROM payments p WHERE p.document_id = documents.id)';
        $query->where('kind', self::INVOICE)->where('state', self::ISSUED);

        match ($status) {
            'unpaid' => $query->whereRaw("$paid = 0"),
            'partial' => $query->whereRaw("$paid > 0")->whereRaw("$paid < documents.total_minor"),
            'paid' => $query->whereRaw("$paid >= documents.total_minor"),
            'overdue' => $query->whereRaw("$paid < documents.total_minor")->whereDate('due_on', '<', $today),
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

    public function isDraft(): bool
    {
        return $this->state === self::DRAFT;
    }

    /** Sent estimates and issued (or voided) invoices are frozen. */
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
        return $this->isEstimate() ? 'Estimate' : 'Invoice';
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

    public function balanceMinor(): int
    {
        if (! $this->isIssued()) {
            return 0;
        }

        return max(0, $this->total_minor - $this->paidMinor());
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

    /** unpaid, partial or paid for issued invoices; null otherwise. */
    public function paymentStatus(): ?string
    {
        if (! $this->isIssued()) {
            return null;
        }
        $paid = $this->paidMinor();

        return match (true) {
            $paid <= 0 => 'unpaid',
            $paid < $this->total_minor => 'partial',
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
            $label = ucfirst($this->paymentStatus());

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
