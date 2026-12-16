<?php

namespace App\Http\Requests\Team;

use App\Enums\StaffPermission;
use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Models\Invite;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreInviteRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Invite::class) ?? false;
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

                    return;
                }

                // The plan sets how many people may join besides the owner; open invites count, as each takes a seat.
                $shop = app(CurrentShop::class)->get();

                if (! $shop->hasFreeTeamSeat()) {
                    $validator->errors()->add('email', __(':plan allows :count people besides you. Choose a bigger plan to invite more.', [
                        'plan' => __($shop->plan()->label()),
                        'count' => (int) $shop->teamSeats(),
                    ]));
                }
            },
        ];
    }

    public function contactEmail(): string
    {
        return $this->string('email')->toString();
    }

    /**
     * The access chosen when inviting; null keeps the defaults.
     *
     * @return array<string, bool>|null
     */
    public function permissions(): ?array
    {
        return $this->filled('permissions') ? StaffPermission::resolve($this->input('permissions')) : null;
    }
}
