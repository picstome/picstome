<?php

namespace App\Services\Booking;

use App\Models\BookingSetting;
use App\Models\Team;
use App\Services\FakePaymentService;

/**
 * Single place that decides whether a team can take bookings.
 *
 * Used by the public profile (to show or hide the entry point) and by the
 * booking page (to return 404), so the button and the page can never disagree.
 */
class BookingPageGate
{
    public function canBook(Team $team): bool
    {
        return $this->isConfigured($team)
            && app(BookingPlanLimitService::class)->canReceive($team);
    }

    /**
     * The page is configured and only the monthly booking allowance blocks it.
     * The booking page uses this to explain the limit instead of showing a 404.
     */
    public function isBlockedByPlanLimit(Team $team): bool
    {
        return $this->isConfigured($team)
            && ! app(BookingPlanLimitService::class)->canReceive($team);
    }

    /**
     * Feature flag, photographer access, products and at least one payment
     * method. The monthly allowance is checked separately.
     */
    private function isConfigured(Team $team): bool
    {
        if (! config('picstome.bookings_feature_enabled', true)) {
            return false;
        }

        if (! $team->owner?->canSeeBookingsFeature()) {
            return false;
        }

        if (! $team->products()->active()->exists()) {
            return false;
        }

        $settings = BookingSetting::forTeam($team);

        // A team can use the booking page even without a payment method when
        // at least one product is request-only (pay later).
        if ($team->products()->active()->where('requires_payment', false)->exists()) {
            return true;
        }

        return $this->canPayWithCard($team, $settings)
            || $this->canPayWithBizum($team)
            || $this->canPayWithTransfer($team);
    }

    public function canPayWithCard(Team $team, BookingSetting $settings): bool
    {
        if (! $settings->card_enabled) {
            return false;
        }

        if (FakePaymentService::enabled()) {
            return true;
        }

        $onboarded = $team->stripe_test_mode
            ? $team->stripe_test_onboarded
            : $team->stripe_onboarded;

        return (bool) $onboarded;
    }

    public function canPayWithBizum(Team $team): bool
    {
        return $team->canAcceptBizumPayments();
    }

    public function canPayWithTransfer(Team $team): bool
    {
        return $team->canAcceptBankTransfers();
    }
}
