@php
    $e = fn (?string $text): string => \App\Support\MailText::escape($text);
    $patientName = $e($patientName);
    $serviceName = $e($serviceName);
    $doctorName = $e($doctorName);
    $clinicName = $e($clinicName);
    $clinicAddress = $e($clinicAddress);
    $clinicPhone = $e($clinicPhone);
    $everyday = $terms->isActive();
    $about = ['clinic' => $clinicName];
@endphp
<x-mail::message>
# {{ $everyday ? match ($kind) {
    'received' => __('We received your booking request'),
    'confirmed' => __('Your booking is confirmed'),
    'declined' => __('Your booking request was declined'),
    'moved' => __('Your booking was moved'),
    default => __('Your booking was cancelled'),
} : match ($kind) {
    'received' => __('We received your booking request'),
    'confirmed' => __('Your visit is confirmed'),
    'declined' => __('Your booking request was declined'),
    'moved' => __('Your visit was moved'),
    default => __('Your visit was cancelled'),
} }}

{{ __('Hello :name,', ['name' => $patientName]) }}

@if ($everyday)
@if ($kind === 'received')
{{ __(':clinic will confirm your booking soon. We will email you when it does.', $about) }}
@elseif ($kind === 'confirmed')
{{ __('Your booking at :clinic is confirmed. See you soon!', $about) }}
@elseif ($kind === 'declined')
{{ __('Unfortunately :clinic could not take this booking. Please choose another time or call us.', $about) }}
@elseif ($kind === 'moved')
{{ __(':clinic moved your booking to a new time.', $about) }}
@else
{{ __('Your booking was cancelled.') }}
@endif
@else
@if ($kind === 'received')
{{ $terms->t('The clinic will confirm your visit soon. We will email you when it does.') }}
@elseif ($kind === 'confirmed')
{{ $terms->t('The clinic confirmed your visit.') }}
@elseif ($kind === 'declined')
{{ $terms->t('The clinic could not take this booking. Please choose another time or call the clinic.') }}
@elseif ($kind === 'moved')
{{ $terms->t('The clinic moved your visit to a new time.') }}
@else
{{ __('Your visit was cancelled.') }}
@endif
@endif

**{{ $when }}**
@if ($serviceName)
<br>{{ $serviceName }}
@endif
@if ($doctorName)
<br>{{ $doctorName }}
@endif
<br>{{ $clinicName }}@if ($clinicAddress), {{ $clinicAddress }}@endif

@if ($clinicPhone)
{{ __('Questions? Call :phone.', ['phone' => $clinicPhone]) }}
@endif

@if ($manageUrl && in_array($kind, ['received', 'confirmed', 'moved'], true))
<x-mail::button :url="$manageUrl">
{{ $everyday ? __('See or change your booking') : __('See or change your visit') }}
</x-mail::button>
@endif

{{ config('app.name') }}
</x-mail::message>
