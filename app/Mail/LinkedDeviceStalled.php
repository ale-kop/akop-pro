<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Not queued, like the other two stall alerts: one of the things it can be
 * reporting is a stopped queue host, and it is sent from a web request by
 * `WatchBackgroundWork`, inside `rescue()`.
 */
class LinkedDeviceStalled extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?Carbon $lastBeatAt,
        public int $staleMinutes,
        public string $environment,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.$this->environment.'] A conexão direta parou',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.linked-device-stalled',
        );
    }
}
