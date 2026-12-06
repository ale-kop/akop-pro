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
 * Warning that a customer's WhatsApp connection is about to stop (or already
 * has).
 *
 * It carries scalars only, on purpose: the e-mail is queued by
 * whatsapp:check-tokens, which runs in the scheduler with no tenant. A model
 * serialized here would be restored by the worker with BelongsToOrganization's
 * global scope active and no organization set — the query would not find the row
 * and the job would die in a ModelNotFoundException, in precisely the warning
 * that exists so the account does not go quiet unnoticed.
 *
 * Two readers, one Mailable. A connection is renewed only from the handset whose
 * line it is, on that person's own home, so the line's owner gets the version
 * that says "you" and links straight into the flow (`$reconnectUrl`). An
 * administrator cannot redo it for them, so theirs names whose line it is
 * (`$lines`) and links to the organization's number list.
 */
class WhatsappTokenExpiring extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $organizationName,
        public string $wabaId,
        public Carbon $expiresAt,
        public bool $expired,
        /** @var list<array{number: string, owner: ?string}> */
        public array $lines = [],
        public ?string $recipientName = null,
        public ?string $reconnectUrl = null,
    ) {}

    /**
     * Whether this copy goes to the person who has to act on it.
     */
    public function toLineOwner(): bool
    {
        return $this->reconnectUrl !== null;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->expired
                ? 'Sua conexão do WhatsApp expirou'
                : 'Sua conexão do WhatsApp expira '.$this->expiresAt->diffForHumans(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.whatsapp-token-expiring',
        );
    }
}
