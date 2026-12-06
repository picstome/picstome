<?php

namespace App\Listeners;

use App\Jobs\SendGa4Purchase;
use App\Models\Team;
use App\Notifications\SubscriptionPaymentFailed;
use App\Services\StripeAttributionMetadata;
use App\Services\SubscriptionPlanService;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Events\WebhookReceived;
use Throwable;

class StripeEventListener
{
    /**
     * Handle the event.
     */
    public function handle(WebhookReceived $event): void
    {
        match ($event->payload['type']) {
            'checkout.session.completed' => $this->handleCheckoutSessionCompleted($event),
            'invoice.paid' => $this->handleInvoicePaid($event),
            'invoice.payment_failed', 'invoice.payment_action_required' => $this->handleInvoicePaymentFailed($event),
            'customer.subscription.created' => $this->handleSubscriptionCreated($event),
            'customer.subscription.updated' => $this->handleSubscriptionUpdated($event),
            'customer.subscription.deleted' => $this->handleSubscriptionDeleted($event),
            default => null,
        };
    }

    /**
     * Handle subscription creation.
     */
    protected function handleSubscriptionCreated(WebhookReceived $event): void
    {
        $team = $this->findTeamByStripeCustomer($event->payload['data']['object']['customer']);

        if ($team) {
            $team->update([
                'custom_storage_limit' => $this->storageLimitFromPayload($event->payload),
                'monthly_contract_limit' => null, // Unlimited contracts
                'monthly_invoice_limit' => null, // Back to the plan default
                'monthly_payment_limit' => null, // Unlimited payments
            ]);

            app(SubscriptionPlanService::class)->resumePaidPlan($team);
        }
    }

    /**
     * Handle subscription updates (plan changes, failed renewals).
     *
     * The payload is used instead of the local row because Cashier persists
     * its own copy after this listener runs.
     */
    protected function handleSubscriptionUpdated(WebhookReceived $event): void
    {
        $data = $event->payload['data']['object'];
        $team = $this->findTeamByStripeCustomer($data['customer'] ?? '');

        if (! $team) {
            return;
        }

        $status = $data['status'] ?? null;

        if ($status === null || in_array($status, ['active', 'trialing'], true)) {
            $team->update([
                'custom_storage_limit' => $this->storageLimitFromPayload($event->payload),
                'monthly_contract_limit' => null, // Unlimited contracts
                'monthly_invoice_limit' => null, // Back to the plan default
                'monthly_payment_limit' => null, // Unlimited payments
            ]);

            app(SubscriptionPlanService::class)->resumePaidPlan($team);

            return;
        }

        if ($status === 'past_due') {
            // The renewal failed: cut the paid plan now, keep the data and let
            // the owner fix the card from the billing portal. A later
            // successful invoice restores the plan automatically.
            if ($team->payment_failed_at === null) {
                $team->forceFill(['payment_failed_at' => now()])->saveQuietly();
            }

            app(SubscriptionPlanService::class)->downgradeToFree($team);

            $this->notifyPaymentFailedOnce($team, []);

            return;
        }

        if ($status === 'unpaid') {
            app(SubscriptionPlanService::class)->downgradeToFree(
                $team,
                notify: $team->payment_failed_notified_at === null
            );

            $this->scheduleDeletion($team, now());

            return;
        }

        if ($status === 'canceled') {
            $endsAt = $this->subscriptionEndsAtFromPayload($data);

            // A cancellation scheduled for the end of the period keeps the
            // plan until that date.
            if ($endsAt !== null && $endsAt->isFuture()) {
                return;
            }

            app(SubscriptionPlanService::class)->downgradeToFree($team);

            $this->scheduleDeletion($team, $endsAt);
        }
    }

    /**
     * Handle subscription termination.
     *
     * Galleries without an expiration date were only allowed while the
     * subscription was active. They get a year from their creation (or a
     * month from now for older galleries, so nothing is deleted overnight),
     * which is the same retention rule free and lifetime plans follow.
     */
    protected function handleSubscriptionDeleted(WebhookReceived $event): void
    {
        $data = $event->payload['data']['object'];
        $team = $this->findTeamByStripeCustomer($data['customer'] ?? '');

        if (! $team) {
            return;
        }

        app(SubscriptionPlanService::class)->downgradeToFree($team);

        $this->scheduleDeletion($team, $this->subscriptionEndsAtFromPayload($data));
    }

