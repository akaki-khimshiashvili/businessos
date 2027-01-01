<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Services\Booking\VisitHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A service a clinic's patient had: the line kept when the visit itself is deleted (see VisitHistory), so a doctor knows
 * what was done and when. Never a note, a price, a phone number or the time of day.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $customer_id
 * @property int|null $doctor_id
 * @property Carbon $date On the clinic's own clock
 * @property string|null $service_name Null when the visit had no service chosen
 * @property string|null $patient_name Only when it was for someone else, booked with this person's phone
 *
 * @see VisitHistory
 */
class ServiceRecord extends Model
{
    use BelongsToShop;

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

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
