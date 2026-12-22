<?php

namespace App\Http\Requests\Clinic;

use App\Models\Doctor;
use App\Rules\NoMarkup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What patients and the AI assistant may be told about a doctor: bio, languages, experience, photo and whether they are on
 * the booking page. Nothing else of the doctor passes through here.
 */
class SaveDoctorProfileRequest extends FormRequest
{
    public const MAX_LANGUAGES = 6;

    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof Doctor && ($this->user()?->can('manageProfile', $doctor) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $languages = $this->input('languages');

        if (is_array($languages)) {
            $this->merge(['languages' => array_values(array_unique(array_filter(
                array_map(fn (mixed $language): mixed => is_string($language) ? mb_strtolower(trim($language)) : $language, $languages),
                fn (mixed $language): bool => $language !== '' && $language !== null,
            )))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'bio' => ['nullable', 'string', 'max:1500'],
            'languages' => ['nullable', 'array', 'max:'.self::MAX_LANGUAGES],
            'languages.*' => ['string', new NoMarkup, 'min:2', 'max:30'],
            'experience_years' => ['nullable', 'integer', 'min:0', 'max:70'],
            'show_on_booking_page' => ['boolean'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_photo' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo.max' => __('The photo can be at most 2 MB.'),
            'photo.mimes' => __('Use a JPG, PNG or WebP photo.'),
            'photo.file' => __('Use a JPG, PNG or WebP photo.'),
            'languages.max' => __('Pick at most :count languages.', ['count' => self::MAX_LANGUAGES]),
            'bio.max' => __('The text can be at most 1500 characters.'),
        ];
    }

    /**
     * The profile columns as saved (the photo is handled by the controller).
     *
     * @return array<string, mixed>
     */
    public function profileAttributes(): array
    {
        $bio = $this->input('bio');

        return [
            'bio' => is_string($bio) && trim($bio) !== '' ? trim($bio) : null,
            'languages' => $this->input('languages') === null || $this->input('languages') === [] ? null : array_values((array) $this->validated('languages')),
            'experience_years' => $this->filled('experience_years') ? $this->integer('experience_years') : null,
            'show_on_booking_page' => $this->boolean('show_on_booking_page', true),
        ];
    }
}
