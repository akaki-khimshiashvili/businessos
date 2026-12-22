<?php

namespace App\Http\Requests\Customers;

use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Models\Customer;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveCustomerRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        $customer = $this->route('customer');

        return $customer instanceof Customer
            ? ($this->user()?->can('update', $customer) ?? false)
            : ($this->user()?->can('create', Customer::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeContactFields([]);

        $handle = $this->input('instagram_handle');

        if (is_string($handle)) {
            $this->merge(['instagram_handle' => ltrim(trim($handle), '@') ?: null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $customer = $this->route('customer');

        return [
            'name' => ['required', 'string', new NoMarkup, 'max:120'],
            'phone' => [
                'nullable', 'string', new MobileNumber,
                Rule::unique('customers', 'phone')
                    ->where('shop_id', app(CurrentShop::class)->id())
                    ->ignore($customer instanceof Customer ? $customer->id : null),
            ],
            'instagram_handle' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._]+$/'],
            'facebook_id' => ['nullable', 'string', 'max:64'],
            'city' => ['nullable', 'string', new NoMarkup, 'max:80'],
            'address' => ['nullable', 'string', new NoMarkup, 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => __('A customer with this phone already exists.'),
            'instagram_handle.regex' => __('Use letters, numbers, dots and underscores only.'),
        ];
    }
}
