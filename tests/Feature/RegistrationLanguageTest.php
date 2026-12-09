<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Livewire tests skip middleware, so the locale resolved by SetLocale is
 * simulated with app()->setLocale().
 */
function registerInLocale(string $locale, string $email): User
{
    app()->setLocale($locale);

    Livewire::test('pages::register')
        ->submit([
            'name' => 'Locale User',
            'email' => $email,
            'terms' => true,
        ], 'register');

    return User::query()->where('email', $email)->firstOrFail();
}

it('stores the language resolved from the browser for new users', function () {
    $user = registerInLocale('es', 'spanish-register@example.com');

    expect($user->language)->toBe('es');
});

it('defaults to the application locale without a supported browser language', function () {
    $user = registerInLocale('en', 'english-register@example.com');

    expect($user->language)->toBe(config('app.locale'));
});

it('does not store unsupported locales', function () {
    $user = registerInLocale('fr', 'french-register@example.com');

    expect($user->language)->toBe(config('app.locale'));
});
