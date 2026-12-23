<?php

namespace App\Models;

use App\Enums\ConsentAnswer;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One answer a clinic's patient gave to "may the AI assistant use your data?": the proof of consent. It holds who
 * answered, the exact question and page they were shown, their words and the times, so it stands on its own after the
 * chat is gone. Never changed (a new answer is a new row) and never deleted automatically: only the clinic's owner
 * deletes it (see ConsentRecords). The current answer is on the chat (ChatConversation::$ai_consent).
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $chat_conversation_id Null once the chat is deleted
 * @property int|null $customer_id
 * @property ConsentAnswer $answer
 * @property string $reply The patient's words
 * @property string|null $question The message they answered, as sent
 * @property string $version Version of the question and the page behind its link
 * @property string|null $channel instagram | facebook | whatsapp
 * @property string|null $account_id The patient's id at Meta (their number on WhatsApp)
 * @property string|null $contact_name
 * @property string|null $contact_account Their name or handle in the chat
 * @property string|null $contact_phone
 * @property string|null $clinic_name As it was then
 * @property string|null $clinic_account The clinic's account they wrote to
 * @property Carbon|null $asked_at
 * @property Carbon|null $replied_at
 * @property string|null $question_mid Meta's id of the question
 * @property string|null $reply_mid Meta's id of the answer
 * @property string|null $page_html The page behind the question's link, as it was then
 * @property Carbon $created_at
 */
#[Fillable([
    'shop_id', 'chat_conversation_id', 'customer_id', 'answer', 'reply', 'question', 'version', 'channel', 'account_id', 'contact_name', 'contact_account',
    'contact_phone', 'clinic_name', 'clinic_account', 'asked_at', 'replied_at', 'question_mid', 'reply_mid', 'page_html',
])]
class ChatConsent extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['answer' => ConsentAnswer::class, 'asked_at' => 'datetime', 'replied_at' => 'datetime'];
    }
}
