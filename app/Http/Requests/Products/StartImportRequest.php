<?php

namespace App\Http\Requests\Products;

use App\Enums\ImportStatus;
use App\Models\ProductImport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The chosen column for each product field (column index, or null to skip the field).
 */
class StartImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $import = $this->route('import');

        return $import instanceof ProductImport && ($this->user()?->can('update', $import) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $import = $this->route('import');
        $maxColumn = $import instanceof ProductImport ? max(0, count($import->headers) - 1) : 0;

        $rules = ['mapping' => ['required', 'array']];

        foreach (ProductImport::FIELDS as $field) {
            $rules["mapping.{$field}"] = [$field === 'name' ? 'required' : 'nullable', 'integer', 'min:0', "max:{$maxColumn}"];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mapping.name.required' => __('Choose the column with product names.'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $import = $this->route('import');

                if ($import instanceof ProductImport && $import->status !== ImportStatus::Uploaded) {
                    $validator->errors()->add('mapping', __('This import has already started.'));
                }
            },
        ];
    }

    /**
     * @return array<string, int|null>
     */
    public function mapping(): array
    {
        $mapping = [];

        foreach (ProductImport::FIELDS as $field) {
            $value = $this->input("mapping.{$field}");
            $mapping[$field] = $value === null || $value === '' ? null : (int) $value;
        }

        return $mapping;
    }
}
