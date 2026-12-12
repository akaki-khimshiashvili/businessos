<?php

namespace App\Models;

use Database\Factories\SupportMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message in a support request after the first one (which is the request itself). Reached only through its request,
 * which is scoped to the shop.
 *
 * @property int $id
 * @property int $support_request_id
 * @property int|null $user_id
 * @property bool $from_admin
 * @property string|null $admin_email
 * @property string $body
 * @property Carbon $created_at
 */
#[Fillable(['support_request_id', 'user_id', 'from_admin', 'admin_email', 'body'])]
class SupportMessage extends Model
{
    /** @use HasFactory<SupportMessageFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['from_admin' => 'boolean'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
