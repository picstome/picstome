<?php

namespace App\Notifications;

use App\Enums\PaymentMethod;
use App\Models\Payment;
use App\Notifications\Concerns\FormatsEmailRows;
use App\Support\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Laravel\Cashier\Cashier;

/**
 * Instructions for a payment link paid with a manual method (Bizum or a bank
 * transfer). The photographer confirms the money later, so this email only
 * carries the reference and how to send it.
 */
class ManualPaymentPending extends Notification
{
    use FormatsEmailRows;
    use Queueable;

    public function __construct(public Payment $payment) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payment = $this->payment;
        $team = $payment->team;
        $isTransfer = $payment->payment_method === PaymentMethod::Transfer;

        $mail = (new MailMessage)
            ->subject($isTransfer
                ? __('Complete your payment with a bank transfer: :reference', ['reference' => $payment->reference])
                : __('Complete your payment with Bizum: :reference', ['reference' => $payment->reference]))
            ->greeting(__('Hello!'))
            ->line($isTransfer
                ? __('Make the bank transfer to complete your payment.')
                : __('Send the Bizum to complete your payment.'))
            ->line($this->row(__('Description'), $payment->description))
            ->line($this->row(__('Amount'), Cashier::formatAmount($payment->amount, $payment->currency)));

        if ($isTransfer) {
            $mail
                ->line(__('Transfer the amount to this account:'))
                ->line($this->row(__('Account holder'), (string) ($team->bank_account_holder ?: '—')))
                ->line($this->row(__('IBAN or account number'), (string) ($team->bank_iban ?: '—')))
                ->line($this->row(__('Reference'), $payment->reference))
                ->line(__('Write the reference in the concept of the transfer.'));

            if (filled($team->bank_instructions)) {
                $mail->line($team->bank_instructions);
            }
        } else {
            $mail
                ->line(__('Send the Bizum to this phone:'))
                ->line('### '.($team->bizum_phone ?: '—'))
                ->line($this->row(__('Reference'), $payment->reference));

            if (filled($team->bizum_instructions)) {
                $mail->line($team->bizum_instructions);
            }
        }

        $mail->line(__('The payment is confirmed as soon as the photographer checks the transfer.'));

        if ($notifiable instanceof AnonymousNotifiable) {
            MailBranding::forTeam($payment->team)->applyTo($mail);
        }

        if ($payment->team->subscribed()) {
            $mail->salutation($payment->team->name);
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'payment_id' => $this->payment->id,
        ];
    }
}
