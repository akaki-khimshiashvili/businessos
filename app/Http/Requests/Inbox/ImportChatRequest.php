<?php

namespace App\Http\Requests\Inbox;

use App\Models\ChatConversation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "Import a chat": the Instagram or Messenger conversation picked from a connected account's list.
 */
class ImportChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ChatConversation::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // The shop's own connection (route model binding is not used: the id comes from the picker).
            'connection_id' => ['required', 'integer'],
            'conversation_id' => ['required', 'string', 'max:255'],
            // Imported from the order form: go on to the order, filled in from the chat.
            'then' => ['nullable', Rule::in(['order'])],
        ];
    }
}