    /**
     * A renewal could not be charged.
     *
     * Stripe retries the same invoice several times. The email is sent once
     * per invoice: the id is stored so retries stay silent, while a new
     * invoice after a recovered payment is notified again.
     */
    protected function handleInvoicePaymentFailed(WebhookReceived $event): void
    {
        $invoice = $event->payload['data']['object'];
        $team = $this->findTeamByStripeCustomer($invoice['customer'] ?? '');

        if (! $team) {
            return;
        }

        $invoiceId = isset($invoice['id']) && is_string($invoice['id']) && $invoice['id'] !== ''
            ? $invoice['id']
            : null;

        if ($invoiceId !== null && $team->payment_failed_invoice_id === $invoiceId) {
            return;
        }

        $team->forceFill(array_filter([
            'payment_failed_at' => $team->payment_failed_at ?? now(),
            'payment_failed_invoice_id' => $invoiceId,
        ], fn ($value) => $value !== null))->saveQuietly();

        // Immediate cut: the free plan applies from the first failed charge.
        // The plan is restored by `invoice.paid` if Stripe recovers the money.
        app(SubscriptionPlanService::class)->downgradeToFree($team);

        $this->notifyPaymentFailedOnce($team, $invoice);
    }

    /**
     * Stamp the attribution metadata on every subscription payment and undo
     * a local downgrade when Stripe confirms the plan is paid again.
     *
     * Checkout only allows payment_intent_data in one-time mode, so the first
     * invoice and every renewal are stamped here instead. The subscription
     * metadata is preferred; old subscriptions fall back to the user.
     */
    protected function handleInvoicePaid(WebhookReceived $event): void
    {
        $invoice = $event->payload['data']['object'];
        $team = $this->findTeamByStripeCustomer($invoice['customer'] ?? '');

        if (! $team) {
            return;
        }

        $this->restorePlanAfterPayment($team, $invoice);

        $paymentIntentId = $invoice['payment_intent'] ?? null;

        if (! is_string($paymentIntentId) || $paymentIntentId === '') {
            return;
        }

        $metadata = $this->subscriptionAttributionMetadata($invoice, $team);

        if ($metadata === []) {
            return;
        }

        $this->stampPaymentIntentMetadata($team, $paymentIntentId, $metadata);
    }

