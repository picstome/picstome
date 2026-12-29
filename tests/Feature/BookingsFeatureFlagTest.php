<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

it('makes bookings available to every photographer', function () {
    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user)->get('/bookings')->assertSuccessful();
});

it('no longer exposes the temporary coming-soon page', function () {
    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user)->get('/bookings/coming-soon')->assertNotFound();
});
