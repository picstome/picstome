{{--
    TallStackUI styled (searchable) select, rendered on behalf of
    `x-ts-select`.

    It lives in a partial because the styled select has no slot: the options
    arrive already parsed. It is also the reason the wrapper cannot inline the
    tag — a component opened inside an `@if` branch and closed after `@else`
    does not compile.
--}}
<x-select.styled
    :label="$label"
    :hint="$description"
    :placeholder="$placeholder"
    :multiple="$multiple"
    :options="$options"
    :required="$required"
    searchable
    {{ $attributes }}
/>
