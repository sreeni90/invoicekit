<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Support\Billing\LineCalculator;

/** Replaces a draft's lines and recalculates its totals from them. Call inside a transaction. */
trait WritesLines
{
    /**
     * @param  list<array{product_id: ?int, description: string, quantity: int, unit_minor: int, discount_bps: int, tax_bps: int}>  $lines
     */
    protected function writeLines(Document $document, array $lines): void
    {
        $document->lines()->delete();
        $calculated = [];
        foreach (array_values($lines) as $position => $line) {
            $amounts = LineCalculator::line($line['quantity'], $line['unit_minor'], $line['discount_bps'], $line['tax_bps']);
            $calculated[] = $amounts;
            $document->lines()->create([
                'position' => $position + 1,
                'product_id' => $line['product_id'] ?? null,
                'description' => $line['description'],
                'quantity' => $line['quantity'],
                'unit_minor' => $line['unit_minor'],
                'discount_bps' => $line['discount_bps'],
                'tax_bps' => $line['tax_bps'],
                ...$amounts,
            ]);
        }

        $document->forceFill(LineCalculator::totals($calculated))->save();
    }

    /** @return list<array{product_id: ?int, description: string, quantity: int, unit_minor: int, discount_bps: int, tax_bps: int}> */
    protected function currentLines(Document $document): array
    {
        return $document->lines()->get()->map(fn ($line) => $line->only(['product_id', 'description', 'quantity', 'unit_minor', 'discount_bps', 'tax_bps']))->all();
    }
}
