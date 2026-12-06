<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The recovery link, in the product's own language and livery.
 *
 * This replaces `Illuminate\Auth\Notifications\ResetPassword`, which is the one
 * message in the app nobody wrote — and therefore the one that arrived in
 * English ("Hello! / You are receiving this email because…") while every other
 * mail was pt-BR. `lang/pt_BR` carries `passwords.php`, so the *toast* announcing
 * the mail was translated and the mail it announced was not.
 *
 * A `lang/pt_BR.json` would have fixed the language and left the message looking
 * unlike every other one the customer gets from us — which, on the one screen
 * where somebody is already worried about their account, reads as phishing.
 *
 * The URL is built by the caller (`User::sendPasswordResetNotification()`) and
 * travels as a scalar: the worker rendering this has no request to build a
 * route from.
 */
class PasswordResetLink extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $url,
        public int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Redefinição de senha no '.config('app.name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.password-reset',
        );
    }
}
