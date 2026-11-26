<?php

namespace App\Notifications;

/**
 * The shop's AI chats are running out: "warning" (80% of the plan's chats for the month), "plan_used" (the plan's chats
 * are used up; extra chats take over if the shop has any) or "credits_used" (the extra chats are used up too).
 */
class AssistantAllowanceNotification extends ShopNotification
{
    /** The day the plan's chats start again (the 1st of next month). */
    private string $resetsOn;

    public function __construct(int $shopId, private int $used, private int $allowance, private int $credits, private string $stage)
    {
        parent::__construct($shopId);

        $this->resetsOn = now()->addMonthNoOverflow()->startOfMonth()->toDateString();
    }

    /**
     * @return array{kind: string, stage: string, used: int, allowance: int, credits: int, resetsOn: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'assistant',
            'stage' => $this->stage,
            'used' => $this->used,
            'allowance' => $this->allowance,
            'credits' => $this->credits,
            'resetsOn' => $this->resetsOn,
        ];
    }
}
