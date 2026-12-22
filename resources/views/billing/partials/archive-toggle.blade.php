<p class="mb-4 text-sm">
    @if ($archived)
        Showing archived {{ $noun }}. <a class="link" href="{{ $route }}">Show active {{ $noun }}</a>
    @else
        <a class="link" href="{{ $route }}?archived=1">Show archived {{ $noun }}</a>
    @endif
</p>
