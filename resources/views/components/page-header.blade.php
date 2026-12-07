@props([
    'title',
    'subtitle' => null,
    'kicker' => null,
    'meta' => null,
    'accent' => 'coral',
])

@php
    $barClasses = match ($accent) {
        'green' => 'bg-brand-green dark:bg-brand-sage',
        default => 'bg-brand-coral',
    };
@endphp

<header {{ $attributes->class(['flex flex-wrap items-end justify-between gap-4']) }}>
    <div class="flex items-center gap-3 max-sm:w-full sm:flex-1">
        <span class="{{ $barClasses }} h-10 w-1 shrink-0 rounded-full" aria-hidden="true"></span>

        <div class="min-w-0">
            @if ($kicker)
                <p class="text-brand-ink/60 dark:text-brand-sage/70 mb-1 text-[11.5px] font-medium">
                    {{ $kicker }}
                </p>
            @endif

            <x-ts-heading level="1" size="xl" class="min-w-0 break-words">
                {{ $title }}
            </x-ts-heading>

            @if ($subtitle)
                <x-ts-subheading>{{ $subtitle }}</x-ts-subheading>
            @endif

            @if ($meta)
                <p class="text-brand-ink/55 dark:text-brand-sage/70 mt-1 text-xs">{{ $meta }}</p>
            @endif
        </div>
    </div>

    @if (! $slot->isEmpty())
        <div class="flex flex-wrap items-end gap-2">{{ $slot }}</div>
    @endif
</header>
