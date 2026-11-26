<?php

namespace App\Mail;

use App\Models\OpsAlert;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An alert for the operators (English, like the console). Sent right away, never queued: the queue may be down.
 */
class OpsAlertMail extends Mailable
{
    public function __construct(public OpsAlert $alert, public ?string $prefix, public string $link) {}

    public function envelope(): Envelope
    {
        $tag = match ($this->alert->level) {
            'critical' => '[CRITICAL]',
            'error' => '[ERROR]',
            'info' => '[NEW]',
            default => '[WARNING]',
        };

        return new Envelope(subject: trim(($this->prefix !== null ? "{$this->prefix}: " : '')."{$tag} {$this->alert->title}"));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.ops-alert', with: [
            'alert' => $this->alert,
            'prefix' => $this->prefix,
            'link' => $this->link,
            'details' => collect($this->alert->context ?? [])
                ->map(fn (mixed $value): string => is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value))
                ->all(),
        ]);
    }
}
