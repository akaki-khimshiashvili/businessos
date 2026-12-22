<?php

namespace App\Http\Requests\Inbox;

use App\Rules\NoMarkup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A saved reply: a short name for the list and the text that goes into the reply box. Who may save it is the policy's call.
 */
class SaveSavedReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', new NoMarkup, 'max:60'],
            'body' => ['required', 'string', 'max:1000'],
        ];
    }
}
