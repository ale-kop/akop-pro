<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the account's verified address that its handset was replaced, or
 * disconnected (`$replaced` false). See `AnnounceHandsetChange`.
 */
class HandsetChanged extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $previousNumber,
        public bool $replaced,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'O celular da sua conta no '.config('app.name').' mudou',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.handset-changed',
        );
    }
}
