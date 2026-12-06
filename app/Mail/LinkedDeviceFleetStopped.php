<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The sidecar stopped every direct-connection session at once (`FleetState`). Not
 * queued, like the stall alerts: it is sent from `direct:drain` inside
 * `rescue()`, and the queue may be one of the things that is down.
 */
class LinkedDeviceFleetStopped extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?string $reason,
        public string $environment,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.$this->environment.'] A conexão direta parou todos os aparelhos',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.linked-device-fleet-stopped',
        );
    }
}
