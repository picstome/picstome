<?php

use App\Models\User;
use App\Services\SubscriptionCheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

function enableMetaPixel(): void
{
    config([
        'analytics.enabled' => true,
        'analytics.meta.pixel_id' => '1487622863478712',
    ]);
}

function marketingConsentValue(bool $accepted): string
{
    return json_encode(['analytics' => true, 'ads' => $accepted]);
}

function mockPaidReceipt(): void
{
    test()->mock(SubscriptionCheckoutService::class, function ($mock): void {
        $mock->shouldReceive('receipt')->andReturn([
            'transaction_id' => 'cs_test_123',
            'value' => 49.0,
            'currency' => 'EUR',
            'items' => [[
                'item_id' => '250gb',
                'item_name' => '250 GB',
                'item_variant' => 'annual',
                'price' => 49.0,
                'quantity' => 1,
            ]],
        ]);
    });
}

it('does not load the meta pixel or banner for current clients in the app', function () {
    enableMetaPixel();

    $user = User::factory()->withPersonalTeam()->create();

    actingAs($user)
        ->withUnencryptedCookie('ps_consent', json_encode(['analytics' => true]))
        ->get('/dashboard')
        ->assertOk()
        ->assertDontSee('1487622863478712')
        ->assertDontSee('connect.facebook.net')
        ->assertDontSee('meta-consent-banner')
        ->assertDontSee('fbq(');
});

it('does not load the meta pixel before marketing consent', function () {
    enableMetaPixel();

    get('/register')
        ->assertOk()
        ->assertSee('data-test="meta-consent-banner"', false)
        ->assertDontSee('1487622863478712')
        ->assertDontSee('connect.facebook.net')
        ->assertDontSee('fbq(');
});

it('asks for marketing consent when only analytics consent exists', function () {
    enableMetaPixel();

    $this->withUnencryptedCookie('ps_consent', json_encode(['analytics' => true]))
        ->get('/register')
        ->assertOk()
        ->assertSee('data-test="meta-consent-banner"', false)
        ->assertDontSee('1487622863478712')
        ->assertDontSee('connect.facebook.net');
});

it('loads the meta pixel on funnel screens with marketing consent', function () {
    enableMetaPixel();

    $this->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/register')
        ->assertOk()
        ->assertSee('1487622863478712')
        ->assertSee('connect.facebook.net')
        ->assertSee("fbq('init'", false)
        ->assertDontSee('meta-consent-banner');

    $unverified = User::factory()->unverified()->create();

    actingAs($unverified)
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/verify-email')
        ->assertOk()
        ->assertSee('1487622863478712')
        ->assertSee('connect.facebook.net');

    auth()->logout();

    $this->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/subscribe')
        ->assertOk()
        ->assertSee('1487622863478712')
        ->assertSee('connect.facebook.net');
});

it('does not load the meta pixel or banner when marketing consent is rejected', function () {
    enableMetaPixel();

    $this->withUnencryptedCookie('ps_consent', marketingConsentValue(false))
        ->get('/register')
        ->assertOk()
        ->assertDontSee('1487622863478712')
        ->assertDontSee('connect.facebook.net')
        ->assertDontSee('meta-consent-banner');
});

it('uses the configurable meta pixel id', function () {
    config([
        'analytics.enabled' => true,
        'analytics.meta.pixel_id' => '999999999',
    ]);

    $this->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/register')
        ->assertOk()
        ->assertSee('999999999')
        ->assertDontSee('1487622863478712');
});

it('stores the marketing consent choice and keeps analytics consent', function () {
    $this->withUnencryptedCookie('ps_consent', json_encode(['analytics' => true]))
        ->post(route('consent.meta'), [
            'choice' => 'accepted',
            'redirect' => '/register',
        ])
        ->assertRedirect('/register')
        ->assertPlainCookie('ps_consent');

    $response = $this->withUnencryptedCookie('ps_consent', json_encode(['analytics' => true]))
        ->post(route('consent.meta'), [
            'choice' => 'accepted',
            'redirect' => '/register',
        ]);

    $cookie = $response->getCookie('ps_consent', false);
    $consent = json_decode((string) $cookie?->getValue(), true);

    expect($consent['analytics'])->toBeTrue()
        ->and($consent['ads'])->toBeTrue()
        ->and($consent['ts'])->toBeInt();
});

