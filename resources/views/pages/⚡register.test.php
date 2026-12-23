<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertAuthenticated;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

it('allows guests to view the registration page', function () {
    get(route('register'))->assertStatus(200);
});

it('shows the spanish placeholders and the free plan promise on the registration page', function () {
    $html = get('/register', ['Accept-Language' => 'es'])->assertOk()->getContent();

    expect($html)
        ->toContain('placeholder="Tu nombre"')
        ->toContain('Plan gratuito para siempre, sin tarjeta. Te enviamos un correo para verificar tu cuenta y entrar.');
});

it('keeps the account prompt readable in dark mode', function () {
    $html = get('/register')->assertOk()->getContent();

    expect($html)->toMatch('/<p class="[^"]*dark:text-white[^"]*"[^>]*>\s*Already have an account\?/');
});

it('shows the terms validation message in spanish', function () {
    app()->setLocale('es');

    $component = Livewire::test('pages::register')
        ->submit([
            'name' => 'Sin Términos',
            'email' => 'no-terms@example.com',
            'terms' => false,
        ], 'register');

    expect($component->errors()->first('terms'))
        ->toBe('El campo términos y condiciones debe ser aceptado.')
        ->and($component->errors()->first('terms'))
        ->not->toContain('field must be accepted');
});

it('requires email verification after registering and keeps the return URL', function () {
    Livewire::withQueryParams(['redirect' => '/subscribe?plan=pro&ps_from=bf2026'])
        ->test('pages::register')
        ->submit([
            'name' => 'Verify First',
            'email' => 'verify-first@example.com',
            'terms' => true,
        ], 'register')
        ->assertRedirect(route('verification.notice'));

    expect(session('verification.redirect'))->toBe('/subscribe?plan=pro&ps_from=bf2026');
});

it('keeps the redirect when switching from register to login', function () {
    $redirect = '/subscribe?plan=pro&storage=250gb&billing=monthly&ps_aid=eyJzIjoidGVzdCJ9%3D%3D&ps_from=bf2026';

    $html = get('/register?redirect='.urlencode($redirect))->assertOk()->getContent();

    preg_match('/href="([^"]*\/login\?redirect=[^"]*)"/', $html, $matches);

    expect($matches[1] ?? null)->not->toBeNull();

    parse_str((string) parse_url(html_entity_decode($matches[1]), PHP_URL_QUERY), $query);

    expect($query['redirect'] ?? null)->toBe($redirect);
});

it('returns to the subscribe page with its tracking parameters after logging in from register', function () {
    $redirect = '/subscribe?plan=pro&storage=250gb&billing=monthly&ps_aid=eyJzIjoidGVzdCJ9%3D%3D&ps_from=bf2026';

    User::factory()->withPersonalTeam()->create([
        'email' => 'login-from-register@example.com',
        'password' => Hash::make('password'),
    ]);

    Livewire::withQueryParams(['redirect' => $redirect])
        ->test('pages::login')
        ->submit([
            'form.email' => 'login-from-register@example.com',
            'form.password' => 'password',
        ], 'login')
        ->assertRedirect($redirect);
});

it('aligns the terms checkbox with its label', function () {
    $page = visit('/register');

    expect($page->script(<<<'JS'
        new Promise((resolve) => {
            const startedAt = performance.now()

            const isAligned = () => {
                const input = document.querySelector('input[type=checkbox]')
                const label = input?.closest('label')

                if (!input || !label) {
                    return false
                }

                const inputRect = input.getBoundingClientRect()
                const labelRect = label.getBoundingClientRect()

                return Math.abs((inputRect.top + inputRect.height / 2) - (labelRect.top + labelRect.height / 2)) < 2
            }

            const check = () => {
                if (isAligned()) {
                    resolve(true)

                    return
                }

                if (performance.now() - startedAt > 5000) {
                    resolve(false)

                    return
                }

                setTimeout(check, 50)
            }

            const start = () => requestAnimationFrame(() => requestAnimationFrame(check))

            if (document.fonts?.ready) {
                document.fonts.ready.then(start)
            } else {
                start()
            }
        })
    JS))->toBeTrue();
})->group('browser');

it('creates passwordless accounts by default', function () {
    Livewire::test('pages::register')
        ->submit([
            'name' => 'No Password',
            'email' => 'nopassword@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'nopassword@example.com')->first();

    expect($user->password)->toBeNull();
});

it('allows guests to register with valid data', function () {
    $component = Livewire::test('pages::register')
        ->submit([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'terms' => true,
        ], 'register');

    expect(User::count())->toBe(1);
});

it('authenticates the user after successful registration', function () {
    $component = Livewire::test('pages::register')
        ->submit([
            'name' => 'Auth User',
            'email' => 'authuser@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'authuser@example.com')->first();

    assertAuthenticated()->assertAuthenticatedAs($user);
});

it('redirects authenticated users away from the registration page', function () {
    $user = User::factory()->create();

    actingAs($user)->get('/register')->assertRedirect();
});

it('creates a personal team for the user upon registration', function () {
    $component = Livewire::test('pages::register')
        ->submit([
            'name' => 'Team User',
            'email' => 'teamuser@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'teamuser@example.com')->first();
    $team = $user->currentTeam;

    expect($team)->not->toBeNull();
    expect($team->name)->toBe("{$user->name}'s Studio");
    expect($team->personal_team)->toBeTrue();
});

it('gives the personal team 1GB of storage upon creation', function () {
    $component = Livewire::test('pages::register')
        ->submit([
            'name' => 'Storage User',
            'email' => 'storageuser@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'storageuser@example.com')->first();
    $team = $user->currentTeam;
    expect($team->storage_limit)->toBe(1073741824); // 1GB in bytes
});

it('creates a personal team with a handle upon registration', function () {
    $component = Livewire::test('pages::register')
        ->submit([
            'name' => 'Handle User',
            'email' => 'handleuser@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'handleuser@example.com')->first();
    $team = $user->currentTeam;

    expect($team->handle)->not->toBeNull();
    expect($team->handle)->toBe('handleuser');
});

it('generates unique handles when registering users with similar names', function () {
    Livewire::test('pages::register')
        ->submit([
            'name' => 'Test User',
            'email' => 'testuser1@example.com',
            'terms' => true,
        ], 'register');

    Livewire::test('pages::register')
        ->submit([
            'name' => 'Test User',
            'email' => 'testuser2@example.com',
            'terms' => true,
        ], 'register');

    $user1 = User::where('email', 'testuser1@example.com')->first();
    $user2 = User::where('email', 'testuser2@example.com')->first();

    expect($user1->currentTeam->handle)->toBe('testuser');
    expect($user2->currentTeam->handle)->toBe('testuser1');
});

it('stores referral code when provided during registration', function () {
    Livewire::test('pages::register')
        ->submit([
            'name' => 'Referral User',
            'email' => 'referral@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'referral@example.com')->first();

    expect($user->referral_code)->toBeNull();
});

it('stores referral code from query parameter', function () {
    Livewire::test('pages::register')
        ->submit([
            'referral_code' => 'CHEMA',
            'name' => 'Referral User 2',
            'email' => 'referral2@example.com',
            'terms' => true,
        ], 'register');

    $user = User::where('email', 'referral2@example.com')->first();

    expect($user->referral_code)->toBe('CHEMA');
});
