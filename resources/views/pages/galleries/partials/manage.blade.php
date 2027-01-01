{{--
    Owner gallery management view.

    Groups the old header dropdown and share modal into one tabbed workspace:
    Share keeps the share link and visitor switches together, Gallery holds
    the gallery details/cover/visibility, and Camera loads the camera upload
    setup inline instead of a separate modal.
--}}
@php
    $manageTabs = [
        'share' => ['label' => __('Share'), 'icon' => 'share'],
        'gallery' => ['label' => __('Gallery'), 'icon' => 'pencil-square'],
        'camera' => ['label' => __('Camera'), 'icon' => 'camera'],
    ];
@endphp

<section
    class="space-y-4"
    data-gallery-manage
    x-data="{ saved: false, timer: null }"
    x-on:gallery-settings-saved.window="saved = true; clearTimeout(timer); timer = setTimeout(() => saved = false, 1800)"
>
    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <nav
            class="inline-flex w-full items-center gap-0.5 rounded-full bg-zinc-100 p-1 sm:w-auto dark:bg-white/5"
            role="tablist"
            aria-label="{{ __('Manage gallery') }}"
        >
            @foreach ($manageTabs as $key => $tab)
                <button
                    type="button"
                    role="tab"
                    wire:click="setManageSection('{{ $key }}')"
                    aria-selected="{{ $manageSection === $key ? 'true' : 'false' }}"
                    data-manage-section="{{ $key }}"
                    @class([
                        'inline-flex flex-1 cursor-pointer items-center justify-center gap-1.5 rounded-full px-2.5 py-1.5 text-xs font-semibold whitespace-nowrap transition focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-green/40 sm:flex-none sm:px-3.5',
                        'bg-white text-primary-700 shadow-sm dark:bg-white/10 dark:text-brand-sage' => $manageSection === $key,
                        'text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-white' => $manageSection !== $key,
                    ])
                >
                    <x-icon :name="$tab['icon']" class="size-4" />
                    {{ $tab['label'] }}
                </button>
            @endforeach
        </nav>

        @if ($manageSection === 'share' && ! $gallery->is_shared)
            <x-ts-button
                type="submit"
                form="gallery-share-form"
                variant="primary"
                class="max-sm:w-full"
                icon="share"
                data-test="save-share-settings"
            >
                {{ __('Share gallery') }}
            </x-ts-button>
        @endif
    </div>

    <div
        x-cloak
        x-show="saved"
        x-transition.opacity.duration.200ms
        class="border-brand-green/20 text-brand-green dark:border-brand-sage/25 dark:bg-zinc-900/95 dark:text-brand-sage pointer-events-none fixed bottom-6 left-1/2 z-50 inline-flex -translate-x-1/2 items-center gap-1.5 rounded-full border bg-white/95 px-3 py-1.5 text-xs font-medium shadow-lg"
        role="status"
        aria-live="polite"
        data-test="gallery-saved-feedback"
    >
        <x-icon name="check-circle" class="size-4" />
        {{ __('Saved') }}
    </div>

    @if ($manageSection === 'share')
        @include('pages.galleries.partials.manage.share')
    @elseif ($manageSection === 'gallery')
        @include('pages.galleries.partials.manage.gallery')
    @else
        @include('pages.galleries.partials.manage.camera-upload')
    @endif
</section>
