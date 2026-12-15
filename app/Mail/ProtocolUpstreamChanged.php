<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * `akop:protocol-upstream` found changes in the files the direct connection's client was
 * read from. AKOP Pro writing to itself, so it carries file names and links
 * and nothing about any organization. Queued: a report, not an emergency.
 */
class ProtocolUpstreamChanged extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $files
     * @param  list<array{tag: string, url: string, at: string}>  $releases
     * @param  list<string>  $stale  watched paths that match nothing on the branch any more
     */
    public function __construct(
        public string $repo,
        public string $pinned,
        public int $commits,
        public string $compareUrl,
        public array $files,
        public array $releases,
        public array $stale = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Conexão direta: a referência mudou desde '.$this->pinned);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.protocol-upstream-changed');
    }
}
