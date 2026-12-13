<?php

namespace App\Console\Commands;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Enums\BusinessType;
use App\Enums\ShopRole;
use App\Enums\TimeOffReason;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Service;
use App\Models\Shop;
use App\Models\TimeOff;
use App\Models\User;
use App\Services\Auth\RegistrationService;
use App\Services\Booking\ClinicSchedule;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\SlotFinder;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * A ready clinic to try the clinic side of the app with: the owner account, services, AI knowledge, AI replies on,
 * three doctors (the owner, one with their own login, one without) and ten days of appointments.
 * Signed up the way anyone signs up. Running it again adds only what is missing and keeps the password unless a new
 * one is given.
 */
#[Signature('demo:clinic {--password= : The owner\'s password (made up and printed when left out)}')]
#[Description('Create the demo clinic "Smile Clinic" (owner clinic@businessos.test) with services, doctors, appointments and AI knowledge')]
class DemoClinic extends Command
{
    private const EMAIL = 'clinic@businessos.test';

    private const NAME = 'Smile Clinic';

    private const DOCTOR_EMAIL = 'doctor@businessos.test';

    /**
     * Name, specialty, color, service categories (besides the consultation), weekdays, working ranges.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: list<int>, 5: list<array{0: string, 1: string}>}>
     */
    private const DOCTORS = [
        ['ნინო ბერიძე', 'თერაპევტი', 'blue', 'თერაპია', [1, 2, 3, 4, 5], [['10:00', '14:00'], ['15:00', '19:00']]],
        ['გიორგი მაისურაძე', 'ქირურგი', 'green', 'ქირურგია და ორთოპედია', [1, 3, 5, 6], [['11:00', '19:00']]],
        ['თამარ კაპანაძე', 'ჰიგიენისტი', 'purple', 'ჰიგიენა და ესთეტიკა', [2, 3, 4, 5, 6], [['10:00', '18:00']]],
    ];

    private const PATIENTS = ['მარიამ ლომიძე', 'ლევან გელაშვილი', 'ანა წიკლაური', 'დავით ხარაიშვილი', 'სალომე ნოზაძე', 'ნიკა ცერცვაძე', 'ელენე ქავთარაძე', 'ლუკა ჯავახიშვილი', 'ქეთევან მამულაშვილი', 'თეონა კაპანაძე'];

    /**
     * Category, name, price in GEL (null: on request), "from", minutes, description.
     *
     * @var list<array{0: string, 1: string, 2: int|null, 3: bool, 4: int, 5: string}>
     */
    private const SERVICES = [
        ['თერაპია', 'პირველადი კონსულტაცია', 30, false, 30, 'კბილების დათვალიერება და მკურნალობის გეგმა.'],
        ['თერაპია', 'კარიესის მკურნალობა', 80, true, 45, 'ფოტოპოლიმერული ბჟენით.'],
        ['თერაპია', 'არხების მკურნალობა', 150, true, 90, 'ფასი არხების რაოდენობაზეა დამოკიდებული.'],
        ['ჰიგიენა და ესთეტიკა', 'პროფესიული წმენდა', 100, false, 45, 'ნადებისა და ქვის მოცილება, გაპრიალება.'],
        ['ჰიგიენა და ესთეტიკა', 'კბილების გათეთრება', 350, false, 60, 'კაბინეტში, ერთ ვიზიტზე.'],
        ['ქირურგია და ორთოპედია', 'კბილის ამოღება', 60, true, 30, 'ანესთეზიით.'],
        ['ქირურგია და ორთოპედია', 'კერამიკული გვირგვინი', 450, true, 60, 'ორი ან სამი ვიზიტი.'],
        ['ქირურგია და ორთოპედია', 'იმპლანტაციის კონსულტაცია', null, false, 30, 'ფასი დგინდება კონსულტაციის შემდეგ.'],
    ];

