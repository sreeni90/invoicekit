<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One priced line. Amounts are calculated on the server and frozen with the document. */
class DocumentLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer', 'quantity' => 'integer', 'unit_minor' => 'integer',
            'discount_bps' => 'integer', 'tax_bps' => 'integer', 'base_minor' => 'integer',
            'discount_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
