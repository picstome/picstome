<?php

namespace App\Services;

use App\Models\Gallery;
use App\Models\Team;
use App\Notifications\SubscriptionDowngraded;
use Laravel\Cashier\Subscription;

/**
 * Applies the plan a Stripe subscription pays for, and reverts a team to the
 * free plan when Stripe stops collecting the payment.
 *
 * The retention rule is shared with the `customer.subscription.deleted`
 * webhook: private galleries without a date get a year from their creation
 * (or a month from now for older ones), while public portfolio galleries are
 * left alone. Galleries touched here are flagged so a later successful payment
 * can remove the date without touching a date the photographer chose.
 */
class SubscriptionPlanService
{
    public function applyPaidPlan(Team $team, Subscription $subscription): void
    {
        $team->update([
            'custom_storage_limit' => $this->storageLimitForPrice($subscription->stripe_price),
            'monthly_contract_limit' => null,
            'monthly_invoice_limit' => null,
            'monthly_payment_limit' => null,
        ]);

        $this->resumePaidPlan($team);
    }

    /**
     * Clear the failed-payment state after Stripe confirms the plan is paid
     * again, restoring any retention date a downgrade had introduced.
     */
    public function resumePaidPlan(Team $team): void
    {
        $team->forceFill([
            'payment_failed_at' => null,
            'payment_failed_invoice_id' => null,
            'payment_failed_notified_at' => null,
            'plan_downgraded_at' => null,
            'deletion_warning_sent_at' => null,
            'deletion_due_at' => null,
        ])->saveQuietly();

        $team->galleries()
            ->where('expiration_set_by_billing', true)
            ->update([
                'expiration_date' => null,
                'expiration_set_by_billing' => false,
                'reminder_sent_at' => null,
            ]);
    }

    /**
     * Move the team to the free plan and cap the retention of private
     * galleries. Data is never deleted here: galleries still expire through
     * the normal `galleries:delete-expired` command, so a payment that arrives
     * late can still recover them.
     */
    public function downgradeToFree(Team $team, bool $notify = false): void
    {
        // A lifetime purchase never expires: a stale subscription row must not
        // downgrade it or schedule its galleries for deletion.
        if ($team->lifetime_at !== null) {
            return;
        }

        $alreadyDowngraded = $team->plan_downgraded_at !== null;

        $team->update([
            'custom_storage_limit' => config('picstome.personal_team_storage_limit'),
            'monthly_contract_limit' => config('picstome.personal_team_monthly_contract_limit'),
            'monthly_invoice_limit' => config('picstome.personal_team_monthly_invoice_limit'),
            'monthly_payment_limit' => config('picstome.personal_team_monthly_payment_limit'),
        ]);

        $team->forceFill(['plan_downgraded_at' => now()])->saveQuietly();

        $this->expirePrivateGalleries($team);

        if ($notify && ! $alreadyDowngraded) {
            $team->owner?->notify(
                (new SubscriptionDowngraded)
                    ->locale($team->owner?->language ?? config('app.locale'))
            );
        }
    }

    public function storageLimitForPrice(?string $priceId): int
    {
        if ($priceId && isset(config('picstome.storage_limits_by_price')[$priceId])) {
            return (int) config('picstome.storage_limits_by_price')[$priceId];
        }

        return (int) config('picstome.subscription_storage_limit');
    }

    private function expirePrivateGalleries(Team $team): void
    {
        $team->galleries()
            ->whereNull('expiration_date')
            ->where('is_public', false)
            ->chunkById(100, function ($galleries): void {
                foreach ($galleries as $gallery) {
                    /** @var Gallery $gallery */
                    $cap = $gallery->created_at->copy()->addYear();

                    $gallery->forceFill([
                        'expiration_date' => $cap->isPast() ? now()->addMonth() : $cap,
                        'expiration_set_by_billing' => true,
                        'reminder_sent_at' => null,
                    ])->saveQuietly();
                }
            });
    }
}
