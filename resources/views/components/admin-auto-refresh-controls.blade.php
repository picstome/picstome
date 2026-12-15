@props(['pollSeconds'])

<x-ts-switch
    wire:model.live="autoRefresh"
    :label="__('Auto-refresh (:seconds s)', ['seconds' => $pollSeconds])"
    data-test="auto-refresh-toggle"
/>

<x-ts-button
    wire:click="refresh"
    icon="arrow-path"
    variant="primary"
    wire:loading.attr="disabled"
    class="btn-ink"
    :title="__('Refresh now')"
>
    {{ __('Refresh now') }}
</x-ts-button>
