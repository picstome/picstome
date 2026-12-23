@props([
    'size' => null,
    'inline' => false,
])

@php
    $classes = match ($size) {
        'xl' => 'text-lg',
        'lg' => 'text-base',
        'sm' => 'text-xs',
        default => 'text-sm',
    };

    $hasCustomColor = (bool) preg_match('/(?:^|\s|:)text-(?!(?:xs|sm|base|lg|xl|[2-9]xl|left|center|right|justify|start|end|wrap|nowrap|balance|pretty|ellipsis|clip)\b)/', $attributes->get('class', ''));
@endphp

<p {{ $attributes->class([$classes, 'text-zinc-500 dark:text-white/70' => ! $hasCustomColor, 'inline' => $inline]) }}>
    {{ $slot }}
</p>
