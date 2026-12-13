<?php

namespace App\Http\Requests\Clinic;

use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Models\Doctor;
use App\Models\User;
use App\Rules\MobileNumber;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * "Give login" on a doctor. Doctor logins do not use the plan's team seats.
 */
class InviteDoctorRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof Doctor && ($this->user()?->can('update', $doctor) ?? false);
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
        return [
            'channel' => ['required', 'in:email,phone'],
            'email' => ['required_if:channel,email', 'nullable', 'string', 'email:rfc', 'max:255'],
            'phone' => ['required_if:channel,phone', 'nullable', 'string', new MobileNumber],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $field = $this->input('channel') === 'email' ? 'email' : 'phone';
                $existing = User::query()->where($field, $this->input($field))->first();

                if ($this->route('doctor')->user_id !== null) {
                    $validator->errors()->add($field, __('This doctor already has a login.'));
                } elseif ($existing !== null && $existing->memberships()->where('shop_id', app(CurrentShop::class)->id())->exists()) {
                    $validator->errors()->add($field, __('This person is already on your team.'));
                }
            },
        ];
    }
}
