<?php

namespace App\Models;

use Database\Factories\DoctorDateHourFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Part of a doctor's working hours, on the clinic's clock. Reached only through its (shop-scoped) doctor.
 *
 * @property int $id
 * @property int $doctor_id
 * @property Carbon $date
 * @property string $starts_at "HH:MM"
 * @property string $ends_at "HH:MM"
 */
#[Fillable(['doctor_id', 'date', 'starts_at', 'ends_at'])]
class DoctorDateHour extends Model
{
    /** @use HasFactory<DoctorDateHourFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'doctor_date_hours';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
