Hello {!! $customer['name'] ?? '' !!},

{!! $document->title() !!} from {!! $business['name'] ?? config('app.name') !!} is attached as a PDF.

Total: {!! $document->money($document->total_minor) !!}
@if ($document->isInvoice())
Due: {!! $document->due_on?->toFormattedDateString() !!}
@else
Valid until: {!! $document->expires_on?->toFormattedDateString() !!}
@endif

@if (! empty($business['email']))
Questions? Reply to this email or write to {!! $business['email'] !!}.
@endif
