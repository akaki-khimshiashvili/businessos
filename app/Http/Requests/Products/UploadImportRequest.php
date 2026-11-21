<?php

namespace App\Http\Requests\Products;

use App\Models\ProductImport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ProductImport::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Browsers report CSV with many MIME types, so the extension is what we trust here; the reader validates the content.
            'file' => ['required', 'file', 'extensions:csv,xlsx,ods,txt', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.extensions' => __('Upload an Excel (.xlsx), .ods or .csv file.'),
        ];
    }

    public function spreadsheet(): UploadedFile
    {
        /** @var UploadedFile $file */
        $file = $this->file('file');

        return $file;
    }
}
