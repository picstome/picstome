@props([
    'label' => null,
    'description' => null,
    'placeholder' => null,
    // Accepted for compatibility with the old native-only wrapper and kept out
    // of the rendered attributes; the searchable select ignores them.
    'variant' => null,
    'name' => null,
    'size' => null,
    'searchable' => null,
    'searchableFrom' => \App\Support\SelectOptions::SEARCHABLE_FROM,
    'multiple' => false,
    'options' => [],
])

{{--
    Select wrapper used across the app.

    Callers keep writing native markup, because that is what the component has
    always accepted:

        <x-ts-select wire:model="form.photoshoot_id" label="Photoshoot">
            <option value="">No photoshoot</option>
            @foreach ($photoshoots as $photoshoot)
                <option value="{{ $photoshoot->id }}">{{ $photoshoot->name }}</option>
            @endforeach
        </x-ts-select>

    When the list has more "real" choices than `searchableFrom`, it renders
    TallStackUI's styled select with a search box, which is the only way to use
    a long list (photoshoots, customers, countries) without scrolling. Short
    lists stay native, where scanning is faster than typing. `searchable` forces
    the search box on and `:searchable="false"` forces the native select.
--}}

@php
    $sizeClasses = match ($size) {
        'sm' => 'text-sm',
        'xs' => 'text-xs',
        'lg' => 'text-base',
        default => null,
    };

    $options = $options instanceof \Illuminate\Support\Collection ? $options->all() : $options;

    // Callers keep passing whatever the native select accepted: a map
    // ([code => name]), a plain list of labels, or TallStackUI's option
    // arrays. The first two are normalised here.
    if ($options !== [] && ! is_array(reset($options))) {
        $options = array_is_list($options)
            ? array_map(fn ($value) => ['label' => $value, 'value' => $value], $options)
            : collect($options)
                ->map(fn ($label, $value) => ['label' => $label, 'value' => $value])
                ->values()
                ->all();
    }

    // The slot is rendered once. The searchable select cannot print a slot, so
    // its markup is parsed into the option array TallStackUI expects; the
    // native select keeps the markup, because `<option>` attributes such as
    // the contract template picker's `data-public` drive Alpine handlers.
    $slotHtml = (string) $slot;

    $parsed = $options !== [] ? $options : \App\Support\SelectOptions::fromHtml($slotHtml);

    $hasEmptyOption = collect($parsed)->contains(function (array $option) {
        $value = $option['value'] ?? null;

        return is_array($value)
            ? collect($value)->contains(fn (array $child) => ($child['value'] ?? null) === '')
            : $value === '';
    });

    // The placeholder was the first, empty `<option>` of the native select and
    // stays the way to clear the field. The searchable select never shows its
    // (x) clear button: it writes null into the model, and Livewire answers a
    // null on a property typed `string` by unsetting the property, which breaks
    // every later read. Clearing goes through this empty row instead, exactly
    // as it did before.
    $showPlaceholder = $placeholder && ! $hasEmptyOption;

    // A list is worth filtering from a handful of options on: two or three
    // entries are faster to scan than to type, while a longer list already
    // needs scrolling inside the panel. `:searchable="false"` opts out and
    // `searchable` forces the filter on. The empty "nothing selected" row is a
    // reset, not a choice, so it does not count towards the threshold.
    $isSearchable = $searchable ?? \App\Support\SelectOptions::choices($parsed) >= $searchableFrom;

    // `@change` is a native select event; the searchable select dispatches
    // `select` once an option is picked. Alpine's `@change` shorthand reaches
    // the component as a literal `@change` attribute, which no browser ever
    // fires, so it is normalised to `x-on:change` for the native select and
    // forwarded as `x-on:select` for the searchable one.
    $changeHandler = $attributes->get('x-on:change') ?? $attributes->get('@change');

    $nativeAttributes = $attributes->except(['@change']);

    if ($changeHandler !== null && ! $attributes->has('x-on:change')) {
        $nativeAttributes = $nativeAttributes->merge(['x-on:change' => $changeHandler]);
    }

    $styledAttributes = $attributes->except(['class', 'required', 'x-on:change', '@change']);

    if ($changeHandler !== null && ! $attributes->has('x-on:select')) {
        $styledAttributes = $styledAttributes->merge(['x-on:select' => $changeHandler]);
    }
@endphp

@if ($isSearchable)
    {{-- Wrapping keeps the caller's layout classes: the searchable select puts
         its own width classes on the button, not on a root element. --}}
    <div @class([$attributes->get('class')])>
        @include('components.partials.searchable-select', [
            'attributes' => $styledAttributes,
            'label' => $label,
            'description' => $description,
            'placeholder' => $placeholder,
            'multiple' => $multiple,
            'options' => $showPlaceholder
                ? [['label' => $placeholder, 'value' => ''], ...$parsed]
                : $parsed,
            // Never the (x) clear button: it writes null into the model, and
            // Livewire answers a null on a property typed `string`/`int` by
            // unsetting the property, which breaks every later read. Resetting
            // goes through the empty option ("All queues", "No photoshoot"…),
            // exactly as it did with the native select, which had no clear
            // button either. Multiple mode is excluded because `required`
            // there also blocks removing the last chip.
            'required' => ! $multiple,
        ])
    </div>
@else
    @include('components.partials.native-select', [
        'attributes' => $nativeAttributes,
        'label' => $label,
        'description' => $description,
        'placeholder' => $placeholder,
        'showPlaceholder' => $showPlaceholder,
        // The native select renders from `options` when the caller passed an
        // array, and from the original slot otherwise so option attributes
        // keep working.
        'options' => $options,
        'slotHtml' => $slotHtml,
        'sizeClasses' => $sizeClasses,
    ])
@endif
