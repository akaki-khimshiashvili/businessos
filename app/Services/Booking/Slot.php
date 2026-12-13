<?php

namespace App\Services\Booking;

use Carbon\CarbonImmutable;

/**
 * A free time with a doctor. "Touching" slots start or end against a shift edge or another visit, so they leave no
 * unusable gap.
 */
final readonly class Slot
{
    public function __construct(
        public int $doctorId,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public bool $touching,
    ) {}
}
