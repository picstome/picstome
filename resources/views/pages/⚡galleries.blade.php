<?php

use App\Livewire\Forms\GalleryForm;
use App\Models\FtpAccount;
use App\Models\Gallery;
use App\Traits\InteractsWithTallStackModals;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use TallStackUi\Traits\Interactions;

new class extends Component
{
    use Interactions;
    use InteractsWithTallStackModals;
    use WithPagination;

    public GalleryForm $form;

    public function mount()
    {
        $this->form->expirationDate = now()->addMonth()->format('Y-m-d');
        $this->form->keepOriginalSize = (bool) (Auth::user()?->galleryDefaults()['keep_original_size'] ?? true);

        if (request()->boolean('create')) {
            $this->openModal('create-gallery');
        }
    }

    public function save()
    {
        $this->authorize('create', Gallery::class);

        tap($this->form->store(), function ($gallery) {
            $this->redirect(route('galleries.show', ['gallery' => $gallery]));
        });
    }

    /**
     * Open today's live shoot: reuse an empty shoot gallery when one already
     * exists, otherwise create a new numbered one, then route uploads to it.
     */
    public function startLiveShoot()
    {
        $this->authorize('create', Gallery::class);

        if (! $this->team->hasStorageLeft()) {
            $this->toast()
                ->error(__('Camera uploads are paused: no storage left.'))
                ->send();

            return;
        }

        $lock = Cache::lock("team:{$this->team->id}:start-live-shoot", 30);

        // A double click or a retried request must not create two sessions.
        if (! $lock->get()) {
            return;
        }

        try {
            $keepOriginalSize = (bool) ($this->team->owner->galleryDefaults()['keep_original_size'] ?? true);
            $gallery = FtpAccount::emptyDailyGalleryFor($this->team);

            if ($gallery) {
                $gallery->update([
                    // The auto-created daily gallery becomes a real session;
                    // later ingest must create a fresh daily gallery if needed.
                    'name' => $gallery->daily_shoot_date
                        ? FtpAccount::shootNameFor($this->team)
                        : $gallery->name,
                    'daily_shoot_date' => null,
                    'keep_original_size' => $keepOriginalSize,
                ]);
            } else {
                $name = FtpAccount::shootNameFor($this->team);

                if ($todayShoots = $this->team->galleries()->where('name', 'like', $name.'%')->count()) {
                    $name = $name.' ('.($todayShoots + 1).')';
                }

                $gallery = $this->team->galleries()->create([
                    'name' => $name,
                    'is_public' => false,
                    'keep_original_size' => $keepOriginalSize,
                ]);
            }

            if (! $account = $this->team->ftpAccount()->first()) {
                $account = FtpAccount::provisionForTeam($this->team);
            }

            if (! $account) {
                $this->toast()->error(__('Could not reach the upload server. Please try again.'))->send();

                $this->redirect(route('galleries.show', ['gallery' => $gallery]));

                return;
            }

            $account->routeTo($gallery);

            $this->redirect(route('galleries.show', ['gallery' => $gallery, 'live' => 1]));
        } finally {
            $lock->release();
        }
    }

    #[Computed]
    public function team()
    {
        return Auth::user()?->currentTeam;
    }

    #[Computed]
    public function galleries()
    {
        return $this->team->galleries()
            // PhotoUrlService reads the gallery to resolve `keep_original_size`,
            // which is needed for the cover/first-image CDN URLs below.
            ->with(['coverPhoto.gallery', 'firstImagePhoto.gallery'])
            ->withCount('photos')
            ->latest()
            ->paginate(24);
    }
}; ?>

