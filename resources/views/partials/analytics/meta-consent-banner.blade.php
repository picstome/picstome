@php
    $metaPixel = app(\App\Services\MetaPixelService::class)->payload(request());
@endphp

@if ($metaPixel !== null && $metaPixel['needs_consent'])
    <div class="fixed inset-x-0 bottom-0 z-60 p-4" data-test="meta-consent-banner" role="dialog" aria-live="polite">
        <div
            class="border-brand-green/15 dark:border-white/10 dark:bg-brand-night mx-auto flex max-w-3xl flex-col gap-3 rounded-2xl border bg-white p-4 shadow-lg sm:flex-row sm:items-center sm:justify-between"
        >
            <p class="text-brand-ink dark:text-brand-cream text-sm">
                {{ __('We use Meta cookies to measure registrations and purchases from our ads.') }}
            </p>

            <form method="POST" action="{{ route('consent.meta') }}" class="flex shrink-0 items-center gap-2">
                @csrf
                <input type="hidden" name="redirect" value="{{ request()->getRequestUri() }}" />

                <x-ts-button type="submit" name="choice" value="rejected" variant="subtle" size="sm" data-test="meta-consent-reject">
                    {{ __('Reject') }}
                </x-ts-button>

                <x-ts-button type="submit" name="choice" value="accepted" variant="primary" size="sm" data-test="meta-consent-accept">
                    {{ __('Accept') }}
                </x-ts-button>
            </form>
        </div>
    </div>
@endif
