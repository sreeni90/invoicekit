<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $fillable = ['name', 'email', 'address', 'currency'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** The currency new drafts for this customer start in: its own, or the workspace's default. */
    public function billingCurrency(BillingProfile $profile): string
    {
        return $this->currency ?: $profile->currency;
    }

    /** The details a draft copies. */
    public function snapshot(): array
    {
        return ['name' => $this->name, 'email' => $this->email, 'address' => $this->address];
    }
}
