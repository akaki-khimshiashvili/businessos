<?php

namespace App\Enums;

/**
 * What kind of business an account runs: an online shop (products and orders) a clinic (services, doctors, bookings) or
 * an appointments business (barbershop, salon, studio...: services, specialists, bookings, same engine as a clinic with
 * everyday wording) or an AI responder (answers questions in chats from its services and knowledge: no orders, bookings or products). Not to
 * be confused with ShopType, which is what a shop sells.
 */
enum BusinessType: string
{
    case Shop = 'shop';
    case Clinic = 'clinic';
    case Appointments = 'appointments';
    case Responder = 'responder';

    /**
     * Whether this kind of business runs on the booking engine (services, specialists, calendars, appointments).
     */
    public function hasBookings(): bool
    {
        return $this === self::Clinic || $this === self::Appointments;
    }

    /**
     * The kinds a new owner can pick when signing up. Clinics are offered outside production only, while that
     * vertical is still being built.
     *
     * @return list<self>
     */
    public static function signupChoices(): array
    {
        return app()->isProduction()
            ? [self::Shop, self::Responder]
            : [self::Shop, self::Clinic, self::Appointments, self::Responder];
    }
}
