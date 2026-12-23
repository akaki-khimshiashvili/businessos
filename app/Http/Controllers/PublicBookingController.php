<?php

namespace App\Http\Controllers;

use App\Enums\AppointmentStatus;
use App\Enums\BusinessType;
use App\Exceptions\BookingRefused;
use App\Exceptions\VerificationRefused;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Scopes\VerifiedBookingScope;
use App\Models\Service;
use App\Models\Shop;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Services\Booking\BookingLink;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\PhoneVerification;
use App\Services\Booking\PublicBooking;
use App\Support\BookingFormToken;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use App\Support\Turnstile;
use App\Support\TurnstileUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A clinic's (or any appointments business's) public booking page (/book/{slug}): anyone can see the services and free times and book a visit, and
 * change it later with the link they were given. No sign-in; the clinic is found by its address, and an address that
 * is unknown, switched off or not a clinic's is the same 404.
 */
class PublicBookingController extends Controller
{
    public function __construct(protected CurrentShop $currentShop, protected PublicBooking $booking, protected PhoneVerification $verification) {}

    /**
     * A business with its own website online takes its bookings there: this page sends people on, also from links given
     * out before.
     */
    public function show(Request $request, string $slug): InertiaResponse|SymfonyResponse
    {
        $website = $request->boolean(BookingLink::STAY) ? null : $this->inClinic($slug, fn (Shop $shop): ?string => BookingRules::for($shop)->enabled ? BookingLink::redirect($shop) : null);

        if ($website !== null) {
            return Inertia::location($website);
        }

        [$component, $props] = $this->inClinic($slug, function (Shop $shop): array {
            $rules = BookingRules::for($shop);

            if (! $rules->enabled) {
                return ['Book/Closed', ['clinic' => $this->clinic($shop)]];
            }

            return ['Book/Show', [
                'clinic' => $this->clinic($shop),
                ...$this->booking->catalog($shop),
                'rules' => ['daysAhead' => $rules->daysAhead, 'confirmation' => $rules->confirmation, 'cancelNoticeHours' => $rules->cancelNoticeHours],
                'today' => ClinicTime::today($shop),
                'formToken' => BookingFormToken::issue($shop),
                'turnstile' => ['siteKey' => Turnstile::siteKey()],
                'links' => [
                    'availability' => route('book.availability', $shop->booking_slug),
                    'nextFree' => route('book.next-free', $shop->booking_slug),
                    'store' => route('book.store', $shop->booking_slug),
                    'terms' => route('legal.terms'),
                    'privacy' => route('legal.privacy'),
                ],
            ]];
        });

        return Inertia::render($component, $props);
    }

