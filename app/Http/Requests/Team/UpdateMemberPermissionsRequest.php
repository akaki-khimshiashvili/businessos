<?php

namespace App\Http\Requests\Team;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Models\ShopMember;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The owner's switches for one staff member: every permission on or off.
 */
class UpdateMemberPermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $member = $this->route('member');

        return $member instanceof ShopMember && ($this->user()?->can('update', $member) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::permissionRules(required: true);
    }

    /**
     * Rules for a permissions map: a boolean per known permission.
     *
     * @return array<string, array<int, string>>
     */
    public static function permissionRules(bool $required): array
    {
        $rules = ['permissions' => [$required ? 'required' : 'nullable', 'array:'.implode(',', array_column(StaffPermission::cases(), 'value'))]];

        foreach (StaffPermission::cases() as $permission) {
            $rules['permissions.'.$permission->value] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    /**
     * The chosen switches, every permission included.
     *
     * @return array<string, bool>
     */
    public function permissions(): array
    {
        $member = $this->route('member');

        return StaffPermission::resolve($this->input('permissions'), $member instanceof ShopMember ? $member->role : ShopRole::Staff);
    }
}
