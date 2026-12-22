<?php

namespace App\Notifications;

use App\Enums\Currency;
use App\Enums\Plan;
use App\Models\Shop;
use App\Models\User;
use App\Services\Billing\SubscriptionBilling;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

/**
 * The shop's free trial: "ending" (a few days before it ends) or "ended" (it ended without a plan: the AI waits for one,
 * everything else works). In the bell and by email, in the owner's language.
 */
class TrialNotification extends ShopNotification
{
    public function __construct(int $shopId, private string $stage, private string $endsAt, private string $plan)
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
     * @return array{kind: string, stage: string, endsAt: string, plan: string}
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'trial', 'stage' => $this->stage, 'endsAt' => $this->endsAt, 'plan' => $this->plan];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $notifiable instanceof User ? $notifiable->locale : app()->getLocale();

        return $this->withLocale($locale, function (): MailMessage {
            [$title, $body] = self::text($this->stage, $this->endsAt, $this->plan, $this->billingCurrency());

            return (new MailMessage)->subject($title)->line($body)->action(__('Choose a plan'), route('settings.plan'));
        });
    }

    private function billingCurrency(): Currency
    {
        $shop = Shop::query()->find($this->shopId);

        return $shop instanceof Shop ? SubscriptionBilling::currencyFor($shop) : Currency::Gel;
    }

    /**
     * The title and text, in the current language: shared by the bell and the email.
     *
     * @return array{string, string}
     */
    public static function text(string $stage, string $endsAt, string $plan, ?Currency $currency = null): array
    {
        $date = Carbon::parse($endsAt)->locale(app()->getLocale())->translatedFormat('j F');
        $trialPlan = Plan::tryFrom($plan) ?? Plan::Business;

        if ($trialPlan->isByAgreement()) {
            return $stage === 'ended'
                ? [__('Your free trial has ended'), __('The AI assistant is paused. Chats and everything else still work. Write to us to agree on your plan and turn the AI back on.')]
                : [__('Your free trial ends on :date', ['date' => $date]), __('Write to us before then to agree on your plan and keep the AI answering your patients.')];
        }

        $price = $trialPlan->monthlyPrice($currency);
        $offer = __(':plan gives :count AI replies a month for :price.', [
            'plan' => __($trialPlan->label()),
            'count' => number_format($trialPlan->aiReplies(), 0, '.', ' '),
            'price' => Money::format($price, null, $currency ?? Plan::billingCurrency()),
        ]);

        return $stage === 'ended'
            ? [__('Your free trial has ended'), __('The AI assistant is paused. Orders, chats and everything else still work. Choose a plan to turn the AI back on.').' '.$offer]
            : [__('Your free trial ends on :date', ['date' => $date]), __('Choose a plan before then to keep the AI answering your buyers.').' '.$offer];
    }
}
