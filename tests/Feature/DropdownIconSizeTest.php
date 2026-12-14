<?php

use Illuminate\Support\Facades\Blade;

it('renders the dropdown icon size classes without double escaping them', function () {
    $html = Blade::render(<<<'BLADE'
        <x-dropdown>
            <x-slot:action>
                <button type="button">Actions</button>
            </x-slot:action>

            <x-dropdown.items text="Download" icon="cloud-arrow-down" />
        </x-dropdown>
        BLADE);

    expect($html)->toContain('data-tsui-dropdown-size="md"');

    preg_match('/<svg\b[^>]*\bdata-slot="icon"[^>]*>/', $html, $icon);
    expect($icon)->not->toBeEmpty();

    preg_match('/\bclass="([^"]*)"/', $icon[0], $class);
    expect($class)->not->toBeEmpty();

    $classes = html_entity_decode($class[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

    expect($classes)
        ->toContain("[[data-tsui-dropdown-size='md']_&]:h-5")
        ->toContain("[[data-tsui-dropdown-size='md']_&]:w-5")
        ->not->toContain('&#039;')
        ->not->toContain('&amp;');
});
