@props([
    'title',
    'subtitle' => null,
    'kicker' => null,
    'meta' => null,
    'accent' => 'coral',
    'back' => null,
    'backDesktop' => false,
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
            @if ($back)
                <a
                    href="{{ $back['href'] }}"
                    wire:navigate
                    data-page-header-back
                    data-back-desktop="{{ $backDesktop ? 'true' : 'false' }}"
                    @class([
                        'text-brand-ink/55 hover:text-brand-ink dark:text-brand-sage/60 dark:hover:text-brand-cream mb-2 inline-flex items-center gap-1 text-xs font-medium transition',
                        'lg:hidden' => ! $backDesktop,
                    ])
                >
                    <x-icon name="chevron-left" class="size-3.5" />
                    {{ $back['label'] }}
                </a>
            @endif

            @if ($kicker)
                <p class="text-brand-ink/60 dark:text-brand-sage/70 mb-1 text-[11.5px] font-medium">
                    {{ $kicker }}
                </p>
            @endif

            <div class="flex flex-wrap items-center gap-2">
                <x-ts-heading level="1" size="xl" class="min-w-0 break-words">
                    {{ $title }}
                </x-ts-heading>

                {{ $badges ?? '' }}
            </div>

            @if ($subtitle)
                <x-ts-subheading>{{ $subtitle }}</x-ts-subheading>
            @endif

            @if ($meta)
                <p class="text-brand-ink/55 dark:text-brand-sage/70 mt-1 text-xs">{{ $meta }}</p>
            @endif
        </div>
    </div>

    @if (! $slot->isEmpty())
        <div class="flex w-full flex-wrap items-end gap-2 sm:w-auto sm:justify-end">{{ $slot }}</div>
    @endif
</header>
