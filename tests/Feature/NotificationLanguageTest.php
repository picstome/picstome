<?php

use App\Models\User;
use App\Notifications\StorageAlmostFull;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('exposes the stored language as the preferred locale', function () {
    $user = User::factory()->create(['language' => 'es']);

    expect($user->preferredLocale())->toBe('es');
});

it('sends queued notifications in the user language', function () {
    Mail::fake();

    $user = User::factory()->create(['language' => 'es']);
    $locales = [];

    Event::listen(NotificationSending::class, function () use (&$locales): void {
        $locales[] = app()->getLocale();
    });

    // The notification is queued: without HasLocalePreference it would be
    // rendered in the application default (English) by the queue worker.
    $user->notify(new StorageAlmostFull(950, 1000, 'https://example.test/subscribe'));

    expect($locales)->toContain('es');
});
