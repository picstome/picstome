<?php

namespace App\Notifications;

use App\Notifications\Concerns\IncludesMagicLoginLink;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent when Stripe cannot charge a subscription renewal. The plan stays active
 * while Stripe retries, so the email links to the billing portal to fix the
 * card instead of asking the customer to buy the plan again.
 */
class SubscriptionPaymentFailed extends Notification
{
    use IncludesMagicLoginLink, Queueable;

    public function __construct(
        public ?CarbonInterface $nextAttemptAt = null
    ) {}

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        $mail = (new MailMessage)
            ->subject(__('We could not charge your subscription'))
            ->line(__('The payment for your subscription failed, so your team is now on the free plan.'))
            ->line(__('Update your payment method to restore your plan and your galleries.'));

        if ($this->nextAttemptAt !== null) {
            $mail->line(__('Stripe will try again on :date.', [
                'date' => $this->nextAttemptAt->translatedFormat('j M Y'),
            ]));
        }

        return $this->addMagicLoginLink(
            $mail
                ->action(__('Update payment method'), route('billing-portal'))
                ->line(__('If the payment is not recovered, your galleries will be deleted after the grace period.')),
            $notifiable,
            route('payments', absolute: false)
        );
    }
}
