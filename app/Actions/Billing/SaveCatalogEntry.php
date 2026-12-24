<?php

namespace App\Actions\Billing;

use App\Models\BillingProfile;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ActivityLogger;

/** Create or update a customer or product. Documents already holding copies are untouched. */
class SaveCatalogEntry
{
    public function customer(User $actor, Workspace $workspace, array $data, ?Customer $customer = null): Customer
    {
        $customer ??= new Customer;
        $customer->fill($data);
        $customer->workspace_id = $workspace->getKey();
        $customer->save();
        ActivityLogger::record($workspace, $actor, 'billing.customer.saved', $customer, ['name' => $customer->name]);

        return $customer;
    }

    public function product(User $actor, Workspace $workspace, array $data, ?Product $product = null): Product
    {
        $product ??= new Product;
        $product->fill($data);
        // A new product without a currency is priced in the workspace's default currency.
        if (! $product->exists && ! isset($data['currency'])) {
            $product->currency = BillingProfile::for($workspace)->currency;
        }
        $product->workspace_id = $workspace->getKey();
        $product->save();
        ActivityLogger::record($workspace, $actor, 'billing.product.saved', $product, ['name' => $product->name]);

        return $product;
    }

    /** Referenced records are archived, not deleted. Archiving hides them from new drafts. */
    public function archive(User $actor, Workspace $workspace, Customer|Product $entry, bool $archived = true): void
    {
        $entry->forceFill(['archived_at' => $archived ? now() : null])->save();
        $type = $entry instanceof Customer ? 'customer' : 'product';
        ActivityLogger::record($workspace, $actor, 'billing.'.$type.($archived ? '.archived' : '.restored'), $entry, ['name' => $entry->name]);
    }
}
