<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Carries the code that proves an address belongs to whoever asked to put it on
 * their account (`VerifyEmailAddress`).
 *
 * Scalars rather than the `User`: the code goes to the address being proved,
 * which is not the one on the account yet, and a model here would invite the
 * mail to read the wrong one.
 */
class EmailVerificationCode extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $code,
        public int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Seu código para confirmar o e-mail no '.config('app.name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.email-verification-code',
        );
    }
}
