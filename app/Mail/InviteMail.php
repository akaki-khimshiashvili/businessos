<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InviteMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $url, public string $shopName, public string $inviterName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __(':name invited you to :shop on BusinessOS', ['name' => $this->inviterName, 'shop' => $this->shopName]));
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.invite',
            with: ['days' => config('businessos.auth.invite_ttl_days')],
        );
    }
}
