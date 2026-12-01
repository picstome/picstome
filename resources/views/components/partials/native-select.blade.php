{{--
    Native `<select>` variant of `x-ts-select`.

    Rendered from a partial because Blade pairs a component's closing tag with
    whatever it finds next: a closing tag inline in the wrapper's `@else`
    branch compiled against the wrapper's `@endif`.

    Options come from the `options` prop when the caller passed one; otherwise
    the caller's slot is printed as-is, so `<option>` attributes survive
    (`data-public` drives the contract template picker).
--}}
@php
    // The placeholder is the empty "nothing selected" row the native select
    // always offered; TallStackUI renders it from the options list.
    $nativeOptions = $showPlaceholder && $options !== []
        ? [['label' => $placeholder, 'value' => ''], ...$options]
        : $options;
@endphp

<x-select.native
    :label="$label"
    :hint="$description"
    :options="$nativeOptions"
    @class([$sizeClasses, 'w-full'])
    {{ $attributes }}
>
    @if ($options === [])
        @if ($showPlaceholder)
            <option value="">{{ $placeholder }}</option>
        @endif

        {!! $slotHtml !!}
    @endif
</x-select.native>
