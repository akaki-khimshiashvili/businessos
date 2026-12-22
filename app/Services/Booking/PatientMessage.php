<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Shop;
use App\Support\Terms;

/**
 * The ready text to send or read to a patient about their visit, in their language (ka, en or ru).
 */
class PatientMessage
{
    public function text(Appointment $appointment, Shop $shop): string
    {
        $locale = $this->locale($appointment, $shop);
        $at = ClinicTime::local($shop, $appointment->starts_at)->locale($locale);
        $values = [
            'name' => $appointment->patient_name,
            'clinic' => $shop->name,
            'date' => $at->translatedFormat('j F'),
            'time' => $at->format('H:i'),
            'doctor' => (string) $appointment->doctor?->name,
        ];

        $kind = match (true) {
            $appointment->status === AppointmentStatus::Cancelled => 'cancelled',
            $appointment->attention !== null => 'problem',
            $appointment->original_doctor_id !== null => 'doctor',
            default => 'reminder',
        };

        if ($locale === 'ru') {
            return strtr(match ($kind) {
                'cancelled' => 'Здравствуйте, :name! Это :clinic. Ваш визит :date в :time отменён. Напишите нам, чтобы записаться снова.',
                'problem' => 'Здравствуйте, :name! Это :clinic. К сожалению, ваш визит :date в :time нужно перенести. Какое время вам удобно?',
                'doctor' => 'Здравствуйте, :name! Это :clinic. Ваш визит :date в :time остаётся в силе, вас примет :doctor.',
                default => 'Здравствуйте, :name! Это :clinic. Напоминаем о визите :date в :time, врач: :doctor.',
            }, collect($values)->mapWithKeys(fn (string $value, string $key): array => [':'.$key => $value])->all());
        }

        $text = Terms::forShop($shop)->apply(__(match ($kind) {
            'cancelled' => 'Hello :name, this is :clinic. Your visit on :date at :time is cancelled. Write to us to book again.',
            'problem' => 'Hello :name, this is :clinic. We are sorry, your visit on :date at :time needs to be moved. What time suits you?',
            'doctor' => 'Hello :name, this is :clinic. Your visit on :date at :time stays the same, and you will be seen by :doctor.',
            default => 'Hello :name, this is :clinic. A reminder of your visit on :date at :time with :doctor.',
        }, [], $locale));

        return strtr($text, collect($values)->mapWithKeys(fn (string $value, string $key): array => [':'.$key => $value])->all());
    }

    private function locale(Appointment $appointment, Shop $shop): string
    {
        $conversation = $appointment->conversation;

        if ($conversation === null) {
            return $shop->buyerLanguage();
        }

        // The shop is known here: reading it from the chat would load it once per chat (and lazy loading is not allowed).
        $conversation->setRelation('shop', $shop);

        $last = collect($conversation->currentMessages())->reverse()->first(fn (array $message): bool => ! $message['fromShop'] && trim($message['text']) !== '');

        return preg_match('/\p{Cyrillic}/u', (string) ($last['text'] ?? '')) === 1 ? 'ru' : $conversation->buyerLocale();
    }
}
