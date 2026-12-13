<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\KnowledgeEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something a clinic wants the AI assistant to know, in its own words.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $title
 * @property string $body
 * @property bool $is_active Only active entries reach the assistant
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'title', 'body', 'is_active'])]
class KnowledgeEntry extends Model
{
    /** @use HasFactory<KnowledgeEntryFactory> */
    use BelongsToShop, HasFactory;

    public const MAX_ENTRIES = 50;

    public const MAX_TITLE_CHARS = 120;

    public const MAX_BODY_CHARS = 3000;

    /** All active texts together: they travel to the assistant with every reply. */
    public const MAX_ACTIVE_CHARS = 20000;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * Characters of the current clinic's active entries, leaving one entry out (the one being changed).
     */
    public static function activeCharacters(?int $exceptId = null): int
    {
        return (int) self::query()->where('is_active', true)->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))->pluck('body')->sum(fn (string $body): int => mb_strlen($body));
    }
}
