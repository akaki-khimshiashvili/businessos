<?php

namespace App\Models;

use App\Enums\PaymentType;
use App\Enums\ShopRole;
use App\Enums\ShopType;
use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $city
 * @property array<string, mixed>|null $settings
 * @property int $order_seq
 */
#[Fillable(['name', 'phone', 'address', 'city', 'settings'])]
class Shop extends Model
{
    /** @use HasFactory<ShopFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'order_seq' => 'integer',
        ];
    }

    /**
     * @return HasMany<ShopMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(ShopMember::class);
    }

    /**
     * People to notify: every member, or only those with the given role, optionally leaving one person out.
     *
     * @return Collection<int, User>
     */
    public function recipients(?ShopRole $role = null, ?int $exceptUserId = null): Collection
    {
        return User::query()
            ->whereHas('memberships', fn (Builder $query) => $query
                ->where('shop_id', $this->id)
                ->when($role !== null, fn (Builder $query) => $query->where('role', $role)))
            ->when($exceptUserId !== null, fn (Builder $query) => $query->whereKeyNot($exceptUserId))
            ->get();
    }

    public function addMember(User $user, ShopRole $role): ShopMember
    {
        return $this->members()->firstOrCreate(['user_id' => $user->id], ['role' => $role]);
    }

    /**
     * What the shop sells: detected from its products (see ShopTypeDetector) unless the owner picked it;
     * "something else" while the catalog is empty or mixed.
     */
    public function type(): ShopType
    {
        return ShopType::tryFrom((string) ($this->settings['type'] ?? '')) ?? ShopType::Other;
    }

    /**
     * Whether the AI assistant answers buyers in imported chats (the owner's switch on Connected accounts; off by default).
     */
    public function aiRepliesEnabled(): bool
    {
        return ($this->settings['ai_replies'] ?? false) === true;
    }

    /**
     * How buyers may pay, as the owner set it (the AI assistant offers exactly these). Shops that never chose get cash on
     * delivery, plus bank transfer when they gave bank details.
     *
     * @return list<PaymentType>
     */
    public function paymentMethods(): array
    {
        $chosen = array_values(array_filter(array_map(
            fn (mixed $value): ?PaymentType => is_string($value) ? PaymentType::tryFrom($value) : null,
            (array) ($this->settings['payment_methods'] ?? []),
        )));

        if ($chosen !== []) {
            return $chosen;
        }

        return $this->paymentDetails() !== null ? [PaymentType::BankTransfer, PaymentType::Cod] : [PaymentType::Cod];
    }

    /**
     * Bank accounts buyers transfer to, as the owner typed them.
     */
    public function paymentDetails(): ?string
    {
        $details = trim((string) ($this->settings['payment_details'] ?? ''));

        return $details !== '' ? $details : null;
    }

    /**
     * The shop's online payment link (e.g. a bank's pay page), if it has one.
     */
    public function paymentLink(): ?string
    {
        $link = trim((string) ($this->settings['payment_link'] ?? ''));

        return $link !== '' ? $link : null;
    }

    /**
     * The assistant's first message to a buyer, as the owner wrote it; null uses the built-in introduction.
     */
    public function assistantIntro(): ?string
    {
        $intro = trim((string) ($this->settings['ai_intro'] ?? ''));

        return $intro !== '' ? $intro : null;
    }

    /**
     * Whether the owner overrode the detected type by picking one themselves.
     */
    public function hasManualType(): bool
    {
        return ($this->settings['type_manual'] ?? false) === true;
    }

    /**
     * What a product's two options are called in this shop ("Size" and "Color", "Volume" and "Shade", or the owner's own words),
     * in the given language. Names the owner typed are used as typed.
     *
     * @return array{0: string, 1: string}
     */
    public function optionLabels(?string $locale = null): array
    {
        $custom = $this->settings['option_labels'] ?? [];
        [$first, $second] = $this->type()->optionLabels();

        return [
            is_string($custom[0] ?? null) && trim($custom[0]) !== '' ? trim($custom[0]) : __($first, [], $locale),
            is_string($custom[1] ?? null) && trim($custom[1]) !== '' ? trim($custom[1]) : __($second, [], $locale),
        ];
    }
}
