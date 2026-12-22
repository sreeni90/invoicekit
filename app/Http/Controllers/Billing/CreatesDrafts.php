<?php

namespace App\Http\Controllers\Billing;

use App\Models\Customer;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

trait CreatesDrafts
{
    protected function newDraftFormData(Workspace $workspace): array
    {
        return [
            'customers' => $workspace->customers()->active()->orderBy('name')->get(['id', 'name']),
            'products' => $workspace->products()->active()->orderBy('name')->get(['id', 'name', 'unit_minor']),
        ];
    }

    /**
     * The customer and an optional first line copied from the catalog.
     *
     * @return array{0: Customer, 1: list<array>}
     */
    protected function draftInput(Request $request, Workspace $workspace): array
    {
        $data = $request->validateWithBag('newDraft', [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('workspace_id', $workspace->getKey())->whereNull('archived_at')],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('workspace_id', $workspace->getKey())->whereNull('archived_at')],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [
            'customer_id.exists' => 'Choose one of your active customers.',
            'product_id.exists' => 'Choose one of your active products.',
        ]);

        $customer = $workspace->customers()->findOrFail($data['customer_id']);
        $lines = [];
        if (! empty($data['product_id'])) {
            $product = $workspace->products()->findOrFail($data['product_id']);
            $lines[] = [
                'product_id' => $product->id,
                'description' => $product->name,
                'quantity' => (int) ($data['quantity'] ?? 1),
                'unit_minor' => $product->unit_minor,
                'discount_bps' => 0,
                'tax_bps' => $product->tax_bps,
            ];
        }

        return [$customer, $lines];
    }
}
