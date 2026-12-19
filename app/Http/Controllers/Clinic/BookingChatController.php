<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\StaffPermission;
use App\Events\AppointmentUpdated;
use App\Events\ChatUpdated;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BookingChat;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\BookingChatKeeper;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\PatientMessage;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The chats visits were booked in, kept until a couple of days after each visit so the team can write to the patient when something changes.
 */
class BookingChatController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private BookingChatKeeper $keeper, private PatientMessage $patientMessage) {}

    public function index(): Response
    {
        abort_unless($this->currentShop->allows(StaffPermission::Chats), 403);

        $shop = $this->currentShop->get();

        $chats = function () use ($shop): Collection {
            $chats = BookingChat::query()
                ->with(['appointment.doctor:id,name', 'appointment.conversation.channelConnection'])
                ->join('appointments', 'appointments.id', '=', 'booking_chats.appointment_id')
                ->orderBy('appointments.starts_at')
                ->select('booking_chats.*')
                ->get();

            // A chat still open in the inbox is read again, so what was written after the booking is here too.
            return $chats
                ->map(fn (BookingChat $chat): BookingChat => $this->keeper->keep($chat->appointment)?->setRelation('appointment', $chat->appointment) ?? $chat)
                ->map(fn (BookingChat $chat): array => $this->present($chat, $shop))
                ->values();
        };

        return Inertia::render('BookingChats/Index', [
            // Live: a visit booked, moved or cancelled, or a new message in any chat, refreshes the list without a reload.
            'chats' => Inertia::live(
                $chats,
                on: [AppointmentUpdated::BROADCAST_NAME, ChatUpdated::BROADCAST_NAME],
                channel: new PrivateChannel(ChatUpdated::channelName($shop->id)),
                throttle: 400,
            ),
            'today' => ClinicTime::today($shop),
            'keptDays' => (int) config('businessos.booking.chat_kept_days_after_visit'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(BookingChat $chat, Shop $shop): array
    {
        /** @var Appointment $appointment */
        $appointment = $chat->appointment;
        $start = ClinicTime::local($shop, $appointment->starts_at)->locale(app()->getLocale());
        $canReply = $appointment->conversation?->canReplyInApp(byPerson: true) === true;

        return [
            'id' => $chat->id,
            'appointmentId' => $appointment->id,
            'conversationId' => $appointment->chat_conversation_id,
            'channel' => $chat->channel,
            'patientName' => $appointment->patient_name,
            'patientPhone' => PhoneNormalizer::format($appointment->patient_phone),
            'contactName' => $chat->contact_name,
            'serviceName' => $appointment->service_name,
            'doctorName' => $appointment->doctor?->name,
            'status' => $appointment->status->value,
            'date' => $start->toDateString(),
            'dateLabel' => $start->translatedFormat('D, j F'),
            'time' => $start->format('H:i'),
            'endTime' => ClinicTime::local($shop, $appointment->ends_at)->format('H:i'),
            'isOver' => $appointment->ends_at->isPast(),
            'canReply' => $canReply,
            'message' => [
                'text' => $this->patientMessage->text($appointment, $shop),
                'canSend' => $canReply,
                'tel' => $appointment->patient_phone !== null ? 'tel:'.$appointment->patient_phone : null,
            ],
            'messages' => array_slice($chat->messages, -40),
            'messagesTotal' => count($chat->messages),
        ];
    }
}