it('rejects marketing consent on the consent endpoint', function () {
    $response = $this->post(route('consent.meta'), [
        'choice' => 'rejected',
        'redirect' => '/register',
    ])->assertRedirect('/register');

    $cookie = $response->getCookie('ps_consent', false);
    $consent = json_decode((string) $cookie?->getValue(), true);

    expect($consent['ads'])->toBeFalse();
});

it('fires CompleteRegistration once when a verified user lands in the app', function () {
    Queue::fake();
    enableMetaPixel();

    $user = User::factory()->withPersonalTeam()->unverified()->create();
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)]
    );

    actingAs($user)
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get($verificationUrl)
        ->assertRedirect();

    expect($user->fresh()->meta_registration_pending_at)->not->toBeNull()
        ->and($user->fresh()->meta_registration_completed_at)->toBeNull();

    actingAs($user->fresh())
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('1487622863478712')
        ->assertSee("fbq('track', 'CompleteRegistration', {})", false);

    expect($user->fresh()->meta_registration_completed_at)->not->toBeNull();

    actingAs($user->fresh())
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/dashboard')
        ->assertOk()
        ->assertDontSee('1487622863478712')
        ->assertDontSee('CompleteRegistration');
});

it('does not fire CompleteRegistration when marketing consent is rejected', function () {
    Queue::fake();
    enableMetaPixel();

    $user = User::factory()->withPersonalTeam()->unverified()->create();
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)]
    );

    actingAs($user)
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(false))
        ->get($verificationUrl);

    actingAs($user->fresh())
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(false))
        ->get('/dashboard')
        ->assertOk()
        ->assertDontSee('1487622863478712')
        ->assertDontSee('CompleteRegistration');

    expect($user->fresh()->meta_registration_completed_at)->not->toBeNull();
});

it('waits for consent before consuming the pending CompleteRegistration event', function () {
    Queue::fake();
    enableMetaPixel();

    $user = User::factory()->withPersonalTeam()->unverified()->create();
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)]
    );

    actingAs($user)->get($verificationUrl);

    actingAs($user->fresh())
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('data-test="meta-consent-banner"', false)
        ->assertDontSee('1487622863478712')
        ->assertDontSee('CompleteRegistration');

    expect($user->fresh()->meta_registration_completed_at)->toBeNull();

    actingAs($user->fresh())
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/dashboard')
        ->assertOk()
        ->assertSee("fbq('track', 'CompleteRegistration', {})", false);
});

it('fires Purchase on the first successful checkout with value and currency', function () {
    enableMetaPixel();
    mockPaidReceipt();

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    actingAs($user)
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/subscribe?checkout=success&session_id=cs_test_123')
        ->assertOk()
        ->assertSee("fbq('track', 'Purchase'", false)
        ->assertSee('49')
        ->assertSee('EUR')
        ->assertSee('cs_test_123');

    expect($team->fresh()->meta_purchase_tracked_at)->not->toBeNull();
});

it('does not fire Purchase again after the first successful checkout', function () {
    enableMetaPixel();
    mockPaidReceipt();

    $user = User::factory()->withPersonalTeam()->create();
    $user->currentTeam->forceFill(['meta_purchase_tracked_at' => now()])->save();

    actingAs($user)
        ->withUnencryptedCookie('ps_consent', marketingConsentValue(true))
        ->get('/subscribe?checkout=success&session_id=cs_test_123')
        ->assertOk()
        ->assertSee('1487622863478712')
        ->assertDontSee("fbq('track', 'Purchase'", false);
});

it('does not fire Purchase before marketing consent', function () {
    enableMetaPixel();
    mockPaidReceipt();

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    actingAs($user)
        ->get('/subscribe?checkout=success&session_id=cs_test_123')
        ->assertOk()
        ->assertSee('data-test="meta-consent-banner"', false)
        ->assertDontSee('1487622863478712')
        ->assertDontSee('Purchase');

    expect($team->fresh()->meta_purchase_tracked_at)->toBeNull();
});
