<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Events\AppointmentUpdated;
use App\Exceptions\BookingRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\SaveAppointmentRequest;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Service;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\AppointmentPresenter;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicSchedule;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\Slot;
use App\Services\Booking\SlotFinder;
use App\Services\Booking\SlotHolds;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AppointmentController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private AppointmentService $appointments, private SlotHolds $holds) {}

    public function show(Appointment $appointment, AppointmentPresenter $presenter): JsonResponse
    {
        Gate::authorize('view', $appointment);

        return response()->json($presenter->detail($appointment, $this->currentShop->get()));
    }

    /**
     * Free times on a date for booking or moving.
     */
    public function slots(Request $request, SlotFinder $finder): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $data = $request->validate([
            'service_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'doctor_id' => ['nullable', 'integer'],
            'appointment_id' => ['nullable', 'integer'],
        ]);
        $shop = $this->currentShop->get();
        $service = Service::query()->findOrFail($data['service_id']);
        $schedule = ClinicSchedule::load($shop, $data['date'], $data['date']);

        // Its own time is free to the appointment being moved.
        if (isset($data['appointment_id'])) {
            $schedule->forget((int) $data['appointment_id']);
        }

        // A doctor without the right to hand visits over only ever sees their own free times.
        if ($this->isDoctor() && ! $this->currentShop->allows(StaffPermission::Handover)) {
            $data['doctor_id'] = $this->ownDoctorId();
        }

        $slots = $schedule->doctors()
            ->when(isset($data['doctor_id']), fn ($doctors) => $doctors->where('id', (int) $data['doctor_id']))
            ->values()
            ->flatMap(fn (Doctor $doctor): array => $finder->slots($schedule, $service, $doctor, $data['date'], BookingAudience::Staff))
            ->sortBy(fn (Slot $slot): array => [$slot->start->getTimestamp(), $slot->doctorId])
            ->map(fn (Slot $slot): array => [
                'doctorId' => $slot->doctorId,
                'time' => ClinicTime::local($shop, $slot->start)->format('H:i'),
                'touching' => $slot->touching,
            ])
            ->values();

        return response()->json(['slots' => $slots]);
    }

    /**
     * Known patients matching what is typed in the booking form.
     */
    public function patients(Request $request): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $term = trim($request->string('q')->toString());

        // A doctor finds only patients they have seen or booked themselves.
        $search = Customer::query()->search($term)
            ->when($this->isDoctor(), fn ($query) => $query->whereIn('id', Appointment::query()->where('doctor_id', $this->ownDoctorId())->whereNotNull('customer_id')->select('customer_id')));

        return response()->json([
            'patients' => mb_strlen($term) < 2 ? [] : $search->orderBy('name')->limit(8)->get()
                ->map(fn (Customer $customer): array => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'phone' => PhoneNormalizer::format($customer->phone),
                    'noShows' => Appointment::query()->where('customer_id', $customer->id)->where('status', AppointmentStatus::NoShow)->count(),
                ]),
        ]);
    }

    public function store(SaveAppointmentRequest $request): RedirectResponse
    {
        $doctorOwn = $this->isDoctor();
        abort_if($doctorOwn && ! $this->currentShop->allows(StaffPermission::OwnVisits), 403);

        $this->guard(fn () => $this->appointments->book([
            ...$request->safe()->only(['doctor_id', 'service_id', 'duration_minutes', 'patient_name', 'patient_phone', 'note', 'chat_conversation_id', 'customer_id']),
            // A doctor books only in their own calendar, and from no chat or patient page.
            ...($doctorOwn ? ['doctor_id' => $this->ownDoctorId(), 'chat_conversation_id' => null, 'customer_id' => null] : []),
            'starts_at' => $request->startsAt(),
            // A doctor cannot override schedule rules (double-booking, closed days, a colleague's hold); only the team can.
        ], BookingAudience::Staff, AppointmentSource::Staff, $request->user(), ! $doctorOwn && $request->boolean('force')));

        $this->holds->release($this->currentShop->get(), $request->user(), 'new');
        Inertia::flash('success', __('Appointment booked.'));

        return back();
    }

    public function update(SaveAppointmentRequest $request, Appointment $appointment): RedirectResponse
    {
        $changes = $request->safe()->only(['doctor_id', 'service_id', 'duration_minutes', 'patient_name', 'patient_phone', 'note']);

        if ($request->startsAt() !== null) {
            $changes['starts_at'] = $request->startsAt();
        }

        $handedTo = null;

        if ($this->isDoctor()) {
            [$changes, $handedTo] = $this->doctorChanges($appointment, $changes);
        }

        $this->guard(fn () => $this->appointments->move($appointment, $changes, actor: $request->user(), force: $this->isDoctor() ? false : $request->boolean('force')));
        $this->holds->releaseForVisit($this->currentShop->get(), $request->user(), $appointment->id);

        // The doctors agreed in person; the patient may not know yet.
        Inertia::flash('success', match (true) {
            $handedTo !== null => Terms::current()->t('Visit handed to :doctor. Make sure the patient knows.', ['doctor' => $handedTo]),
            $this->isDoctor() => Terms::current()->t('Visit moved. Make sure the patient knows the new time.'),
            default => __('Appointment saved.'),
        });

        return back();
    }

    public function status(Request $request, Appointment $appointment): RedirectResponse
    {
        Gate::authorize('attend', $appointment);

        $status = AppointmentStatus::from($request->validate(['status' => ['required', Rule::enum(AppointmentStatus::class)]])['status']);
        $isDoctor = $this->currentShop->role() === ShopRole::Doctor;

        abort_if($isDoctor && ! $appointment->status->doctorMaySet($status), 403);

        $this->guard(fn () => $this->appointments->setStatus($appointment, $status, $request->user(), ! $isDoctor && $request->boolean('force')), 'status');

        return back();
    }

    public function note(Request $request, Appointment $appointment): RedirectResponse
    {
        Gate::authorize('attend', $appointment);

        $appointment->update(['note' => $request->validate(['note' => ['nullable', 'string', 'max:1000']])['note'] ?? null]);
        Inertia::flash('success', __('Note saved.'));

        return back();
    }

    /**
     * What the visit cost, for when it differs from the price at booking. The owner and reception only.
     */
    public function price(Request $request, Appointment $appointment): RedirectResponse
    {
        Gate::authorize('update', $appointment);
        abort_if($this->isDoctor(), 403);

        $value = $request->input('price');

        if (is_string($value) && trim($value) !== '') {
            $request->merge(['price' => Money::parse($value) ?? $value]);
        }

        $price = $request->validate(
            ['price' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000']],
            ['price.integer' => __('Enter an amount like 120 or 45.50.'), 'price.min' => __('Enter an amount like 120 or 45.50.')],
        )['price'];

        $appointment->update(['price' => $price === null ? null : (int) $price]);
        AppointmentUpdated::dispatch($appointment->shop_id, $appointment->id);
        Inertia::flash('success', __('Price saved.'));

        return back();
    }

    public function cancel(Request $request, Appointment $appointment): RedirectResponse
    {
        Gate::authorize('update', $appointment);
        abort_if($this->isDoctor() && ! $this->currentShop->allows(StaffPermission::OwnVisits), 403);

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:300']])['reason'] ?? null;
        $this->guard(fn () => $this->appointments->cancel($appointment, actor: $request->user(), reason: $reason), 'status');
        Inertia::flash('success', __('Appointment cancelled.'));

        return back();
    }

    /**
     * Sends a message into the patient's chat, as the person who pressed the button (Meta's time windows apply).
     */
    public function message(Request $request, Appointment $appointment, ChannelReplySender $sender): RedirectResponse
    {
        Gate::authorize('update', $appointment);
        abort_unless($this->currentShop->allows(StaffPermission::Chats), 403);

        $text = trim($request->validate(['text' => ['required', 'string', 'max:900']])['text']);
        $conversation = $appointment->conversation()->with('channelConnection')->first();

        if ($conversation === null) {
            throw ValidationException::withMessages(['text' => __('This chat cannot be answered from here right now.')]);
        }

        try {
            $sender->send($conversation, $text, $request->user());
        } catch (MetaApiException $exception) {
            throw ValidationException::withMessages(['text' => $exception->getMessage()]);
        }

        Inertia::flash('success', __('Message sent.'));

        return back();
    }

    private function isDoctor(): bool
    {
        return $this->currentShop->role() === ShopRole::Doctor;
    }

    private function ownDoctorId(): int
    {
        return (int) Doctor::query()->where('user_id', auth()->id())->value('id');
    }

    /**
     * What a doctor may change on one of their visits: the time and length and the note with "Own visits", the doctor
     * with "Hand visits to colleagues". The patient's details and the service stay with reception.
     *
     * @param  array<string, mixed>  $changes
     * @return array{0: array<string, mixed>, 1: string|null} The allowed changes, and the colleague's name when handed over
     */
    private function doctorChanges(Appointment $appointment, array $changes): array
    {
        $allowed = Arr::only($changes, ['note']);
        $handedTo = null;

        $newDoctorId = isset($changes['doctor_id']) ? (int) $changes['doctor_id'] : $appointment->doctor_id;

        if ($newDoctorId !== $appointment->doctor_id) {
            abort_unless($this->currentShop->allows(StaffPermission::Handover), 403);
            $allowed['doctor_id'] = $newDoctorId;
            $handedTo = Doctor::query()->whereKey($newDoctorId)->value('name');
        }

        $timeChanged = isset($changes['starts_at']) || isset($changes['duration_minutes']);

        if ($timeChanged || array_key_exists('note', $allowed)) {
            // The new time with a colleague is part of handing over; moving in their own calendar needs "Own visits".
            abort_unless($handedTo !== null || $this->currentShop->allows(StaffPermission::OwnVisits), 403);
            $allowed += Arr::only($changes, ['starts_at', 'duration_minutes']);
        }

        return [$allowed, $handedTo];
    }

    /**
     * A refusal becomes a form error; "force" tells the screen the team may insist.
     */
    private function guard(callable $change, string $field = 'starts_at'): void
    {
        try {
            $change();
        } catch (BookingRefused $refusal) {
            throw ValidationException::withMessages(array_filter([
                $field => $refusal->getMessage(),
                'reason' => $refusal->reason,
                'force' => $refusal->forceable() ? '1' : null,
            ]));
        }
    }
}
