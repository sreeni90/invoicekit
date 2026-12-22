<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A workspace's billing identity and defaults. Changes never touch sent or issued documents. */
class BillingProfile extends Model
{
    protected $fillable = [
        'business_name', 'address', 'email', 'tax_id', 'currency', 'invoice_prefix',
        'estimate_prefix', 'payment_days', 'estimate_days', 'default_terms',
    ];

    protected function casts(): array
    {
        return ['payment_days' => 'integer', 'estimate_days' => 'integer'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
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
            'payment_days' => 30,
            'estimate_days' => 30,
        ]);
    }
}
