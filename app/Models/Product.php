<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    protected $fillable = ['name', 'unit_minor', 'currency', 'tax_bps'];

    protected function casts(): array
    {
        return ['unit_minor' => 'integer', 'tax_bps' => 'integer', 'archived_at' => 'datetime'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function scopeInCurrency(Builder $query, string $currency): void
    {
        $query->where('currency', $currency);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
