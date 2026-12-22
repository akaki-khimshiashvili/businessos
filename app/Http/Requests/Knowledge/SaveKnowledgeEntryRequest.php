<?php

namespace App\Http\Requests\Knowledge;

use App\Models\KnowledgeEntry;
use App\Rules\NoMarkup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create or change something the assistant should know, within the clinic's limits (number of entries, active text).
 */
class SaveKnowledgeEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $entry = $this->route('entry');

        return $entry instanceof KnowledgeEntry
            ? ($this->user()?->can('update', $entry) ?? false)
            : ($this->user()?->can('create', KnowledgeEntry::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        // A line break counts as one character, however the browser sends it.
        if (is_string($this->input('body'))) {
            $this->merge(['body' => str_replace("\r\n", "\n", $this->input('body'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', new NoMarkup, 'max:'.KnowledgeEntry::MAX_TITLE_CHARS],
            'body' => ['required', 'string', 'max:'.KnowledgeEntry::MAX_BODY_CHARS],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $entry = $this->route('entry');
            $entryId = $entry instanceof KnowledgeEntry ? $entry->id : null;

            if ($entryId === null && KnowledgeEntry::query()->count() >= KnowledgeEntry::MAX_ENTRIES) {
                $validator->errors()->add('title', __('You can keep up to :count entries. Delete one to add another.', ['count' => KnowledgeEntry::MAX_ENTRIES]));
            }

            if ($this->boolean('is_active', true) && KnowledgeEntry::activeCharacters($entryId) + mb_strlen(trim((string) $this->input('body'))) > KnowledgeEntry::MAX_ACTIVE_CHARS) {
                $validator->errors()->add('body', __('All active entries together can be up to :count characters. Shorten or switch off some.', ['count' => KnowledgeEntry::MAX_ACTIVE_CHARS]));
            }
        }];
    }

    /**
     * @return array{title: string, body: string, is_active: bool}
     */
    public function entryAttributes(): array
    {
        return [
            'title' => trim((string) $this->validated('title')),
            'body' => trim((string) $this->validated('body')),
            'is_active' => $this->boolean('is_active', true),
        ];
    }
}
