@php
    $promoUser = auth()->user();
    $promoYear = $promoUser
        ? app(\App\Services\YearInReviewService::class)->promoYearFor($promoUser)
        : null;
    $showPromoCard = $promoYear !== null
        && (string) request()->cookie(\App\Services\YearInReviewService::PROMO_CARD_COOKIE) !== (string) $promoYear;
@endphp

@if ($showPromoCard)
    <section
        x-data="{ open: true }"
        x-show="open"
        data-yir-promo-card
        data-year="{{ $promoYear }}"
        aria-labelledby="yir-promo-card-title"
        class="bg-brand-night text-brand-cream relative overflow-hidden rounded-2xl px-5 pt-5 pb-5 shadow-sm ring-1 ring-black/5 dark:ring-white/10"
    >
        <div
            aria-hidden="true"
            class="bg-brand-green/60 pointer-events-none absolute -top-14 -right-12 size-40 rounded-full blur-2xl"
        ></div>
        <div
            aria-hidden="true"
            class="bg-brand-coral/20 pointer-events-none absolute -bottom-16 -left-10 size-36 rounded-full blur-2xl"
        ></div>
        <span
            aria-hidden="true"
            class="text-brand-cream/10 pointer-events-none absolute right-2 -bottom-8 font-serif text-[86px] leading-none italic select-none"
        >{{ $promoYear }}</span>

        <div class="relative">
            <div class="flex items-center justify-between gap-3">
                <span
                    class="bg-brand-sage/15 text-brand-sage inline-flex items-center gap-2 rounded-full px-2.5 py-1 text-[10.5px] font-semibold tracking-[0.16em] uppercase"
                >
                    <x-icon name="sparkles" class="size-3.5" />
                    {{ __('Year in Review') }}
                </span>

                <button
                    type="button"
                    x-on:click="open = false; document.cookie = '{{ \App\Services\YearInReviewService::PROMO_CARD_COOKIE }}={{ $promoYear }};path=/;max-age=7776000;samesite=lax'"
                    class="text-brand-cream/50 hover:bg-white/10 hover:text-brand-cream -mt-1 -mr-1 inline-flex size-7 shrink-0 items-center justify-center rounded-lg transition"
                    aria-label="{{ __('Dismiss') }}"
                    title="{{ __('Dismiss') }}"
                >
                    <x-icon name="x-mark" class="size-4" />
                </button>
            </div>

            <p id="yir-promo-card-title" class="mt-6 text-[42px] leading-none font-bold tracking-tight">
                {{ $promoYear }}
            </p>
            <p class="text-brand-sage mt-1 font-serif text-[26px] leading-none italic">
                {{ __('in photos') }}
            </p>

            <p class="text-brand-cream/70 mt-3 text-xs leading-relaxed">
                {{ __('A story built with your photos, favorites, galleries and clients.') }}
            </p>

            <a
                href="{{ route('year-in-review', ['year' => $promoYear]) }}"
                class="bg-brand-cream text-brand-ink hover:bg-white mt-5 inline-flex w-full items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold transition"
            >
                {{ __('See my story') }}
                <x-icon name="arrow-right" class="size-4" />
            </a>
        </div>
    </section>
@endif
