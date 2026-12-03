<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One ad's results on one day, as Meta reports them.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $ad_id
 * @property Carbon $date
 * @property int $spend Minor units of the ad account's currency
 * @property int $impressions
 * @property int $reach
 * @property int $clicks
 * @property int $engagements Likes, comments, shares, saves and other taps
 * @property int $messages Conversations started from the ad
 * @property int $purchases
 * @property int $purchase_value
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'ad_id', 'date', 'spend', 'impressions', 'reach', 'clicks', 'engagements', 'messages', 'purchases', 'purchase_value'])]
class AdInsight extends Model
{
    use BelongsToShop;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /**
     * @return BelongsTo<Ad, $this>
     */
    public function ad(): BelongsTo
    {
        return $this->belongsTo(Ad::class);
    }
}
