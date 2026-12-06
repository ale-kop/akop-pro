<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * The second alert in this application that is **not** queued, and the one
 * where saying so is barely necessary: this message reports that the queue is
 * not running. Handing it to a worker would file it behind the outage it
 * describes, where it would sit until somebody noticed by other means — which
 * is the whole thing this exists to replace.
 *
 * `SchedulerStalled` refuses the queue for the more general form of the same
 * reason. Both are sent synchronously from a web request, and
 * `WatchBackgroundWork` wraps that in `rescue()` so a refused send never
 * becomes the salesperson's error page.
 */
class QueueStalled extends Mailable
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
            subject: '['.$this->environment.'] A fila parou',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.queue-stalled',
        );
    }
}
