<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the address an account is leaving that it is being left — replaced by
 * another, or removed by an administrator (`$newAddress` null).
 *
 * Sent to the old one, never the new: the new one just proved itself, and the
 * old one is the only place the owner would hear about it if somebody holding
 * their phone or their session moved recovery to an inbox of their own.
 */
class EmailAddressChanged extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $previousAddress,
        public ?string $newAddress,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'O e-mail da sua conta no '.config('app.name').' mudou',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.email-address-changed',
        );
    }
}
