<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\FormatsBookingAmounts;
use App\Notifications\Concerns\FormatsBookingEmail;
use App\Notifications\Concerns\IncludesMagicLoginLink;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The photographer's copy of a pre-session reminder.
 *
 * Sent with the client reminder so the studio sees the same "paid / pending"
 * numbers the client just received, without opening the agenda. It is a
 * separate class, like `BookingPaid`, because the client copy must not carry
 * the client's own contact details back to them.
 */
class BookingReminderForPhotographer extends Notification
{
    use FormatsBookingAmounts;
    use FormatsBookingEmail;
    use IncludesMagicLoginLink, Queueable;

    public function __construct(
        public Booking $booking,
        public string $kind,
    ) {}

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
            ->subject(__('Reminder: session with :name on :date', [
                'name' => $booking->customer_name,
                'date' => $startsAt->isoFormat('LL'),
            ]))
            ->greeting(__('Upcoming session'))
            ->line($this->row(__('Customer'), $booking->customer_name))
            ->line($this->row(__('Email'), $booking->customer_email));

        if (filled($booking->customer_phone)) {
            $mail->line($this->row(__('Phone'), $booking->customer_phone));
        }

        $mail
            ->line($this->row(__('Session'), $booking->product_name))
            ->line($this->row(__('Date'), $startsAt->isoFormat('LL')))
            ->line($this->row(__('Time'), $startsAt->format('H:i').' - '.$endsAt->format('H:i')));

        if (filled($booking->product?->location_name)) {
            $mail->line($this->row(__('Location'), $booking->product->location_name));
        }

        foreach ($this->bookingAmountRows($booking) as $row) {
            $mail->line($row);
        }

        $mail->action(__('Open the agenda'), route('bookings', ['view' => 'agenda']));

        return $this->addMagicLoginLink($mail, $notifiable, route('bookings', ['view' => 'agenda'], absolute: false));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
            'kind' => $this->kind,
        ];
    }
}
