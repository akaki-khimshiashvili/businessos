<?php

namespace App\Notifications;

/**
 * The shop is running out of (or has used up) its monthly AI chats: new chats will come to the team.
 */
class AssistantAllowanceNotification extends ShopNotification
{
    /** The day the allowance starts again (the 1st of next month). */
    private string $resetsOn;

    public function __construct(int $shopId, private int $used, private int $allowance)
    {
        parent::__construct($shopId);

        $this->resetsOn = now()->addMonthNoOverflow()->startOfMonth()->toDateString();
    }

    /**
     * @return array{kind: string, used: int, allowance: int, resetsOn: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'assistant',
            'used' => $this->used,
            'allowance' => $this->allowance,
            'resetsOn' => $this->resetsOn,
        ];
    }
}
