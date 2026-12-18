<x-mail::message>
# {{ match ($kind) {
    'received' => __('We received your booking request'),
    'confirmed' => __('Your visit is confirmed'),
    'declined' => __('Your booking request was declined'),
    'moved' => __('Your visit was moved'),
    default => __('Your visit was cancelled'),
} }}

{{ __('Hello :name,', ['name' => $patientName]) }}

@if ($kind === 'received')
{{ __('The clinic will confirm your visit soon. We will email you when it does.') }}
@elseif ($kind === 'confirmed')
{{ __('The clinic confirmed your visit.') }}
@elseif ($kind === 'declined')
{{ __('The clinic could not take this booking. Please choose another time or call the clinic.') }}
@elseif ($kind === 'moved')
{{ __('The clinic moved your visit to a new time.') }}
@else
{{ __('Your visit was cancelled.') }}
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
{{ __('See or change your visit') }}
</x-mail::button>
@endif

{{ config('app.name') }}
</x-mail::message>
