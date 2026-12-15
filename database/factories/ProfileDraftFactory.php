<?php

namespace Database\Factories;

use App\Models\ProfileDraft;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProfileDraft>
 */
class ProfileDraftFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory()->responder(),
            'status' => ProfileDraft::READY,
            'sources' => [['provider' => 'instagram', 'name' => 'Glow Studio', 'posts' => 12]],
            'data' => [
                'summary' => 'სილამაზის სტუდია თბილისში.',
                'city' => 'თბილისი',
                'address' => 'რუსთაველის 10',
                'phone' => '+995 555 12 34 56',
                'services' => [['name' => 'მანიკური', 'category' => 'ფრჩხილები', 'price' => 35.0, 'price_from' => false, 'description' => null]],
                'knowledge' => [['title' => 'სამუშაო საათები', 'body' => 'ორშაბათი-შაბათი 10:00-20:00']],
                'faq' => [['question' => 'საჭიროა წინასწარი ჩაწერა?', 'answer' => 'დიახ, გვწერეთ ჩატში.']],
                'ai_intro' => 'გამარჯობა! რით შემიძლია დაგეხმაროთ?',
            ],
            'error' => null,
        ];
    }

    public function failed(string $error = 'Could not read.'): static
    {
        return $this->state(fn (): array => ['status' => ProfileDraft::FAILED, 'data' => null, 'error' => $error]);
    }
}
