<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\StaffPermission;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Collection;

/**
 * How well the AI assistant's bookings hold up, so an owner can trust them without approving each one: what it booked
 * in the last days, what was cancelled soon after (a sign of a wrong booking) and what it handed to the team. Bookings
 * stay instant; this only shows. Run with the shop selected, except acrossShops.
 */
class AssistantBookingReport
{
    public const DAYS = 7;

    /** A cancellation this soon after the booking is the signal of a possibly wrong booking. */
    public const SOON_HOURS = 2;

    /** A cancellation within this many hours is counted as "the same day". */
    public const SAME_DAY_HOURS = 24;

    private const LIST_LENGTH = 5;

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * Whether the appointment, as it is now, was cancelled within the given hours of being made. A cancellation is the
     * last change a cancelled visit gets, so its update time is the cancel time.
     */
    public static function cancelledWithin(Appointment $appointment, int $hours): bool
    {
        return $appointment->status === AppointmentStatus::Cancelled
            && $appointment->updated_at->getTimestamp() - $appointment->created_at->getTimestamp() <= $hours * 3600;
    }

    /**
     * @return array{days: int, booked: int, cancelledSoon: int, cancelledSameDay: int, soonHours: int, handedToTeam: int, rows: list<array<string, mixed>>}
     */
    public function for(Shop $shop): array
    {
        $since = now()->subDays(self::DAYS);
        $canOpenChats = $this->currentShop->allows(StaffPermission::Chats);

        /** @var Collection<int, Appointment> $visits */
        $visits = Appointment::query()
            ->where('source', AppointmentSource::Assistant)
            ->where('created_at', '>=', $since)
            ->with('conversation:id')
            ->latest()->latest('id')
            ->get(['id', 'patient_name', 'service_name', 'starts_at', 'status', 'chat_conversation_id', 'created_at', 'updated_at']);

        return [
            'days' => self::DAYS,
            'booked' => $visits->count(),
            'cancelledSoon' => $visits->filter(fn (Appointment $one): bool => self::cancelledWithin($one, self::SOON_HOURS))->count(),
            'cancelledSameDay' => $visits->filter(fn (Appointment $one): bool => self::cancelledWithin($one, self::SAME_DAY_HOURS))->count(),
            'soonHours' => self::SOON_HOURS,
            'handedToTeam' => ChatConversation::query()->whereNotNull('handoff_reason')->where('handoff_at', '>=', $since)->count(),
            'rows' => $visits->take(self::LIST_LENGTH)->map(function (Appointment $one) use ($shop, $canOpenChats): array {
                $start = ClinicTime::local($shop, $one->starts_at);

                return [
                    'id' => $one->id,
                    'patientName' => $one->patient_name,
                    'serviceName' => $one->service_name,
                    'date' => $start->toDateString(),
                    'time' => $start->format('H:i'),
                    'status' => $one->status->value,
                    'cancelledSoon' => self::cancelledWithin($one, self::SOON_HOURS),
                    'chatUrl' => $canOpenChats && $one->conversation !== null ? route('inbox.show', $one->conversation->id) : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * The same story across every shop for the operator: only numbers, nothing about a person.
     *
     * @return array{days: int, booked: int, cancelledSoon: int, rate: float, soonHours: int}
     */
    public function acrossShops(): array
    {
        $visits = Appointment::withoutGlobalScope(ShopScope::class)
            ->where('source', AppointmentSource::Assistant)
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->get(['id', 'status', 'created_at', 'updated_at']);

        $soon = $visits->filter(fn (Appointment $one): bool => self::cancelledWithin($one, self::SOON_HOURS))->count();

        return [
            'days' => self::DAYS,
            'booked' => $visits->count(),
            'cancelledSoon' => $soon,
            'rate' => $visits->isEmpty() ? 0.0 : round($soon / $visits->count() * 100, 1),
            'soonHours' => self::SOON_HOURS,
        ];
    }
}
