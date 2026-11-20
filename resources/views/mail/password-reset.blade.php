<x-mail::message>
# {{ __('Reset your password') }}

{{ __('We received a request to reset your password. The link works once and expires in :minutes minutes.', ['minutes' => $minutes]) }}

<x-mail::button :url="$url">
{{ __('Choose a new password') }}
</x-mail::button>

{{ __('If you did not ask for this, ignore this email. Your password stays the same.') }}

{{ config('app.name') }}
</x-mail::message>
