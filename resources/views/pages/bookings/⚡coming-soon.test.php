<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

it('explains that bookings are unavailable when the kill switch is off', function () {
    config(['picstome.bookings_feature_enabled' => false]);

    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user)
        ->get('/bookings/coming-soon')
        ->assertSuccessful()
        ->assertSee('Bookings are temporarily unavailable')
        ->assertSee('Temporarily unavailable');
});

it('sends photographers to the agenda when bookings are enabled', function () {
    config(['picstome.bookings_feature_enabled' => true]);

    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user)
        ->get('/bookings/coming-soon')
        ->assertRedirect(route('bookings'));
});