    /**
     * A successful invoice clears a previous failure and restores the plan
     * that a downgrade had taken away. Stripe is asked for the subscription
     * status because a late retry can pay an invoice for a plan that is
     * already cancelled.
     *
     * @param  array<string, mixed>  $invoice
     */
    protected function restorePlanAfterPayment(Team $team, array $invoice): void
    {
        if ($team->payment_failed_at === null && $team->plan_downgraded_at === null) {
            return;
        }

        // A lifetime purchase wins over any stale subscription invoice.
        if ($team->lifetime_at !== null) {
            $team->forceFill([
                'payment_failed_at' => null,
                'payment_failed_invoice_id' => null,
                'payment_failed_notified_at' => null,
                'plan_downgraded_at' => null,
                'deletion_warning_sent_at' => null,
                'deletion_due_at' => null,
            ])->saveQuietly();

            return;
        }

        $subscriptionId = $invoice['subscription'] ?? null;

        if (! is_string($subscriptionId) || $subscriptionId === '') {
            return;
        }

        try {
            $stripeSubscription = $team->stripe()->subscriptions->retrieve($subscriptionId);

            // A paid invoice for a subscription that Stripe still shows as
            // `past_due`/`unpaid` will become active on the next webhook; the
            // money is in, so restore now. Only a cancelled subscription's
            // final invoice must not bring the plan back.
            if (in_array($stripeSubscription->status, ['canceled', 'incomplete_expired'], true)) {
                return;
            }
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        $localSubscription = $team->subscription('default');
        $plan = app(SubscriptionPlanService::class);

        if ($localSubscription !== null) {
            $plan->applyPaidPlan($team, $localSubscription);
        } else {
            $plan->resumePaidPlan($team);
        }
    }

    /**
     * Store the deletion deadline once, so the cleanup command can warn and
     * delete on a reliable schedule even if a webhook is redelivered.
     *
     * @param  array<string, mixed>  $data
     */
    protected function scheduleDeletion(Team $team, ?Carbon $endsAt): void
    {
        if ($team->deletion_warning_sent_at !== null) {
            return;
        }

        $endsAt ??= now();

        $team->forceFill([
            'deletion_due_at' => $endsAt->copy()->addDays((int) config('picstome.subscription_grace_period_days', 7)),
            'deletion_warning_sent_at' => null,
        ])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    protected function subscriptionEndsAtFromPayload(array $subscription): ?Carbon
    {
        foreach (['cancel_at', 'canceled_at', 'ended_at', 'current_period_end'] as $key) {
            if (! empty($subscription[$key])) {
                return Carbon::createFromTimestamp($subscription[$key]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    protected function notifyPaymentFailedOnce(Team $team, array $invoice): void
    {
        // `customer.subscription.updated` can arrive seconds before the
        // invoice event for the same failure. One email per incident.
        if ($team->payment_failed_notified_at !== null
            && $team->payment_failed_notified_at->gt(now()->subHours(6))) {
            return;
        }

        $nextAttempt = ! empty($invoice['next_payment_attempt'])
            ? Carbon::createFromTimestamp($invoice['next_payment_attempt'])
            : null;

        $team->owner?->notify(
            (new SubscriptionPaymentFailed($nextAttempt))
                ->locale($team->owner?->language ?? config('app.locale'))
        );

        $team->forceFill(['payment_failed_notified_at' => now()])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<string, string>
     */
    protected function subscriptionAttributionMetadata(array $invoice, Team $team): array
    {
        $subscriptionId = $invoice['subscription'] ?? null;
        $attribution = app(StripeAttributionMetadata::class);

        if (is_string($subscriptionId) && $subscriptionId !== '') {
            try {
                $subscription = $team->stripe()->subscriptions->retrieve($subscriptionId);
                $metadata = $attribution->fromMetadata($subscription->metadata);

                if ($metadata !== []) {
                    return $metadata;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $attribution->forTeam($team);
    }

    /**
     * @param  array<string, string>  $metadata
     */
    protected function stampPaymentIntentMetadata(Team $team, string $paymentIntentId, array $metadata): void
    {
        try {
            $team->stripe()->paymentIntents->update($paymentIntentId, ['metadata' => $metadata]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Handle one-time payment (lifetime) completions and queue the GA4
     * purchase backup for both subscription and lifetime checkouts.
     */
    protected function handleCheckoutSessionCompleted(WebhookReceived $event): void
    {
        $session = $event->payload['data']['object'];

        $status = $session['payment_status'] ?? null;

        if (! in_array($status, ['paid', 'no_payment_required'], true)) {
            return;
        }

        $team = $this->findTeamByStripeCustomer($session['customer'] ?? '');

        if (! $team) {
            return;
        }

        $this->queueGa4Purchase($session, $team);

        if (($session['mode'] ?? '') !== 'payment') {
            return;
        }

        $priceId = $this->getCheckoutPriceId($session['id'], $team);

        $team->update([
            'lifetime_at' => now(),
            'custom_storage_limit' => $this->storageLimitForPrice($priceId),
        ]);

        // A lifetime purchase cancels any pending deletion from a previous
        // subscription. The one-year retention dates stay as they are.
        $team->forceFill([
            'payment_failed_at' => null,
            'payment_failed_invoice_id' => null,
            'payment_failed_notified_at' => null,
            'plan_downgraded_at' => null,
            'deletion_warning_sent_at' => null,
            'deletion_due_at' => null,
        ])->saveQuietly();
    }

    /**
     * Send the purchase to GA4 through Measurement Protocol. The client-side
     * event uses the same transaction id, so GA4 keeps only one purchase.
     *
     * @param  array<string, mixed>  $session
     */
    protected function queueGa4Purchase(array $session, Team $team): void
    {
        if (! config('analytics.enabled')) {
            return;
        }

        $user = $team->owner;
        $clientId = $user?->attr_json['ga_client_id'] ?? null;

        if (! $clientId) {
            return;
        }

        $value = round(((int) ($session['amount_total'] ?? 0)) / 100, 2);
        $tier = (string) ($session['metadata']['tier'] ?? '');
        $interval = (string) ($session['metadata']['interval'] ?? '');

        SendGa4Purchase::dispatch([
            'client_id' => (string) $clientId,
            'user_id' => $user ? (string) $user->id : null,
            'transaction_id' => (string) ($session['id'] ?? ''),
            'value' => $value,
            'currency' => strtoupper((string) ($session['currency'] ?? 'eur')),
            'items' => [[
                'item_id' => $tier !== '' ? $tier : 'plan',
                'item_name' => $tier !== ''
                    ? (string) config("plans.tiers.{$tier}.name", $tier)
                    : 'Picstome',
                'item_variant' => $interval !== '' ? $interval : null,
                'price' => $value,
                'quantity' => 1,
            ]],
            'coupon' => $session['metadata']['coupon'] ?? null,
        ]);
    }

    /**
     * Fetch the price ID from a checkout session's line items.
     */
    protected function getCheckoutPriceId(string $sessionId, Team $team): ?string
    {
        $lineItems = $team->stripe()->checkout->sessions->allLineItems($sessionId, ['limit' => 1]);

        return $lineItems->data[0]->price->id ?? null;
    }

    /**
     * Determine the storage limit from the webhook payload based on the price ID.
     */
    protected function storageLimitFromPayload(array $payload): int
    {
        $price = $payload['data']['object']['items']['data'][0]['price'] ?? [];
        $storageLimit = $price['metadata']['storage_limit'] ?? null;

        if (is_numeric($storageLimit)) {
            return (int) $storageLimit;
        }

        $priceId = $price['id'] ?? null;

        return $this->storageLimitForPrice($priceId);
    }

    /**
     * Look up the storage limit for a price ID, falling back to 1TB.
     */
    protected function storageLimitForPrice(?string $priceId): int
    {
        return app(SubscriptionPlanService::class)->storageLimitForPrice($priceId);
    }

    /**
     * Find team by Stripe customer ID.
     */
    protected function findTeamByStripeCustomer(string $customerId): ?Team
    {
        return Team::where('stripe_id', $customerId)->first();
    }
}
