<?php

namespace App\Http\Requests\Posts;

use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\Product;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A new post: the caption, its photos (uploaded and/or the product's own), the accounts it goes to, and when.
 */
class StorePostRequest extends FormRequest
{
    /** Instagram's and Facebook's own scheduling window; a post further away is easy to forget. */
    public const MAX_DAYS_AHEAD = 60;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Post::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $shopId = app(CurrentShop::class)->id();

        return [
            'caption' => ['required', 'string', 'max:'.Post::MAX_CAPTION],
            'photos' => ['nullable', 'array', 'max:'.Post::MAX_PHOTOS],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('shop_id', $shopId)],
            'use_product_photo' => ['boolean'],
            'accounts' => ['required', 'array', 'min:1'],
            'accounts.*' => ['integer', 'distinct', Rule::exists('channel_connections', 'id')->where('shop_id', $shopId)],
            'when' => ['required', Rule::in(['now', 'later'])],
            'scheduled_at' => ['nullable', 'required_if:when,later', 'date'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Instagram refuses a post with more than 5 hashtags.
            if (preg_match_all('/(^|\s)#[\p{L}\p{N}_]+/u', (string) $this->input('caption')) > Post::MAX_HASHTAGS) {
                $validator->errors()->add('caption', __('Use at most :count hashtags: Instagram does not allow more.', ['count' => Post::MAX_HASHTAGS]));
            }

            $at = $this->scheduledAt();

            if ($this->input('when') === 'later' && ($at === null || $at->lt(now()->addMinutes(5)) || $at->gt(now()->addDays(self::MAX_DAYS_AHEAD)))) {
                $validator->errors()->add('scheduled_at', __('Pick a time at least 5 minutes from now and within :days days.', ['days' => self::MAX_DAYS_AHEAD]));
            }

            $photos = count($this->file('photos', [])) + ($this->boolean('use_product_photo') && $this->product()?->image_path !== null ? 1 : 0);

            if ($photos > Post::MAX_PHOTOS) {
                $validator->errors()->add('photos', __('At most :count photos in one post.', ['count' => Post::MAX_PHOTOS]));
            }

            if ($this->accounts()->contains(fn (ChannelConnection $connection): bool => ! $connection->isActive())) {
                $validator->errors()->add('accounts', __('One of the accounts is not connected right now. Connect it again on Connected accounts.'));
            }
        }];
    }

    public function product(): ?Product
    {
        $id = $this->validated('product_id');

        return $id !== null ? Product::query()->find((int) $id) : null;
    }

    /**
     * @return Collection<int, ChannelConnection>
     */
    public function accounts(): Collection
    {
        return ChannelConnection::query()->whereIn('id', array_map('intval', (array) $this->input('accounts', [])))->get();
    }

    /**
     * When to publish, in the app's timezone (Tbilisi); null for right away.
     */
    public function scheduledAt(): ?Carbon
    {
        $value = $this->input('scheduled_at');

        return $this->input('when') === 'later' && is_string($value) && $value !== '' ? Carbon::parse($value, config('app.timezone')) : null;
    }
}
