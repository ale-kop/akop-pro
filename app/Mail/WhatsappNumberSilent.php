<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Warning that a WhatsApp number has gone quiet with no error and no expired
 * token to explain it — the common case is nobody opening the WhatsApp
 * Business app on the phone within Meta's ≤14-day Coexistence window.
 *
 * Carries scalars only, on purpose: queued by whatsapp:check-tokens, which
 * runs in the scheduler with no tenant. See WhatsappTokenExpiring for why a
 * model here would die in a ModelNotFoundException on the worker.
 *
 * Two readers, as WhatsappTokenExpiring has: the line's owner, who holds the
 * phone, gets the copy linking into their own home (`$reconnectUrl`); an
 * administrator gets the one naming whose line it is (`$ownerName`).
 */
class WhatsappNumberSilent extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $organizationName,
        public string $numberLabel,
        public Carbon $lastEventAt,
        public int $silentDays,
        public ?string $recipientName = null,
        public ?string $reconnectUrl = null,
        public ?string $ownerName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Seu WhatsApp parou de receber mensagens',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.whatsapp-number-silent',
        );
    }
}
