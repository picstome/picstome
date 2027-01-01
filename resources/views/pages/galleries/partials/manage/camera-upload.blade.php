{{--
    Inline camera upload setup. It lives directly in the Manage view so the
    photographer can copy the FTP/SFTP settings without opening a modal.
--}}
<div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_21rem]" data-camera-upload>
    <div class="space-y-4">
        <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex min-w-[260px] flex-1 items-start gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                        <x-icon name="camera" class="size-5" />
                    </span>
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold text-zinc-900 dark:text-white">{{ __('Camera upload') }}</h3>
                        <p class="mt-1 max-w-xl text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                            {{ __('Set your camera up once — every shot lands in the gallery receiving uploads.') }}
                        </p>
                    </div>
                </div>

                <div class="shrink-0 pt-1">
                    <x-ts-switch
                        wire:click="toggleFtpUploads"
                        :checked="$this->ftpAccount?->routesTo($gallery)"
                        :label="__('Receive photos in this gallery')"
                        :disabled="$this->remainingStorageBytes !== null && $this->remainingStorageBytes <= 0"
                    />
                </div>
            </div>

            @if ($this->remainingStorageBytes !== null && $this->remainingStorageBytes <= 0)
                <div class="mt-4 flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50/80 px-3.5 py-3 text-xs text-amber-900 sm:flex-row sm:items-center sm:justify-between dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-200">
                    <div class="flex items-start gap-2.5">
                        <x-icon name="bolt" class="mt-0.5 size-4 shrink-0" />
                        <div>
                            <p class="font-semibold">{{ __('Camera uploads are paused') }}</p>
                            <p class="mt-0.5 leading-relaxed">{{ __('You have no storage left, so new shots cannot be imported. Free up space or upgrade your plan to keep shooting.') }}</p>
                        </div>
                    </div>
                    <x-ts-button :href="route('subscribe')" variant="primary" size="sm">
                        {{ __('Upgrade') }}
                    </x-ts-button>
                </div>
            @endif

            @if ($this->ftpAccount && ! $this->ftpAccount->routesTo($gallery) && $this->ftpAccount->activeGallery)
                <div class="mt-4 flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50/80 px-3.5 py-3 text-xs text-amber-900 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-200">
                    <x-icon name="exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
                    <span>{{ __('Photos currently upload to :gallery.', ['gallery' => $this->ftpAccount->activeGallery->name]) }}</span>
                </div>
            @endif
        </div>

        @if ($this->ftpAccount)
            <div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
                <div class="mb-4 flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Camera connection') }}</h3>
                        <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Copy these settings into your camera.') }}</p>
                    </div>
                    @if ($this->ftpAccount->last_upload_at)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300">
                            <x-icon name="check-circle" class="size-3.5" />
                            {{ __('Last photo received') }}
                        </span>
                    @endif
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <x-ts-input :value="config('picstome.ftp_uploads.host')" :label="__('Host')" readonly copyable />
                    </div>

                    <x-ts-input
                        :value="config('picstome.ftp_uploads.sftp_port')"
                        :label="__('SFTP port')"
                        readonly
                        copyable
                    />

                    <x-ts-input
                        :value="config('picstome.ftp_uploads.ftp_port')"
                        :label="__('FTP port')"
                        readonly
                        copyable
                    />

                    <x-ts-input :value="$this->ftpAccount->username" :label="__('Username')" readonly copyable />

                    <x-ts-field>
                        <x-ts-label>{{ __('Password') }}</x-ts-label>
                        <div class="flex gap-2">
                            <x-ts-input
                                class="flex-1"
                                type="{{ $showFtpPassword ? 'text' : 'password' }}"
                                :value="$this->ftpAccount->password"
                                readonly
                                copyable
                            />
                            <x-ts-button
                                variant="subtle"
                                icon="{{ $showFtpPassword ? 'eye-slash' : 'eye' }}"
                                wire:click="toggleFtpPassword"
                            />
                        </div>
                    </x-ts-field>
                </div>

                @if ($this->ftpAccount->last_upload_at)
                    <div class="mt-4 flex items-center gap-2.5 rounded-xl border border-emerald-200/70 bg-emerald-50/70 px-3 py-2.5 text-xs text-emerald-800 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200">
                        <x-icon name="check-circle" class="size-4 shrink-0" />
                        <span>
                            <span class="font-semibold">{{ __('Last photo received') }}</span>
                            · {{ $this->ftpAccount->last_upload_at->diffForHumans() }}
                        </span>
                    </div>
                @else
                    <div class="mt-4 flex items-start gap-2.5 rounded-xl bg-zinc-50 px-3 py-2.5 text-xs text-zinc-600 dark:bg-white/5 dark:text-zinc-400">
                        <x-icon name="clock" class="mt-0.5 size-4 shrink-0 text-zinc-400" />
                        <span>{{ __('Waiting for the first photo. It will appear here within a minute of shooting.') }}</span>
                    </div>
                @endif
            </div>
        @endif
    </div>

    <aside class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60">
        <div class="flex items-center gap-2">
            <span class="grid size-7 place-items-center rounded-lg bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                <x-icon name="wifi" class="size-3.5" />
            </span>
            <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Camera setup') }}</h3>
        </div>

        <ol class="mt-4 space-y-4">
            <li class="flex gap-3">
                <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                    <x-icon name="wifi" class="size-3.5" />
                </span>
                <div>
                    <p class="text-xs font-semibold text-zinc-800 dark:text-zinc-200">{{ __('Connect to Wi-Fi') }}</p>
                    <p class="mt-0.5 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">{{ __('Use a regular Wi-Fi network with internet. A phone hotspot may be slower.') }}</p>
                </div>
            </li>
            <li class="flex gap-3">
                <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                    <x-icon name="server-stack" class="size-3.5" />
                </span>
                <div>
                    <p class="text-xs font-semibold text-zinc-800 dark:text-zinc-200">{{ __('Add the FTP server') }}</p>
                    <p class="mt-0.5 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">{{ __('In your camera network menu, add a server with the settings above.') }}</p>
                </div>
            </li>
            <li class="flex gap-3">
                <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                    <x-icon name="arrow-up-tray" class="size-3.5" />
                </span>
                <div>
                    <p class="text-xs font-semibold text-zinc-800 dark:text-zinc-200">{{ __('Send JPEGs automatically') }}</p>
                    <p class="mt-0.5 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">{{ __('Enable auto send. Shoot RAW+JPEG and send the JPEG only for the fastest uploads.') }}</p>
                </div>
            </li>
            <li class="flex gap-3">
                <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
                    <x-icon name="camera" class="size-3.5" />
                </span>
                <div>
                    <p class="text-xs font-semibold text-zinc-800 dark:text-zinc-200">{{ __('Take a test shot') }}</p>
                    <p class="mt-0.5 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">{{ __('New photos appear in this gallery automatically within a minute.') }}</p>
                </div>
            </li>
        </ol>
    </aside>
</div>
