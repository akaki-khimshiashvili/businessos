<?php

namespace App\Http\Requests\Settings;

use App\Models\Shop;
use App\Rules\NoMarkup;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AnswerAssistantQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null && ($this->user()?->can('update', $shop) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', new NoMarkup, 'max:200'],
            'answer' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => __('Write the question.'),
            'answer.required' => __('Write the answer.'),
        ];
    }

    /**
     * The new pair must fit among the common questions: nothing of it may be cut off later.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $shop = app(CurrentShop::class)->get();

            if ($shop === null || $validator->errors()->isNotEmpty()) {
                return;
            }

            $items = $shop->faqItems();

            if (count($items) >= $shop->faqMaxItems()) {
                $validator->errors()->add('answer', __('Common questions are full. Remove one below and save, then add this answer.'));
            } elseif (Shop::faqLength([...$items, $this->faqItem()]) > $shop->faqMaxChars()) {
                $validator->errors()->add('answer', __('All questions and answers together can be up to :count characters.', ['count' => $shop->faqMaxChars()]));
            }
        }];
    }

    /**
     * @return array{question: string, answer: string}
     */
    public function faqItem(): array
    {
        return ['question' => (string) $this->input('question'), 'answer' => (string) $this->input('answer')];
    }
}
