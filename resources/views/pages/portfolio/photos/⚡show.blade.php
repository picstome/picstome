<?php

use App\Models\Gallery;
use App\Models\Photo;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

new
#[Layout('layouts.guest', ['fullScreen' => true])]
class extends Component
{
    public Photo $photo;

    public ?Photo $next;

    public ?Photo $previous;

    public function mount(string $handle, Gallery $gallery, Photo $photo)
    {
        abort_unless($photo->gallery_id === $gallery->id, 404);
        // Handles are stored lowercase; match the URL case-insensitively.
        abort_unless(strcasecmp((string) $gallery->team?->handle, $handle) === 0, 404);

        abort_unless($photo->gallery->is_public, 404);

        // Archived photos are hidden from clients, so their public page must
        // 404 as well: a shared link would otherwise leak the photo.
        abort_if($photo->isArchived(), 404);

        $this->photo = $photo;
        $this->next = $this->imageNeighbor(1);
        $this->previous = $this->imageNeighbor(-1);
    }

    /**
     * Find the neighbor image offset positions away, skipping non-image
     * photos the way the portfolio grid does.
     */
    protected function imageNeighbor(int $offset): ?Photo
    {
        $imageIds = $this->photo->gallery->readyImagePhotoIds();

        $currentIndex = $imageIds->search($this->photo->id);

        if ($currentIndex === false) {
            return null;
        }

        $neighborId = $imageIds->get($currentIndex + $offset);

        if ($neighborId === null) {
            return null;
        }

        return Photo::find($neighborId)?->setRelation('gallery', $this->photo->gallery);
    }

    public function rendering(View $view): void
    {
        $view->title($this->photo->gallery->name.' - Photo');
    }
}; ?>

<x-slot name="font">{{ $photo->gallery->team->brand_font }}</x-slot>

<x-slot name="color">{{ $photo->gallery->team->brand_color }}</x-slot>

<x-slot name="head">
</x-slot>

