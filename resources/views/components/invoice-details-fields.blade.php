@props(['prefix' => '', 'open' => false])

@php
    $field = static fn (string $name): string => $prefix === '' ? $name : $prefix.'.'.$name;
@endphp

<div class="mt-5">
    <x-ts-checkbox
        wire:model.live="{{ $field('needsInvoice') }}"
        :label="__('Do you need an invoice?')"
    />
</div>

@if ($open)
    <div class="mt-4 space-y-4 rounded-lg bg-zinc-50 p-4 dark:bg-white/5">
        <div>
            <p class="text-brand-ink font-semibold dark:text-white">{{ __('Invoice details') }}</p>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('We will issue the invoice with these details.') }}</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-ts-input wire:model="{{ $field('legalName') }}" :label="__('Legal name')" required />
            <x-ts-input wire:model="{{ $field('taxId') }}" :label="__('Tax ID')" required />
            <x-ts-input wire:model="{{ $field('address') }}" :label="__('Address')" required class="sm:col-span-2" />
            <x-ts-input wire:model="{{ $field('city') }}" :label="__('City')" required />
            <x-ts-input wire:model="{{ $field('state') }}" :label="__('State / Province')" />
            <x-ts-input wire:model="{{ $field('postalCode') }}" :label="__('Postal code')" required />
            <x-ts-select wire:model="{{ $field('country') }}" :label="__('Country')" required>
                <x-ts-select-option value="">{{ __('Select a country') }}</x-ts-select-option>
                @foreach (\App\Support\Countries::options() as $code => $name)
                    <x-ts-select-option value="{{ $code }}">{{ $name }}</x-ts-select-option>
                @endforeach
            </x-ts-select>
        </div>
    </div>
@endif
