<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\RecordPayment;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Support\Billing\Money;
use App\Support\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    use FindsDocuments;

    public function store(Request $request, CurrentWorkspace $current, RecordPayment $record, int $document): RedirectResponse
    {
        $workspace = $current->workspace;
        $this->authorize('billing.manage', $workspace);
        $invoice = $this->document($workspace, $document, Document::INVOICE);
        $today = Document::today($workspace);

        $data = $request->validateWithBag('payment', [
            'amount' => ['required', 'string', 'regex:'.Money::PATTERN],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'reference' => ['nullable', 'string', 'max:120'],
            'request_key' => self::requestKeyRules(),
        ], [
            'amount.regex' => 'Enter the amount like 100 or 100.00.',
            'paid_on.before_or_equal' => 'The payment date cannot be in the future.',
        ]);

        [$payment, $created] = $this->inBag('payment', fn () => $record->handle($request->user(), $invoice, Money::parse($data['amount']), $data['paid_on'], $data['reference'] ?? null, $data['request_key']));

        $balance = $invoice->refresh()->balanceMinor();
        $status = $created
            ? 'Payment of '.$invoice->money($payment->amount_minor).' recorded. Open balance: '.$invoice->money($balance).'.'
            : 'This payment was already recorded. Nothing was added. Open balance: '.$invoice->money($balance).'.';

        return $this->backTo($workspace, $invoice, $status);
    }
}
