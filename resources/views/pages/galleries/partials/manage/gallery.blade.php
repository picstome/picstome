<div class="space-y-4">
    <form id="gallery-edit-form" wire:submit="update" class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_20rem]">
        <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
            <div class="mb-4">
                <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Edit gallery') }}</h3>
                <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Enter your gallery details.') }}</p>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <x-ts-input wire:model.live.debounce.700ms="form.name" :label="__('Gallery name')" type="text" />
                </div>

                @if ($photoshoots)
                    <x-ts-select
                        wire:model.live="form.photoshoot_id"
                        :label="__('Photoshoot')"
                        :placeholder="__('Choose photoshoot...')"
                    >
                        <x-ts-select-option value="">{{ __('No photoshoot') }}</x-ts-select-option>
                        <hr />
                        @foreach ($photoshoots as $photoshoot)
                            <x-ts-select-option value="{{ $photoshoot->id }}">
                                {{ $photoshoot->name }}
                            </x-ts-select-option>
                        @endforeach
                    </x-ts-select>
                @endif

                <x-ts-input
                    wire:model.live="form.expirationDate"
                    data-test="gallery-expiration-date"
                    :label="__('Expiration date')"
                    :badge="$this->team?->hasUnlimitedRetention() ? __('Optional') : null"
                    type="date"
                    :clearable="$this->team?->hasUnlimitedRetention()"
                    :disabled="$gallery->is_public"
                />

                @unless ($this->team?->hasUnlimitedRetention())
                    <x-ts-callout variant="secondary" icon="information-circle" class="md:col-span-2">
                        <x-ts-callout-text>
                            {{ __('This gallery will be deleted on :date. Your plan keeps galleries for one year from creation; subscribe to remove the expiration date.', ['date' => $gallery->created_at->copy()->addYear()->isoFormat('LL')]) }}
                        </x-ts-callout-text>
                    </x-ts-callout>
                @endunless

                <div class="md:col-span-2">
                    <x-ts-switch
                        wire:click="toggleKeepOriginalSize"
                        :checked="$gallery->keep_original_size"
                        :label="__('Keep photos at their original size')"
                        :description="__('Applies to photos uploaded from now on. Photos already uploaded keep their current size.')"
                        data-test="gallery-keep-original-toggle"
                    />
                </div>

                @if ($gallery->is_public)
                    <x-ts-callout variant="secondary" icon="information-circle" class="md:col-span-2">
                        <x-ts-callout-text>
                            {{ __('Public galleries do not expire. You cannot set an expiration date while the gallery is public.') }}
                        </x-ts-callout-text>
                    </x-ts-callout>
                @endif
            </div>
        </div>

        <aside class="space-y-4">
            <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
                <x-ts-switch
                    wire:click="togglePublic"
                    :checked="$gallery->is_public"
                    :label="__('Visible in the portfolio')"
                    :description="__('Appears on your public profile')"
                    data-test="gallery-public-toggle"
                />
            </div>

            <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
                <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Cover') }}</h3>

                @if ($gallery->coverPhoto)
                    <p class="mt-1 truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $gallery->coverPhoto->name }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <x-ts-button
                            type="button"
                            variant="outline"
                            icon="viewfinder-circle"
                            size="sm"
                            wire:click="$set('adjustingCover', true)"
                            data-cover-adjust
                        >
                            {{ __('Adjust cover focus') }}
                        </x-ts-button>
                        <x-ts-button
                            type="button"
                            variant="outline"
                            color="red"
                            icon="x-mark"
                            size="sm"
                            wire:click="removeAsCover({{ $gallery->coverPhoto->id }})"
                        >
                            {{ __('Remove as Cover') }}
                        </x-ts-button>
                    </div>
                @else
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Pick a cover from any photo in the gallery.') }}</p>
                @endif
            </div>

            @include('pages.galleries.partials.manage.camera-shortcut')

            @if ($this->canUsePeopleFeature && $this->facesNeedWork)
                <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
                    <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Detect people') }}</h3>
                    <p class="mt-1 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                        {{ __('Analyze the photos on this device to group faces into people.') }}
                    </p>
                    <x-ts-button
                        type="button"
                        variant="outline"
                        icon="user-group"
                        size="sm"
                        class="mt-3"
                        data-detect-people-action
                        x-on:click="window.loadPicstomeFaces({{ $gallery->id }}, {{ Illuminate\Support\Js::from($gallery->name) }})"
                    >
                        {{ __('Detect people') }}
                    </x-ts-button>
                </div>
            @endif

        </aside>
    </form>

    <div class="flex flex-col gap-3 rounded-2xl border border-red-200 bg-red-50/60 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-red-500/20 dark:bg-red-500/10">
        <div class="flex items-start gap-3">
            <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300">
                <x-icon name="trash" class="size-4" />
            </span>
            <div>
                <p class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Delete gallery') }}</p>
                <p class="mt-0.5 text-xs text-red-900/70 dark:text-red-200/70">{{ __('This action cannot be undone.') }}</p>
            </div>
        </div>
        <x-ts-modal-trigger name="delete-gallery">
            <x-ts-button type="button" variant="danger" icon="trash" data-test="delete-gallery">
                {{ __('Delete gallery') }}
            </x-ts-button>
        </x-ts-modal-trigger>
    </div>
</div>
