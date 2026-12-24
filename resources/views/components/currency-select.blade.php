@props(['name' => 'currency', 'label' => 'Currency', 'value' => null, 'id' => null, 'bag' => 'default', 'help' => null, 'emptyLabel' => null])
@php
    $id = $id ?? 'field-'.$name;
    $errorBag = $errors->getBag($bag);
    $error = $errorBag->first($name);
    $refill = $bag === 'default'
        ? collect($errors->getBags())->except('default')->every(fn ($b) => $b->isEmpty()) && $errors->getBag('default')->any()
        : $errorBag->any();
    $selected = (string) ($refill ? old($name, $value) : $value);
    $describedBy = trim(($error ? $id.'-error ' : '').($help ? $id.'-help' : ''));
@endphp
<div class="mb-4">
    <label for="{{ $id }}" class="block text-sm font-medium text-zinc-800 dark:text-zinc-200">{{ $label }}</label>
    <select id="{{ $id }}" name="{{ $name }}" {{ $attributes->merge(['class' => 'field-input']) }} @if ($error) aria-invalid="true" @endif @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif>
        @if ($emptyLabel !== null)
            <option value="" @selected($selected === '')>{{ $emptyLabel }}</option>
        @endif
        @foreach (array_keys(\App\Support\Billing\Money::CURRENCIES) as $code)
            <option value="{{ $code }}" @selected($selected === $code)>{{ $code }}</option>
        @endforeach
    </select>
    @if ($help)
        <p id="{{ $id }}-help" class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $help }}</p>
    @endif
    @if ($error)
        <p id="{{ $id }}-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $error }}</p>
    @endif
</div>
