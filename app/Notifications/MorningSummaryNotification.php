<?php

namespace App\Notifications;

use App\Support\Money;

/**
 * The owner's morning summary: in the app's bell only, never by email.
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
        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'summary', 'shopName' => $this->shopName, ...$this->summary];
    }

    /**
     * The summary as short sentences, most urgent first; nothing to say about a part, no line for it.
     *
     * @param  array<string, int>  $summary
     * @return list<string>
     */
    public static function lines(array $summary): array
    {
        return array_column(self::rows($summary), 'text');
    }

    /**
     * The same sentences with the part each belongs to (see MorningSummary::TOPICS) and the page it is dealt with on.
     *
     * @param  array<string, int>  $summary
     * @return list<array{topic: string, text: string, url: string}>
     */
    public static function rows(array $summary): array
    {
        $count = fn (string $key): int => (int) ($summary[$key] ?? 0);
        $rows = [];
        $add = function (string $topic, string $key, string $sentence, string $url, array $replace = []) use (&$rows, $count): void {
            $rows[] = ['topic' => $topic, 'text' => trans_choice($sentence, $count($key), ['count' => $count($key), ...$replace]), 'url' => $url];
        };

        if ($count('chatsWaiting') > 0) {
            $add('chats', 'chatsWaiting', '{1} 1 chat is waiting for your answer|[2,*] :count chats are waiting for your answer', route('inbox.index'));
        }

        if ($count('toConfirm') > 0) {
            $add('orders', 'toConfirm', '{1} 1 new order to confirm|[2,*] :count new orders to confirm', route('orders.index', ['status' => 'new']));
        }

        if ($count('toSend') > 0) {
            $add('orders', 'toSend', '{1} 1 order to hand to the courier|[2,*] :count orders to hand to the courier', route('orders.index'));
        }

        if ($count('withCourier') > 0) {
            $add('courier', 'withCourier', '{1} 1 order is with the courier|[2,*] :count orders are with the courier', route('orders.index', ['status' => 'sent']));
        }

        if ($count('soldOut') > 0) {
            $add('stock', 'soldOut', '{1} 1 size or color is sold out|[2,*] :count sizes or colors are sold out', route('products.index', ['stock' => 'out']));
        }

        if ($count('lowStock') > 0) {
            $add('stock', 'lowStock', '{1} 1 size or color is running low|[2,*] :count sizes or colors are running low', route('products.index', ['stock' => 'low']));
        }

        if ($count('paymentsDue') > 0) {
            $add('payments', 'paymentsDue', '{1} 1 payment is due (:amount)|[2,*] :count payments are due (:amount)', route('money.expenses'), ['amount' => Money::format($count('paymentsDueAmount'), app()->getLocale())]);
        }

        if (array_key_exists('yesterdayOrders', $summary)) {
            $add('yesterday', 'yesterdayOrders', '{0} Yesterday: no new orders|{1} Yesterday: 1 order, :amount|[2,*] Yesterday: :count orders, :amount', route('orders.index'), ['amount' => Money::format($count('yesterdayRevenue'), app()->getLocale())]);
        }

        return $rows;
    }
}
