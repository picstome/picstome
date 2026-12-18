@php
    $promoUser = auth()->user();
    $promoYear = $promoUser
        ? app(\App\Services\YearInReviewService::class)->promoYearFor($promoUser)
        : null;
    $showPromoBanner = $promoYear !== null
        && (string) request()->cookie(\App\Services\YearInReviewService::PROMO_BANNER_COOKIE) !== (string) $promoYear;
@endphp

@if ($showPromoBanner)
    <div
        x-data="{ open: true }"
        x-show="open"
        data-yir-promo-banner
        data-year="{{ $promoYear }}"
        class="bg-brand-green text-brand-cream relative z-10"
    >
        <div class="mx-auto flex w-full max-w-7xl flex-wrap items-center justify-center gap-x-3 gap-y-2 px-4 py-2.5 text-center sm:flex-nowrap sm:px-6 sm:py-2 lg:px-8">
            <p class="flex flex-wrap items-center justify-center gap-x-2 gap-y-0.5 text-xs font-medium sm:text-[13px]">
                <x-icon name="sparkles" class="text-brand-cream size-4 shrink-0" />
                <span class="font-semibold">{{ __('Your :year in photos is ready', ['year' => $promoYear]) }}</span>
                <span class="text-brand-cream/75 hidden lg:inline">· {{ __('See your Year in Review') }}</span>
            </p>

            <a
                href="{{ route('year-in-review', ['year' => $promoYear]) }}"
                class="bg-brand-cream text-brand-green inline-flex shrink-0 items-center gap-1.5 rounded-full px-3 py-1 text-[11px] font-semibold transition hover:bg-white"
            >
                {{ __('View') }}
                <x-icon name="arrow-right" class="size-3" />
            </a>

            <button
                type="button"
                x-on:click="open = false; document.cookie = '{{ \App\Services\YearInReviewService::PROMO_BANNER_COOKIE }}={{ $promoYear }};path=/;max-age=7776000;samesite=lax'"
                class="text-brand-cream/70 hover:bg-white/15 hover:text-brand-cream inline-flex size-6 shrink-0 items-center justify-center rounded-full transition"
                aria-label="{{ __('Dismiss') }}"
                title="{{ __('Dismiss') }}"
            >
                <x-icon name="x-mark" class="size-3.5" />
            </button>
        </div>
    </div>
@endif
