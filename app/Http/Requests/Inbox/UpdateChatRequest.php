<?php

namespace App\Http\Requests\Inbox;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Models\ChatConversation;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moving a chat to another tab (when the analyzer guessed wrong) or marking it done / open again.
 */
class UpdateChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        $conversation = $this->route('conversation');

        return $conversation instanceof ChatConversation && ($this->user()?->can('update', $conversation) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // A clinic or responder has no orders or returns piles to move a chat into.
        $intent = app(CurrentShop::class)->get()?->isShop() === false ? Rule::enum(ChatIntent::class)->only(ChatIntent::questions()) : Rule::enum(ChatIntent::class);

        return [
            'intent' => ['sometimes', $intent],
            'status' => ['sometimes', Rule::enum(ChatStatus::class)],
        ];
    }
}
