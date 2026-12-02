<?php

namespace App\Notifications;

use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Notifications\Concerns\FormatsBookingEmail;
use App\Support\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Laravel\Cashier\Cashier;

/**
 * Instructions for a booking paid with a manual method (Bizum or a bank
 * transfer). Nothing is confirmed yet: the photographer checks the money and
 * confirms it from the calendar.
 */
class BookingPendingManual extends Notification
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
        $team = $booking->team;
        $timezone = $booking->timezone;
        $startsAt = $booking->starts_at->setTimezone($timezone);
        $endsAt = $booking->ends_at->setTimezone($timezone);
        $isTransfer = $booking->payment_method === PaymentMethod::Transfer;

        $amount = $booking->payment_kind === PaymentKind::Deposit
            ? $booking->deposit_amount
            : $booking->total_amount;

        $mail = (new MailMessage)
            ->subject($isTransfer
                ? __('Complete your booking with a bank transfer: :name', ['name' => $booking->product_name])
                : __('Complete your booking with Bizum: :name', ['name' => $booking->product_name]))
            ->greeting(__('Hello!'))
            ->line(__('Your slot is reserved. Send the payment to confirm it:'))
            ->line($this->row(__('Session'), $booking->product_name))
            ->line($this->row(__('Date'), $startsAt->isoFormat('LL')))
            ->line($this->row(__('Time'), $startsAt->format('H:i').' - '.$endsAt->format('H:i')))
            ->line($this->row(__('Amount'), Cashier::formatAmount($amount, $booking->currency)));

        if ($isTransfer) {
            $mail
                ->line(__('Transfer the amount to this account:'))
                ->line($this->row(__('Account holder'), (string) ($team->bank_account_holder ?: '—')))
                ->line($this->row(__('IBAN or account number'), (string) ($team->bank_iban ?: '—')))
                ->line($this->row(__('Reference'), $booking->bizumReference()))
                ->line(__('Write the reference in the concept of the transfer.'));

            if (filled($team->bank_instructions)) {
                $mail->line($team->bank_instructions);
            }
        } else {
            $mail
                ->line(__('Send the Bizum to this phone:'))
                ->line('### '.($team->bizum_phone ?: '—'))
                ->line($this->row(__('Reference'), $booking->bizumReference()));

            if (filled($team->bizum_instructions)) {
                $mail->line($team->bizum_instructions);
            }
        }

        $mail->line(__('The reservation is confirmed as soon as the photographer checks the payment.'));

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
