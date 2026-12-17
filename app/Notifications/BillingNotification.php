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

        return $this->withLocale($locale, function () use ($date): MailMessage {
            [$subject, $line] = match ($this->stage) {
                'ended' => [__('Your plan has ended'), __('Your plan ended on :date, so the AI assistant is off. Everything else still works. Choose a plan any time to turn the AI back on.', ['date' => $date])],
                'lapsed' => [__('Your plan has ended: the AI assistant is off'), __('Your plan ended on :date without a payment, so the AI assistant is off. Everything else still works. Choose a plan to turn the AI back on.', ['date' => $date])],
                'no_card' => [__('Add a card to keep your plan'), __('Your plan ends on :date and there is no card to renew it from. Add a card by then to keep the AI assistant working.', ['date' => $date])],
                'refunded' => [__('Your payment was refunded'), __('We sent the full amount back to the card you paid with. Banks usually show it within a few days.')],
                default => [__('We could not charge your card'), __('We could not charge your card. We will try again; if it is not paid by :date, the AI assistant stops. To pay now, choose your plan.', ['date' => $date])],
            };

            return (new MailMessage)->subject($subject)->line($line)->action(__('Open your plan'), route('settings.plan'));
        });
    }
}
