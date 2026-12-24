{{-- Line editor rows. $rows: saved lines as text fields (with an optional formatted 'total'); $extraRows: empty rows to add. --}}
@php($oldLines = $errors->any() ? old('lines') : null)
@php($count = is_array($oldLines) ? max(count($oldLines), 1) : count($rows) + $extraRows)
@for ($i = 0; $i < $count; $i++)
    @php($row = is_array($oldLines) ? ($oldLines[$i] ?? []) : ($rows[$i] ?? ['quantity' => '1']))
    <div class="mb-3 rounded-md border border-zinc-200 p-3 dark:border-zinc-700">
        <p class="mb-2 text-sm font-medium">Line {{ $i + 1 }}@if (! is_array($oldLines) && isset($rows[$i]['total'])) · {{ $rows[$i]['total'] }} @endif</p>
        <input type="hidden" name="lines[{{ $i }}][product_id]" value="{{ $row['product_id'] ?? '' }}">
        <div class="grid gap-x-3 sm:grid-cols-6">
            @foreach ([['description', 'Description', 'sm:col-span-6', 'text'], ['quantity', 'Quantity', 'sm:col-span-1', 'numeric'], ['unit', 'Unit price', 'sm:col-span-2', 'decimal'], ['discount', 'Discount %', 'sm:col-span-1', 'decimal'], ['tax', 'Tax %', 'sm:col-span-2', 'decimal']] as [$field, $label, $span, $mode])
                @php($id = "lines-$i-$field")
                @php($error = $errors->first("lines.$i.$field"))
                <div class="mb-2 {{ $span }}">
                    <label for="{{ $id }}" class="block text-sm">{{ $label }}</label>
                    <input id="{{ $id }}" name="lines[{{ $i }}][{{ $field }}]" value="{{ $row[$field] ?? '' }}" inputmode="{{ $mode }}" class="field-input" @if ($field === 'description') maxlength="500" @endif @if ($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>
                    @if ($error) <p id="{{ $id }}-error" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $error }}</p> @endif
                </div>
            @endforeach
        </div>
        @if (! is_array($oldLines) && isset($rows[$i]))
            <label class="mt-1 flex items-center gap-2 text-sm"><input type="checkbox" name="lines[{{ $i }}][remove]" value="1"> Remove this line</label>
        @endif
    </div>
@endfor
@if ($errors->has('lines')) <p class="text-sm text-red-700 dark:text-red-300">{{ $errors->first('lines') }}</p> @endif
