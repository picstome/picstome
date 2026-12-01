<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertGuest;

uses(RefreshDatabase::class);

test('account menu links to branding', function () {
    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user);

    Livewire::test('profile-dropdown')
        ->assertSee(route('branding'), false)
        ->assertDontSee('Install the app');
});

test('users can logout', function () {
    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user);

    $component = Livewire::test('profile-dropdown');

    $component->call('logout');

    $component
        ->assertHasNoErrors()
        ->assertRedirect('/');

    assertGuest();
});

test('logging out does not sign out the same user on other devices', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'remember_token' => 'current-device-token',
    ]);

    actingAs($user);

    DB::table('sessions')->insert([
        'id' => 'other-device-session',
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Mozilla/5.0 (Android)',
        'payload' => base64_encode('session-payload'),
        'last_activity' => time(),
    ]);

    Livewire::test('profile-dropdown')
        ->call('logout')
        ->assertHasNoErrors()
        ->assertRedirect('/');

    assertGuest();

    // The remember token is shared by every device, so rotating it would
    // expire the other device's recaller cookie too.
    expect($user->fresh()->remember_token)->toBe('current-device-token');
    expect(DB::table('sessions')->where('id', 'other-device-session')->exists())->toBeTrue();
});
