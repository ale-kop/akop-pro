<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The weekly canary on "one phone line, one customer record" — sent only when
 * `akop:phone-duplicates` has something to say.
 *
 * This is AKOP Pro writing to itself, not a customer notice: the recipient is
 * `akop.ops_email` and the body names organization ids, never an organization's
 * name or a customer's. The check reads across every tenant on the owner
 * connection, so anything richer than an id would copy one customer's data into
 * a message about a different one.
 *
 * Carries scalars only, like WhatsappNumberSilent and for the same reason: it
 * is queued from the scheduler, where the worker has no tenant and a serialized
 * model would come back as a ModelNotFoundException. The rows arrive already
 * flattened into strings by the command — the PG array literals are unpicked
 * there, in PHP, where they can be read and corrected.
 */
class PhoneDuplicatesFound extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array<string, string>>  $blocking
     * @param  array<int, array<string, string>>  $split
     * @param  array<int, array<string, string>>  $sellers
     */
    public function __construct(
        public array $blocking,
        public array $split,
        public array $sellers,
        public int $scanned,
        public string $environment,
        public string $database,
    ) {}

    public function envelope(): Envelope
    {
        // The environment is in the subject line, not only in the body. The
        // command already learned this lesson on screen (see its identify()):
        // a report of duplicates reads identically against a laptop and against
        // production, and the whole point of it arriving by e-mail is that it
        // is read on a phone, away from the terminal that would say which.
        return new Envelope(
            subject: '['.$this->environment.'] Números duplicados encontrados',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.phone-duplicates-found',
        );
    }
}
