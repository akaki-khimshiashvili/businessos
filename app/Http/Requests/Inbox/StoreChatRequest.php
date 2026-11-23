<?php

namespace App\Http\Requests\Inbox;

use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreChatRequest extends FormRequest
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
            'channel' => ['required', Rule::enum(OrderChannel::class)->only([OrderChannel::Instagram, OrderChannel::Facebook, OrderChannel::Whatsapp, OrderChannel::Other])],
            'transcript' => ['required', 'string', 'min:3', 'max:20000'],
            // Pasted from the order form: go back to it, filled in from the chat.
            'then' => ['nullable', Rule::in(['order'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'transcript.required' => __('Paste the chat first.'),
            'transcript.max' => __('This chat is too long. Paste only the part about this order.'),
        ];
    }
}
