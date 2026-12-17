<?php

namespace App\Models;

use Database\Factories\SavedCardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The card a shop's plan is renewed from (one per shop). Only Flitt's token and the masked number are kept. Not
 * tenant-scoped, like Subscription.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $token
 * @property string|null $mask
 * @property string|null $type
 */
#[Fillable(['shop_id', 'token', 'mask', 'type'])]
#[Hidden(['token'])]
class SavedCard extends Model
{
    /** @use HasFactory<SavedCardFactory> */
    use HasFactory;

    /**
     * Card names as people know them, for Flitt's card_type values.
     */
    private const BRANDS = ['VISA' => 'Visa', 'MASTERCARD' => 'Mastercard', 'AMERICAN EXPRESS' => 'American Express', 'HUMO' => 'Humo', 'UZCARD' => 'UzCard'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['token' => 'encrypted'];
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function brand(): ?string
    {
        $type = trim((string) $this->type);

        return $type === '' ? null : (self::BRANDS[strtoupper($type)] ?? $type);
    }

    public function lastFour(): ?string
    {
        return preg_match('/(\d{4})$/', (string) $this->mask, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * The card as the app shows it: "Visa •••• 1111".
     */
    public function label(): string
    {
        $lastFour = $this->lastFour();

        return trim(($this->brand() ?? '').($lastFour !== null ? ' •••• '.$lastFour : ''));
    }
}
