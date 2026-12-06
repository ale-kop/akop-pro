<?php

namespace App\Mail;

use App\Support\Digest\WeeklyFigures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The one message in this application that is sent whether or not it has
 * anything to report.
 *
 * That is a deliberate exception to a rule the rest of the codebase follows and
 * documents: `akop:phone-duplicates --mail` and `whatsapp:check-tokens` write
 * only when they find something, because a weekly "all clear" teaches its reader
 * to filter it — and the thirty-first one, the one that says 1, gets filtered
 * along with the rest.
 *
 * The exception holds because this is not an alarm. It carries the numbers a
 * decision is being made from — what the week cost, whether anybody is still
 * using the product — and a decision needs the
 * quiet weeks as much as the loud ones. A baseline with the boring weeks removed
 * is not a baseline.
 *
 * **The risk is real and does not go away by being explained.** It shares an
 * inbox with the two stall alarms, which *are* exception reports, and a filter
 * trained on this one catches those too. Two things push back: the subject line
 * says when a week needs attention, and the digest is expected to be read:
 * one nobody reads is to be deleted, not kept sending.
 *
 * Queued, unlike `SchedulerStalled` and `QueueStalled`. Those two report that
 * the machinery is down and so cannot be handed to it; this one is ordinary
 * scheduled work, and a digest that failed to send is not itself an emergency.
 */
class WeeklyDigest extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public WeeklyFigures $figures,
        public string $environment,
    ) {}

    public function envelope(): Envelope
    {
        $week = $this->figures->from->format('d/m').'–'.$this->figures->to->format('d/m');

        // The marker is in the subject and not only in the body: a digest that
        // reads the same at a glance every week is one that stops being opened,
        // and the list view is where that decision gets made.
        $state = $this->figures->needsAttention() ? '⚠ ' : '';

        return new Envelope(
            subject: '['.$this->environment.'] '.$state.'AKOP Pro · semana de '.$week,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.weekly-digest',
        );
    }
}
