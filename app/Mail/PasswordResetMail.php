<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Reset your BusinessOS password'));
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.password-reset',
            with: ['minutes' => config('businessos.auth.password_reset_ttl_minutes')],
        );
    }
}
