<?php

namespace App\Http\Requests\Inbox;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Models\ChatConversation;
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
        return [
            'intent' => ['sometimes', Rule::enum(ChatIntent::class)],
            'status' => ['sometimes', Rule::enum(ChatStatus::class)],
        ];
    }
}
