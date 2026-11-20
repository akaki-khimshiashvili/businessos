<x-mail::message>
# {{ __('Your code') }}

{{ $intro }}

<x-mail::panel>
<div style="font-size: 32px; font-weight: 700; letter-spacing: 8px; text-align: center; font-variant-numeric: tabular-nums;">{{ $code }}</div>
</x-mail::panel>

{{ __('The code expires in :minutes minutes. If you did not request it, you can ignore this email; someone may have typed your address by mistake.', ['minutes' => $minutes]) }}

{{ config('app.name') }}
</x-mail::message>
