<?php

namespace App\Support;

use App\Models\Shop;

/**
 * How a clinic takes bookings (settings.booking). "Patients only" rules bind the AI assistant and online booking; the
 * team is not held to them.
 */
final readonly class BookingRules
{
    public const SLOT_STEPS = [5, 10, 15, 20, 30, 60];

    public const CONFIRMATIONS = ['auto', 'manual'];

    public const ASSIGNMENTS = ['least_busy', 'earliest', 'order'];

    public const SICK_POLICIES = ['ask', 'auto_same_time'];

    public const MAX_DAYS_AHEAD = 180;

    /** How far ahead the team may book. */
    public const STAFF_DAYS_AHEAD = 365;

    /**
     * @param  list<array{weekday: int, start: string, end: string}>  $hours  The clinic's opening hours; a day without rows is closed
     */
    public function __construct(
        public bool $enabled = true,
        public int $daysAhead = 14,
        public int $minNoticeMinutes = 120,
        public int $slotStep = 30,
        public int $buffer = 0,
        public string $confirmation = 'auto',
        public string $assignment = 'least_busy',
        public int $maxUpcoming = 2,
        public int $cancelNoticeHours = 12,
        public string $sickPolicy = 'ask',
        public array $hours = [],
        public bool $doctorsSetPrices = false,
        public bool $smsEnabled = false,
    ) {}

    public static function for(Shop $shop): self
    {
        return self::fromArray((array) ($shop->settings['booking'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $defaults = new self;
        $int = fn (string $key, int $default, int $min, int $max): int => is_numeric($stored[$key] ?? null) ? max($min, min($max, (int) $stored[$key])) : $default;
        $oneOf = fn (string $key, array $allowed, string $default): string => in_array($stored[$key] ?? null, $allowed, true) ? $stored[$key] : $default;
        $step = (int) ($stored['slot_step_minutes'] ?? $defaults->slotStep);

        return new self(
            enabled: (bool) ($stored['enabled'] ?? $defaults->enabled),
            daysAhead: $int('days_ahead', $defaults->daysAhead, 0, self::MAX_DAYS_AHEAD),
            minNoticeMinutes: $int('min_notice_minutes', $defaults->minNoticeMinutes, 0, 43200),
            slotStep: in_array($step, self::SLOT_STEPS, true) ? $step : $defaults->slotStep,
            buffer: $int('buffer_minutes', $defaults->buffer, 0, 240),
            confirmation: $oneOf('confirmation', self::CONFIRMATIONS, $defaults->confirmation),
            assignment: $oneOf('assignment', self::ASSIGNMENTS, $defaults->assignment),
            maxUpcoming: $int('max_upcoming_per_patient', $defaults->maxUpcoming, 1, 20),
            cancelNoticeHours: $int('cancel_notice_hours', $defaults->cancelNoticeHours, 0, 720),
            sickPolicy: $oneOf('sick_policy', self::SICK_POLICIES, $defaults->sickPolicy),
            hours: array_values(array_map(
                fn (array $row): array => ['weekday' => (int) $row['weekday'], 'start' => (string) $row['start'], 'end' => (string) $row['end']],
                (array) ($stored['hours'] ?? []),
            )),
            doctorsSetPrices: (bool) ($stored['doctors_set_prices'] ?? $defaults->doctorsSetPrices),
            smsEnabled: (bool) ($stored['sms_enabled'] ?? $defaults->smsEnabled),
        );
    }

    /**
     * Saves the given settings over the current ones.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function save(Shop $shop, array $changes): self
    {
        $rules = self::fromArray([...self::for($shop)->toArray(), ...$changes]);
        $shop->update(['settings' => [...($shop->settings ?? []), 'booking' => $rules->toArray()]]);

        return $rules;
    }

    /**
     * @return array{enabled: bool, days_ahead: int, min_notice_minutes: int, slot_step_minutes: int, buffer_minutes: int, confirmation: string, assignment: string, max_upcoming_per_patient: int, cancel_notice_hours: int, sick_policy: string, hours: list<array{weekday: int, start: string, end: string}>, doctors_set_prices: bool, sms_enabled: bool}
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'days_ahead' => $this->daysAhead,
            'min_notice_minutes' => $this->minNoticeMinutes,
            'slot_step_minutes' => $this->slotStep,
            'buffer_minutes' => $this->buffer,
            'confirmation' => $this->confirmation,
            'assignment' => $this->assignment,
            'max_upcoming_per_patient' => $this->maxUpcoming,
            'cancel_notice_hours' => $this->cancelNoticeHours,
            'sick_policy' => $this->sickPolicy,
            'hours' => $this->hours,
            'doctors_set_prices' => $this->doctorsSetPrices,
            'sms_enabled' => $this->smsEnabled,
        ];
    }

    public function hasHours(): bool
    {
        return $this->hours !== [];
    }
}
