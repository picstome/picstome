{{--
    Persistent face-scan panel. Mirrors the upload dock: its state lives in the
    `facescan` Alpine store maintained by resources/js/faces.js, while the
    markup is cloned into the persisted `#face-scan-mount` from the owner
    gallery template. The scan keeps running across wire:navigate; SQL holds
    the resumable source of truth.

    Uploads and face scanning are mutually exclusive while either has pending
    work, so this dock and the upload dock never need to be on screen together.
--}}
<div
    x-show="$store.facescan.open"
    x-cloak
    data-test="face-scan-dock"
    role="region"
    aria-label="{{ __('People') }}"
    class="fixed inset-x-[3px] bottom-[max(3px,env(safe-area-inset-bottom))] z-[60] sm:inset-x-auto sm:right-[3px] sm:bottom-[3px] sm:w-[26rem]"
>
    <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-2xl dark:border-white/10 dark:bg-brand-night">
        <div class="flex items-start gap-3 px-4 pt-3 pb-2">
            <button
                type="button"
                class="min-w-0 flex-1 text-left"
                x-on:click="$store.facescan.toggleCollapsed()"
                x-bind:aria-expanded="(! $store.facescan.collapsed).toString()"
            >
                <span class="flex items-center gap-2">
                    <span class="bg-brand-green/10 text-brand-green dark:bg-brand-sage/10 dark:text-brand-sage grid size-7 shrink-0 place-items-center rounded-full">
                        <x-icon name="user-group" class="size-4" />
                    </span>
                    <span class="truncate text-base font-semibold text-zinc-900 dark:text-white" x-text="$store.facescan.phaseLabel || @js(__('People'))"></span>
                </span>
                <span class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 pl-9 text-xs font-medium text-zinc-500 dark:text-white/60">
                    <span class="tabular-nums" x-text="$store.facescan.percent + '%'"></span>
                    <template x-if="$store.facescan.progressLabel !== ''">
                        <span class="flex items-center gap-x-2">
                            <span aria-hidden="true">·</span>
                            <span class="tabular-nums" x-text="$store.facescan.progressLabel"></span>
                        </span>
                    </template>
                    <template x-if="$store.facescan.phase === 'paused'">
                        <span class="flex items-center gap-x-2">
                            <span aria-hidden="true">·</span>
                            <span>{{ __('Resume when you are ready') }}</span>
                        </span>
                    </template>
                    <template x-if="$store.facescan.etaLabel !== ''">
                        <span class="flex items-center gap-x-2">
                            <span aria-hidden="true">·</span>
                            <span x-text="$store.facescan.etaLabel"></span>
                        </span>
                    </template>
                </span>
            </button>

            <div class="flex shrink-0 items-center gap-1">
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-zinc-500 transition hover:bg-zinc-100 hover:text-zinc-800 dark:text-white/60 dark:hover:bg-white/10 dark:hover:text-white"
                    x-show="$store.facescan.hasUnfinishedWork"
                    x-on:click="$store.facescan.toggleCollapsed()"
                    x-bind:title="$store.facescan.collapsed ? @js(__('Expand')) : @js(__('Collapse'))"
                    x-bind:aria-label="$store.facescan.collapsed ? @js(__('Expand')) : @js(__('Collapse'))"
                >
                    <x-icon
                        name="chevron-down"
                        class="size-4 transition-transform duration-200"
                        x-bind:class="$store.facescan.collapsed ? 'rotate-180' : ''"
                    />
                </button>
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-zinc-500 transition hover:bg-zinc-100 hover:text-zinc-800 dark:text-white/60 dark:hover:bg-white/10 dark:hover:text-white"
                    x-show="$store.facescan.hasUnfinishedWork"
                    x-on:click="$store.facescan.minimize()"
                    title="{{ __('Minimize') }}"
                    aria-label="{{ __('Minimize') }}"
                    data-test="face-scan-dock-minimize"
                >
                    <x-icon name="minus" class="size-4" />
                </button>
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-zinc-500 transition hover:bg-zinc-100 hover:text-zinc-800 dark:text-white/60 dark:hover:bg-white/10 dark:hover:text-white"
                    x-on:click="$store.facescan.requestClose()"
                    title="{{ __('Close') }}"
                    aria-label="{{ __('Close') }}"
                    data-test="face-scan-dock-close"
                >
                    <x-icon name="x-mark" class="size-4" />
                </button>
            </div>
        </div>

        <div class="h-1 w-full bg-zinc-100 dark:bg-white/10">
            <div
                class="h-full transition-[width] duration-300"
                x-bind:class="$store.facescan.phase === 'error' ? 'bg-rose-500' : ($store.facescan.phase === 'paused' ? 'bg-amber-500' : 'bg-brand-green dark:bg-brand-sage')"
                x-bind:style="`width: ${$store.facescan.percent}%`"
            ></div>
        </div>

        <div x-show="! $store.facescan.collapsed" class="space-y-3 border-t border-zinc-100 px-4 py-3 dark:border-white/10">
            {{-- A blocked action or other one-line notice. --}}
            <div
                x-show="$store.facescan.notice"
                x-cloak
                class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200"
                data-test="face-scan-notice"
            >
                <x-icon name="exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
                <p class="flex-1" x-text="$store.facescan.notice"></p>
                <button type="button" class="font-semibold underline" x-on:click="$store.facescan.notice = null">
                    {{ __('Dismiss') }}
                </button>
            </div>

            {{-- Running: current photo and controls. --}}
            <div x-show="['preparing', 'analyzing', 'clustering'].includes($store.facescan.phase)" class="space-y-3">
                <div class="flex items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300">
                    <span class="border-brand-green/30 border-t-brand-green size-3.5 shrink-0 animate-spin rounded-full border-2"></span>
                    <span class="min-w-0 flex-1 truncate" x-text="$store.facescan.currentPhoto || $store.facescan.phaseLabel"></span>
                </div>
                <p class="text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                    {{ __('This runs on your computer. You can keep working in Picstome; keep this tab open until it finishes.') }}
                </p>
                <div class="flex items-center justify-between gap-2">
                    <button
                        type="button"
                        class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-zinc-600 transition hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-white/10"
                        x-on:click="$store.facescan.pause()"
                        data-test="face-scan-pause"
                    >
                        {{ __('Pause') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-zinc-500 transition hover:bg-zinc-100 hover:text-rose-700 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-rose-300"
                        x-on:click="$store.facescan.cancel()"
                        data-test="face-scan-cancel"
                    >
                        {{ __('Cancel analysis') }}
                    </button>
                </div>
            </div>

            {{-- Paused: resumable. --}}
            <div x-show="$store.facescan.phase === 'paused'" class="space-y-3" data-test="face-scan-paused">
                <p class="text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                    {{ __('The scan is paused. Everything saved so far is kept; resume from the next pending photo.') }}
                </p>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <button
                        type="button"
                        class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-zinc-500 transition hover:bg-zinc-100 hover:text-rose-700 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-rose-300"
                        x-on:click="$store.facescan.cancel()"
                        data-test="face-scan-cancel"
                    >
                        {{ __('Cancel analysis') }}
                    </button>
                    <x-ts-button size="sm" variant="primary" icon="play" x-on:click="$store.facescan.resume()" data-test="face-scan-resume">
                        {{ __('Resume analysis') }}
                    </x-ts-button>
                </div>
            </div>

            {{-- Finished. --}}
            <div x-show="$store.facescan.phase === 'done'" class="space-y-3" data-test="face-scan-done">
                <div class="flex items-start gap-2 rounded-lg bg-emerald-50 px-3 py-2.5 text-sm text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-200">
                    <x-icon name="check-circle" class="mt-0.5 size-4 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <p class="font-medium" x-text="$store.facescan.totalCount === 0 ? @js(__('No photos to analyze')) : @js(__('Face analysis complete'))"></p>
                        <p class="mt-0.5 text-xs opacity-80" x-show="$store.facescan.totalCount > 0">
                            <span x-text="$store.facescan.totalCount"></span>
                            {{ __('photos analyzed') }}
                            <template x-if="$store.facescan.hasFaces">
                                <span>
                                    ·
                                    <span x-text="$store.facescan.peopleCount"></span>
                                    {{ __('people') }}
                                </span>
                            </template>
                            <template x-if="! $store.facescan.hasFaces">
                                <span>· {{ __('no faces detected') }}</span>
                            </template>
                        </p>
                    </div>
                </div>

                <div x-show="$store.facescan.failedCount > 0" class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                    <x-icon name="exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
                    <p class="flex-1">
                        <span x-text="$store.facescan.failedCount"></span>
                        {{ __('photos could not be analyzed.') }}
                    </p>
                    <button type="button" class="shrink-0 font-semibold underline" x-on:click="$store.facescan.retryFailed()" data-test="face-scan-retry-failed">
                        {{ __('Retry failed') }}
                    </button>
                </div>

                <div class="flex items-center justify-between gap-2">
                    <button type="button" class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-zinc-500 transition hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-white/10" x-on:click="$store.facescan.dismiss()">
                        {{ __('Close') }}
                    </button>
                    <x-ts-button size="sm" variant="primary" icon="user-group" x-show="$store.facescan.hasFaces" x-on:click="$store.facescan.showPeople()" data-test="face-scan-view-people">
                        {{ __('View people') }}
                    </x-ts-button>
                </div>
            </div>

            {{-- Error: retryable unless the scan was cancelled. --}}
            <div x-show="$store.facescan.phase === 'error'" class="space-y-3" data-test="face-scan-error">
                <div class="flex items-start gap-2 rounded-lg bg-rose-50 px-3 py-2.5 text-xs text-rose-800 dark:bg-rose-500/10 dark:text-rose-200">
                    <x-icon name="exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ __('The face analysis could not finish.') }}</p>
                        <p class="mt-0.5 break-words opacity-80" x-text="$store.facescan.error"></p>
                    </div>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <button type="button" class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-zinc-500 transition hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-white/10" x-on:click="$store.facescan.dismiss()">
                        {{ __('Close') }}
                    </button>
                    <x-ts-button size="sm" variant="primary" icon="arrow-path" x-on:click="$store.facescan.resume()" data-test="face-scan-retry">
                        {{ __('Try again') }}
                    </x-ts-button>
                </div>
            </div>

            {{-- Idle with a notice (for example an upload blocks the start). --}}
            <div x-show="$store.facescan.phase === 'idle'" class="flex justify-end">
                <button type="button" class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-zinc-500 transition hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-white/10" x-on:click="$store.facescan.dismiss()">
                    {{ __('Close') }}
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Collapsed chip when minimized during an unfinished scan. --}}
<button
    type="button"
    x-show="$store.facescan.showChip"
    x-cloak
    x-on:click="$store.facescan.show()"
    class="fixed right-[3px] bottom-[max(3px,env(safe-area-inset-bottom))] z-[60] flex items-center gap-2 rounded-full border border-zinc-200 bg-white px-3.5 py-2 text-xs font-semibold text-zinc-700 shadow-lg transition hover:bg-zinc-50 dark:border-white/10 dark:bg-brand-night dark:text-white dark:hover:bg-white/10"
    data-test="face-scan-dock-chip"
