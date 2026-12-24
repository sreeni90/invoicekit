<?php

namespace App\Actions\Billing;

use App\Models\Document;
use App\Models\Payment;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\Billing\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Post a payment against an issued invoice. The invoice row is locked while
 * the open balance is checked, so two payments (or a payment and a credit
 * note) can never together exceed it, and the form's request key makes a retried submission a no-op.
 */
class RecordPayment
{
    use LocksDocument;

    /** @return array{0: Payment, 1: bool} the payment, and whether this call recorded it */
    public function handle(User $actor, Document $document, int $amountMinor, string $paidOn, ?string $reference, string $requestKey): array
    {
        try {
            return DB::transaction(function () use ($actor, $document, $amountMinor, $paidOn, $reference, $requestKey) {
                $document = $this->lock($document);
                abort_unless($document->isInvoice(), 404);

                $existing = Payment::query()->where('document_id', $document->getKey())->where('request_key', $requestKey)->first();
                if ($existing) {
                    return [$existing, false];
                }
                if ($document->state !== Document::ISSUED) {
                    throw ValidationException::withMessages(['amount' => 'Payments can be recorded only against an issued invoice.']);
                }
                if ($amountMinor < 1) {
                    throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
                }

                // Issued credit notes lower what is owed; they lock this same row when issued.
                $balance = $document->balanceMinor();
                if ($amountMinor > $balance) {
                    throw ValidationException::withMessages(['amount' => $balance > 0
                        ? 'This payment would overpay the invoice. The open balance is '.Money::format($balance, $document->currency).'.'
                        : 'This invoice is already paid in full.']);
                }

                $payment = Payment::query()->create([
                    'workspace_id' => $document->workspace_id,
                    'document_id' => $document->getKey(),
                    'amount_minor' => $amountMinor,
                    'paid_on' => $paidOn,
                    'reference' => $reference,
                    'request_key' => $requestKey,
                    'recorded_by' => $actor->getKey(),
                ]);
                ActivityLogger::record($document->workspace, $actor, 'billing.payment.recorded', $document, ['number' => $document->number, 'amount' => Money::decimal($amountMinor)]);

                return [$payment, true];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return [Payment::query()->where('document_id', $document->getKey())->where('request_key', $requestKey)->firstOrFail(), false];
        }
    }
}
