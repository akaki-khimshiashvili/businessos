<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

/**
 * The shop's plan payment did not go through: "declined" (the renewal was declined; the AI keeps working until the
 * paid period ends) or "lapsed" (the period ended unpaid: the AI is off, everything else works). In the bell and by
 * email, in the owner's language.
 */
class BillingNotification extends ShopNotification
{
    public function __construct(int $shopId, private string $stage, private string $endsAt)
    {
        parent::__construct($shopId);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast', 'mail'];
    }

    /**
     * @return array{kind: string, stage: string, endsAt: string}
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'billing', 'stage' => $this->stage, 'endsAt' => $this->endsAt];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $notifiable instanceof User ? $notifiable->locale : app()->getLocale();
        $date = Carbon::parse($this->endsAt)->locale($locale)->translatedFormat('j F');

        return $this->withLocale($locale, fn (): MailMessage => (new MailMessage)
            ->subject($this->stage === 'lapsed' ? __('Your plan was not renewed: the AI assistant is off') : __('We could not charge your card'))
            ->line($this->stage === 'lapsed'
                ? __('Your plan was not renewed, so the AI assistant is off. Orders, chats and everything else still work. Choose a plan to turn the AI back on.')
                : __('We could not charge your card. We will try again; if it is not paid by :date, the AI assistant stops. To pay now, choose your plan.', ['date' => $date]))
            ->action(__('Open your plan'), route('settings.plan')));
    }
}
