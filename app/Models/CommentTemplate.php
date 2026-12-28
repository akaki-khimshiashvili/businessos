<?php

namespace App\Models;

use App\Enums\CommentTopic;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\CommentTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A ready answer to comments under the shop's posts, sent to the commenter as a direct message (see CommentReplies).
 *
 * @property int $id
 * @property int $shop_id
 * @property string $title Name in the owner's list ("Price", "Karat and material")
 * @property CommentTopic|null $topic What the app recognises by itself; null: only the owner's words
 * @property list<string> $keywords The owner's own words that also call for this answer ("+", "925")
 * @property string $body The message, with {price}-like details filled in when it is sent (see CommentTemplateText)
 * @property bool $is_enabled
 * @property int $position
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'title', 'topic', 'keywords', 'body', 'is_enabled', 'position'])]
class CommentTemplate extends Model
{
    /** @use HasFactory<CommentTemplateFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'topic' => CommentTopic::class,
            'keywords' => 'array',
            'is_enabled' => 'boolean',
            'position' => 'integer',
        ];
    }
}