    /** @var array<string, string> */
    private const KNOWLEDGE = [
        'სამუშაო საათები და მისამართი' => 'ვმუშაობთ ორშაბათიდან შაბათის ჩათვლით 10:00-დან 19:00 საათამდე, კვირას დაკეტილია. კლინიკა ვაკეშია, ჭავჭავაძის გამზირი 37-ში, მეორე სართულზე.',
        'პარკინგი და როგორ მოგვაგნოთ' => 'შენობის ეზოში პაციენტებისთვის უფასო პარკინგია. შესასვლელი ჭავჭავაძის გამზირიდანაა, აფთიაქის გვერდით.',
        'ვიზიტისთვის მომზადება' => 'ვიზიტამდე გაიხეხეთ კბილები და თუ გაქვთ, თან წამოიღეთ ბოლო რენტგენის სურათი. ალერგიისა და მიღებული მედიკამენტების შესახებ ექიმს წინასწარ უთხარით.',
        'გადახდა და ჩაწერის გაუქმება' => 'გადახდა შესაძლებელია ნაღდით ან ბარათით. ძვირადღირებული მკურნალობა ნაწილ-ნაწილ იფარება. ვიზიტის გაუქმება ან გადატანა გთხოვთ მინიმუმ 24 საათით ადრე გვაცნობოთ.',
    ];

    public function handle(RegistrationService $registration, CurrentShop $currentShop): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('demo:clinic makes a test account and does not run in production.');

