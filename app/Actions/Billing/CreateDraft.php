<?php

namespace App\Actions\Billing;

use App\Models\BillingProfile;
use App\Models\Customer;
use App\Models\Document;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ActivityLogger;
use App\Support\Billing\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Start an estimate or invoice draft. The customer's details, terms and
 * default dates are copied from the current records, and lines are
 * calculated on the server. The currency is the one chosen, else the
 * customer's billing currency, else the workspace default.
 */
class CreateDraft
{
    use WritesLines;

    public function handle(User $actor, Workspace $workspace, string $kind, Customer $customer, array $lines = [], ?string $expiresOn = null, ?string $currency = null): Document
    {
        abort_unless((int) $customer->workspace_id === (int) $workspace->getKey(), 404);
        $profile = BillingProfile::for($workspace);
        $currency ??= $customer->billingCurrency($profile);
        abort_unless(Money::isCurrency($currency), 422);

        return DB::transaction(function () use ($actor, $workspace, $kind, $customer, $lines, $expiresOn, $profile, $currency) {
            $document = new Document;
            $document->forceFill([
                'workspace_id' => $workspace->getKey(),
                'kind' => $kind,
                'customer_id' => $customer->getKey(),
                'state' => Document::DRAFT,
                'currency' => $currency,
                'customer_snapshot' => $customer->snapshot(),
                'payment_days' => $profile->payment_days,
                'expires_on' => $kind === Document::ESTIMATE
                    ? ($expiresOn ?? Carbon::parse(Document::today($workspace))->addDays($profile->estimate_days)->toDateString())
                    : null,
                'terms' => $profile->default_terms,
                'created_by' => $actor->getKey(),
            ])->save();

            $this->writeLines($document, $lines);
            ActivityLogger::record($workspace, $actor, 'billing.'.$kind.'.created', $document);

            return $document->refresh();
        });
    }
}
