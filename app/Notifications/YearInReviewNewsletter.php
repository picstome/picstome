<?php

namespace App\Notifications;

use App\Notifications\Concerns\IncludesMagicLoginLink;
use App\Services\YearInReviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * One-off announcement of the user's Year in Review story.
 *
 * The photo count is read when the queued email is rendered, so every user
 * gets their own figure. The command that dispatches it guarantees it is
 * queued at most once per account and campaign year.
 */
class YearInReviewNewsletter extends Notification implements ShouldQueue
{
    use IncludesMagicLoginLink, Queueable;

    public function __construct(public int $year) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $photos = app(YearInReviewService::class)->photoCountFor($notifiable, $this->year);
        $formatted = Number::format($photos, locale: app()->getLocale());

        $mail = (new MailMessage)
            ->subject(__('Your :year in photos is ready', ['year' => $this->year]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]));

        $mail
            ->line('## '.trans_choice(
                'You took :count photo this year.|You took :count photos this year.',
                $photos,
                ['count' => $formatted],
            ))
            ->line(__('We have turned your year into a story with your photos, favorites, galleries and clients.'))
            ->action(__('See my story'), route('year-in-review', ['year' => $this->year]))
            ->line(__('Thank you for being with us!'))
            ->salutation(__('Best regards, Picstome Team'));

        return $this->addMagicLoginLink($mail, $notifiable, route('year-in-review', ['year' => $this->year], absolute: false));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'year' => $this->year,
        ];
    }
}
