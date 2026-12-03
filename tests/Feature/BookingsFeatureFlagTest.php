<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('hides bookings when the kill switch is off', function () {
    config(['picstome.bookings_feature_enabled' => false]);

    $user = User::factory()->create();

    expect($user->canSeeBookingsFeature())->toBeFalse();
});

it('shows bookings to every photographer when the kill switch is on', function () {
    config(['picstome.bookings_feature_enabled' => true]);

    $user = User::factory()->create();

    expect($user->canSeeBookingsFeature())->toBeTrue();
});
