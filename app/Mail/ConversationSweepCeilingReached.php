<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * An organization's conversation reads reached the month's ceiling, so the
 * hourly sweep has stopped for it.
 *
 * Staff mail: it goes to `akop.ops_email` and names the organization by id,
 * like `PhoneDuplicatesFound`. Scalars only, because it is queued from the
 * scheduler and the worker has no tenant.
 */
class ConversationSweepCeilingReached extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public int $organizationId,
        public string $spent,
        public string $ceiling,
        public string $month,
        public string $environment,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.$this->environment.'] Organização '.$this->organizationId.' atingiu o teto dos resumos',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.conversation-sweep-ceiling-reached',
        );
    }
}