>
    <span class="bg-brand-green dark:bg-brand-sage size-2 animate-pulse rounded-full"></span>
    <span x-text="$store.facescan.phaseLabel"></span>
    <span class="tabular-nums text-zinc-500 dark:text-white/60" x-text="$store.facescan.percent + '%'"></span>
</button>

{{-- X on an unfinished scan pauses it and hides the dock. Saved photos stay. --}}
<div
    x-show="$store.facescan.closePrompt"
    x-cloak
    class="fixed inset-0 z-[75] flex items-center justify-center bg-zinc-950/50 p-4 backdrop-blur-sm"
    data-test="face-scan-close-prompt"
>
    <div class="w-full max-w-sm rounded-2xl bg-white p-5 shadow-2xl dark:bg-zinc-900">
        <h2 class="text-base font-semibold text-zinc-900 dark:text-white">{{ __('Pause face analysis?') }}</h2>
        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">
            {{ __('The scan will pause and keep everything analyzed so far. You can continue it from this gallery later.') }}
        </p>
        <div class="mt-4 flex justify-end gap-2">
            <button type="button" class="rounded-lg px-3 py-1.5 text-sm font-medium text-zinc-600 transition hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-white/10" x-on:click="$store.facescan.cancelClose()">
                {{ __('Keep analyzing') }}
            </button>
            <button type="button" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-white/80" x-on:click="$store.facescan.confirmClose()">
                {{ __('Pause and hide') }}
            </button>
        </div>
    </div>
</div>
