Hello {!! $customer['name'] ?? '' !!},

{!! $document->title() !!} from {!! $business['name'] ?? config('app.name') !!} is attached as a PDF.

Total: {!! $document->money($document->total_minor) !!}
@if ($document->isInvoice())
Due: {!! $document->due_on?->toFormattedDateString() !!}
@if ($document->period_on)
Period: {!! $document->period_on->toFormattedDateString() !!} to {!! $document->period_ends_on?->toFormattedDateString() !!}
@endif
@elseif ($document->isCreditNote())
Credits invoice: {!! $document->creditedInvoice?->number !!}
@else
Valid until: {!! $document->expires_on?->toFormattedDateString() !!}
@endif

@if (! empty($business['email']))
Questions? Reply to this email or write to {!! $business['email'] !!}.
@endif
