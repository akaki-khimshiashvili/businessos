<?php

namespace App\Notifications;

use App\Models\RecurringExpense;

/**
 * A recurring payment (rent, salaries, ads) is due today or has been missed.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class ExpenseDueNotification extends ShopNotification
{
    /** @var array{kind: string, recurringExpenseId: int, name: string, amount: int, dueOn: string} */
    private array $data;

    public function __construct(RecurringExpense $expense)
    {
        parent::__construct($expense->shop_id);

        $this->data = [
            'kind' => 'expense',
            'recurringExpenseId' => $expense->id,
            'name' => $expense->name,
            'amount' => $expense->amount,
            'dueOn' => $expense->next_due_on->toDateString(),
        ];
    }

    /**
     * @return array{kind: string, recurringExpenseId: int, name: string, amount: int, dueOn: string}
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
