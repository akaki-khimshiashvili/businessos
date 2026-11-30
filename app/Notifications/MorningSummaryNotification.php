<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The owner's morning summary: in the bell and by email, in the owner's language.
 */
class MorningSummaryNotification extends ShopNotification
{
    /**
     * @param  array<string, int>  $summary  See MorningSummary::for()
     */
    public function __construct(int $shopId, private string $shopName, private array $summary)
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
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'summary', 'shopName' => $this->shopName, ...$this->summary];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $notifiable instanceof User ? $notifiable->locale : app()->getLocale();

        return $this->withLocale($locale, function (): MailMessage {
            $mail = (new MailMessage)
                ->subject(__('Your day at :shop', ['shop' => $this->shopName]))
                ->greeting(__('Good morning!'));

            foreach (self::lines($this->summary) as $line) {
                $mail->line('• '.$line);
            }

            return $mail->action(__('Open BusinessOS'), route('orders.index'))
                ->line(__('You get this summary every morning. You can turn it off on the Shop details page.'));
        });
    }

    /**
     * The summary as short sentences, most urgent first; nothing to say about a part, no line for it.
     *
     * @param  array<string, int>  $summary
     * @return list<string>
     */
    public static function lines(array $summary): array
    {
        $count = fn (string $key): int => (int) ($summary[$key] ?? 0);

        return array_values(array_filter([
            $count('chatsWaiting') > 0 ? trans_choice('{1} 1 chat is waiting for your answer|[2,*] :count chats are waiting for your answer', $count('chatsWaiting'), ['count' => $count('chatsWaiting')]) : null,
            $count('toConfirm') > 0 ? trans_choice('{1} 1 new order to confirm|[2,*] :count new orders to confirm', $count('toConfirm'), ['count' => $count('toConfirm')]) : null,
            $count('toSend') > 0 ? trans_choice('{1} 1 order to hand to the courier|[2,*] :count orders to hand to the courier', $count('toSend'), ['count' => $count('toSend')]) : null,
            $count('withCourier') > 0 ? trans_choice('{1} 1 order is with the courier|[2,*] :count orders are with the courier', $count('withCourier'), ['count' => $count('withCourier')]) : null,
            $count('soldOut') > 0 ? trans_choice('{1} 1 size or color is sold out|[2,*] :count sizes or colors are sold out', $count('soldOut'), ['count' => $count('soldOut')]) : null,
            $count('lowStock') > 0 ? trans_choice('{1} 1 size or color is running low|[2,*] :count sizes or colors are running low', $count('lowStock'), ['count' => $count('lowStock')]) : null,
            $count('paymentsDue') > 0 ? trans_choice('{1} 1 payment is due (:amount)|[2,*] :count payments are due (:amount)', $count('paymentsDue'), ['count' => $count('paymentsDue'), 'amount' => Money::format($count('paymentsDueAmount'), app()->getLocale())]) : null,
            trans_choice('{0} Yesterday: no new orders|{1} Yesterday: 1 order, :amount|[2,*] Yesterday: :count orders, :amount', $count('yesterdayOrders'), ['count' => $count('yesterdayOrders'), 'amount' => Money::format($count('yesterdayRevenue'), app()->getLocale())]),
        ]));
    }
}
