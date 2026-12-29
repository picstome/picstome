@props([
    'people',
    'activePersonIds' => [],
    'canManage' => false,
    'canRename' => false,
])

@php
    $activeIds = array_map('intval', $activePersonIds);
    $allActive = $activeIds === [];
@endphp

<div class="mt-3 flex gap-2 overflow-x-auto pb-1" data-people-strip role="list" aria-label="{{ __('People') }}">
    <button
        type="button"
        role="listitem"
        wire:click="clearPersonFilter"
        aria-pressed="{{ $allActive ? 'true' : 'false' }}"
        data-person-filter="all"
        class="flex w-18 shrink-0 flex-col items-center gap-1.5 rounded-xl px-1 py-2 text-center transition {{ $allActive ? 'bg-brand-green/10 ring-brand-green/40 ring-1 dark:bg-brand-sage/10' : 'hover:bg-zinc-100 dark:hover:bg-white/5' }}"
    >
        <span class="bg-brand-green/10 text-brand-green dark:bg-brand-sage/10 dark:text-brand-sage grid size-14 place-items-center rounded-full">
            <x-icon name="user-group" class="size-6" />
        </span>
        <span class="w-full truncate text-xs font-medium text-zinc-700 dark:text-zinc-200">{{ __('Everyone') }}</span>
        <span class="text-[10px] text-zinc-500 dark:text-zinc-400">{{ __('All photos') }}</span>
    </button>

    @foreach ($people as $person)
        @php
            $active = in_array((int) $person->id, $activeIds, true);
            $label = $person->displayName();
        @endphp

        <div class="relative w-18 shrink-0" wire:key="gallery-person-{{ $person->id }}">
            <button
                type="button"
                role="listitem"
                wire:click="filterByPerson({{ $person->id }})"
                aria-pressed="{{ $active ? 'true' : 'false' }}"
                aria-label="{{ $label }}"
                title="{{ $label }}"
                data-person-filter="{{ $person->id }}"
                class="flex w-full flex-col items-center gap-1.5 rounded-xl px-1 py-2 text-center transition {{ $active ? 'bg-brand-green/10 ring-brand-green ring-1 dark:bg-brand-sage/10' : 'hover:bg-zinc-100 dark:hover:bg-white/5' }}"
            >
                <span class="relative block size-14 overflow-hidden rounded-full bg-zinc-200 ring-2 {{ $active ? 'ring-brand-green dark:ring-brand-sage' : 'ring-white dark:ring-zinc-900' }}">
                    <x-face-avatar :face="$person->coverFace" :gallery="$gallery" />
                    @if ($active)
                        <span class="bg-brand-green dark:bg-brand-sage absolute right-0 bottom-0 grid size-4 place-items-center rounded-full text-white ring-2 ring-white dark:text-zinc-900 dark:ring-zinc-900">
                            <x-icon name="check" class="size-2.5" />
                        </span>
                    @endif
                </span>
                <span class="w-full truncate text-xs font-medium text-zinc-700 dark:text-zinc-200">{{ $label }}</span>
                <span class="text-[10px] text-zinc-500 dark:text-zinc-400">{{ $person->photos_count === 1 ? __('1 photo') : __(':count photos', ['count' => $person->photos_count]) }}</span>
            </button>

            @if ($canManage || $canRename)
                <button
                    type="button"
                    wire:click="{{ $canManage ? 'openPersonEditor' : 'openPersonRenamer' }}({{ $person->id }})"
                    class="absolute top-1 right-0 grid size-6 place-items-center rounded-full border border-zinc-200 bg-white text-zinc-500 shadow-sm transition hover:text-zinc-900 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:text-white"
                    title="{{ $canManage ? __('Edit person') : __('Rename person') }}"
                    aria-label="{{ $canManage ? __('Edit :name', ['name' => $label]) : __('Rename :name', ['name' => $label]) }}"
                    data-person-edit="{{ $person->id }}"
                >
                    <x-icon name="pencil-square" class="size-3" />
                </button>
            @endif
        </div>
    @endforeach
</div>
