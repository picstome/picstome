{{--
    Month navigation shared by the agenda, the monthly availability editor and
    the public booking calendar.

    The issue #403 complaint was that the ‹ › arrows lived at the far right of
    the screen, away from the month they act on, so switching months was hard to
    find. Here the arrows hug the visible month and the two neighbouring months
    are shown as small, clickable names: the target of every arrow is visible
    before clicking it, and the month itself is a second way to jump.

    The neighbours are hidden below `sm` because the big label plus two names
    does not fit a phone; the arrows stay available at every width. `min-w-*`
    and `text-center` on the label keep the arrows from shifting when months
    have names of different lengths.

    The strip is centred on every screen so the month sits over the middle of
    the calendar it controls, instead of hanging on the left edge.

    The parent Livewire component must expose a `goToMonth(string $month)`
    action that accepts a `Y-m` string and ignores anything invalid.
--}}

@props([
    'monthStart',
    'method' => 'goToMonth',
    'previousDisabled' => false,
    'nextDisabled' => false,
    'compact' => false,
])

@php
    $previous = $monthStart->subMonthNoOverflow();
    $next = $monthStart->addMonthNoOverflow();
    $label = fn ($date) => ucfirst($date->translatedFormat('F Y'));

    $neighbourClass = 'hidden rounded-md px-2 py-1 text-xs font-medium whitespace-nowrap transition sm:inline-block';
    $neighbourEnabledClass = 'text-zinc-500 hover:text-brand-green dark:text-zinc-400 dark:hover:text-brand-sage';
@endphp

<div {{ $attributes->class(['flex min-w-0 items-center justify-center gap-1']) }} data-test="month-switcher">
    <x-ts-button
        type="button"
        variant="ghost"
        size="sm"
        square
        icon="chevron-left"
        wire:click="{{ $method }}('{{ $previous->format('Y-m') }}')"
        :disabled="$previousDisabled"
        :tooltip="__('Previous month')"
        :aria-label="__('Previous month')"
        data-test="month-switcher-previous"
    />

    <button
        type="button"
        wire:click="{{ $method }}('{{ $previous->format('Y-m') }}')"
        @disabled($previousDisabled)
        @class([$neighbourClass, $neighbourEnabledClass => ! $previousDisabled])
        aria-label="{{ __('Go to :month', ['month' => $label($previous)]) }}"
    >
        {{ $label($previous) }}
    </button>

    @if ($compact)
        <span class="min-w-0 text-center text-sm font-semibold capitalize whitespace-nowrap sm:min-w-36">
            {{ $label($monthStart) }}
        </span>
    @else
        <x-ts-heading size="xl" level="2" class="min-w-0 text-center capitalize whitespace-nowrap sm:min-w-40">
            {{ $label($monthStart) }}
        </x-ts-heading>
    @endif

    <button
        type="button"
        wire:click="{{ $method }}('{{ $next->format('Y-m') }}')"
        @disabled($nextDisabled)
        @class([$neighbourClass, $neighbourEnabledClass => ! $nextDisabled])
        aria-label="{{ __('Go to :month', ['month' => $label($next)]) }}"
    >
        {{ $label($next) }}
    </button>

    <x-ts-button
        type="button"
        variant="ghost"
        size="sm"
        square
        icon="chevron-right"
        wire:click="{{ $method }}('{{ $next->format('Y-m') }}')"
        :disabled="$nextDisabled"
        :tooltip="__('Next month')"
        :aria-label="__('Next month')"
        data-test="month-switcher-next"
    />
</div>
