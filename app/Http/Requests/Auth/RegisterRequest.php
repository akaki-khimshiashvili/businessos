<?php

namespace App\Http\Requests\Auth;

use App\Enums\AppointmentKind;
use App\Enums\BusinessType;
use App\Enums\Currency;
use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Support\Countries;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeContactFields(country: $this->selectedCountry());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /* An online shop (the default) or an AI responder: clinics are not offered at sign-up for now. */
            'business_type' => ['nullable', Rule::enum(BusinessType::class)->only(BusinessType::signupChoices())],
            /* What an appointments business does: picked at sign-up, other when missing. */
            'appointment_kind' => [Rule::requiredIf(fn (): bool => $this->input('business_type') === BusinessType::Appointments->value), 'nullable', Rule::in(array_map(fn (AppointmentKind $kind): string => $kind->value, AppointmentKind::choices()))],
            'name' => ['required', 'string', new NoMarkup, 'max:120'],
            'shop_name' => ['required', 'string', new NoMarkup, 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'country' => ['required', 'string', Rule::in(Countries::codes())],
            'currency' => ['nullable', 'string', Rule::in(array_map(fn (Currency $currency): string => $currency->value, Currency::forCountry($this->selectedCountry())))],
            'phone' => ['nullable', 'string', new MobileNumber($this->selectedCountry()), Rule::unique('users', 'phone')],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            // The Terms and the Privacy Policy (the version is recorded with the account).
            'terms' => ['accepted'],
        ];
    }

    /**
     * The chosen country, Georgia when missing or unknown (the country rule reports it).
     */
    private function selectedCountry(): string
    {
        $country = strtoupper((string) $this->input('country'));

        return Countries::exists($country) ? $country : Countries::GEORGIA;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'appointment_kind.required' => __('Choose what you do.'),
            'terms.accepted' => __('Please accept the Terms and the Privacy Policy.'),
        ];
    }
}
