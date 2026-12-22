<?php

namespace App\Support\Billing;

use App\Models\BillingProfile;
use App\Models\Document;
use App\Models\Workspace;

/**
 * The business and customer details printed on a document, captured once
 * when it is sent or issued. Later edits to the profile, customer or catalog
 * never reach a frozen document.
 */
final class PartySnapshot
{
    public static function capture(Workspace $workspace, Document $document): array
    {
        $profile = BillingProfile::for($workspace);

        return [
            'business' => [
                'name' => $profile->business_name,
                'address' => $profile->address,
                'email' => $profile->email,
                'tax_id' => $profile->tax_id,
                'logo_path' => $profile->logo_path,
            ],
            'customer' => [
                'name' => $document->customer_snapshot['name'] ?? '',
                'email' => $document->customer_snapshot['email'] ?? null,
                'address' => $document->customer_snapshot['address'] ?? null,
            ],
        ];
    }
}
