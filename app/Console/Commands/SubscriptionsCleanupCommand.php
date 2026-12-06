<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Notifications\SubscriptionExpiredWarning;
use App\Notifications\SubscriptionExpiringSoon;
use App\Services\SubscriptionPlanService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SubscriptionsCleanupCommand extends Command
{
    protected $signature = 'subscriptions:cleanup {--dry-run} {--force}';

    protected $description = 'Warn about expiring subscriptions, downgrade unpaid teams and delete expired data';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        // A dry run only reports: it must not email customers, change plans
        // or delete anything.
        if ($dryRun) {
            $this->line('Dry run: no notifications were sent, no plan changed and expired data was not deleted.');

            return self::SUCCESS;
        }

        $this->notifyExpiringSoon();
        $this->notifyExpired();

        if (! $force) {
            $this->warn('Skipped downgrading unpaid teams and deleting expired data. Use --force to apply it.');

            return self::SUCCESS;
        }

        $this->downgradeOverdueTeams();
        $this->deleteExpiredData();

        return self::SUCCESS;
    }

    private function notifyExpiringSoon(): void
    {
        $warningDays = config('picstome.subscription_warning_days', [15, 7, 1]);

        Team::has('subscriptions')->cursor()->each(function (Team $team) use ($warningDays) {
            $subscription = $team->subscription();

            if (! $subscription || $subscription->stripe_status !== 'active' || ! $subscription->ends_at) {
                return;
            }

            // The command can be run by hand on the same day as the scheduler.
            if ($team->subscription_expiring_notified_on !== null
                && Carbon::parse($team->subscription_expiring_notified_on)->isSameDay(now())) {
                return;
            }

            foreach ($warningDays as $days) {
                if ($subscription->ends_at->isSameDay(now()->addDays($days))) {
                    $team->owner->notify(
                        (new SubscriptionExpiringSoon($days))
                            ->locale($team->owner->language ?? config('app.locale'))
                    );

                    $team->forceFill(['subscription_expiring_notified_on' => now()])->saveQuietly();

                    break;
                }
            }
        });
    }

    /**
     * Warn once that a subscription has ended for good and its data is going
     * to be removed.
     *
     * The clock only starts when Stripe stops retrying (`unpaid`) or cancels,
     * never on the first failed charge: a retry can still succeed. A flag
     * makes the message reliable and idempotent even if a daily run is missed.
     */
    private function notifyExpired(): void
    {
        $gracePeriodDays = (int) config('picstome.subscription_grace_period_days', 7);
        $maxFailureDays = (int) config('picstome.subscription_payment_failure_max_days', 30);

        Team::has('subscriptions')->cursor()->each(function (Team $team) use ($gracePeriodDays, $maxFailureDays) {
            $subscription = $team->subscription();

            if (! $subscription || $team->deletion_warning_sent_at !== null || $team->lifetime_at !== null) {
                return;
            }

            $anchor = null;

            if ($subscription->stripe_status === 'canceled' && $subscription->ends_at?->isPast()) {
                $anchor = $subscription->ends_at;
            } elseif ($subscription->stripe_status === 'unpaid') {
                $anchor = now();
            } elseif ($subscription->stripe_status === 'past_due'
                && $team->payment_failed_at !== null
                && Carbon::parse($team->payment_failed_at)->lt(now()->subDays($maxFailureDays))) {
                // Safety net for a subscription whose final webhook never
                // arrived. The first failed charge is long past.
                $anchor = now();
            }

            if ($anchor === null) {
                return;
            }

            $dueAt = $team->deletion_due_at ?? $anchor->copy()->addDays($gracePeriodDays);

            // If the scheduler was down and the deadline already passed, give
            // at least one day between the warning and the deletion.
            if ($dueAt->isPast()) {
                $dueAt = now()->addDay();
            }

            $daysLeft = max(1, (int) ceil(now()->diffInDays($dueAt, false)));

            $team->owner->notify(
                (new SubscriptionExpiredWarning($daysLeft))
                    ->locale($team->owner->language ?? config('app.locale'))
            );

            $team->forceFill([
                'deletion_warning_sent_at' => now(),
                'deletion_due_at' => $dueAt,
            ])->saveQuietly();
        });
    }

    /**
     * Move teams whose renewal definitely failed to the free plan.
     *
     * `past_due` is left alone while Stripe retries. Only `unpaid` (Stripe
     * gave up), an expired `canceled` subscription without the deleted
     * webhook, or a `past_due` older than the safety cap are downgraded.
     * Nothing is deleted here: the free-plan retention takes over.
     */
    private function downgradeOverdueTeams(): void
    {
        $maxFailureDays = (int) config('picstome.subscription_payment_failure_max_days', 30);
        $plan = app(SubscriptionPlanService::class);

        Team::has('subscriptions')->cursor()->each(function (Team $team) use ($maxFailureDays, $plan) {
            if ($team->plan_downgraded_at !== null || $team->lifetime_at !== null) {
                return;
            }

            $subscription = $team->subscription();

            if (! $subscription) {
                return;
            }

            $isUnpaid = $subscription->stripe_status === 'unpaid';
            $isStalePastDue = $subscription->stripe_status === 'past_due'
                && $team->payment_failed_at !== null
                && Carbon::parse($team->payment_failed_at)->lt(now()->subDays($maxFailureDays));
            $isEndedCancellation = $subscription->stripe_status === 'canceled'
                && $subscription->ends_at?->isPast();

            if (! $isUnpaid && ! $isStalePastDue && ! $isEndedCancellation) {
                return;
            }

            // The payment-failed email already announced the downgrade; this
            // one is the fallback for a missed failure webhook.
            $plan->downgradeToFree(
                $team,
                notify: ! $isEndedCancellation && $team->payment_failed_notified_at === null
            );
        });
    }

    /**
     * Delete all the galleries of a subscription that has ended for good, once
     * the warning has been sent and the grace period is over. Public portfolio
     * galleries are included: they also occupy storage, and the owner was
     * warned after Stripe stopped retrying the payment.
     */
    private function deleteExpiredData(): void
    {
        Team::has('subscriptions')->cursor()->each(function (Team $team) {
            $subscription = $team->subscription();

            if (! $subscription
                || $subscription->valid()
                || $team->lifetime_at !== null
                || $team->deletion_warning_sent_at === null
                || $team->deletion_due_at === null
                || Carbon::parse($team->deletion_due_at)->isFuture()) {
                return;
            }

            // Never delete less than a day after the warning, even when a
            // manual run lands on the deadline.
            if (Carbon::parse($team->deletion_warning_sent_at)->gt(now()->subDay())) {
                return;
            }

            $team->galleries()->chunkById(100, function ($galleries): void {
                foreach ($galleries as $gallery) {
                    $gallery->deletePhotos()->delete();
                }
            });

            $team->forceFill(['deletion_due_at' => null])->saveQuietly();
        });
    }
}
