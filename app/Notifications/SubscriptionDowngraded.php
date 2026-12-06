<?php

namespace App\Notifications;

use App\Notifications\Concerns\IncludesMagicLoginLink;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent once when Stripe gives up retrying a renewal and the team is moved back
 * to the free plan. Galleries are not deleted: they keep the free-plan
 * retention, so the message explains the new expiry instead of a deletion.
 */
class SubscriptionDowngraded extends Notification
{
    use IncludesMagicLoginLink, Queueable;

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        $mail = (new MailMessage)
            ->subject(__('Your subscription is now inactive'))
            ->line(__('We could not charge your subscription, so your team is back on the free plan: 1 GB of storage and 1 invoice, contract and payment per month.'))
            ->line(__('Private galleries without an expiry date now expire one year after they were created. Public portfolio galleries keep their permanent link.'))
            ->action(__('Reactivate subscription'), route('subscribe'));

        return $this->addMagicLoginLink($mail, $notifiable, route('payments', absolute: false));
    }
}
