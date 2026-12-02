<?php

namespace App\Services\Booking;

use App\Models\Booking;
use App\Models\Photoshoot;

/**
 * Creates the working folder of a confirmed booking.
 *
 * Both the payment fulfilment and the photographer confirmation use it, so a
 * session always gets the same name, time and customer data no matter how it
 * was confirmed.
 */
class BookingPhotoshootService
{
    public function createFor(Booking $booking): Photoshoot
    {
        if ($booking->photoshoot !== null) {
            return $booking->photoshoot;
        }

        $startsAt = $booking->starts_at->setTimezone($booking->timezone);

        return $booking->team->photoshoots()->create([
            'name' => $booking->photoshootName(),
            'date' => $startsAt->toDateString(),
            // The real time lives in its own columns, not in the comment: the
            // agenda, the calendar file and the reminders all need it.
            'starts_at' => $booking->starts_at,
            'ends_at' => $booking->ends_at,
            'customer_name' => $booking->customer_name,
            'customer_email' => $booking->customer_email,
            'customer_id' => $booking->customer_id,
            'location' => $booking->product?->location_name,
        ]);
    }
}
