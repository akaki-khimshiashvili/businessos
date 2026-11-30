<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\SavedReplyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One of the team's ready answers, put into the chat reply box with a tap.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $title Short name shown in the list ("Sunday", "Delivery times")
 * @property string $body The text that goes into the reply box
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'title', 'body'])]
class SavedReply extends Model
{
    /** @use HasFactory<SavedReplyFactory> */
    use BelongsToShop, HasFactory;
}