    /**
     * Free times for a service (and a doctor, or any) between two dates. Cached for a few seconds: the page is public.
     */
    public function availability(Request $request, string $slug): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($request): JsonResponse {
            if (! BookingRules::for($shop)->enabled) {
                return $this->closed($shop);
            }

            $data = $request->validate([
                'service_id' => ['required', 'integer'],
                'doctor_id' => ['nullable', 'integer'],
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d'],
            ]);

            return $this->freeTimes($shop, $data, null);
        });
    }

    /**
     * The first free time per doctor for one service (the hint under each doctor on the page). Cached like availability.
     */
    public function nextFree(Request $request, string $slug): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($request): JsonResponse {
            if (! BookingRules::for($shop)->enabled) {
                return $this->closed($shop);
            }

            $data = $request->validate(['service_id' => ['required', 'integer']]);
            $service = Service::query()->find($data['service_id']);

            if ($service === null || ! $service->is_active) {
                return response()->json(['message' => __('This service is no longer available online.'), 'reason' => 'service_gone', 'refresh' => true], 409);
            }

            $key = implode(':', ['book-next', $shop->id, $this->booking->cacheVersion($shop), $service->id]);

            return response()->json(Cache::remember($key, 20, fn (): array => $this->booking->nextFree($shop, $service)));
        });
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($request): JsonResponse {
            $data = $this->bookingInput($request, $shop);

            if (($blocked = $this->captchaRefusal($request, $shop, $data['idempotency_key'])) !== null) {
                return $blocked;
            }

            try {
                $appointment = $this->booking->book($shop, $data);
            } catch (BookingRefused $refusal) {
                return $this->refused($shop, $refusal);
            }

            BookingFormToken::markUsed($data['form_token'], $data['idempotency_key']);

            return response()->json($this->confirmation($shop, $appointment, $data['idempotency_key']), 201);
        });
    }

    /**
     * The 422 for a visitor who did not pass the captcha; null when it is off, passed, or this is a retry of a booking
     * that already went through (its token was used up by that first request).
     */
    protected function captchaRefusal(Request $request, Shop $shop, string $idempotencyKey): ?JsonResponse
    {
        if (! Turnstile::enabled() || Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->where('idempotency_key', $idempotencyKey)->exists()) {
            return null;
        }

        try {
            if (Turnstile::verify($request->input(Turnstile::FIELD), $request->ip())) {
                return null;
            }

            return $this->refused($shop, new BookingRefused('captcha_failed'));
        } catch (TurnstileUnavailable) {
            return $this->refused($shop, new BookingRefused('captcha_unavailable'));
        }
    }

    public function visit(string $slug, string $token): InertiaResponse
    {
        return Inertia::render('Book/Visit', $this->inClinic($slug, fn (Shop $shop): array => $this->visitProps($shop, $this->visitFor($token), $token)));
    }

    public function visitAvailability(Request $request, string $slug, string $token): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($request, $token): JsonResponse {
            $visit = $this->visitFor($token);
            $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);

            if (! BookingRules::for($shop)->enabled || $visit->service_id === null) {
                return $this->closed($shop);
            }

            return $this->freeTimes($shop, [...$data, 'service_id' => $visit->service_id, 'doctor_id' => $visit->doctor_id], $visit);
        });
    }

    /**
     * The code texted to the patient: the right one makes the booking real.
     */
    public function verify(Request $request, string $slug, string $token): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($request, $token): JsonResponse {
            $visit = $this->visitFor($token);
            $data = $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/']], ['code.regex' => __('Enter the 6-digit code.')]);

            try {
                $visit = $this->verification->verify($visit, $data['code']);
            } catch (VerificationRefused $refusal) {
                return $this->verificationRefused($visit, $refusal);
            }

            return response()->json(['visit' => $this->visitData($shop, $visit)]);
        });
    }

    /**
     * A new code for a booking still waiting for one.
     */
    public function resend(string $slug, string $token): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($token): JsonResponse {
            $visit = $this->visitFor($token);

            try {
                $visit = $this->verification->resend($visit);
            } catch (VerificationRefused $refusal) {
                return $this->verificationRefused($visit, $refusal);
            }

            return response()->json(['visit' => $this->visitData($shop, $visit)]);
        });
    }

    public function cancel(string $slug, string $token): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($token): JsonResponse {
            $visit = $this->visitFor($token);

            try {
                $visit = $this->booking->cancel($shop, $visit);
            } catch (BookingRefused $refusal) {
                return $this->refused($shop, $refusal);
            }

            return response()->json(['visit' => $this->visitData($shop, $visit)]);
        });
    }

    public function reschedule(Request $request, string $slug, string $token): JsonResponse
    {
        return $this->inClinic($slug, function (Shop $shop) use ($request, $token): JsonResponse {
            $visit = $this->visitFor($token);
            $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i']]);

            try {
                $visit = $this->booking->reschedule($shop, $visit, ClinicTime::at($shop, $data['date'], $data['time']));
            } catch (BookingRefused $refusal) {
                return $this->refused($shop, $refusal);
            }

            return response()->json(['visit' => $this->visitData($shop, $visit)]);
        });
    }

    public function ics(string $slug, string $token): Response
    {
        return $this->inClinic($slug, function (Shop $shop) use ($token): Response {
            $visit = $this->visitFor($token);

            return response($this->booking->invite($shop, $visit), 200, [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="visit.ics"',
            ]);
        });
    }

    /**
     * A doctor's photo, only while the doctor is shown on the page.
     */
    public function photo(string $slug, int $doctor): StreamedResponse
    {
        return $this->inClinic($slug, function () use ($doctor): StreamedResponse {
            $one = Doctor::query()->find($doctor);
            $disk = Storage::disk(config('filesystems.default'));

            abort_if($one === null || ! $one->isPublic() || $one->photo_path === null || ! $disk->exists($one->photo_path), 404);

            return $disk->response($one->photo_path, 'doctor.jpg', ['Cache-Control' => 'public, max-age=86400']);
        });
    }

    /**
     * Runs the callback as the clinic with this address; 404 when there is none that takes bookings online.
     *
     * @template TReturn
     *
     * @param  callable(Shop): TReturn  $callback
     * @return TReturn
     */
    private function inClinic(string $slug, callable $callback): mixed
    {
        $shop = Shop::query()
            ->where('booking_slug', $slug)
            ->where('booking_page_enabled', true)
            ->whereIn('business_type', [BusinessType::Clinic, BusinessType::Appointments])
            ->first();

        abort_if($shop === null, 404);

        // Only while the page's data is read: the pages are not given the signed-in person's clinic (if any).
        return $this->currentShop->runAs($shop, fn (): mixed => $callback($shop));
    }

    private function visitFor(string $token): Appointment
    {
        return $this->booking->findByToken($token) ?? abort(404);
    }

    /**
     * @return array<string, mixed>
     */
    protected function clinic(Shop $shop): array
    {
        return [
            'name' => $shop->name,
            'phone' => $shop->phone,
            'address' => $shop->address,
            'city' => $shop->city,
            'timezone' => $shop->timezone(),
            'currency' => $shop->currency()->value,
            'businessType' => $shop->business_type->value,
            'appointmentKind' => $shop->isAppointments() ? $shop->appointmentKind()->value : null,
            'slug' => $shop->booking_slug,
            'url' => route('book.show', $shop->booking_slug),
            'hours' => BookingRules::for($shop)->hours,
        ];
    }

    /**
     * @param  array{service_id: int|string, doctor_id?: int|string|null, from?: string|null, to?: string|null}  $data
     */
    protected function freeTimes(Shop $shop, array $data, ?Appointment $moving): JsonResponse
    {
        $service = Service::query()->find($data['service_id']);
        $doctor = ($data['doctor_id'] ?? null) !== null ? Doctor::query()->with('services')->find($data['doctor_id']) : null;

        if ($service !== null && $service->is_active && $doctor !== null && $doctor->isPublic() && ! $doctor->offers($service)) {
            return response()->json(['message' => Terms::forShop($shop)->t('This doctor does not do this service. Please pick another doctor or service.'), 'reason' => 'specialist_not_offering', 'refresh' => true], 409);
        }

        if ($service === null || ! $service->is_active || (($data['doctor_id'] ?? null) !== null && ($doctor === null || ! $doctor->isPublic() || ! $doctor->offers($service)))) {
            return response()->json(['message' => __('This service is no longer available online.'), 'reason' => 'service_gone', 'refresh' => true], 409);
        }

        $today = ClinicTime::today($shop);
        $from = max($data['from'] ?? $today, $today);
        $to = min($data['to'] ?? ClinicTime::addDays($from, PublicBooking::MAX_RANGE_DAYS - 1), ClinicTime::addDays($from, PublicBooking::MAX_RANGE_DAYS - 1));

        $key = implode(':', ['book', $shop->id, $this->booking->cacheVersion($shop), $service->id, $doctor?->id ?? 0, $moving?->id ?? 0, $from, $to]);

        return response()->json(Cache::remember($key, 20, fn (): array => $this->booking->availability($shop, $service, $doctor, $from, $to, $moving)));
    }

    /**
     * The booking form's fields, cleaned and checked.
     *
     * @return array{service_id: int, doctor_id: int|null, date: string, time: string, name: string, phone: string, email: string|null, note: string|null, idempotency_key: string, locale: string}
     */
    protected function bookingInput(Request $request, Shop $shop): array
    {
        $request->merge([
            'name' => $this->clean($request->input('name'), false),
            'note' => $this->clean($request->input('note'), true),
            'phone' => $this->clean($request->input('phone'), false),
            'email' => $this->clean($request->input('email'), false),
        ]);

        $data = $request->validate([
            'service_id' => ['required', 'integer'],
            'doctor_id' => ['nullable', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'name' => ['required', 'string', new NoMarkup, 'min:2', 'max:120', 'regex:/\p{L}.*\p{L}/u', 'not_regex:'.self::LOOKS_LIKE_SPAM, 'not_regex:'.self::MARKUP_CHARACTERS],
            'phone' => ['required', 'string', 'max:30', new MobileNumber($shop->country)],
            'email' => ['nullable', 'email:rfc', 'max:160'],
            'note' => ['nullable', 'string', 'max:100', 'not_regex:/(https?:\/\/|www\.).*(https?:\/\/|www\.).*(https?:\/\/|www\.)/is'],
            'consent' => ['accepted'],
            'website' => ['nullable', 'prohibited'],
            'form_token' => ['required', 'string'],
            'idempotency_key' => ['required', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
        ], [
            'name.regex' => __('Please enter your name (at least 2 letters).'),
            'name.not_regex' => __('The name cannot contain links, email addresses, brackets or other symbols.'),
            'note.not_regex' => __('The note cannot contain several links.'),
            'consent.accepted' => __('Please accept to continue'),
        ], [
            'name' => __('Full name'),
            'phone' => __('Phone'),
            'email' => __('Email'),
            'note' => __('Note'),
            'date' => __('Date'),
            'time' => __('Time'),
            'service_id' => __('Service'),
            'doctor_id' => Terms::forShop($shop)->t('Doctor'),
        ]);

        BookingFormToken::assertValid($shop, $data['form_token'], $data['idempotency_key']);

        return [
            ...collect($data)->only(['service_id', 'doctor_id', 'date', 'time', 'name', 'phone', 'email', 'note', 'idempotency_key', 'form_token'])->all(),
            'service_id' => (int) $data['service_id'],
            'doctor_id' => isset($data['doctor_id']) ? (int) $data['doctor_id'] : null,
            'locale' => app()->getLocale(),
        ];
    }

    /** Brackets, angle brackets, backticks and backslashes turn a name into a link or markup in an email. */
    private const MARKUP_CHARACTERS = '/[\[\]()<>`\\\\]/';

    /** A name with a link or an email address in it is an advertisement, not a patient. */
    private const LOOKS_LIKE_SPAM = '/(https?:|www\.|@|\.(com|net|org|ru|ge|info|biz|xyz|top|click)\b)/i';

    /**
     * Control and invisible direction characters out; names on one line.
     */
    private function clean(mixed $value, bool $multiline): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', str_replace("\r\n", "\n", $value));
        $text = $multiline ? (string) preg_replace("/\n{3,}/", "\n\n", $text) : (string) preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * What the patient sees after booking.
     *
     * @return array<string, mixed>
     */
    protected function confirmation(Shop $shop, Appointment $appointment, string $idempotencyKey): array
    {
        $token = PublicBooking::tokenFor($shop->id, $idempotencyKey);

        return [
            'visit' => $this->visitData($shop, $appointment),
            'manageUrl' => route('book.visit', [$shop->booking_slug, $token]),
            'icsUrl' => route('book.visit.ics', [$shop->booking_slug, $token]),
            'needsConfirmation' => $appointment->status === AppointmentStatus::Pending,
            'awaitingVerification' => $appointment->isAwaitingVerification(),
            'links' => $this->verificationLinks($shop, $token),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function visitProps(Shop $shop, Appointment $appointment, string $token): array
    {
        return [
            'clinic' => $this->clinic($shop),
            'visit' => $this->visitData($shop, $appointment),
            'today' => ClinicTime::today($shop),
            'rules' => ['daysAhead' => BookingRules::for($shop)->daysAhead, 'confirmation' => BookingRules::for($shop)->confirmation, 'cancelNoticeHours' => BookingRules::for($shop)->cancelNoticeHours],
            'links' => [
                'availability' => route('book.visit.availability', [$shop->booking_slug, $token]),
                'cancel' => route('book.visit.cancel', [$shop->booking_slug, $token]),
                'reschedule' => route('book.visit.reschedule', [$shop->booking_slug, $token]),
                ...$this->verificationLinks($shop, $token),
                'ics' => route('book.visit.ics', [$shop->booking_slug, $token]),
                'book' => route('book.show', $shop->booking_slug),
            ],
        ];
    }

    /**
     * One visit as its patient sees it: nothing about other people.
     *
     * @return array<string, mixed>
     */
    private function visitData(Shop $shop, Appointment $appointment): array
    {
        $start = ClinicTime::local($shop, $appointment->starts_at);
        $doctor = Doctor::query()->find($appointment->doctor_id);

        return [
            'status' => $appointment->status->value,
            'serviceName' => $appointment->service_name,
            'price' => $appointment->price,
            'doctor' => $doctor === null ? null : ['name' => $doctor->name, 'specialty' => $doctor->specialty],
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'endTime' => ClinicTime::local($shop, $appointment->ends_at)->format('H:i'),
            'patientName' => $appointment->patient_name,
            'canChange' => $this->booking->mayChange($shop, $appointment),
            'isPast' => $appointment->ends_at->isPast(),
            'verification' => $this->verification->state($appointment),
        ];
    }

    /**
     * @return array{verify: string, resend: string}
     */
    private function verificationLinks(Shop $shop, string $token): array
    {
        return [
            'verify' => route('book.visit.verify', [$shop->booking_slug, $token]),
            'resend' => route('book.visit.resend', [$shop->booking_slug, $token]),
        ];
    }

    /**
     * A wrong, late or too frequent code as the page needs it: the 422 with the reason and what is left to try.
     */
    protected function verificationRefused(Appointment $visit, VerificationRefused $refusal): JsonResponse
    {
        return response()->json([
            'message' => $refusal->getMessage(),
            'reason' => $refusal->reason,
            'secondsLeft' => $refusal->secondsLeft,
            'verification' => $this->verification->state($visit->refresh()),
        ], 422);
    }

    protected function closed(Shop $shop): JsonResponse
    {
        return $this->refused($shop, new BookingRefused('booking_off'));
    }

    /**
     * A refusal as the page needs it: the explanation, whether the times on screen are now stale, and the clinic's phone
     * where the patient has to call.
     */
    protected function refused(Shop $shop, BookingRefused $refusal): JsonResponse
    {
        $callUs = ['too_many', 'pending_exists', 'phone_limit', 'shop_limit', 'code_limit', 'code_unavailable', 'too_late', 'booking_off', 'not_bookable', 'bad_status'];
        $stale = ['taken', 'held', 'not_a_slot', 'too_soon', 'too_far', 'clinic_closed', 'doctor_off', 'outside_hours', 'day_full', 'no_doctor', 'service_gone', 'doctor_inactive', 'service_not_offered', 'service_inactive', 'patient_busy'];
        $message = $refusal->getMessage();

        if ($shop->phone !== null && in_array($refusal->reason, $callUs, true)) {
            $message .= ' '.__('Call :phone.', ['phone' => $shop->phone]);
        }

        if ($refusal->reason === 'booking_off') {
            $message = __('Online booking is closed right now.').($shop->phone !== null ? ' '.__('Call :phone.', ['phone' => $shop->phone]) : '');
        }

        return response()->json(['message' => Terms::forShop($shop)->apply($message), 'reason' => $refusal->reason, 'refresh' => in_array($refusal->reason, $stale, true)], match (true) {
            $refusal->reason === 'shop_limit' => 429,
            in_array($refusal->reason, ['captcha_failed', 'captcha_unavailable'], true) => 422,
            default => 409,
        });
    }
}
