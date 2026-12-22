<?php

namespace App\Support\Billing;

use App\Models\Workspace;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Turns the editor's line rows into validated values. Blank rows and rows
 * marked for removal are dropped. Amounts and rates are parsed from text;
 * any total the browser sends is ignored.
 */
final class LineInput
{
    /**
     * @return list<array{product_id: ?int, description: string, quantity: int, unit_minor: int, discount_bps: int, tax_bps: int}>
     */
    public static function normalize(Workspace $workspace, mixed $rows): array
    {
        $rows = is_array($rows) ? array_values($rows) : [];
        $errors = [];
        $lines = [];

        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! empty($row['remove'])) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $quantity = trim((string) ($row['quantity'] ?? ''));
            $unit = trim((string) ($row['unit'] ?? ''));
            if ($description === '' && $unit === '' && ($quantity === '' || $quantity === '1')) {
                continue; // an untouched blank row
            }

            $n = $i + 1;
            if ($description === '') {
                $errors["lines.$i.description"] = "Line $n needs a description.";
            } elseif (mb_strlen($description) > 500) {
                $errors["lines.$i.description"] = "Line $n's description is longer than 500 characters.";
            }
            if (! preg_match('/^\d{1,6}$/', $quantity) || (int) $quantity < 1 || (int) $quantity > LineCalculator::MAX_QUANTITY) {
                $errors["lines.$i.quantity"] = "Line $n's quantity must be a whole number from 1 to ".number_format(LineCalculator::MAX_QUANTITY).'.';
            }
            try {
                $unitMinor = Money::parse($unit === '' ? 'x' : $unit);
                if ($unitMinor > Money::MAX_UNIT_MINOR) {
                    throw new InvalidArgumentException;
                }
            } catch (InvalidArgumentException) {
                $errors["lines.$i.unit"] = "Line $n's unit price must be an amount like 125 or 125.00, up to 9,999,999.99.";
                $unitMinor = 0;
            }
            $rates = [];
            foreach (['discount' => 'discount', 'tax' => 'tax rate'] as $field => $label) {
                try {
                    $rates[$field] = Percent::parse((string) ($row[$field] ?? ''));
                } catch (InvalidArgumentException) {
                    $errors["lines.$i.$field"] = "Line $n's $label must be a percentage from 0 to 100, like 8 or 8.25.";
                    $rates[$field] = 0;
                }
            }

            $productId = isset($row['product_id']) && preg_match('/^\d+$/', (string) $row['product_id'])
                ? (int) $row['product_id'] : null;
            if ($productId !== null && ! $workspace->products()->whereKey($productId)->exists()) {
                $productId = null; // never link another workspace's product
            }

            $lines[] = [
                'product_id' => $productId,
                'description' => $description,
                'quantity' => (int) $quantity,
                'unit_minor' => $unitMinor,
                'discount_bps' => $rates['discount'],
                'tax_bps' => $rates['tax'],
            ];
        }

        if (count($lines) > LineCalculator::MAX_LINES) {
            $errors['lines'] = 'A document can have at most '.LineCalculator::MAX_LINES.' lines.';
        }

        if ($errors === []) {
            foreach ($lines as $i => $line) {
                try {
                    LineCalculator::line($line['quantity'], $line['unit_minor'], $line['discount_bps'], $line['tax_bps']);
                } catch (InvalidArgumentException) {
                    $errors["lines.$i.unit"] = 'Line '.($i + 1).' is too large. Split it into smaller lines.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }
}
