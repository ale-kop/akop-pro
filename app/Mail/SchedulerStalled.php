<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * The one alert in this application that is **not** queued.
 *
 * Every other Mailable here implements ShouldQueue, and this one deliberately
 * does not. A queued message is handed to a worker, and the outage it reports
 * is one where scheduled work has stopped — the state of the queue is exactly
 * what is in question. Queueing the alarm about the machinery, through the
 * machinery, is how it arrives never.
 *
 * The cost is a synchronous SMTP round trip on one unlucky web request, once a
 * day at most. That is `WatchSchedulerPulse`'s reason for wrapping this in
 * `rescue()`: a refused send must not become the salesperson's error page.
 */
class SchedulerStalled extends Mailable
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
            subject: '['.$this->environment.'] O agendador parou',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.scheduler-stalled',
        );
    }
}
