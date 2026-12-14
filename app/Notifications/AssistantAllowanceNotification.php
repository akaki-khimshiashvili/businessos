<?php

namespace App\Notifications;

/**
 * The shop's AI replies are running out: "warning" (80% of the plan's replies for the month), "plan_used" (the plan's
 * replies are used up; extra replies take over if the shop has any) or "credits_used" (the extra replies are used up too).
 */
class AssistantAllowanceNotification extends ShopNotification
{
    /** The day the plan's replies start again (the 1st of next month). */
    private string $resetsOn;

    /**
     * @param  string|null  $plan  The shop's plan (null on a custom plan): the alert suggests the next plan up.
     */
    public function __construct(int $shopId, private int $used, private int $allowance, private int $credits, private string $stage, private ?string $plan = null)
    {
        parent::__construct($shopId);

        $this->resetsOn = now()->addMonthNoOverflow()->startOfMonth()->toDateString();
    }

    /**
     * @return array{kind: string, stage: string, used: int, allowance: int, credits: int, resetsOn: string, plan: string|null}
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
            'plan' => $this->plan,
        ];
    }
}
