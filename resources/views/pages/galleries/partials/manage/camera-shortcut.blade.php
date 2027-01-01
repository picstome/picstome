@php
    $cameraRoutesHere = (bool) $this->ftpAccount?->routesTo($gallery);
    $cameraElsewhere = $this->ftpAccount && ! $cameraRoutesHere && $this->ftpAccount->activeGallery;
@endphp

<div class="rounded-2xl border border-zinc-200/80 bg-white p-4 shadow-sm sm:p-5 dark:border-white/10 dark:bg-zinc-900/60" data-camera-shortcut>
    <div class="flex items-start gap-3">
        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-brand-sage">
            <x-icon name="camera" class="size-4" />
        </span>
        <div class="min-w-0">
            <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Camera') }}</h3>
            <p class="mt-0.5 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                @if ($cameraRoutesHere)
                    {{ __('Receiving photos in this gallery') }}
                @elseif ($cameraElsewhere)
                    {{ __('Photos currently upload to :gallery.', ['gallery' => $this->ftpAccount->activeGallery->name]) }}
                @else
                    {{ __('Send photos straight from your camera.') }}
                @endif
            </p>
        </div>
    </div>

    <x-ts-button
        type="button"
        variant="outline"
        icon="camera"
        size="sm"
        class="mt-4 w-full"
        wire:click="setManageSection('camera')"
        data-camera-shortcut-button
    >
        {{ $cameraRoutesHere || $cameraElsewhere ? __('Open camera upload') : __('Activate camera upload') }}
    </x-ts-button>
</div>
