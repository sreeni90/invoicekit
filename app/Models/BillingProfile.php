<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A workspace's billing identity and defaults. Changes never touch sent or issued documents. */
class BillingProfile extends Model
{
    protected $fillable = [
        'business_name', 'address', 'email', 'tax_id', 'currency', 'invoice_prefix',
        'estimate_prefix', 'credit_note_prefix', 'payment_days', 'estimate_days', 'default_terms',
    ];

    protected function casts(): array
    {
        return ['payment_days' => 'integer', 'estimate_days' => 'integer'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The number prefix for a document kind. */
    public function prefixFor(string $kind): string
    {
        return match ($kind) {
            Document::ESTIMATE => $this->estimate_prefix,
            Document::CREDIT_NOTE => $this->credit_note_prefix ?: 'CN-',
            default => $this->invoice_prefix,
        };
    }

    /** The profile to use for a workspace, with defaults when none was saved yet. */
    public static function for(Workspace $workspace): self
    {
        return $workspace->billingProfile()->first() ?? (new self)->forceFill([
            'workspace_id' => $workspace->getKey(),
            'business_name' => $workspace->name,
            'currency' => 'USD',
            'invoice_prefix' => 'INV-',
            'estimate_prefix' => 'EST-',
            'credit_note_prefix' => 'CN-',
            'payment_days' => 30,
            'estimate_days' => 30,
        ]);
    }
}
