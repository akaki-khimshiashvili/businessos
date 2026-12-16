<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Support\Tenancy\CurrentShop;
use Database\Factories\ProfileDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the AI drafted for a clinic or AI responder from its connected Instagram / Facebook account. The owner reviews
 * and edits it; nothing reaches the business until they save. One per shop: reading again replaces it.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $status reading, ready, failed, applied or dismissed
 * @property list<array{provider: string, name: string|null, posts: int}>|null $sources
 * @property array<string, mixed>|null $data See BusinessProfileDrafter
 * @property string|null $error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'status', 'sources', 'data', 'error'])]
class ProfileDraft extends Model
{
    /** @use HasFactory<ProfileDraftFactory> */
    use BelongsToShop, HasFactory;

    public const READING = 'reading';

    public const READY = 'ready';

    public const FAILED = 'failed';

    public const APPLIED = 'applied';

    public const DISMISSED = 'dismissed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['sources' => 'array', 'data' => 'array'];
    }

    /**
     * The draft of the current shop, if any.
     */
    public static function current(): ?self
    {
        return self::query()->first();
    }

    /**
     * Starts over for the current shop: the old draft (whatever its state) is replaced by an empty one that is being read.
     */
    public static function begin(): self
    {
        $draft = self::query()->updateOrCreate([], ['status' => self::READING, 'sources' => null, 'data' => null, 'error' => null]);

        // A draft that was already "reading" has no changed attributes, but the new read starts now.
        if (! $draft->wasRecentlyCreated && ! $draft->wasChanged()) {
            $draft->touch();
        }

        return $draft;
    }

    /**
     * What the Services and Knowledge pages need for their "your draft is ready" banner: only the owner, only a draft
     * that waits for review.
     *
     * @return array{status: string}|null
     */
    public static function bannerFor(?User $user): ?array
    {
        $shop = app(CurrentShop::class)->get();

        if ($user === null || $shop === null || $shop->isShop() || ! $user->can('update', $shop)) {
            return null;
        }

        $draft = self::current();

        return $draft?->status === self::READY ? ['status' => self::READY] : null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::READING, self::READY, self::FAILED], true);
    }
}
