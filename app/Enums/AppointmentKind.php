<?php

namespace App\Enums;

/**
 * What an appointment business does (barbershop, nail studio, tattoo parlor...). One booking system serves all of
 * them; the kind only picks the starting point: example services, the tone and examples of the AI assistant and the
 * hero words of the website. Stored in the shop's settings under "appointment_kind".
 */
enum AppointmentKind: string
{
    case Barbershop = 'barbershop';
    case HairBeauty = 'hair_beauty';
    case Nails = 'nails';
    case Spa = 'spa';
    case Tattoo = 'tattoo';
    case Fitness = 'fitness';
    case Pets = 'pets';
    case Auto = 'auto';
    case Pro = 'pro';
    case Other = 'other';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Barbershop => 'Barbershop',
            self::HairBeauty => 'Hair and beauty salon',
            self::Nails => 'Nails, lashes and brows',
            self::Spa => 'Massage, spa and wellness',
            self::Tattoo => 'Tattoo and piercing',
            self::Fitness => 'Trainer, coach or tutor',
            self::Pets => 'Pet grooming',
            self::Auto => 'Car detailing and service',
            self::Pro => 'Photographer, consultant or other pro',
            self::Other => 'Something else',
        };
    }

    /**
     * Example services the owner can add in one tap: name, minutes and a price in GEL (the shop's currency is applied
     * by the caller). Never medical.
     *
     * @return list<array{name: string, duration: int, price: int, category: string}>
     */
    public function exampleServices(): array
    {
        return match ($this) {
            self::Barbershop => [
                ['name' => 'Haircut', 'duration' => 30, 'price' => 25, 'category' => 'Hair'],
                ['name' => 'Beard trim', 'duration' => 20, 'price' => 15, 'category' => 'Beard'],
                ['name' => 'Haircut and beard', 'duration' => 50, 'price' => 35, 'category' => 'Hair'],
                ['name' => 'Kids haircut', 'duration' => 25, 'price' => 18, 'category' => 'Hair'],
            ],
            self::HairBeauty => [
                ['name' => 'Women’s haircut', 'duration' => 45, 'price' => 40, 'category' => 'Hair'],
                ['name' => 'Coloring', 'duration' => 120, 'price' => 120, 'category' => 'Hair'],
                ['name' => 'Styling', 'duration' => 40, 'price' => 35, 'category' => 'Hair'],
                ['name' => 'Makeup', 'duration' => 60, 'price' => 70, 'category' => 'Beauty'],
            ],
            self::Nails => [
                ['name' => 'Manicure', 'duration' => 60, 'price' => 35, 'category' => 'Nails'],
                ['name' => 'Gel polish', 'duration' => 90, 'price' => 50, 'category' => 'Nails'],
                ['name' => 'Lash extensions', 'duration' => 120, 'price' => 90, 'category' => 'Lashes'],
                ['name' => 'Brow shaping', 'duration' => 30, 'price' => 25, 'category' => 'Brows'],
            ],
            self::Spa => [
                ['name' => 'Relaxing massage', 'duration' => 60, 'price' => 80, 'category' => 'Massage'],
                ['name' => 'Deep tissue massage', 'duration' => 90, 'price' => 110, 'category' => 'Massage'],
                ['name' => 'Sauna session', 'duration' => 60, 'price' => 40, 'category' => 'Spa'],
                ['name' => 'Facial care', 'duration' => 60, 'price' => 70, 'category' => 'Spa'],
            ],
            self::Tattoo => [
                ['name' => 'Consultation', 'duration' => 30, 'price' => 0, 'category' => 'Tattoo'],
                ['name' => 'Small tattoo', 'duration' => 120, 'price' => 150, 'category' => 'Tattoo'],
                ['name' => 'Large tattoo session', 'duration' => 240, 'price' => 400, 'category' => 'Tattoo'],
                ['name' => 'Piercing', 'duration' => 30, 'price' => 40, 'category' => 'Piercing'],
            ],
            self::Fitness => [
                ['name' => 'Intro session', 'duration' => 30, 'price' => 0, 'category' => 'Sessions'],
                ['name' => 'Personal training', 'duration' => 60, 'price' => 50, 'category' => 'Sessions'],
                ['name' => 'Online session', 'duration' => 60, 'price' => 40, 'category' => 'Sessions'],
            ],
            self::Pets => [
                ['name' => 'Small dog grooming', 'duration' => 60, 'price' => 45, 'category' => 'Grooming'],
                ['name' => 'Large dog grooming', 'duration' => 120, 'price' => 90, 'category' => 'Grooming'],
                ['name' => 'Nail clipping', 'duration' => 15, 'price' => 12, 'category' => 'Grooming'],
            ],
            self::Auto => [
                ['name' => 'Exterior wash', 'duration' => 45, 'price' => 25, 'category' => 'Wash'],
                ['name' => 'Interior cleaning', 'duration' => 90, 'price' => 70, 'category' => 'Detailing'],
                ['name' => 'Full detailing', 'duration' => 240, 'price' => 300, 'category' => 'Detailing'],
            ],
            self::Pro => [
                ['name' => 'Consultation', 'duration' => 30, 'price' => 0, 'category' => 'Sessions'],
                ['name' => 'Standard session', 'duration' => 60, 'price' => 80, 'category' => 'Sessions'],
                ['name' => 'Long session', 'duration' => 120, 'price' => 150, 'category' => 'Sessions'],
            ],
            self::Other => [
                ['name' => 'Short appointment', 'duration' => 30, 'price' => 25, 'category' => 'Appointments'],
                ['name' => 'Standard appointment', 'duration' => 60, 'price' => 50, 'category' => 'Appointments'],
            ],
        };
    }

    /**
     * What the website's hero says about the place (English; translate with __() where shown), in the owner's
     * language of business: a short promise, not a medical claim.
     */
    public function tagline(): string
    {
        return match ($this) {
            self::Barbershop => 'Sharp cuts, clean beards. Book your chair in a minute.',
            self::HairBeauty => 'Hair and beauty, on your schedule. Book online any time.',
            self::Nails => 'Nails, lashes and brows done right. Pick a time that suits you.',
            self::Spa => 'Take an hour for yourself. Book your session online.',
            self::Tattoo => 'Your idea, our craft. Book a consultation or a session.',
            self::Fitness => 'Train with a plan. Book your next session.',
            self::Pets => 'Happy, clean pets. Book a grooming slot.',
            self::Auto => 'Your car, looking new. Book a slot for your car.',
            self::Pro => 'Book a session in a minute and come prepared.',
            self::Other => 'Book your appointment online, any time.',
        };
    }

    /**
     * The kinds a new owner picks from at signup, in the order shown.
     *
     * @return list<self>
     */
    public static function choices(): array
    {
        // Tattoo and piercing is switched off for now (shops that already chose it keep working): not offered at signup or in settings.
        return array_values(array_filter(self::cases(), fn (self $kind): bool => $kind !== self::Tattoo));
    }
}
