<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Isto aqui parece repetido — é?" — sent only when `assistant:duplicate-report`
 * has something to ask.
 *
 * Unlike `PhoneDuplicatesFound`, which is AKOP Pro writing to itself, this goes
 * to the salesperson and names their customers. That is the whole reason it can
 * carry titles at all: on an ops inbox, unfiltered and read by staff, an agenda
 * title would copy one organization's data out of the tenant that owns it.
 *
 * Carries scalars only, like every other Mailable queued from the scheduler.
 * The worker has no tenant, so a serialized `AgendaEntry` would come back from
 * an RLS-filtered query as a ModelNotFoundException; the command flattens the
 * rows inside the tenant, where they can still be read.
 *
 * Queued. A report that failed to send is ordinary scheduled work going wrong,
 * not an emergency — the opposite of `SchedulerStalled`, which cannot be handed
 * to the machinery it is reporting on.
 */
class AgendaDuplicatesFound extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{customer: string, title: string, repeats: string, when: string, url: string}>  $rows
     */
    public function __construct(
        public string $sellerName,
        public array $rows,
        public int $days,
        public string $environment,
    ) {}

    public function envelope(): Envelope
    {
        $count = count($this->rows);

        // The count is in the subject because the whole message is a question
        // with a size: one repetition is worth a glance on a phone and six is
        // worth opening the app. The environment rides along for the reason
        // `PhoneDuplicatesFound` gives — this is read away from any terminal
        // that would say which database it came from — and only outside
        // production, where a prefix on every subject would be noise on the one
        // copy that matters.
        $subject = $count === 1
            ? '1 item da agenda parece repetido'
            : "{$count} itens da agenda parecem repetidos";

        return new Envelope(
            subject: $this->environment === 'production' ? $subject : "[{$this->environment}] {$subject}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.agenda-duplicates-found',
        );
    }
}