            return self::FAILURE;
        }

        $password = $this->option('password') !== null ? (string) $this->option('password') : null;

        if ($password !== null && mb_strlen($password) < 8) {
            $this->components->error('The password needs at least 8 characters.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', self::EMAIL)->first();

        if ($user === null) {
            $password ??= Str::password(14, symbols: false);
            ['user' => $user, 'shop' => $shop] = $registration->registerOwner([
                'name' => 'ნინო ბერიძე',
                'email' => self::EMAIL,
                'password' => $password,
                'shop_name' => self::NAME,
                'business_type' => BusinessType::Clinic->value,
                'locale' => 'ka',
            ]);
        } else {
            $shop = $user->shops()->where('business_type', BusinessType::Clinic)->oldest('shops.id')->first();

            if (! $shop instanceof Shop) {
                $this->components->error(self::EMAIL.' exists but owns no clinic. Delete that account first.');

                return self::FAILURE;
            }

            if ($password !== null) {
                $user->update(['password' => $password]);
            }
        }

        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
        $this->fill($shop, $currentShop);
        [$doctorUser, $doctorPassword] = $this->doctorLogin($shop, $password);
        $currentShop->runAs($shop, fn () => $this->fillCalendar($shop, $user, $doctorUser));

        $this->components->info("Demo clinic “{$shop->name}” is ready (business #{$shop->id}).");
        $this->components->twoColumnDetail('Email', self::EMAIL);
        $this->components->twoColumnDetail('Password', $password ?? 'unchanged (pass --password to set a new one)');
        $this->components->twoColumnDetail('Doctor email', self::DOCTOR_EMAIL);
        $this->components->twoColumnDetail('Doctor password', $doctorPassword ?? 'unchanged (pass --password to set a new one)');
        $this->components->twoColumnDetail('Try a chat', "php artisan channels:simulate {$shop->id} --from=mariam --text=\"რა ღირს კბილების გათეთრება?\"");

        return self::SUCCESS;
    }

    private function fill(Shop $shop, CurrentShop $currentShop): void
    {
        // An ended trial would leave the assistant silent: a demo starts it again.
        if ($shop->trialHasEnded()) {
            $shop->startTrial();
        }

        $shop->update([
            'city' => $shop->city ?? 'თბილისი',
            'address' => $shop->address ?? 'ჭავჭავაძის გამზ. 37',
            'phone' => $shop->phone ?? '+995555123456',
            'settings' => [...($shop->settings ?? []), 'ai_replies' => true, 'ai_setup_done' => true],
        ]);

        $currentShop->runAs($shop, function (): void {
            foreach (self::SERVICES as [$category, $name, $price, $from, $minutes, $description]) {
                Service::query()->firstOrCreate(['name' => $name], [
                    'category' => $category,
                    'price' => $price === null ? null : $price * 100,
                    'price_from' => $from,
                    'duration_minutes' => $minutes,
                    'description' => $description,
                ]);
            }

            foreach (self::KNOWLEDGE as $title => $body) {
                KnowledgeEntry::query()->firstOrCreate(['title' => $title], ['body' => $body]);
            }
        });
    }

    /**
     * The second doctor's own account, with the owner's password unless the account is older.
     *
     * @return array{0: User, 1: string|null} The account and the password set now, if one was
     */
    private function doctorLogin(Shop $shop, ?string $password): array
    {
        $doctor = User::query()->where('email', self::DOCTOR_EMAIL)->first();

        if ($doctor === null) {
            $password ??= Str::password(14, symbols: false);
            $doctor = User::query()->create([
                'name' => self::DOCTORS[1][0],
                'email' => self::DOCTOR_EMAIL,
                'password' => $password,
                'locale' => 'ka',
                'terms_accepted_at' => now(),
                'terms_version' => (string) config('businessos.legal.version'),
            ]);
            $doctor->forceFill(['email_verified_at' => now()])->save();
        } elseif ($password !== null) {
            $doctor->update(['password' => $password]);
        }

        $shop->addMember($doctor, ShopRole::Doctor);

        return [$doctor, $password];
    }

    /**
     * Clinic hours, doctors, one vacation and appointments. Runs in the clinic's context; adds only what is missing.
     */
    private function fillCalendar(Shop $shop, User $owner, User $doctorUser): void
    {
        if (! BookingRules::for($shop)->hasHours()) {
            BookingRules::save($shop, ['hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => '19:00'], range(1, 6))]);
        }

        $users = [$owner->id, $doctorUser->id, null];
        $doctors = [];

        foreach (self::DOCTORS as $position => [$name, $specialty, $color, $category, $weekdays, $ranges]) {
            $userId = $users[$position];
            $doctor = Doctor::query()->where($userId !== null ? ['user_id' => $userId] : ['name' => $name])->first();

            if ($doctor === null) {
                $doctor = Doctor::query()->create(['user_id' => $userId, 'name' => $name, 'specialty' => $specialty, 'color' => $color, 'position' => $position]);
                $doctor->services()->sync(Service::query()->where('category', $category)->orWhere('name', self::SERVICES[0][1])->pluck('id'));

                foreach ($weekdays as $weekday) {
                    foreach ($ranges as [$from, $to]) {
                        $doctor->hours()->create(['weekday' => $weekday, 'starts_at' => $from, 'ends_at' => $to]);
                    }
                }
            }

            $doctors[] = $doctor;
        }

        $today = ClinicTime::today($shop);

        if (! TimeOff::query()->exists()) {
            $day = ClinicTime::addDays($today, 7);

            // Not a Sunday or Monday, when this doctor is off anyway.
            while (! in_array(CarbonImmutable::parse($day)->dayOfWeekIso, self::DOCTORS[2][4], true)) {
                $day = ClinicTime::addDays($day, 1);
            }

            TimeOff::query()->create([
                'doctor_id' => $doctors[2]->id,
                'reason' => TimeOffReason::Vacation,
                'starts_at' => ClinicTime::at($shop, $day),
                'ends_at' => ClinicTime::at($shop, ClinicTime::addDays($day, 1)),
            ]);
        }

        if (! Appointment::query()->exists()) {
            $this->fillAppointments($shop, $today);
        }
    }

    private function fillAppointments(Shop $shop, string $today): void
    {
        $finder = app(SlotFinder::class);
        $schedule = ClinicSchedule::load($shop, $today, ClinicTime::addDays($today, 10));
        $made = 0;

        // Round by round over the days and doctors, so the ten days fill evenly.
        for ($round = 0; $round < 4 && $made < 25; $round++) {
            foreach (range(1, 10) as $offset) {
                foreach ($schedule->doctors() as $doctor) {
                    if ($made >= 25 || $doctor->services->isEmpty() || ($offset + $doctor->position + $round) % 2 === 1) {
                        continue;
                    }

                    $date = ClinicTime::addDays($today, $offset);
                    $service = $doctor->services->values()[$made % $doctor->services->count()];
                    $slots = $finder->slots($schedule, $service, $doctor, $date, BookingAudience::Staff);

                    if ($slots === []) {
                        continue;
                    }

                    $slot = $slots[($made * 5) % count($slots)];
                    $name = self::PATIENTS[$made % count(self::PATIENTS)];
                    $phone = sprintf('+995555%06d', 100 + $made % count(self::PATIENTS));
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
