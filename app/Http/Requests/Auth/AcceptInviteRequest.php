<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Signed-in users accept with one tap; guests create their account in the same step.
 */
class AcceptInviteRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeContactFields();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->user() !== null) {
            return [];
        }

        return [
            'name' => ['required', 'string', new NoMarkup, 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', new MobileNumber, Rule::unique('users', 'phone')],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            // The Terms and the Privacy Policy (the version is recorded with the account).
            'terms' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => __('An account with this email already exists. Log in to accept the invite.'),
            'phone.unique' => __('An account with this phone already exists. Log in to accept the invite.'),
            'terms.accepted' => __('Please accept the Terms and the Privacy Policy.'),
        ];
    }
}
