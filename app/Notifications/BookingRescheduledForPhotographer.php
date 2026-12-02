<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\FormatsBookingEmail;
use App\Notifications\Concerns\IncludesMagicLoginLink;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reschedule record for the photographer, with the client details and both
 * ranges so the change can be checked from the inbox.
 */
class BookingRescheduledForPhotographer extends Notification
{
    use FormatsBookingEmail;
    use IncludesMagicLoginLink, Queueable;

    public function __construct(
        public Booking $booking,
        public CarbonInterface $previousStartsAt,
        public CarbonInterface $previousEndsAt,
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
        $previousStartsAt = CarbonImmutable::instance($this->previousStartsAt)->setTimezone($timezone);
        $previousEndsAt = CarbonImmutable::instance($this->previousEndsAt)->setTimezone($timezone);

        $mail = (new MailMessage)
            ->subject(__('Booking rescheduled by you: :name', ['name' => $booking->product_name]))
            ->greeting(__('Booking rescheduled'))
            ->line($this->row(__('Customer'), $booking->customer_name))
            ->line($this->row(__('Email'), $booking->customer_email));

        if (filled($booking->customer_phone)) {
            $mail->line($this->row(__('Phone'), $booking->customer_phone));
        }

        $mail
            ->line($this->row(__('Session'), $booking->product_name))
            ->line($this->row(__('Previous date'), '~~'.$previousStartsAt->isoFormat('LL').'~~'))
            ->line($this->row(__('Previous time'), '~~'.$previousStartsAt->format('H:i').' - '.$previousEndsAt->format('H:i').'~~'))
            ->line($this->row(__('New date'), $startsAt->isoFormat('LL')))
            ->line($this->row(__('New time'), $startsAt->format('H:i').' - '.$endsAt->format('H:i')))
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
