<?php

namespace App\Models;

use App\Enums\TimeOffReason;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\TimeOffFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A doctor away, or (without a doctor) the whole clinic closed.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $doctor_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property TimeOffReason $reason
 * @property string|null $note
 * @property int|null $created_by
 */
#[Fillable(['shop_id', 'doctor_id', 'starts_at', 'ends_at', 'reason', 'note', 'created_by'])]
class TimeOff extends Model
{
    /** @use HasFactory<TimeOffFactory> */
    use BelongsToShop, HasFactory;

    protected $table = 'time_off';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'doctor_id' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'reason' => TimeOffReason::class,
        ];
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
