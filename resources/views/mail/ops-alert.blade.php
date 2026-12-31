<x-mail::message>
# {{ $prefix !== null ? $prefix.': ' : '' }}{{ \App\Support\MailText::escape($alert->title) }}

@if ($alert->level !== 'info')
**Level:** {{ ucfirst($alert->level) }} · **Seen:** {{ $alert->occurrences }} {{ $alert->occurrences === 1 ? 'time' : 'times' }} · **First:** {{ $alert->first_seen_at->format('j M Y, H:i') }} · **Last:** {{ $alert->last_seen_at->format('j M Y, H:i') }}
@endif

@if ($alert->body)
{{ \App\Support\MailText::escape($alert->body) }}
@endif

@if ($details !== [])
<x-mail::panel>
@foreach ($details as $label => $value)
**{{ \App\Support\MailText::escape($label) }}:** {{ \App\Support\MailText::escape(\Illuminate\Support\Str::limit($value, 300)) }}<br>
@endforeach
</x-mail::panel>
@endif

<x-mail::button :url="$link">
{{ $alert->level === 'info' ? 'Open in the console' : 'Open alerts in the console' }}
</x-mail::button>

{{ config('app.name') }} · {{ app()->environment() }}
</x-mail::message>
