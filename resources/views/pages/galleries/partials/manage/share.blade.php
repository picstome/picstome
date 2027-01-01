<form id="gallery-share-form" wire:submit="share" class="space-y-4">
    @if ($gallery->is_shared)
        <div class="rounded-2xl border border-primary-200/80 bg-gradient-to-b from-primary-50/70 to-white p-4 shadow-sm dark:border-primary-500/20 dark:from-primary-950/30 dark:to-zinc-900/60">
            <div class="mb-3 flex items-center gap-2.5">
                <span class="grid size-8 place-items-center rounded-xl bg-primary-100 text-primary-700 dark:bg-primary-500/15 dark:text-brand-sage">
                    <x-icon name="link" class="size-4" />
                </span>
                <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Share link') }}</h3>
            </div>

            <div class="flex min-w-0 items-center gap-2">
                <div class="min-w-0 flex-1">
                    <x-ts-input
                        icon="link"
                        :value="route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])"
                        readonly
                        copyable
                    />
                </div>
                <x-ts-button
                    :href="route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])"
                    target="_blank"
                    rel="noopener"
                    variant="outline"
                    icon="arrow-top-right-on-square"
                    square
                    class="border-zinc-300! text-zinc-600! dark:border-white/15! dark:text-zinc-300!"
                    :tooltip="__('Open shared gallery')"
                />
            </div>
        </div>
    @endif

    <div class="grid items-start gap-4 lg:grid-cols-2">
        <div class="space-y-4">
            <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
                <div class="flex items-center gap-2.5">
                    <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                        <x-icon name="lock-closed" class="size-4" />
                    </span>
                    <h4 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Access and downloads') }}</h4>
                </div>

                <div class="mt-4 divide-y divide-zinc-200/70 dark:divide-white/10">
                    <div class="pb-3.5">
                        <x-ts-switch
                            wire:click="toggleShareWatermark"
                            x-bind:checked="$wire.shareForm.watermarked"
                            :checked="$shareForm->watermarked"
                            :label="__('Watermark photos')"
                            data-test="share-watermark-toggle"
                        />
                    </div>

                    <div class="py-3.5">
                        <x-ts-switch
                            wire:click="toggleShareDownloads"
                            x-bind:checked="$wire.shareForm.downloadable"
                            :checked="$shareForm->downloadable"
                            :label="__('Visitors can download photos')"
                            data-test="share-downloads-toggle"
                        />
                    </div>

                    <div class="py-3.5">
                        <x-ts-switch
                            wire:model.live="shareForm.versionsVisible"
                            :label="__('Visitors can view and compare versions')"
                        />
                    </div>

                    <div class="pt-3.5">
                        <x-ts-switch
                            wire:model.live="shareForm.passwordProtected"
                            :label="__('Protect with a password')"
                            data-test="share-password-toggle"
                        />

                        <div x-show="$wire.shareForm.passwordProtected" class="mt-3 max-w-sm">
                            <x-ts-input
                                wire:model.live.blur="shareForm.password"
                                data-test="share-password-input"
                                type="text"
                                :label="__('Password')"
                                :placeholder="$shareForm->hasLegacyHashedPassword() ? __('Leave blank to keep the current password') : null"
                            />
                        </div>
                    </div>
                </div>
            </div>

            <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
                <div class="flex items-center gap-2.5">
                    <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                        <x-icon name="pencil-square" class="size-4" />
                    </span>
                    <h4 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Description') }}</h4>
                </div>

                <div class="mt-4">
                    <x-ts-switch
                        wire:model.live="shareForm.descriptionEnabled"
                        :label="__('Add description')"
                        data-test="share-description-toggle"
                    />

                    <div x-show="$wire.shareForm.descriptionEnabled" class="mt-3">
                        <x-ts-textarea
                            wire:model.live.blur="shareForm.description"
                            :label="__('Description')"
                            :placeholder="__('Add a description for your shared gallery...')"
                            rows="3"
                        />
                    </div>
                </div>
            </div>
        </div>

        <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
            <div class="flex items-center gap-2.5">
                <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                    <x-icon name="user-group" class="size-4" />
                </span>
                <h4 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Participation') }}</h4>
            </div>

            <div class="mt-4 divide-y divide-zinc-200/70 dark:divide-white/10">
                <div class="pb-3.5">
                    <x-ts-switch wire:model.live="shareForm.selectable" :label="__('Visitors can select photos')" />

                    <div x-show="$wire.shareForm.selectable" class="mt-3 rounded-xl border border-zinc-200/80 bg-zinc-50/70 p-3.5 dark:border-white/10 dark:bg-white/5">
                        <x-ts-switch wire:model.live="shareForm.limitedSelection" :label="__('Limit selection')" />

                        <div x-show="$wire.shareForm.limitedSelection" class="mt-3 max-w-56">
                            <x-ts-input
                                wire:model.live.blur="shareForm.selectionLimit"
                                data-test="share-selection-limit-input"
                                :label="__('Limit photo selection')"
                                type="number"
                            />
                        </div>
                    </div>
                </div>

                <div class="py-3.5">
                    <x-ts-switch
                        wire:model.live="shareForm.commentsEnabled"
                        :label="__('Enable photo comments')"
                        data-test="share-comments-toggle"
                    />
                </div>

                <div class="py-3.5">
                    <x-ts-switch
                        wire:model.live="shareForm.annotationsEnabled"
                        :label="__('Enable photo annotations')"
                        :description="__('Visitors can pin a comment to a spot on the photo. Enabling this also enables photo comments.')"
                        data-test="share-annotations-toggle"
                    />
                </div>

                @if (auth()->user()?->canSeePeopleFeature())
                    <div class="pt-3.5">
                        <x-ts-switch
                            wire:model.live="shareForm.peopleNamingEnabled"
                            :label="__('Visitors can rename people')"
                            :description="__('Visitors can change the names of people shown in the People tab. They cannot merge or remove people.')"
                            data-test="share-people-naming-toggle"
                        />
                    </div>
                @endif
            </div>
        </div>
    </div>

    @if ($gallery->is_shared)
        <div class="flex flex-col gap-3 rounded-2xl border border-red-200 bg-red-50/60 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-red-500/20 dark:bg-red-500/10">
            <div class="flex items-start gap-3">
                <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300">
                    <x-icon name="link-slash" class="size-4" />
                </span>
                <div>
                    <p class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Stop sharing') }}</p>
                    <p class="mt-0.5 text-xs text-red-900/70 dark:text-red-200/70">{{ __('The share link will stop working. Your photos stay in the gallery.') }}</p>
                </div>
            </div>
            <x-ts-button
                type="button"
                variant="danger"
                icon="link-slash"
                wire:click="disableSharing"
                data-test="stop-sharing"
            >
                {{ __('Stop sharing') }}
            </x-ts-button>
        </div>
    @endif
</form>
