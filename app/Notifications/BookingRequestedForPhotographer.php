<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\FormatsBookingEmail;
use App\Notifications\Concerns\IncludesMagicLoginLink;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Laravel\Cashier\Cashier;

/**
 * Tells the photographer that a request-only booking is waiting for approval.
 */
class BookingRequestedForPhotographer extends Notification
{
    use FormatsBookingEmail;
    use IncludesMagicLoginLink, Queueable;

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
            ->subject(__('New booking request: :name', ['name' => $booking->product_name]))
            ->greeting(__('New booking request'))
            ->line($this->row(__('Customer'), $booking->customer_name))
            ->line($this->row(__('Email'), $booking->customer_email));

        if (filled($booking->customer_phone)) {
            $mail->line($this->row(__('Phone'), $booking->customer_phone));
        }

        $mail
            ->line($this->row(__('Session'), $booking->product_name))
            ->line($this->row(__('Date'), $startsAt->isoFormat('LL')))
            ->line($this->row(__('Time'), $startsAt->format('H:i').' - '.$endsAt->format('H:i')))
            ->line($this->row(__('Total'), Cashier::formatAmount($booking->total_amount, $booking->currency)));

        if (filled($booking->notes)) {
            $mail->line($this->row(__('Notes'), $booking->notes));
        }

        $mail->line(__('No payment has been taken. Confirm the booking from the agenda when you are ready.'))
            ->action(__('Open the agenda'), $booking->agendaUrl());

        return $this->addMagicLoginLink($mail, $notifiable, $booking->agendaUrl());
    }

    public function toArray(object $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
        ];
    }
}
