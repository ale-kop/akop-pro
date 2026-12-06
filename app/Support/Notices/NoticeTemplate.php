<?php

namespace App\Support\Notices;

/**
 * One template as Meta holds it: what `assistant:install-templates` creates and
 * compares against. A notice can have two while a new version waits for
 * approval and the current one keeps sending.
 */
final readonly class NoticeTemplate
{
    /**
     * @param  array<int, string>  $examples  one per body variable, for Meta's review
     * @param  ?string  $buttonUrl  the URL button's address, `{{1}}` at the end; null for no button
     */
    public function __construct(
        public string $name,
        public string $body,
        public array $examples,
        public ?string $buttonUrl = null,
    ) {}

    /**
     * @return ?array{text: string, url: string, example: string}
     */
    public function button(): ?array
    {
        if ($this->buttonUrl === null) {
            return null;
        }

        return [
            'text' => 'Abrir no AKOP Pro',
            'url' => $this->buttonUrl,
            'example' => str_replace('{{1}}', '123', $this->buttonUrl),
        ];
    }
}
