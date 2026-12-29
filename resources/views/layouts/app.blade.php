<!DOCTYPE html>
<html lang="en" class="antialiased {{ request()->cookie('app-rail-open') === '0' ? '' : 'app-rail-open' }}">
    <head>
        <meta charset="UTF-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />
        <meta name="csrf-token" content="{{ csrf_token() }}" />
        <title>{{ config('app.name') }}</title>

        <link rel="icon" type="image/png" href="/favicon-96x96.png" sizes="96x96" />
        <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
        <link rel="shortcut icon" href="/favicon.ico" />
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png" />
        <meta name="apple-mobile-web-app-title" content="Picstome" />
        <link rel="manifest" href="/site-b.webmanifest" />

        <link rel="preconnect" href="https://fonts.bunny.net" />
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600&display=swap" rel="stylesheet" />

        <tallstackui:script />
        @vite('resources/css/app.css')
        @vite('resources/js/uploads.js')
        @include('partials.analytics.meta-pixel')

        {{-- Routes and labels consumed by the persistent uploader. The
             `__gallery__` placeholder is replaced in JS with the gallery id. --}}
        <script data-navigate-once>
            window.PicstomeUploadsConfig = {
                uploadUrl: @js(route('galleries.uploads.store', ['gallery' => '__gallery__'])),
                signUrl: @js(route('galleries.uploads.sign', ['gallery' => '__gallery__'])),
                completeUrl: @js(route('galleries.uploads.complete', ['gallery' => '__gallery__'])),
                checkUrl: @js(route('galleries.uploads.check', ['gallery' => '__gallery__'])),
                statusUrl: @js(route('galleries.uploads.status', ['gallery' => '__gallery__'])),
                galleryUrl: @js(route('galleries.show', ['gallery' => '__gallery__'])),
                csrfToken: @js(csrf_token()),
                extensions: @js(config('picstome.upload_extensions')),
                rawExtensions: @js(\App\Services\PhotoIdentityService::RAW_EXTENSIONS),
                maxBytes: {{ 5 * 1024 * 1024 * 1024 }},
                locale: @js(app()->getLocale()),
                labels: @js([
                    'fileCount' => __(':count file'),
                    'fileCountPlural' => __(':count files'),
                    'checking' => __('Checking...'),
                    'queued' => __('Queued'),
                    'uploading' => __('Uploading...'),
                    'finalizing' => __('Finalizing'),
                    'pending' => __('Finalizing'),
                    'processing' => __('Finalizing'),
                    'warming' => __('Finalizing'),
                    'processed' => __('Ready'),
                    'skipped' => __('Skipped'),
                    'failed' => __('Failed'),
                    'waitingToRetry' => __('Waiting to retry...'),
                    'failedOne' => __('1 file could not be uploaded.'),
                    'failedMany' => __(':count files could not be uploaded.'),
                    'alreadyExists' => __('Already exists'),
                    'remaining' => __('~:time remaining'),
                    'calculating' => __('Calculating...'),
                    'estimating' => __('Estimating...'),
                    'finalizingCount' => __('Finalizing :count files...'),
                    'finalizingOne' => __('Finalizing 1 file...'),
                    'conflictOne' => __('1 file already exists. Choose what to do, or apply to all:'),
                    'conflictMany' => __(':count files already exist. Choose what to do, or apply to all:'),
                    'photoUploaded' => __(':count photo uploaded to :gallery'),
                    'photosUploaded' => __(':count photos uploaded to :gallery'),
                    'closeWarning' => __(':count photos left, if you close they will stop uploading but the ones already uploaded stay.'),
                    'closeWarningOne' => __('1 photo left, if you close it will stop uploading but the ones already uploaded stay.'),
                    'allReady' => __('All files ready'),
                    'storageQuota' => __('You do not have enough storage space to upload this photo.'),
                    'uploadFailed' => __('The file could not be uploaded. Please try again.'),
                    'fileTooLargeForServer' => __('The file is too large for the server to accept.'),
                    'sessionExpired' => __('Your session expired. Reload the page and try again.'),
                    'processingFailed' => __('Processing failed'),
                ]),
            };
        </script>
        @stack('head')

        {{-- Apply the saved rail state before the first paint, so a reload never flashes the collapsed rail. --}}
        <script>
            try {
                const storedRail = window.localStorage.getItem('app-rail-open');

                if (storedRail === '0') {
                    document.documentElement.classList.remove('app-rail-open');
                } else if (storedRail === '1') {
                    document.documentElement.classList.add('app-rail-open');
                }
            } catch (error) {}
        </script>
    </head>
    <body
        x-data="tallstackui_darkTheme({ name: 'dark-theme', default: 'system' })"
        x-bind:class="{ 'dark': darkTheme }"
        class="app-shell bg-brand-paper text-brand-ink dark:bg-brand-night dark:text-brand-cream min-h-screen"
    >
        @if ($fullScreen ?? false)
            <main class="min-h-screen">
                {{ $slot }}
            </main>
        @else
            <div
                x-data="{
                    sidebarOpen: false,
                    railOpen: document.documentElement.classList.contains('app-rail-open'),
                }"
                x-effect="window.localStorage.setItem('app-rail-open', railOpen ? '1' : '0'); document.cookie = 'app-rail-open=' + (railOpen ? '1' : '0') + ';path=/;max-age=31536000;samesite=lax'; document.documentElement.classList.toggle('app-rail-open', railOpen)"
                class="app-shell-frame min-h-screen"
            >
                <div
                    x-show="sidebarOpen"
                    x-cloak
                    x-on:click="sidebarOpen = false"
                    class="fixed inset-0 z-40 bg-black/40 backdrop-blur-sm lg:hidden"
                ></div>

                <aside
                    x-bind:class="sidebarOpen ? 'translate-x-0!' : ''"
                    class="app-rail border-brand-green/10 bg-brand-paper dark:border-white/10 dark:bg-brand-night fixed inset-y-0 left-0 z-50 flex w-[248px] -translate-x-full flex-col border-r lg:translate-x-0"
                >
                    <div class="app-rail-expanded flex items-center justify-between gap-2 px-4 pt-4 pb-6">
                        <a
                            href="{{ route('dashboard') }}"
                            wire:navigate
                            class="flex min-w-0 flex-1 justify-center"
                            aria-label="{{ __('Dashboard') }}"
                        >
                            @if (auth()->user()->currentTeam->brand_logo_icon_url)
                                <img
                                    src="{{ auth()->user()->currentTeam->brand_logo_icon_url }}"
                                    class="block h-16 rounded"
                                    alt="{{ auth()->user()->currentTeam->name }}"
                                />
                            @else
                                <img src="/app-logo.png" class="block h-16 rounded dark:hidden" alt="Picstome" />
                                <img src="/app-logo-dark.png" class="hidden h-16 rounded dark:block" alt="Picstome" />
                            @endif
                        </a>

                        <button
                            type="button"
                            x-on:click="railOpen = false"
                            class="text-zinc-500 hover:bg-brand-sage-soft hover:text-brand-green dark:text-brand-sage/70 dark:hover:bg-white/10 dark:hover:text-brand-cream hidden size-7 shrink-0 items-center justify-center rounded-lg transition lg:inline-flex"
                            aria-label="{{ __('Collapse menu') }}"
                        >
                            <x-icon name="bars-2" class="size-4" />
                        </button>

                        <button
                            type="button"
                            x-on:click="sidebarOpen = false"
                            class="text-zinc-400 hover:text-zinc-700 lg:hidden dark:hover:text-white"
                            aria-label="{{ __('Close menu') }}"
                        >
                            <x-icon name="x-mark" class="size-5" />
                        </button>
                    </div>

                    <div class="app-rail-collapsed hidden justify-center pt-4 pb-4">
                        <a href="{{ route('dashboard') }}" wire:navigate aria-label="{{ __('Dashboard') }}">
                            @if (auth()->user()->currentTeam->brand_logo_icon_url)
                                <img
                                    src="{{ auth()->user()->currentTeam->brand_logo_icon_url }}"
                                    class="size-9 rounded-lg bg-brand-cream object-contain p-0.5 ring-1 ring-black/5 dark:ring-white/10"
                                    alt="{{ auth()->user()->currentTeam->name }}"
                                />
                            @else
                                <img src="/app-logo-icon.png" class="size-9 rounded-lg ring-1 ring-black/5 dark:ring-white/10" alt="Picstome" />
                            @endif
                        </a>
                    </div>

                    <div class="app-rail-expanded px-4 pb-3">
                        <x-ts-modal-trigger name="search" shortcut="cmd.k">
                            <button
                                type="button"
                                class="text-brand-ink hover:bg-brand-sage-soft/80 dark:text-brand-cream dark:hover:bg-white/10 flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm font-medium transition"
                            >
                                <x-icon name="magnifying-glass" class="text-brand-coral dark:text-brand-sage size-4 shrink-0" />
                                <span class="truncate">{{ __('Search') }}</span>
                                <kbd
                                    class="border-brand-green/10 text-brand-ink/50 dark:border-white/10 dark:text-brand-sage/60 ml-auto rounded border px-1.5 py-0.5 text-[10px] font-medium"
                                >
                                    ⌘K
                                </kbd>
                            </button>
                        </x-ts-modal-trigger>
                    </div>

                    <div class="app-rail-collapsed hidden justify-center px-2 pb-3">
                        <x-ts-modal-trigger name="search" shortcut="cmd.k">
                            <button
                                type="button"
                                aria-label="{{ __('Search') }}"
                                class="text-brand-coral hover:bg-brand-sage-soft hover:text-brand-green dark:text-brand-sage/80 dark:hover:bg-white/10 dark:hover:text-brand-cream flex size-10 items-center justify-center rounded-lg transition"
                            >
                                <x-icon name="magnifying-glass" class="size-5" />
                            </button>
                        </x-ts-modal-trigger>
                    </div>

                    <x-ts-modal
                        name="search"
                        variant="bare"
                        class="my-[12vh] max-h-screen w-full max-w-[30rem] overflow-y-hidden px-2"
                    >
                        <livewire:search />
                    </x-ts-modal>

                    <nav data-sidebar-scroll class="min-h-0 flex-1 space-y-0.5 overflow-y-auto overscroll-contain px-4 pb-3" aria-label="Sidebar">
                        <x-app-nav-link :href="route('dashboard')" icon="home" :current="request()->routeIs('dashboard')">
                            {{ __('Dashboard') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('public-profile')"
                            icon="at-symbol"
                            :current="request()->routeIs('public-profile')"
                        >
                            {{ __('Public Profile') }}
                        </x-app-nav-link>

                        <p class="app-rail-label app-rail-group px-3 py-2 text-sm leading-none font-medium text-zinc-400 dark:text-brand-sage/60">
                            {{ __('Photos') }}
                        </p>

                        <x-app-nav-link
                            :href="route('galleries')"
                            icon="photo"
                            :current="request()->routeIs('galleries*')"
                        >
                            {{ __('Galleries') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('photoshoots')"
                            icon="camera"
                            :current="request()->routeIs('photoshoots*')"
                        >
                            {{ __('Photoshoots') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('portfolio')"
                            icon="briefcase"
                            :current="request()->routeIs('portfolio*')"
                        >
                            {{ __('Portfolio') }}
                        </x-app-nav-link>

                        <p class="app-rail-label app-rail-group mt-4 px-3 py-2 text-sm leading-none font-medium text-zinc-400 dark:text-brand-sage/60">
                            {{ __('Manage') }}
                        </p>

                        <x-app-nav-link
                            :href="route('bookings')"
                            icon="calendar-days"
                            :current="request()->routeIs('bookings*')"
                        >
                            {{ __('Bookings') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('customers')"
                            icon="user-group"
                            :current="request()->routeIs('customers*') || request()->routeIs('clients*')"
                        >
                            {{ __('Customers') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('contracts')"
                            icon="document-text"
                            :current="request()->routeIs('contracts*') || request()->routeIs('contract-templates*')"
                        >
                            {{ __('Contracts') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('finance')"
                            icon="chart-bar"
                            :current="request()->routeIs('finance*')"
                        >
                            {{ __('Finance') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('invoices')"
                            icon="document-plus"
                            :current="request()->routeIs('invoices*')"
                        >
                            {{ __('Invoices') }}
                        </x-app-nav-link>

                        <x-app-nav-link
                            :href="route('payments')"
                            icon="banknotes"
                            :current="request()->routeIs('payments*') || request()->routeIs('stripe.connect*')"
                        >
                            {{ __('Payments') }}
                        </x-app-nav-link>

                        <div x-data="{ open: {{ request()->routeIs('tools.*') ? 'true' : 'false' }} }" class="app-rail-expanded mt-4" data-sidebar-tools="{{ request()->routeIs('tools.*') ? 'open' : 'closed' }}">
                            <button
                                type="button"
                                x-on:click="open = ! open"
                                class="text-brand-ink hover:bg-brand-sage-soft/80 dark:text-brand-sage flex h-8 w-full items-center gap-3 rounded-lg px-3 text-sm font-semibold transition dark:hover:bg-white/7"
                            >
                                <span class="grid size-4 shrink-0 place-items-center">
                                    <x-icon name="chevron-down" class="size-3 transition" x-bind:class="{ 'rotate-180': open }" />
                                </span>
                                {{ __('Tools') }}
                            </button>

                            <div x-show="open" class="mt-1 space-y-0.5">
                                <x-app-nav-link
                                    :href="route('tools.calculator')"
                                    icon="calculator"
                                    :current="request()->routeIs('tools.calculator')"
                                >
                                    {{ __('Calculator') }}
                                </x-app-nav-link>

                                <x-app-nav-link
                                    :href="app()->getLocale() === 'es' ? 'https://picstome.com/es/descargar/' : 'https://picstome.com/download/'"
                                    icon="device-phone-mobile"
                                    target="_blank"
                                >
                                    {{ __('Picstome APP') }}
                                </x-app-nav-link>

                                <x-app-nav-link
                                    :href="app()->getLocale() === 'es' ? 'https://picstome.com/es/photo-stats/' : 'https://picstome.com/photostats/'"
                                    icon="chart-bar"
                                    target="_blank"
                                >
                                    {{ __('Photo Stats') }}
                                </x-app-nav-link>

                                @if (auth()->user()?->canSeeSyncFeature())
                                    <x-app-nav-link
                                        href="https://github.com/picstome/picstome-sync/releases/latest"
                                        icon="arrow-path"
                                        target="_blank"
                                    >
                                        {{ __('Picstome Sync') }}
                                    </x-app-nav-link>
                                @else
                                    <x-app-nav-link
                                        href="https://github.com/picstome/picstome-rater/releases/latest"
                                        icon="star"
                                        target="_blank"
                                    >
                                        {{ __('Rater') }}
                                    </x-app-nav-link>
                                @endif

                                <div class="relative flex items-center">
                                    <x-app-nav-link
                                        :href="route('tools.black-screen')"
                                        icon="computer-desktop"
                                        :current="request()->routeIs('tools.black-screen')"
                                        class="min-w-0 flex-1 pe-9!"
                                    >
                                        {{ __('Black Screen') }}
                                    </x-app-nav-link>

                                    <button
                                        type="button"
                                        x-data
                                        x-on:click="$dispatch('black-screen:start')"
                                        @class([
                                            'absolute end-1 top-1/2 -translate-y-1/2 rounded-md p-1.5 transition',
                                            'text-brand-cream/75 hover:bg-white/10 hover:text-brand-cream' => request()->routeIs('tools.black-screen'),
                                            'text-zinc-400 hover:bg-brand-sage-soft hover:text-brand-green dark:text-zinc-500 dark:hover:bg-white/10 dark:hover:text-white' => ! request()->routeIs('tools.black-screen'),
                                        ])
                                        title="{{ __('Turn screen black') }} (⌘B / Ctrl+B)"
                                        aria-label="{{ __('Turn screen black') }}"
                                        aria-keyshortcuts="Meta+B Control+B"
                                        data-black-screen-shortcut
                                    >
                                        <x-icon name="bolt" class="size-3.5" />
                                    </button>
                                </div>
                            </div>
                        </div>

                        @if (auth()->user()?->is_admin)
                            <p class="app-rail-label app-rail-group mt-4 px-3 py-2 text-sm leading-none font-medium text-zinc-400 dark:text-brand-sage/60">
                                {{ __('Admin') }}
                            </p>

                            <x-app-nav-link :href="route('users')" icon="user" :current="request()->routeIs('users')">
                                {{ __('Users') }}
                            </x-app-nav-link>

                            <x-app-nav-link
                                :href="route('admin.stats')"
                                icon="chart-bar"
                                :current="request()->routeIs('admin.stats')"
                            >
                                {{ __('Statistics') }}
                            </x-app-nav-link>

                            <x-app-nav-link
                                :href="route('admin.translations')"
                                icon="language"
                                :current="request()->routeIs('admin.translations')"
                            >
                                {{ __('Translations') }}
                            </x-app-nav-link>

                            <x-app-nav-link
                                :href="route('admin.emails')"
                                icon="envelope"
                                :current="request()->routeIs('admin.emails')"
                            >
                                {{ __('Emails') }}
                            </x-app-nav-link>

                            <x-app-nav-link
                                :href="route('admin.queue')"
                                icon="queue-list"
                                :current="request()->routeIs('admin.queue')"
                            >
                                {{ __('Queue') }}
                            </x-app-nav-link>

                            <x-app-nav-link
                                :href="route('admin.system')"
                                icon="server"
                                :current="request()->routeIs('admin.system')"
                            >
                                {{ __('System info') }}
                            </x-app-nav-link>
                        @endif
                    </nav>

                    <div class="app-rail-footer border-brand-green/10 dark:border-white/10 mt-auto space-y-3 border-t px-4 py-3">
                        <div class="app-rail-hide">
                            <livewire:storage-usage-indicator />
                        </div>

                        <div class="app-rail-footer-row flex items-center justify-between gap-2">
                            <livewire:profile-dropdown />
                            <div class="app-rail-hide">
                                <x-help-link />
                            </div>
                        </div>

                        <div class="app-rail-collapse-toggle hidden justify-center lg:flex">
                            <button
                                type="button"
                                x-on:click="railOpen = true"
                                x-bind:aria-expanded="railOpen"
                                aria-label="{{ __('Expand menu') }}"
                                class="text-zinc-500 hover:bg-brand-sage-soft hover:text-brand-green dark:text-brand-sage/70 dark:hover:bg-white/10 dark:hover:text-brand-cream flex size-7 items-center justify-center rounded-lg transition"
                            >
                                <x-icon name="bars-2" class="size-4" />
                            </button>
                        </div>
                    </div>
                </aside>

                <div class="app-shell-content flex min-h-screen flex-col">
                    @include('partials.year-in-review-banner')

                    <header
                        class="border-brand-green/10 bg-brand-paper/90 dark:bg-brand-night/90 flex items-center gap-3 border-b px-4 py-2 backdrop-blur lg:hidden dark:border-white/10"
                    >
                        <button
                            type="button"
                            x-on:click="sidebarOpen = true"
                            class="text-brand-ink dark:text-brand-cream"
                            aria-label="{{ __('Open menu') }}"
                        >
                            <x-icon name="bars-2" class="size-5" />
                        </button>

                        <x-ts-spacer />

                        <livewire:profile-dropdown :with-name="false" />
                    </header>

                    <main @class([
                        'min-w-0 flex-1',
                        'mx-auto w-full max-w-7xl p-6 lg:p-8' => ! ($isTool ?? false),
                        'p-0' => $isTool ?? false,
                    ])>
                        {{ $slot }}
                    </main>
                </div>
            </div>

            {{-- Transitions only after the first frame, so a reload never animates the rail into place. --}}
            <script>
                requestAnimationFrame(function () {
                    document.documentElement.classList.add('app-rail-ready');
                });
            </script>
        @endif

        @auth
            @include('partials.black-screen')

            {{-- Uploads must survive `wire:navigate`, so the dock lives in the
                 layout inside a persisted element instead of the gallery page. --}}
            @persist('upload-dock')
                <x-upload-dock />
            @endpersist

            {{-- Empty mount: faces.js is loaded on demand from an owner gallery and
                 injects the dock here once, so it then survives in-app navigation. --}}
            @if (auth()->user()?->canSeePeopleFeature())
                @persist('face-scan-mount')
                    <div id="face-scan-mount"></div>
                @endpersist
            @endif
        @endauth

        @include('partials.analytics.meta-consent-banner')

        <x-toast />
    </body>
</html>
