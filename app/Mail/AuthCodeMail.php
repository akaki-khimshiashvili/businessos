<?php

namespace App\Mail;

use App\Enums\AuthCodePurpose;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AuthCodeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $code, public AuthCodePurpose $purpose) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __(':code is your BusinessOS code', ['code' => $this->code]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.auth-code',
            with: [
                'intro' => $this->purpose === AuthCodePurpose::Login
                    ? __('Use this code to finish signing in to BusinessOS.')
                    : __('Use this code to confirm your email address.'),
                'minutes' => config('businessos.auth.code_ttl_minutes'),
            ],
        );
    }
}