<div
    x-data="{
        zoom: false,
        scale: 1,
        translateX: 0,
        translateY: 0,
        thumbnailUrl: '{{ $photo->thumbnail_url }}',
        photoUrl: '{{ $photo->url }}',
        navigating: false,
        gestureActive: false,
        gestureBlocked: false,
        gestureHadMultipleTouches: false,
        swipeStartX: null,
        swipeStartY: null,
        swipeStartedAt: 0,
        pinchStartDistance: 0,
        pinchStartScale: 1,
        panStartX: 0,
        panStartY: 0,
        panStartTranslateX: 0,
        panStartTranslateY: 0,
        ensureFullImage() {
            const image = document.querySelector('[data-full-image]')

            if (image && this.photoUrl && ! image.getAttribute('src')) {
                image.src = this.photoUrl
            }
        },
        isMobile() {
            return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
        },
        onTouchStart(event) {
            if (event.target.closest('button, a, input, textarea, select, [data-no-gesture]')) {
                this.gestureBlocked = true

                return
            }

            this.gestureBlocked = false
            this.gestureActive = true

            if (event.touches.length >= 2) {
                this.gestureHadMultipleTouches = true
                this.swipeStartX = null
                this.swipeStartY = null

                const first = event.touches[0]
                const second = event.touches[1]
                this.pinchStartDistance = Math.hypot(
                    first.clientX - second.clientX,
                    first.clientY - second.clientY,
                ) || 1
                this.pinchStartScale = this.scale
                this.ensureFullImage()
                this.zoom = true

                return
            }

            if (event.touches.length === 1) {
                const touch = event.touches[0]

                if (this.scale > 1.01) {
                    this.ensureFullImage()
                    this.zoom = true
                    this.panStartX = touch.clientX
                    this.panStartY = touch.clientY
                    this.panStartTranslateX = this.translateX
                    this.panStartTranslateY = this.translateY
                } else {
                    this.swipeStartX = touch.clientX
                    this.swipeStartY = touch.clientY
                    this.swipeStartedAt = Date.now()
                }
            }
        },
        onTouchMove(event) {
            if (this.gestureBlocked || ! this.gestureActive) {
                return
            }

            if (event.touches.length >= 2 && this.pinchStartDistance > 0) {
                const first = event.touches[0]
                const second = event.touches[1]
                const distance = Math.hypot(
                    first.clientX - second.clientX,
                    first.clientY - second.clientY,
                )
                this.scale = Math.min(
                    4,
                    Math.max(1, this.pinchStartScale * (distance / this.pinchStartDistance)),
                )
                this.zoom = this.scale > 1.01

                if (this.zoom) {
                    this.ensureFullImage()
                }

                if (this.scale <= 1.01) {
                    this.translateX = 0
                    this.translateY = 0
                }

                return
            }

            if (event.touches.length === 1 && this.scale > 1.01) {
                const touch = event.touches[0]
                this.translateX = this.panStartTranslateX + (touch.clientX - this.panStartX)
                this.translateY = this.panStartTranslateY + (touch.clientY - this.panStartY)
            }
        },
        onTouchEnd(event) {
            if (this.gestureBlocked) {
                this.resetGesture()

                return
            }

            if (event.touches.length > 0) {
                if (this.scale > 1.01 && event.touches[0]) {
                    this.panStartX = event.touches[0].clientX
                    this.panStartY = event.touches[0].clientY
                    this.panStartTranslateX = this.translateX
                    this.panStartTranslateY = this.translateY
                }

                this.swipeStartX = null
                this.swipeStartY = null

                return
            }

            const wasMulti = this.gestureHadMultipleTouches
            const touch = event.changedTouches[0]
            const startX = this.scale > 1.01 ? this.panStartX : this.swipeStartX
            const startY = this.scale > 1.01 ? this.panStartY : this.swipeStartY
            const dx = touch && startX !== null ? touch.clientX - startX : 0
            const dy = touch && startY !== null ? touch.clientY - startY : 0
            const duration = Date.now() - this.swipeStartedAt

            if (this.scale > 1.01 && Math.abs(dx) < 10 && Math.abs(dy) < 10 && ! wasMulti) {
                this.resetZoom()
            }

            this.resetGesture()

            if (wasMulti || this.scale > 1.01 || this.zoom) {
                return
            }

            if (Math.abs(dx) < 60 || Math.abs(dx) < Math.abs(dy) * 1.5 || duration > 800) {
                return
            }

            this.navigatePhoto(dx < 0 ? 'next' : 'previous')
        },
        resetGesture() {
            this.gestureActive = false
            this.gestureBlocked = false
            this.gestureHadMultipleTouches = false
            this.swipeStartX = null
            this.swipeStartY = null
            this.swipeStartedAt = 0
            this.pinchStartDistance = 0
        },
        resetZoom() {
            this.zoom = false
            this.scale = 1
            this.translateX = 0
            this.translateY = 0
        },
        toggleZoom() {
            if (this.scale > 1.01) {
                this.resetZoom()

                return
            }

            this.ensureFullImage()
            this.zoom = true
            this.scale = 2
        },
        navigatePhoto(direction) {
            if (this.navigating) {
                return
            }

            const ref = direction === 'next' ? this.$refs.next : this.$refs.previous

            if (! ref) {
                return
            }

            this.navigating = true
            Livewire.navigate(ref.href)
            setTimeout(() => { this.navigating = false }, 500)
        },
    }"
    @keyup.window.left="$refs.previous && Livewire.navigate($refs.previous.href)"
    @keyup.window.right="$refs.next && Livewire.navigate($refs.next.href)"
    class="flex h-screen flex-col"
