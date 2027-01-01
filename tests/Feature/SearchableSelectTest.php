<?php

use App\Models\Gallery;
use App\Models\Photoshoot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

use function Pest\Laravel\withoutDefer;

uses(RefreshDatabase::class);

/**
 * Decode the base64 options payload TallStackUI's styled select embeds.
 *
 * @return list<array<string, mixed>>
 */
function styledSelectOptions(string $html): array
{
    preg_match_all('/JSON\.parse\(atob\(\'([^\']+)\'\)\)/', html_entity_decode($html), $matches);

    return collect($matches[1])
        ->flatMap(fn (string $encoded) => json_decode(base64_decode($encoded), true) ?: [])
        ->all();
}

beforeEach(function () {
    withoutDefer();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

it('adds a search box to the photoshoot select of the gallery edit form', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    Photoshoot::factory()->for($this->team)->create(['name' => 'Boda de Ana y Luis']);
    Photoshoot::factory()->for($this->team)->count(4)->create();

    $html = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->call('openManage', 'gallery')
        ->html();

    $labels = collect(styledSelectOptions($html))->pluck('label');

    expect($html)->toContain('dusk="tallstackui_select_search_input"')
        ->and($labels)->toContain('Boda de Ana y Luis');
});

it('keeps the native select when a team has only a couple of photoshoots', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    Photoshoot::factory()->for($this->team)->count(2)->create();

    $html = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->call('openManage', 'gallery')
        ->html();

    expect($html)->not->toContain('dusk="tallstackui_select_search_input"')
        ->and($html)->toContain('No photoshoot');
});

it('makes a select searchable once it lists more than a few options', function () {
    $options = '';

    foreach (range(1, 3) as $index) {
        $options .= '<option value="'.$index.'">Sesión '.$index.'</option>';
    }

    $short = Blade::render('<x-ts-select wire:model="x" label="X">'.$options.'</x-ts-select>');
    $long = Blade::render(
        '<x-ts-select wire:model="x" label="X">'.$options.'<option value="4">Sesión 4</option></x-ts-select>'
    );

    expect($short)->not->toContain('dusk="tallstackui_select_search_input"')
        ->and($long)->toContain('dusk="tallstackui_select_search_input"');
});

it('never counts the empty "nothing selected" row as a reason to search', function () {
    $html = Blade::render(<<<'BLADE'
        <x-ts-select wire:model="x" label="X">
            <option value="">All</option>
            <option value="draft">Draft</option>
            <option value="sent">Sent</option>
            <option value="paid">Paid</option>
        </x-ts-select>
    BLADE);

    expect($html)->not->toContain('dusk="tallstackui_select_search_input"');
});

it('lets a caller force or forbid the search box', function () {
    $options = '<option value="1">One</option><option value="2">Two</option>';

    expect(Blade::render('<x-ts-select wire:model="x" label="X" searchable>'.$options.'</x-ts-select>'))
        ->toContain('dusk="tallstackui_select_search_input"')
        ->and(Blade::render('<x-ts-select wire:model="x" label="X" :searchable="false">'.
            $options.'<option value="3">Three</option><option value="4">Four</option><option value="5">Five</option>'.
            '</x-ts-select>'))
        ->not->toContain('dusk="tallstackui_select_search_input"');
});

it('keeps the extra attributes of an option in the searchable select', function () {
    $html = Blade::render(<<<'BLADE'
        <x-ts-select wire:model="x" label="X">
            <option value="1">Mine</option>
            <option value="2" data-public="1">Public</option>
            <option value="3">Other</option>
            <option value="4">Another</option>
        </x-ts-select>
    BLADE);

    $public = collect(styledSelectOptions($html))->firstWhere('value', '2');

    expect($public['data-public'])->toBe('1');
});
