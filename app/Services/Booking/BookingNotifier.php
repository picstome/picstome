<?php

namespace App\Services\Booking;

use App\Models\Booking;
use App\Notifications\BookingConfirmed;
use App\Notifications\BookingPaid;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Confirmation emails shared by the public checkout and manual bookings.
 *
 * The client gets the session summary and calendar links; the photographer
 * gets an actionable copy with the customer details and agenda link.
 */
class BookingNotifier
{
    public function confirmed(Booking $booking): void
    {
        Notification::route('mail', $booking->customer_email)
            ->notify(new BookingConfirmed($booking));

        $owner = $booking->team->owner;

        if ($owner === null) {
            Log::warning('Booking has no owner to notify', ['booking' => $booking->ulid]);

            return;
        }

        $owner->notify(new BookingPaid($booking));
    }
}
