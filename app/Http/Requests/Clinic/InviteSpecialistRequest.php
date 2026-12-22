<?php

namespace App\Http\Requests\Clinic;

use App\Models\Doctor;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Validation\Validator;

/**
 * "Invite a specialist": a new person who becomes a specialist, with their own login and calendar, once they accept.
 * Specialists use the plan's doctor seats, not its team seats.
 */
class InviteSpecialistRequest extends InviteDoctorRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Doctor::class) ?? false;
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

                if ($existing !== null && $existing->memberships()->where('shop_id', app(CurrentShop::class)->id())->exists()) {
                    $validator->errors()->add('email', __('This person is already on your team.'));
                }
            },
        ];
    }
}
