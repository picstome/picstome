<?php

use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

it('displays team name for valid handle', function () {
    $team = Team::factory()->create(['handle' => 'testuser', 'name' => 'Test User Studio']);

    get('/@testuser')
        ->assertStatus(200)
        ->assertSee('Test User Studio');
});

it('returns 404 for non-existent handle', function () {
    get('/@nonexistent')
        ->assertStatus(404);
});

it('uses the picstome palette when the team has no accent color', function () {
    Team::factory()->create(['handle' => 'defaultbrand', 'brand_color' => null]);

    get('/@defaultbrand')
        ->assertOk()
        ->assertSee('--color-brand-green', false)
        ->assertSee('bg-brand-paper', false);
});

it('uses the team accent color on public pages when set', function () {
    Team::factory()->create(['handle' => 'redbrand', 'brand_color' => 'red']);

    get('/@redbrand')
        ->assertOk()
        ->assertSee('--color-red-500', false);
});

it('is case insensitive', function () {
    $team = Team::factory()->create(['handle' => 'testuser', 'name' => 'Test User Studio']);

    get('/@TestUser')
        ->assertStatus(200)
        ->assertSee('Test User Studio');
});

it('handles handle with numbers', function () {
    $team = Team::factory()->create(['handle' => 'user123', 'name' => 'User 123 Studio']);

    get('/@user123')
        ->assertStatus(200)
        ->assertSee('User 123 Studio');
});

it('handles handle with underscores', function () {
    $team = Team::factory()->create(['handle' => 'test_user', 'name' => 'Test User Studio']);

    get('/@test_user')
        ->assertStatus(200)
        ->assertSee('Test User Studio');
});

it('shows team profile page for all users', function () {
    $team = Team::factory()->create(['handle' => 'publicteam', 'name' => 'Public Team']);

    get('/@publicteam')
        ->assertStatus(200)
        ->assertSee('Public Team');
});

it('handles empty handle', function () {
    get('/@')
        ->assertStatus(404);
});

it('handles handle with special characters', function () {
    get('/@test@user')
        ->assertStatus(404);
});

it('redirects to the payment page after entering the amount and description', function () {
    $team = Team::factory()->create(['handle' => 'publicteam', 'name' => 'Public Team']);

    Livewire::test('pages::handle.show', ['handle' => $team->handle])
        ->set('amount', 80)
        ->set('description', 'Bono')
        ->call('checkout')
        ->assertRedirect(route('handle.pay', [
            'handle' => $team->handle,
            'amount' => 80,
            'description' => 'Bono',
        ]));
});

it('fails validation if amount is missing', function () {
    $team = Team::factory()->create(['handle' => 'publicteam', 'name' => 'Public Team']);

    Livewire::test('pages::handle.show', ['handle' => $team->handle])
        ->submit([
            'description' => 'Test public payment',
        ], 'checkout')
        ->assertHasErrors(['amount' => 'required']);
});

it('fails validation if amount is not integer or < 1', function () {
    $team = Team::factory()->create(['handle' => 'publicteam', 'name' => 'Public Team']);

    $component = Livewire::test('pages::handle.show', ['handle' => $team->handle])
        ->submit([
            'amount' => 0,
            'description' => 'Test public payment',
        ], 'checkout')
        ->assertHasErrors(['amount' => 'min']);

    $component->set('amount', 'abc')
        ->call('checkout')
        ->assertHasErrors(['amount' => 'integer']);
});

it('fails validation if description is missing', function () {
    $team = Team::factory()->create(['handle' => 'publicteam', 'name' => 'Public Team']);

    Livewire::test('pages::handle.show', ['handle' => $team->handle])
        ->submit([
            'amount' => 1500,
        ], 'checkout')
        ->assertHasErrors(['description' => 'required']);
});

it('fails validation if description is too long', function () {
    $team = Team::factory()->create(['handle' => 'publicteam', 'name' => 'Public Team']);

    Livewire::test('pages::handle.show', ['handle' => $team->handle])
        ->submit([
            'amount' => 1500,
            'description' => str_repeat('a', 256),
        ], 'checkout')
        ->assertHasErrors(['description' => 'max']);
});
