<?php

namespace App\Http\Requests\Clinic;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Http\Requests\Team\UpdateMemberPermissionsRequest;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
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

        return $doctor instanceof Doctor && ($this->user()?->can('manageLogin', $doctor) ?? false);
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
            'channel' => ['required', 'in:email'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            ...UpdateMemberPermissionsRequest::permissionRules(required: false),
        ];
    }

    /**
     * The doctor's switches chosen when inviting (their own visits, handing over, chats); null keeps the defaults.
     *
     * @return array<string, bool>|null
     */
    public function permissions(): ?array
    {
        return $this->filled('permissions') ? StaffPermission::resolve($this->input('permissions'), ShopRole::Doctor) : null;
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

                $existing = User::query()->where('email', $this->input('email'))->first();

                if ($this->route('doctor')->user_id !== null) {
                    $validator->errors()->add('email', Terms::current()->t('This doctor already has a login.'));
                } elseif ($existing !== null && $existing->memberships()->where('shop_id', app(CurrentShop::class)->id())->exists()) {
                    $validator->errors()->add('email', __('This person is already on your team.'));
                }
            },
        ];
    }
}
