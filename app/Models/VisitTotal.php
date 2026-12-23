<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Services\Booking\VisitHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day's numbers of visits that were deleted (see VisitHistory): no names, phones or notes. A day may have several
 * rows of the same kind; they are always summed.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $basis VISIT or BOOKING
 * @property Carbon $date On the business's own clock
 * @property int|null $doctor_id
 * @property string|null $label The service (VISIT) or the source (BOOKING)
 * @property int $visits VISIT: completed ones; BOOKING: all made that day
 * @property int $priced Completed visits that had a price
 * @property int $income Minor units; BOOKING: the price of those not cancelled
 * @property int $no_shows
 * @property int $no_show_loss
 * @property int $cancelled
 *
 * @see VisitHistory
 */
class VisitTotal extends Model
{
    use BelongsToShop;

    public const VISIT = 'visit';

    public const BOOKING = 'booking';

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
