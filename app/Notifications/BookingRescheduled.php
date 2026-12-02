<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\FormatsBookingEmail;
use App\Notifications\Concerns\IncludesMagicLoginLink;
use App\Services\Booking\BookingCalendarFile;
use App\Services\Booking\BookingCalendarLinks;
use App\Support\MailBranding;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reschedule notice for the client.
 *
 * It shows the previous and the new range so the change cannot be missed, and
 * carries a fresh .ics with a higher SEQUENCE so an existing calendar event is
 * updated instead of duplicated.
 */
class BookingRescheduled extends Notification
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
            ->subject(__('Booking rescheduled: :name', ['name' => $booking->product_name]))
            ->greeting(__('Hello!'))
            ->line(__('Your session has been rescheduled.'))
            ->line($this->row(__('Session'), $booking->product_name))
            ->line($this->row(__('Previous date'), '~~'.$previousStartsAt->isoFormat('LL').'~~'))
            ->line($this->row(__('Previous time'), '~~'.$previousStartsAt->format('H:i').' - '.$previousEndsAt->format('H:i').'~~'))
            ->line($this->row(__('New date'), $startsAt->isoFormat('LL')))
            ->line($this->row(__('New time'), $startsAt->format('H:i').' - '.$endsAt->format('H:i')));

        if (filled($booking->policy_snapshot)) {
            $mail->line(__('Cancellation policy: :policy', ['policy' => $booking->policy_snapshot]));
        }

        $links = app(BookingCalendarLinks::class);

        $mail->line(__('Update it in your calendar:'))
            ->line(
                '['.__('Google Calendar').']('.$links->google($booking).') · '
                .'['.__('Outlook Calendar').']('.$links->outlook($booking).') · '
                .'['.__('iCloud Calendar').']('.$links->ics($booking).')'
            );

        $mail
            ->action(__('View booking'), route('handle.book.success', [
                'handle' => $booking->team->handle,
                'booking' => $booking->ulid,
            ]))
            ->attachData(
                app(BookingCalendarFile::class)->for($booking),
                'session.ics',
                ['mime' => 'text/calendar'],
            );

        if ($notifiable instanceof AnonymousNotifiable) {
            MailBranding::forTeam($booking->team)->applyTo($mail);
        }

        if ($booking->team->subscribed()) {
            $mail->salutation($booking->team->name);
        }

        return $this->addMagicLoginLink($mail, $notifiable, route('bookings', absolute: false));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
        ];
    }
}
