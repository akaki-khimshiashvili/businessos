<?php

namespace App\Console\Commands;

use App\Enums\AppointmentKind;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Enums\BusinessType;
use App\Enums\ShopRole;
use App\Enums\TimeOffReason;
use App\Enums\WebsiteTemplate;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\TimeOff;
use App\Models\User;
use App\Services\Auth\RegistrationService;
use App\Services\Booking\BookingPagePublisher;
use App\Services\Booking\ClinicSchedule;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\SlotFinder;
use App\Services\Website\ClinicWebsitePanel;
use App\Services\Website\WebsitePublisher;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * A ready appointments business to try the app with (a barbershop unless --kind says otherwise): the owner account,
 * the kind's example services in categories, three specialists with their own hours (one with a login), a week of
 * appointments, the booking page and a website draft. Running it again adds only what is missing and keeps the
 * password unless a new one is given.
 */
#[Signature('demo:appointments {--kind=barbershop : What the business does (barbershop, hair_beauty, nails, spa, tattoo, fitness, pets, auto, pro, other)} {--password= : The owner\'s password (made up and printed when left out)}')]
#[Description('Create a demo appointments business (default: the barbershop "Sharp Barbers", owner barber@businessos.test) with services, specialists, appointments and a website draft')]
class DemoAppointments extends Command
{
    /**
     * Name, color, weekdays, working ranges.
     *
     * @var list<array{0: string, 1: string, 2: list<int>, 3: list<array{0: string, 1: string}>}>
     */
    private const TEAM = [
        ['Nika Beridze', 'blue', [1, 2, 3, 4, 5], [['10:00', '14:00'], ['15:00', '19:00']]],
        ['Giorgi Maisuradze', 'green', [1, 3, 5, 6], [['11:00', '19:00']]],
        ['Tamar Kapanadze', 'purple', [2, 3, 4, 5, 6], [['10:00', '18:00']]],
    ];

    private const CLIENTS = ['Mariam Lomidze', 'Levan Gelashvili', 'Ana Tsiklauri', 'Davit Kharaishvili', 'Salome Nozadze', 'Nika Tsertsvadze', 'Elene Kavtaradze', 'Luka Javakhishvili', 'Ketevan Mamulashvili', 'Teona Kapanadze'];

    public function handle(RegistrationService $registration, CurrentShop $currentShop, BookingPagePublisher $bookingPages, ClinicWebsitePanel $panel): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('demo:appointments makes a test account and does not run in production.');

