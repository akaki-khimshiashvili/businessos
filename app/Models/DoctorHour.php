<?php

namespace App\Models;

use Database\Factories\DoctorHourFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of a doctor's working hours, on the clinic's clock. Reached only through its (shop-scoped) doctor.
 *
 * @property int $id
 * @property int $doctor_id
 * @property int $weekday 1 (Monday) to 7
 * @property string $starts_at "HH:MM"
 * @property string $ends_at "HH:MM"
 */
#[Fillable(['doctor_id', 'weekday', 'starts_at', 'ends_at'])]
class DoctorHour extends Model
{
    /** @use HasFactory<DoctorHourFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'doctor_hours';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
