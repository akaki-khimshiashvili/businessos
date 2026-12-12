<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * BusinessOS answered a shop's request, or finished it. In the bell and by email, in the reader's language.
 */
class SupportReplyNotification extends ShopNotification
{
    public function __construct(int $shopId, private int $requestId, private string $subject, private string $status, private bool $hasReply)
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
     * @return array{kind: string, requestId: int, subject: string, status: string, hasReply: bool}
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'support', 'requestId' => $this->requestId, 'subject' => $this->subject, 'status' => $this->status, 'hasReply' => $this->hasReply];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $notifiable instanceof User ? $notifiable->locale : app()->getLocale();

        return $this->withLocale($locale, fn (): MailMessage => (new MailMessage)
            ->subject($this->hasReply ? __('BusinessOS answered your request') : __('Your request was updated'))
            ->line('“'.$this->subject.'”')
            ->line($this->hasReply ? __('Open it to read the answer.') : __('Open it to see where it stands.'))
            ->action(__('Open help and ideas'), route('support.show', $this->requestId)));
    }
}