            return self::FAILURE;
        }

        $kind = AppointmentKind::tryFrom((string) $this->option('kind'));

        if ($kind === null) {
            $this->components->error('Unknown kind. Use one of: '.implode(', ', array_column(AppointmentKind::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $password = $this->option('password') !== null ? (string) $this->option('password') : null;

        if ($password !== null && mb_strlen($password) < 8) {
            $this->components->error('The password needs at least 8 characters.');

            return self::FAILURE;
        }

        $email = $kind === AppointmentKind::Barbershop ? 'barber@businessos.test' : "demo-{$kind->value}@businessos.test";
        $specialistEmail = $kind === AppointmentKind::Barbershop ? 'specialist@businessos.test' : "specialist-{$kind->value}@businessos.test";
        $name = $kind === AppointmentKind::Barbershop ? 'Sharp Barbers' : 'Demo '.$kind->label();
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $password ??= Str::password(14, symbols: false);
            ['user' => $user, 'shop' => $shop] = $registration->registerOwner([
                'name' => self::TEAM[0][0],
                'email' => $email,
                'password' => $password,
                'shop_name' => $name,
                'business_type' => BusinessType::Appointments->value,
                'locale' => 'en',
            ]);
        } else {
            $shop = $user->shops()->where('business_type', BusinessType::Appointments)->oldest('shops.id')->first();

            if (! $shop instanceof Shop) {
                $this->components->error("{$email} exists but owns no appointments business. Delete that account first.");

                return self::FAILURE;
            }

            if ($password !== null) {
                $user->update(['password' => $password]);
            }
        }

        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
        $this->fill($shop, $kind, $currentShop);
        [$specialistUser, $specialistPassword] = $this->specialistLogin($shop, $specialistEmail, $password);
        $currentShop->runAs($shop, fn () => $this->fillCalendar($shop, $user, $specialistUser));
        $bookingPages->publish($shop->refresh(), $user);
        $this->fillWebsite($shop->refresh(), $panel, $currentShop);

        $this->components->info("Demo business “{$shop->name}” ({$kind->label()}) is ready (business #{$shop->id}).");
        $this->components->twoColumnDetail('Email', $email);
        $this->components->twoColumnDetail('Password', $password ?? 'unchanged (pass --password to set a new one)');
        $this->components->twoColumnDetail('Specialist email', $specialistEmail);
        $this->components->twoColumnDetail('Specialist password', $specialistPassword ?? 'unchanged (pass --password to set a new one)');
        $this->components->twoColumnDetail('Booking page', route('book.show', $shop->booking_slug));

        return self::SUCCESS;
    }

    private function fill(Shop $shop, AppointmentKind $kind, CurrentShop $currentShop): void
    {
        // An ended trial would leave the assistant silent: a demo starts it again.
        if ($shop->trialHasEnded()) {
            $shop->startTrial();
        }

        $shop->update([
            'city' => $shop->city ?? 'Tbilisi',
            'address' => $shop->address ?? 'Chavchavadze Ave 37',
            'phone' => $shop->phone ?? '+995555123456',
            'settings' => [...($shop->settings ?? []), 'appointment_kind' => $kind->value, 'ai_replies' => true, 'ai_setup_done' => true],
        ]);

        $currentShop->runAs($shop, function () use ($kind, $shop): void {
            foreach ($kind->exampleServices() as ['name' => $name, 'duration' => $minutes, 'price' => $price, 'category' => $category]) {
                Service::query()->firstOrCreate(['name' => $name], [
                    'category' => $category,
                    'price' => $price * 100,
                    'price_from' => false,
                    'duration_minutes' => $minutes,
                ]);
            }

            KnowledgeEntry::query()->firstOrCreate(['title' => 'Opening hours and address'], [
                'body' => 'We are open Monday to Saturday, 10:00 to 19:00, closed on Sunday. Find us at Chavchavadze Ave 37, second floor.',
            ]);
            // The notice is the booking rule's own, so the assistant and the booking page never disagree.
            $hours = BookingRules::for($shop)->cancelNoticeHours;
            $payment = KnowledgeEntry::query()->firstOrCreate(['title' => 'Payment and cancelling'], [
                'body' => "You can pay by cash or card. Please tell us at least {$hours} hours ahead if you need to cancel or move your appointment.",
            ]);

            if (str_contains($payment->body, 'at least 3 hours ahead')) {
                $payment->update(['body' => str_replace('at least 3 hours ahead', "at least {$hours} hours ahead", $payment->body)]);
            }
        });
    }

    /**
     * The second specialist's own account, with the owner's password unless the account is older.
     *
     * @return array{0: User, 1: string|null} The account and the password set now, if one was
     */
    private function specialistLogin(Shop $shop, string $email, ?string $password): array
    {
        $specialist = User::query()->where('email', $email)->first();

        if ($specialist === null) {
            $password ??= Str::password(14, symbols: false);
            $specialist = User::query()->create([
                'name' => self::TEAM[1][0],
                'email' => $email,
                'password' => $password,
                'locale' => 'en',
                'terms_accepted_at' => now(),
                'terms_version' => (string) config('businessos.legal.version'),
            ]);
            $specialist->forceFill(['email_verified_at' => now()])->save();
        } elseif ($password !== null) {
            $specialist->update(['password' => $password]);
        }

        $shop->addMember($specialist, ShopRole::Doctor);

        return [$specialist, $password];
    }

    /**
     * Opening hours, specialists, one day off and appointments. Runs in the business's context; adds only what is missing.
     */
    private function fillCalendar(Shop $shop, User $owner, User $specialistUser): void
    {
        if (! BookingRules::for($shop)->hasHours()) {
            BookingRules::save($shop, ['hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => '19:00'], range(1, 6))]);
        }

        $users = [$owner->id, $specialistUser->id, null];
        $roles = $this->roles($shop->appointmentKind());
        $team = [];

        foreach (self::TEAM as $position => [$name, $color, $weekdays, $ranges]) {
            $userId = $users[$position];
            $specialist = Doctor::query()->where($userId !== null ? ['user_id' => $userId] : ['name' => $name])->first();

            if ($specialist === null) {
                $specialist = Doctor::query()->create(['user_id' => $userId, 'name' => $name, 'specialty' => $roles[$position], 'color' => $color, 'position' => $position]);
                $specialist->services()->sync(Service::query()->pluck('id'));

                foreach ($weekdays as $weekday) {
                    foreach ($ranges as [$from, $to]) {
                        $specialist->hours()->create(['weekday' => $weekday, 'starts_at' => $from, 'ends_at' => $to]);
                    }
                }
            }

            $team[] = $specialist;
        }

        $today = ClinicTime::today($shop);

        if (! TimeOff::query()->exists()) {
            $day = ClinicTime::addDays($today, 5);

            while (! in_array(CarbonImmutable::parse($day)->dayOfWeekIso, self::TEAM[2][2], true)) {
                $day = ClinicTime::addDays($day, 1);
            }

            TimeOff::query()->create([
                'doctor_id' => $team[2]->id,
                'reason' => TimeOffReason::Vacation,
                'starts_at' => ClinicTime::at($shop, $day),
                'ends_at' => ClinicTime::at($shop, ClinicTime::addDays($day, 1)),
            ]);
        }

        if (! Appointment::query()->exists()) {
            $this->fillAppointments($shop, $today);
        }
    }

    /**
     * What each of the three specialists is called on the website.
     *
     * @return list<string>
     */
    private function roles(AppointmentKind $kind): array
    {
        return match ($kind) {
            AppointmentKind::Barbershop => ['Master barber', 'Barber', 'Barber and beard specialist'],
            AppointmentKind::HairBeauty => ['Senior stylist', 'Colorist', 'Stylist'],
            AppointmentKind::Nails => ['Nail artist', 'Lash artist', 'Brow specialist'],
            AppointmentKind::Spa => ['Massage therapist', 'Spa therapist', 'Therapist'],
            AppointmentKind::Tattoo => ['Tattoo artist', 'Tattoo artist', 'Piercer'],
            AppointmentKind::Fitness => ['Head coach', 'Personal trainer', 'Tutor'],
            AppointmentKind::Pets => ['Head groomer', 'Groomer', 'Groomer'],
            AppointmentKind::Auto => ['Lead detailer', 'Detailer', 'Technician'],
            AppointmentKind::Pro, AppointmentKind::Other => ['Senior specialist', 'Specialist', 'Specialist'],
        };
    }

    /**
     * A draft website to preview: an address from the name, the first design, nothing published.
     */
    private function fillWebsite(Shop $shop, ClinicWebsitePanel $panel, CurrentShop $currentShop): void
    {
        $currentShop->runAs($shop, function () use ($shop, $panel): void {
            if (ShopWebsite::query()->exists()) {
                return;
            }

            ShopWebsite::query()->create([
                'shop_id' => $shop->id,
                'subdomain' => $panel->freeAddresses($shop)[0] ?? ClinicWebsitePanel::fallbackName($shop),
                'template' => WebsiteTemplate::Clinic,
                'settings' => ['tagline' => null, 'about' => null],
                'host' => app(WebsitePublisher::class)->host()->key(),
                'status' => ShopWebsite::DRAFT,
            ]);
        });
    }

    private function fillAppointments(Shop $shop, string $today): void
    {
        $finder = app(SlotFinder::class);
        $schedule = ClinicSchedule::load($shop, $today, ClinicTime::addDays($today, 7));
        $made = 0;

        // Round by round over the days and doctors, so the week fills evenly.
        for ($round = 0; $round < 4 && $made < 20; $round++) {
            foreach (range(1, 7) as $offset) {
                foreach ($schedule->doctors() as $doctor) {
                    if ($made >= 20 || $doctor->services->isEmpty() || ($offset + $doctor->position + $round) % 2 === 1) {
                        continue;
                    }

                    $date = ClinicTime::addDays($today, $offset);
                    $service = $doctor->services->values()[$made % $doctor->services->count()];
                    $slots = $finder->slots($schedule, $service, $doctor, $date, BookingAudience::Staff);

                    if ($slots === []) {
                        continue;
                    }

                    $slot = $slots[($made * 5) % count($slots)];
                    $name = self::CLIENTS[$made % count(self::CLIENTS)];
                    $phone = sprintf('+995555%06d', 100 + $made % count(self::CLIENTS));
                    $customer = Customer::query()->firstOrCreate(['phone' => $phone], ['name' => $name]);

                    $appointment = Appointment::query()->create([
                        'doctor_id' => $doctor->id,
                        'service_id' => $service->id,
                        'service_name' => $service->name,
                        'price' => $service->price,
                        'customer_id' => $customer->id,
                        'patient_name' => $name,
                        'patient_phone' => $phone,
                        'starts_at' => $slot->start,
                        'ends_at' => $slot->end,
                        'status' => $made % 8 === 7 ? AppointmentStatus::Pending : AppointmentStatus::Confirmed,
                        'source' => $made % 8 === 7 ? AppointmentSource::Assistant : AppointmentSource::Staff,
                    ]);
                    $schedule->book($doctor->id, $slot->start, $slot->end, $appointment->id);
                    $made++;
                }
            }
        }
    }
}