<div>
    <x-page-header :title="__('Galleries')" :subtitle="__('View, create, and manage your galleries.')">
        <x-ts-button
            icon="camera"
            wire:click="startLiveShoot"
            wire:loading.attr="disabled"
            wire:target="startLiveShoot"
            variant="primary"
            class="btn-ink"
        >
            {{ __('Connect camera') }}
        </x-ts-button>

        <x-ts-modal-trigger :name="auth()->check() ? 'create-gallery' : 'login'">
            <x-ts-button variant="primary">{{ __('Create gallery') }}</x-ts-button>
        </x-ts-modal-trigger>
    </x-page-header>

    @if ($this->galleries?->isNotEmpty())
        <div class="mt-12">
            <div id="grid" class="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-4">
                @foreach ($this->galleries as $gallery)
                    <x-ts-card
                        wire:key="gallery-{{ $gallery->id }}"
                        data-gallery-card
                        class="group relative overflow-hidden p-0! transition-colors hover:bg-zinc-50 dark:hover:bg-zinc-700"
                    >
                        <a href="{{ route('galleries.show', ['gallery' => $gallery]) }}" class="block" wire:navigate>
                            @if ($gallery->coverPhoto && $gallery->coverPhoto->isImage())
                                <img
                                    x-data="{ loaded: false, errored: false }"
                                    x-init="if ($el.complete) loaded = true"
                                    data-gallery-image
                                    src="{{ $gallery->coverPhoto->small_thumbnail_url }}"
                                    alt="{{ $gallery->name }}"
                                    x-on:load="loaded = true"
                                    x-on:error="errored = true"
                                    class="aspect-3/2 w-full rounded-t-lg bg-zinc-300 object-cover transition-transform duration-300 group-hover:scale-105 dark:bg-zinc-700"
                                    :class="loaded || errored ? '' : 'animate-pulse'"
                                    style="object-position: {{ $gallery->cover_focal_position }};"
                                    loading="lazy"
                                    width="400"
                                    height="267"
                                />
                            @elseif ($gallery->firstImagePhoto)
                                <img
                                    x-data="{ loaded: false, errored: false }"
                                    x-init="if ($el.complete) loaded = true"
                                    data-gallery-image
                                    src="{{ $gallery->firstImagePhoto->small_thumbnail_url }}"
                                    alt="{{ $gallery->name }}"
                                    x-on:load="loaded = true"
                                    x-on:error="errored = true"
                                    class="aspect-3/2 w-full rounded-t-lg bg-zinc-300 object-cover transition-transform duration-300 group-hover:scale-105 dark:bg-zinc-700"
                                    :class="loaded || errored ? '' : 'animate-pulse'"
                                    loading="lazy"
                                    width="400"
                                    height="267"
                                    decoding="async"
                                />
                            @else
                                <div
                                    class="flex aspect-3/2 w-full items-center justify-center rounded-t-lg bg-zinc-200 dark:bg-zinc-700"
                                >
                                    <x-icon name="photo" class="size-12 text-zinc-400 dark:text-zinc-500" />
                                </div>
                            @endif

                            <div class="p-4">
                                <x-ts-heading size="lg" class="mb-2">
                                    {{ $gallery->name }}
                                </x-ts-heading>

                                <div class="flex items-center justify-between">
                                    <x-ts-text variant="subtle" size="sm">
                                        {{ $gallery->photos_count }} {{ __('photos') }}
                                    </x-ts-text>

                                    @if ($gallery->created_at)
                                        <x-ts-text variant="subtle" size="sm">
                                            {{ $gallery->created_at->format('M j, Y') }}
                                        </x-ts-text>
                                    @endif
                                </div>
                            </div>
                        </a>
                    </x-ts-card>
                @endforeach
            </div>

            <div
                x-data
                x-on:click="
                    let el = $event.target
                    while (el && el !== $el) {
                        if (el.hasAttribute('wire:click')) {
                            window.scrollTo({ top: 0, behavior: 'smooth' })
                            break
                        }
                        el = el.parentElement
                    }
                "
                class="mt-6"
            >
                <x-ts-pagination :paginator="$this->galleries" />
            </div>
        </div>
    @else
        <div class="mt-14 flex flex-1 flex-col items-center justify-center pb-32">
            <x-icon name="sparkles" class="mb-6 size-12 text-zinc-500 dark:text-white/70" />
            <x-ts-heading size="lg" level="2">{{ __('Welcome to Picstome') }}</x-ts-heading>
            <x-ts-subheading class="mb-8 max-w-md text-center">
                {{ __('Start here:') }}
            </x-ts-subheading>

            <ol class="w-full max-w-xl space-y-3">
                <li class="flex flex-wrap items-center gap-3 rounded-xl border border-zinc-200 bg-white p-4 sm:flex-nowrap dark:border-white/10 dark:bg-zinc-800">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-sm font-semibold text-zinc-700 dark:bg-zinc-700 dark:text-zinc-100">1</span>
                    <x-ts-text variant="strong" class="min-w-0 flex-1">{{ __('Create your first gallery') }}</x-ts-text>
                    <x-ts-modal-trigger name="create-gallery">
                        <x-ts-button variant="primary" size="sm">{{ __('Create gallery') }}</x-ts-button>
                    </x-ts-modal-trigger>
                </li>

                <li class="flex flex-wrap items-center gap-3 rounded-xl border border-zinc-200 bg-white p-4 sm:flex-nowrap dark:border-white/10 dark:bg-zinc-800">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-sm font-semibold text-zinc-700 dark:bg-zinc-700 dark:text-zinc-100">2</span>
                    <x-ts-text variant="strong" class="min-w-0 flex-1">{{ __('Connect your camera to upload photos directly') }}</x-ts-text>
                    <x-ts-button
                        variant="secondary"
                        size="sm"
                        wire:click="startLiveShoot"
                        wire:loading.attr="disabled"
                        wire:target="startLiveShoot"
                    >
                        {{ __('Connect camera') }}
                    </x-ts-button>
                </li>

                <li class="flex flex-wrap items-center gap-3 rounded-xl border border-zinc-200 bg-white p-4 sm:flex-nowrap dark:border-white/10 dark:bg-zinc-800">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-sm font-semibold text-zinc-700 dark:bg-zinc-700 dark:text-zinc-100">3</span>
                    <x-ts-text variant="strong" class="min-w-0 flex-1">{{ __('Set up your online bookings') }}</x-ts-text>
                    <x-ts-button :href="route('bookings.settings')" variant="secondary" size="sm" wire:navigate>
                        {{ __('Configure bookings') }}
                    </x-ts-button>
                </li>
            </ol>
        </div>
    @endif

    <x-ts-modal name="create-gallery" class="w-full sm:max-w-lg">
        <form wire:submit="save" class="space-y-6">
            <div>
                <x-ts-heading size="lg">{{ __('Create a new gallery') }}</x-ts-heading>
                <x-ts-subheading>{{ __('Enter your gallery details.') }}</x-ts-subheading>
            </div>

            <x-ts-input wire:model="form.name" :label="__('Gallery name')" type="text" />

            <x-ts-input
                wire:model="form.expirationDate"
                :label="__('Expiration date')"
                :badge="$this->team?->hasUnlimitedRetention() ? __('Optional') : null"
                type="date"
                :clearable="$this->team?->hasUnlimitedRetention()"
            />

            @unless ($this->team?->hasUnlimitedRetention())
                <x-ts-callout icon="bolt" variant="secondary">
                    <x-ts-callout-heading>{{ __('Gallery retention') }}</x-ts-callout-heading>
                    <x-ts-callout-text>
                        {{ __('Your plan keeps galleries for one year from creation and sends a reminder before they expire. Subscribe to keep them forever.') }}
                    </x-ts-callout-text>
                    <x-slot name="actions">
                        <x-ts-button :href="route('subscribe')" variant="primary">
                            {{ __('Subscribe') }}
                        </x-ts-button>
                    </x-slot>
                </x-ts-callout>
            @endunless

            <x-ts-switch
                wire:model="form.keepOriginalSize"
                :label="__('Keep photos at their original size')"
                :description="__('This setting is shared with the create gallery modal.')"
            />

            <div class="flex">
                <x-ts-spacer />

                <x-ts-button type="submit" variant="primary">{{ __('Save') }}</x-ts-button>
            </div>
        </form>
    </x-ts-modal>
</div>
