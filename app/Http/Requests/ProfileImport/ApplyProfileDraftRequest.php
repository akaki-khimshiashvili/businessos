<?php

namespace App\Http\Requests\ProfileImport;

use App\Models\KnowledgeEntry;
use App\Rules\NoMarkup;
use App\Services\Profile\BusinessProfileDrafter;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The owner's reviewed and edited draft. Only items still ticked are validated and saved. Owner only (the controller
 * authorizes).
 */
class ApplyProfileDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', app(CurrentShop::class)->get()) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $ticked = fn (mixed $items): array => array_values(array_filter(is_array($items) ? $items : [], fn (mixed $item): bool => is_array($item) && filter_var($item['include'] ?? false, FILTER_VALIDATE_BOOLEAN)));

        $isResponder = app(CurrentShop::class)->get()?->isResponder() ?? false;

        if ($isResponder) {
            // An AI responder has no services: anything sent as one is saved as knowledge.
            $this->merge([
                'services' => [],
                'knowledge' => [
                    ...BusinessProfileDrafter::withServicesAsKnowledge($ticked($this->input('services')), []),
                    ...$ticked($this->input('knowledge')),
                ],
                'faq' => $ticked($this->input('faq')),
            ]);

            return;
        }

        $services = array_map(function (array $service): array {
            $price = $service['price'] ?? null;

            if (is_string($price) || is_numeric($price)) {
                $service['price'] = trim((string) $price) === '' ? null : (Money::parse((string) $price) ?? $price);
            }

            return $service;
        }, $ticked($this->input('services')));

        $this->merge([
            'services' => $services,
            'knowledge' => $ticked($this->input('knowledge')),
            'faq' => $ticked($this->input('faq')),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'summary_include' => ['boolean'],
            'summary' => ['nullable', 'string', 'max:'.KnowledgeEntry::MAX_BODY_CHARS],
            'contact_include' => ['boolean'],
            'city' => ['nullable', 'string', new NoMarkup, 'max:100'],
            'address' => ['nullable', 'string', new NoMarkup, 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'ai_intro_include' => ['boolean'],
            'ai_intro' => ['nullable', 'string', 'max:600'],
            'services' => ['array', 'max:30'],
            'services.*.name' => ['required', 'string', new NoMarkup, 'max:160'],
            'services.*.category' => ['nullable', 'string', new NoMarkup, 'max:60'],
            'services.*.description' => ['nullable', 'string', 'max:1000'],
            'services.*.price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'services.*.price_from' => ['boolean'],
            'knowledge' => ['array', 'max:'.(app(CurrentShop::class)->get()?->isResponder() ? BusinessProfileDrafter::MAX_SERVICES + BusinessProfileDrafter::MAX_KNOWLEDGE : BusinessProfileDrafter::MAX_KNOWLEDGE)],
            'knowledge.*.title' => ['required', 'string', new NoMarkup, 'max:'.KnowledgeEntry::MAX_TITLE_CHARS],
            'knowledge.*.body' => ['required', 'string', 'max:'.KnowledgeEntry::MAX_BODY_CHARS],
            'faq' => ['array', 'max:10'],
            'faq.*.question' => ['required', 'string', new NoMarkup, 'max:200'],
            'faq.*.answer' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'services.*.name.required' => __('Write the name of the service.'),
            'services.*.price.integer' => __('Enter a price like 25 or 25.50.'),
            'knowledge.*.title.required' => __('Write a title.'),
            'knowledge.*.body.required' => __('Write the text.'),
            'faq.*.question.required' => __('Write the question.'),
            'faq.*.answer.required' => __('Write the answer.'),
        ];
    }
}
