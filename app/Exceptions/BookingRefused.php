<?php

namespace App\Exceptions;

use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use RuntimeException;

/**
 * A booking, move or status change that the schedule or the clinic's rules do not allow.
 */
class BookingRefused extends RuntimeException
{
    /** Reasons the team may override on purpose (an emergency squeeze-in). */
    private const FORCEABLE = ['past', 'too_far', 'clinic_closed', 'doctor_off', 'outside_hours', 'taken', 'held', 'day_full', 'patient_busy'];

    public function __construct(public readonly string $reason)
    {
        parent::__construct($this->text($reason));
    }

    public function forceable(): bool
    {
        return in_array($this->reason, self::FORCEABLE, true);
    }

    private function text(string $reason): string
    {
        return Terms::forShop(app(CurrentShop::class)->get())->apply(match ($reason) {
            'doctor_inactive' => __('This doctor no longer takes appointments.'),
            'service_not_offered' => __('This doctor does not do this service.'),
            'service_inactive', 'service_required' => __('Choose a service.'),
            'booking_off', 'not_bookable' => __('Booking is not open for this doctor.'),
            'too_far' => __('This date is too far ahead.'),
            'too_soon' => __('This time is too soon to book.'),
            'past' => __('This time has already passed.'),
            'clinic_closed' => __('The clinic is closed then.'),
            'doctor_off' => __('The doctor is away then.'),
            'outside_hours' => __('This is outside the doctor’s working hours.'),
            'taken', 'not_a_slot' => __('This time is already taken.'),
            'held' => __('This time is being held for another patient right now.'),
            'day_full' => __('The doctor’s day is full.'),
            'patient_busy' => __('This patient already has an appointment at this time.'),
            'too_many' => __('This patient already has the most upcoming appointments allowed.'),
            'pending_exists' => __('This patient already has a visit waiting for the clinic’s confirmation.'),
            'phone_limit' => __('Too many bookings were made with this number today. Please call the clinic.'),
            'shop_limit' => __('Many bookings are being made through this page right now. Please try again a little later.'),
            'code_limit' => __('Too many verification codes were sent to this number today. Please call the clinic.'),
            'code_unavailable' => __('We cannot send verification codes right now. Please call the clinic to book.'),
            'service_gone' => __('This service is no longer available online.'),
            'too_late' => __('It is too close to the visit to change it online. Please call the clinic.'),
            'busy' => __('Many bookings are being made right now. Please try again in a moment.'),
            'captcha_failed' => __('Please confirm you are not a robot and try again.'),
            'captcha_unavailable' => __('We could not run the security check right now. Please try again in a moment.'),
            'no_doctor' => __('No doctor is free at this time.'),
            default => __('This appointment cannot be changed like that.'),
        });
    }
}
