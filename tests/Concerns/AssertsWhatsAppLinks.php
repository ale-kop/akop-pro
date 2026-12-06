<?php

namespace Tests\Concerns;

use Dom\HTMLDocument;

/**
 * A link out to WhatsApp opens in a new tab, never over the page it came from.
 *
 * The pages that carry one are usually waiting on what happens over there — the
 * sign-in page polls for the `LOGIN` reply, the profile for the pairing — and a
 * `wa.me` link that replaces them loses that moment along with the person's
 * place in AKOP Pro. Parsed with the HTML5 parser rather than searched as text,
 * so an attribute on the wrong element does not count.
 */
trait AssertsWhatsAppLinks
{
    protected function assertWhatsAppLinksOpenElsewhere(string $html, int $atLeast = 1): void
    {
        $document = HTMLDocument::createFromString(
            str_contains($html, '<html') ? $html : '<!doctype html><body>'.$html,
            LIBXML_NOERROR,
        );

        $links = iterator_to_array($document->querySelectorAll('a[href*="wa.me"]'));

        $this->assertGreaterThanOrEqual($atLeast, count($links), 'Expected a link out to WhatsApp on the page.');

        foreach ($links as $link) {
            $this->assertSame('_blank', $link->getAttribute('target'), $link->getAttribute('href').' replaces the page.');
            $this->assertStringContainsString('noopener', (string) $link->getAttribute('rel'));
        }

        $this->assertCount(
            0,
            $document->querySelectorAll('[data-ak-url*="wa.me"]'),
            'A WhatsApp link through data-ak-url — an <a target="_blank"> says it in the markup.',
        );
    }
}
