<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\Product;
use App\Models\User;
use App\Support\Billing\LineCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Append a catalog product to a draft, copying its name, price and tax rate as they are now. */
class AddCatalogLine
{
    use LocksDocument, WritesLines;

    public function handle(User $actor, Document $document, Product $product, int $quantity): Document
    {
        abort_unless((int) $product->workspace_id === (int) $document->workspace_id, 404);

        return DB::transaction(function () use ($document, $product, $quantity) {
            $document = $this->lock($document);
            $this->requireDraft($document);
            if ($product->isArchived()) {
                throw ValidationException::withMessages(['product_id' => 'This product is archived.']);
            }
            if ($product->currency !== $document->currency) {
                // Prices are never converted between currencies.
                throw ValidationException::withMessages(['product_id' => $product->name.' is priced in '.$product->currency.', but this '.strtolower($document->kindLabel()).' is in '.$document->currency.'.']);
            }

            $lines = $this->currentLines($document);
            if (count($lines) >= LineCalculator::MAX_LINES) {
                throw ValidationException::withMessages(['product_id' => 'A document can have at most '.LineCalculator::MAX_LINES.' lines.']);
            }
            $lines[] = [
                'product_id' => $product->getKey(),
                'description' => $product->name,
                'quantity' => $quantity,
                'unit_minor' => $product->unit_minor,
                'discount_bps' => 0,
                'tax_bps' => $product->tax_bps,
            ];
            $this->writeLines($document, $lines);

            return $document->refresh();
        });
    }
}
