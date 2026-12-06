<?php

use App\Listeners\StripeEventListener;
use App\Models\Gallery;
use App\Models\Team;
use App\Models\User;
use App\Notifications\SubscriptionExpiredWarning;
use App\Notifications\SubscriptionPaymentFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Cashier\Events\WebhookReceived;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $payload
 */
function dispatchStripeWebhook(array $payload): void
{
    (new StripeEventListener)->handle(new WebhookReceived($payload));
}

/**
 * Minimal Stripe client for the calls made by the billing flow.
 *
 * @param  array<string, mixed>  $subscription
 */
function fakeBillingStripe(array $subscription = []): void
{
    ApiRequestor::setHttpClient(new class($subscription) implements ClientInterface
    {
        /** @param  array<string, mixed>  $subscription */
        public function __construct(private array $subscription) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            if (str_contains($absUrl, '/v1/billing_portal/sessions')) {
                return [json_encode([
                    'id' => 'bps_test',
                    'object' => 'billing_portal.session',
                    'url' => 'https://billing.stripe.test/session',
                ]), 200, []];
            }

            if (str_contains($absUrl, '/v1/subscriptions/')) {
                return [json_encode(array_merge([
                    'id' => 'sub_test',
                    'object' => 'subscription',
                    'status' => 'active',
                    'metadata' => [],
                ], $this->subscription)), 200, []];
            }

            return [json_encode(['object' => 'list', 'data' => [], 'has_more' => false]), 200, []];
        }
    });
}

beforeEach(function () {
    Notification::fake();
    fakeBillingStripe();

    $this->user = User::factory()->create();
    $this->team = Team::factory()->for($this->user, 'owner')->create([
        'stripe_id' => 'cus_dunning',
        'custom_storage_limit' => config('picstome.subscription_storage_limit'),
        'monthly_contract_limit' => null,
        'monthly_invoice_limit' => null,
        'monthly_payment_limit' => null,
    ]);
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

it('notifies the owner once per failed invoice and drops to the free plan', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $payload = [
        'type' => 'invoice.payment_failed',
        'data' => ['object' => [
            'id' => 'in_failed',
            'customer' => 'cus_dunning',
            'subscription' => 'sub_test',
            'next_payment_attempt' => now()->addDays(3)->timestamp,
        ]],
    ];

    dispatchStripeWebhook($payload);
    dispatchStripeWebhook($payload);

    Notification::assertSentToTimes($this->user, SubscriptionPaymentFailed::class, 1);

    $team = $this->team->fresh();

    expect($team->payment_failed_at)->not->toBeNull();
    expect($team->payment_failed_invoice_id)->toBe('in_failed');
    expect($team->plan_downgraded_at)->not->toBeNull();
    expect($team->custom_storage_limit)->toBe(config('picstome.personal_team_storage_limit'));
    expect($team->subscribed())->toBeFalse();
    expect($team->hasUnlimitedRetention())->toBeFalse();
});

it('sends the payment email when the subscription update arrives first', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    dispatchStripeWebhook([
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_test',
            'customer' => 'cus_dunning',
            'status' => 'past_due',
        ]],
    ]);

    dispatchStripeWebhook([
        'type' => 'invoice.payment_failed',
        'data' => ['object' => [
            'id' => 'in_failed',
            'customer' => 'cus_dunning',
            'subscription' => 'sub_test',
        ]],
    ]);

    Notification::assertSentToTimes($this->user, SubscriptionPaymentFailed::class, 1);
});

it('cuts the paid plan on a past due renewal but keeps the data', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $gallery = Gallery::factory()->for($this->team)->create();

    dispatchStripeWebhook([
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_test',
            'customer' => 'cus_dunning',
            'status' => 'past_due',
        ]],
    ]);

    $team = $this->team->fresh();

    expect($team->subscribed())->toBeFalse();
    expect($team->hasUnlimitedRetention())->toBeFalse();
    expect($team->plan_downgraded_at)->not->toBeNull();
    expect(Gallery::find($gallery->id))->not->toBeNull();
    expect($team->deletion_due_at)->toBeNull();
});

it('downgrades to the free plan when Stripe gives up with an unpaid subscription', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'unpaid',
        'stripe_price' => 'price_250gb',
    ]);

    $private = Gallery::factory()->for($this->team)->create([
        'created_at' => now()->subMonths(3),
        'expiration_date' => null,
    ]);
    $public = Gallery::factory()->for($this->team)->public()->create([
        'expiration_date' => null,
    ]);

    dispatchStripeWebhook([
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_test',
            'customer' => 'cus_dunning',
            'status' => 'unpaid',
        ]],
    ]);

    $team = $this->team->fresh();

    expect($team->custom_storage_limit)->toBe(config('picstome.personal_team_storage_limit'));
    expect($team->plan_downgraded_at)->not->toBeNull();
    expect($team->subscribed())->toBeFalse();
    expect($team->hasUnlimitedRetention())->toBeFalse();

    expect($private->fresh()->expiration_date->toDateString())
        ->toBe($private->created_at->copy()->addYear()->toDateString());
    expect($private->fresh()->expiration_set_by_billing)->toBeTrue();
    expect($public->fresh()->expiration_date)->toBeNull();

});

