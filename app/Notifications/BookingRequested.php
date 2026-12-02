<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\FormatsBookingEmail;
use App\Support\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Laravel\Cashier\Cashier;

/**
 * "Request received" notice for a booking that does not require payment now.
 *
 * The session is not confirmed yet: the photographer has to approve it from
 * the agenda. The confirmation email is sent later, when that happens.
 */
class BookingRequested extends Notification
{
    use FormatsBookingEmail;
    use Queueable;

    public function __construct(public Booking $booking) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking;
        $timezone = $booking->timezone;
        $startsAt = $booking->starts_at->setTimezone($timezone);
        $endsAt = $booking->ends_at->setTimezone($timezone);

        $mail = (new MailMessage)
            ->subject(__('Booking request received: :name', ['name' => $booking->product_name]))
            ->greeting(__('Hello!'))
            ->line(__('Your booking request has been received. The photographer will confirm it shortly.'))
            ->line($this->row(__('Session'), $booking->product_name))
            ->line($this->row(__('Date'), $startsAt->isoFormat('LL')))
            ->line($this->row(__('Time'), $startsAt->format('H:i').' - '.$endsAt->format('H:i')))
            ->line($this->row(__('Total'), Cashier::formatAmount($booking->total_amount, $booking->currency)));

        if (filled($booking->policy_snapshot)) {
            $mail->line(__('Cancellation policy: :policy', ['policy' => $booking->policy_snapshot]));
        }

        $mail->line(__('No payment has been taken. You will receive another email once the booking is confirmed.'))
            ->action(__('View booking'), route('handle.book.success', [
                'handle' => $booking->team->handle,
                'booking' => $booking->ulid,
            ]));

        if ($notifiable instanceof AnonymousNotifiable) {
            MailBranding::forTeam($booking->team)->applyTo($mail);
        }

        if ($booking->team->subscribed()) {
            $mail->salutation($booking->team->name);
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
        ];
    }
}
