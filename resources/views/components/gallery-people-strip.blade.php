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

<div class="mt-3 min-w-0" data-people-strip role="list" aria-label="{{ __('People') }}">
    <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8">
        <button
            type="button"
            role="listitem"
            wire:click="clearPersonFilter"
            x-show="normalizedPeopleQuery === ''"
            aria-pressed="{{ $allActive ? 'true' : 'false' }}"
            data-person-filter="all"
            class="flex min-h-32 h-full w-full min-w-0 flex-col items-center justify-center gap-1.5 rounded-xl px-1 py-2 text-center transition {{ $allActive ? 'bg-brand-green/10 ring-brand-green/40 ring-1 dark:bg-brand-sage/10' : 'hover:bg-zinc-100 dark:hover:bg-white/5' }}"
        >
            <span class="bg-brand-green/10 text-brand-green dark:bg-brand-sage/10 dark:text-brand-sage grid size-14 shrink-0 place-items-center rounded-full">
                <x-icon name="user-group" class="size-6" />
            </span>
            <span class="w-full truncate text-xs font-medium text-zinc-700 dark:text-zinc-200">{{ __('Everyone') }}</span>
            <span class="text-[10px] leading-4 text-zinc-500 dark:text-zinc-400">{{ __('All photos') }}</span>
        </button>

        @foreach ($people as $person)
            @php
                $active = in_array((int) $person->id, $activeIds, true);
                $label = $person->displayName();
            @endphp
            <div
                class="relative h-full min-h-32 min-w-0"
                wire:key="gallery-person-{{ $person->id }}"
                x-show="personVisible({{ (int) $person->id }})"
                data-person-tile="{{ (int) $person->id }}"
            >
                <button
                    type="button"
                    role="listitem"
                    wire:click="filterByPerson({{ $person->id }})"
                    aria-pressed="{{ $active ? 'true' : 'false' }}"
                    aria-label="{{ $label }}"
                    title="{{ $label }}"
                    data-person-filter="{{ $person->id }}"
                    class="flex h-full w-full min-w-0 flex-col items-center gap-1.5 rounded-xl px-1 py-2 text-center transition {{ $active ? 'bg-brand-green/10 ring-brand-green ring-1 dark:bg-brand-sage/10' : 'hover:bg-zinc-100 dark:hover:bg-white/5' }}"
                >
                    <span class="relative block size-14 shrink-0 overflow-hidden rounded-full bg-zinc-200 ring-2 {{ $active ? 'ring-brand-green dark:ring-brand-sage' : 'ring-white dark:ring-zinc-900' }}">
                        <x-face-avatar :face="$person->coverFace" :gallery="$gallery" />
                        @if ($active)
                            <span class="bg-brand-green dark:bg-brand-sage absolute right-0 bottom-0 grid size-4 place-items-center rounded-full text-white ring-2 ring-white dark:text-zinc-900 dark:ring-zinc-900">
                                <x-icon name="check" class="size-2.5" />
                            </span>
                        @endif
                    </span>
                    <span class="w-full truncate text-xs font-medium text-zinc-700 dark:text-zinc-200">{{ $label }}</span>
                    <span class="text-[10px] leading-4 text-zinc-500 dark:text-zinc-400">
                        {{ $person->photos_count === 1 ? __('1 photo') : __(':count photos', ['count' => $person->photos_count]) }}
                    </span>
                </button>

                @if ($canManage || ($canRename && ! $person->customer_id))
                    <button
                        type="button"
                        wire:click="{{ $canManage ? 'openPersonEditor' : 'openPersonRenamer' }}({{ $person->id }})"
                        class="absolute top-1 right-1 grid size-6 place-items-center rounded-full border border-zinc-200 bg-white text-zinc-500 shadow-sm transition hover:text-zinc-900 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:text-white"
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

    <div class="mt-3 flex justify-center" x-cloak x-show="hasMorePeople">
        <button
            type="button"
            x-on:click="loadMorePeople()"
            class="bg-brand-green/10 text-brand-green dark:bg-brand-sage/10 dark:text-brand-sage inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold transition hover:bg-brand-green/15 dark:hover:bg-brand-sage/15"
            data-people-load-more
        >
            <x-icon name="chevron-down" class="size-3.5" />
            {{ __('Load more people') }}
            <span class="rounded-full bg-white/60 px-1.5 py-0.5 text-[10px] tabular-nums dark:bg-black/20" x-text="remainingPeople"></span>
        </button>
    </div>
</div>
