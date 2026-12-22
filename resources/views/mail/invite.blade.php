<x-mail::message>
@php
    $shopName = \App\Support\MailText::escape($shopName);
    $inviterName = \App\Support\MailText::escape($inviterName);
@endphp
# {{ __('You are invited to :shop', ['shop' => $shopName]) }}

{{ __(':name invited you to help run :shop on BusinessOS.', ['name' => $inviterName, 'shop' => $shopName]) }}

<x-mail::button :url="$url">
{{ __('Accept invite') }}
</x-mail::button>

{{ __('The invite expires in :days days.', ['days' => $days]) }}

{{ config('app.name') }}
</x-mail::message>
