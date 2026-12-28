<?php

namespace App\Http\Requests;

use App\Models\CommentTemplate;
use App\Rules\NoMarkup;
use App\Services\Comments\CommentTemplateText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A ready answer to comments: its name, the owner's own words that call for it, and the message. Who may save it is the
 * controller's call.
 */
class SaveCommentTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $template = $this->route('commentTemplate');

        return [
            'title' => ['required', 'string', new NoMarkup, 'max:60'],
            // One the app does not recognise by itself needs words to look for.
            'keywords' => [$template instanceof CommentTemplate && $template->topic !== null ? 'present' : 'required', 'array', 'max:30'],
            'keywords.*' => ['required', 'string', new NoMarkup, 'max:40'],
            'body' => ['required', 'string', 'max:700', $this->knownDetails(...)],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['keywords.required' => __('Add at least one word to look for in comments.')];
    }

    /**
     * @return array{title: string, keywords: list<string>, body: string, is_enabled: bool}
     */
    public function cleaned(): array
    {
        return [
            'title' => trim((string) $this->validated('title')),
            'keywords' => array_values(array_unique(array_map(fn (string $word): string => mb_strtolower(trim($word)), $this->validated('keywords')))),
            'body' => trim((string) $this->validated('body')),
            'is_enabled' => (bool) $this->validated('is_enabled'),
        ];
    }

    private function knownDetails(string $attribute, mixed $value, Closure $fail): void
    {
        $unknown = CommentTemplateText::unknown((string) $value);

        if ($unknown !== []) {
            $fail(__('There is no detail called {:name}. Pick one from the list.', ['name' => $unknown[0]]));
        }
    }
}