it('downgrades a stale past due subscription after the safety cap', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $this->team->forceFill([
        'payment_failed_at' => now()->subDays(config('picstome.subscription_payment_failure_max_days') + 1),
    ])->saveQuietly();

    $gallery = Gallery::factory()->for($this->team)->create([
        'created_at' => now()->subMonths(2),
        'expiration_date' => null,
    ]);

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect($this->team->fresh()->plan_downgraded_at)->not->toBeNull();
    expect($gallery->fresh()->expiration_date)->not->toBeNull();
    Notification::assertSentTo($this->user, SubscriptionPaymentFailed::class);
});

it('backfills a past due subscription that predates the dunning flow', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $gallery = Gallery::factory()->for($this->team)->create([
        'created_at' => now()->subMonths(2),
        'expiration_date' => null,
    ]);

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    $team = $this->team->fresh();

    expect($team->payment_failed_at)->not->toBeNull();
    expect($team->payment_failed_notified_at)->not->toBeNull();
    expect($team->plan_downgraded_at)->not->toBeNull();
    expect($team->custom_storage_limit)->toBe(config('picstome.personal_team_storage_limit'));
    expect($gallery->fresh()->expiration_date)->not->toBeNull();

    Notification::assertSentToTimes($this->user, SubscriptionPaymentFailed::class, 1);

    // A second run must not email the same customer again.
    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    Notification::assertSentToTimes($this->user, SubscriptionPaymentFailed::class, 1);
});

it('restores the plan and the retention dates when the invoice is paid', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $this->team->forceFill([
        'payment_failed_at' => now()->subDay(),
        'plan_downgraded_at' => now()->subDay(),
        'custom_storage_limit' => config('picstome.personal_team_storage_limit'),
    ])->saveQuietly();

    $gallery = Gallery::factory()->for($this->team)->create([
        'expiration_date' => now()->addMonths(6),
        'expiration_set_by_billing' => true,
    ]);

    config()->set('picstome.storage_limits_by_price', ['price_250gb' => 268435456000]);

    dispatchStripeWebhook([
        'type' => 'invoice.paid',
        'data' => ['object' => [
            'id' => 'in_paid',
            'customer' => 'cus_dunning',
            'subscription' => 'sub_test',
            'payment_intent' => null,
        ]],
    ]);

    $team = $this->team->fresh();

    expect($team->payment_failed_at)->toBeNull();
    expect($team->plan_downgraded_at)->toBeNull();
    expect($team->custom_storage_limit)->toBe(268435456000);
    expect($gallery->fresh()->expiration_date)->toBeNull();
    expect($gallery->fresh()->expiration_set_by_billing)->toBeFalse();
});

it('keeps a date the photographer chose when the plan is restored', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $this->team->forceFill([
        'payment_failed_at' => now()->subDay(),
        'plan_downgraded_at' => now()->subDay(),
    ])->saveQuietly();

    $chosen = now()->addMonths(6)->startOfDay();

    $gallery = Gallery::factory()->for($this->team)->create([
        'expiration_date' => $chosen,
        'expiration_set_by_billing' => false,
    ]);

    dispatchStripeWebhook([
        'type' => 'invoice.paid',
        'data' => ['object' => [
            'id' => 'in_paid',
            'customer' => 'cus_dunning',
            'subscription' => 'sub_test',
        ]],
    ]);

    expect($gallery->fresh()->expiration_date->toDateString())->toBe($chosen->toDateString());
});

it('starts the deletion clock only when Stripe gives up, not on the failed charge', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $private = Gallery::factory()->for($this->team)->create();
    $public = Gallery::factory()->for($this->team)->public()->create();

    dispatchStripeWebhook([
        'type' => 'invoice.payment_failed',
        'data' => ['object' => [
            'id' => 'in_failed',
            'customer' => 'cus_dunning',
            'subscription' => 'sub_test',
        ]],
    ]);

    expect($this->team->fresh()->deletion_due_at)->toBeNull();
    expect(Gallery::find($private->id))->not->toBeNull();
    expect(Gallery::find($public->id))->not->toBeNull();

    dispatchStripeWebhook([
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_test',
            'customer' => 'cus_dunning',
            'status' => 'unpaid',
        ]],
    ]);

    expect($this->team->fresh()->deletion_due_at)->not->toBeNull();

    // Cashier persists the Stripe status right after the listener; the test
    // dispatches the event directly, so mirror it here.
    $this->team->subscriptions()->update(['stripe_status' => 'unpaid']);

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    Notification::assertSentTo($this->user, SubscriptionExpiredWarning::class);

    // The retry window is over; the warned grace period still has to pass.
    expect(Gallery::find($private->id))->not->toBeNull();

    $this->travel(8)->days();

    artisan('subscriptions:cleanup --force')->assertExitCode(0);

    expect(Gallery::find($private->id))->toBeNull();
    expect(Gallery::find($public->id))->toBeNull();
});

it('lets a past due team reach the billing portal to update the card', function () {
    $this->team->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_test',
        'stripe_status' => 'past_due',
        'stripe_price' => 'price_250gb',
    ]);

    $this->actingAs($this->user);

    $this->get(route('billing-portal'))
        ->assertRedirect('https://billing.stripe.test/session');
});