>
    <div
        id="photo"
        class="relative flex h-full flex-1 overflow-hidden"
        style="touch-action: none;"
        @touchstart="onTouchStart($event)"
        @touchmove.prevent="onTouchMove($event)"
        @touchend="onTouchEnd($event)"
        @touchcancel="onTouchEnd($event)"
    >
        @if ($photo->isImage())
            <div
                aria-hidden="true"
                class="pointer-events-none absolute inset-0"
                style="background-image: url('{{ $photo->small_thumbnail_url }}'); background-size: contain; background-repeat: no-repeat; background-position: center;"
                data-photo-placeholder
            ></div>

            <img
                x-show="!zoom"
                src="{{ $photo->thumbnail_url }}"
                srcset="{{ $photo->thumbnail_url }} 1000w, {{ $photo->large_thumbnail_url }} 2040w"
                sizes="(max-width: 640px) 100vw, 80vw"
                fetchpriority="high"
                x-data="{ loaded: false, errored: false }"
                x-init="if ($el.complete && $el.naturalWidth > 0) { loaded = true }"
                x-on:load="loaded = true"
                x-on:error="errored = true"
                @click="if (!isMobile()) toggleZoom()"
                @contextmenu.prevent
                :class="loaded || errored ? 'opacity-100' : 'opacity-0'"
                class="relative mx-auto h-full w-full max-w-full object-contain transition-opacity duration-200 hover:cursor-zoom-in"
                alt="{{ $photo->name }}"
            />

            <img
                x-show="zoom"
                x-data="{ loaded: false, errored: false }"
                x-init="if ($el.complete && $el.naturalWidth > 0) { loaded = true }"
                x-ref="fullImage"
                x-bind:style="{ transform: 'translate(' + translateX + 'px, ' + translateY + 'px) scale(' + scale + ')' }"
                x-on:load="loaded = true"
                x-on:error="errored = true"
                @click="if (!isMobile()) resetZoom()"
                @contextmenu.prevent
                :class="loaded || errored ? 'opacity-100' : 'opacity-0'"
                class="relative mx-auto max-h-full max-w-full object-contain transition-opacity duration-200 hover:cursor-zoom-out"
                alt="{{ $photo->name }}"
                x-cloak
                data-full-image
            />
        @else
            <div class="flex h-full w-full flex-col items-center justify-center gap-4 px-8 text-center">
                <x-icon name="document-text" class="size-16 text-zinc-400 dark:text-white/50" />
                <x-ts-text class="max-w-full truncate">{{ $photo->name }}</x-ts-text>
            </div>
        @endif

        <div class="absolute top-0 bottom-0 left-0 items-center max-sm:top-auto max-sm:py-1 flex px-3 max-sm:px-1"
            :class="zoom ? 'hidden' : 'flex'">
            @if ($previous)
                <x-ts-button
                    href="{{ route('portfolio.photos.show', ['handle' => $photo->gallery->team->handle, 'gallery' => $photo->gallery, 'photo' => $previous]) }}"
                    wire:navigate
                    x-ref="previous"
                    icon="chevron-left"
                    size="sm"
                    class="py-10 max-sm:py-0"
                    square
                />
            @endif
        </div>
        <div class="absolute top-0 bottom-0 right-0 items-center max-sm:top-auto max-sm:py-1 flex px-3 max-sm:px-1"
            :class="zoom ? 'hidden' : 'flex'">
            @if ($next)
                <x-ts-button
                    href="{{ route('portfolio.photos.show', ['handle' => $photo->gallery->team->handle, 'gallery' => $photo->gallery, 'photo' => $next]) }}"
                    wire:navigate
                    x-ref="next"
                    icon="chevron-right"
                    size="sm"
                    class="py-10 max-sm:py-0"
                    square
                />
            @endif
        </div>
        <div class="flex items-center justify-between gap-4 absolute top-0 left-0 right-0 p-3 max-sm:p-1"
            :class="zoom ? 'hidden' : 'flex'">
            <div class="flex gap-3">
                <x-ts-button
                    href="{{ route('portfolio.show', ['handle' => $photo->gallery->team->handle, 'gallery' => $photo->gallery]) }}"
                    wire:navigate
                    icon="arrow-left"
                    size="sm"
                    icon:variant="micro"
                >
                    {{ __('Back') }}
                </x-ts-button>
            </div>
        </div>
    </div>

    @unlesssubscribed($photo->gallery->team)
        <div class="py-3">
            @include('partials.powered-by')
        </div>
    @endsubscribed
</div>

@assets
@endassets

@push('head')
    @if ($photo->isImage())
        <link rel="preload" as="image" href="{{ $photo->small_thumbnail_url }}" fetchpriority="high">
    @endif

    @foreach ([$next, $previous] as $neighbor)
        @if ($neighbor && $neighbor->isImage())
            <link
                rel="preload"
                as="image"
                href="{{ $neighbor->thumbnail_url }}"
                imagesrcset="{{ $neighbor->thumbnail_url }} 1000w, {{ $neighbor->large_thumbnail_url }} 2040w"
                imagesizes="(max-width: 640px) 100vw, 80vw"
                fetchpriority="low"
            >
        @endif
    @endforeach
@endpush
