<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every semantic colour utility in a Blade file resolves to a token that
 * actually exists in `@theme`.
 *
 * **A Tailwind class naming a colour that was never defined is not an error.**
 * It compiles to nothing, ships, and the element simply renders unpainted —
 * which on a light background usually means transparent, and transparent
 * against a light page is invisible rather than obviously broken. Nothing in
 * the build, the linter or the browser console says a word.
 *
 * That is not hypothetical here: `border-hot-line` shipped on the support
 * screen, because `--color-good-line` and `--color-bad-line` both exist and
 * `hot` has only `--color-hot` and `--color-hot-soft`. The pattern was right,
 * the token was not, and it looked exactly like a border that was meant to be
 * subtle.
 *
 * Only the project's own palette is checked. Tailwind's built-in colours
 * (`white`, `black`, `transparent`) are deliberately outside the scan — they
 * are guaranteed by the framework, and including them would mean maintaining a
 * copy of its palette here.
 */
class DesignTokensTest extends TestCase
{
    /**
     * The families defined in `resources/css/app.css`. A new family added there
     * has to be added here too, or its typos go unchecked.
     */
    private const FAMILIES = [
        'canvas', 'surface', 'raised', 'cream', 'brand', 'done',
        'ink', 'body', 'muted', 'faint', 'meta',
        'line', 'accent', 'good', 'bad', 'hot',
        'm-ink', 'm-text', 'm-muted', 'm-blue', 'm-indigo', 'm-violet',
        'm-lilac', 'm-amber',
    ];

    public function test_every_colour_utility_names_a_token_that_exists(): void
    {
        $defined = $this->definedTokens();
        $missing = [];

        foreach ($this->bladeFiles() as $file) {
            foreach ($this->colourUtilities($file->getContents()) as $line => $utilities) {
                foreach ($utilities as $utility => $colour) {
                    if (! in_array($colour, $defined, true)) {
                        $missing[] = sprintf(
                            '%s:%d — %s (não existe --color-%s)',
                            str_replace(base_path().'/', '', $file->getPathname()),
                            $line,
                            $utility,
                            $colour,
                        );
                    }
                }
            }
        }

        $this->assertSame([], $missing, "Classes de cor apontando para tokens inexistentes:\n".implode("\n", $missing));
    }

    /**
     * @return array<int, string>
     */
    private function definedTokens(): array
    {
        preg_match_all(
            '/--color-([a-z0-9-]+)\s*:/',
            (string) file_get_contents(resource_path('css/app.css')),
            $matches,
        );

        return $matches[1];
    }

    /**
     * Colour utilities, keyed by the line they appear on so a failure points at
     * one.
     *
     * `border` carries an optional side (`border-b-bad-line`), and any utility
     * may carry an opacity (`/90`) or a variant prefix (`hover:`,
     * `group-data-[open=true]:`) — the match starts at the utility itself, so
     * prefixes take care of themselves.
     *
     * @return array<int, array<string, string>>
     */
    private function colourUtilities(string $contents): array
    {
        $families = implode('|', array_map('preg_quote', self::FAMILIES));
        $found = [];

        foreach (explode("\n", $contents) as $index => $line) {
            preg_match_all(
                '/\b((?:bg|text|border(?:-[trblxyse])?|ring|fill|stroke|divide|outline|from|to|via)-((?:'.$families.')(?:-[a-z0-9]+)*))\b/',
                $line,
                $matches,
                PREG_SET_ORDER,
            );

            foreach ($matches as $match) {
                $found[$index + 1][$match[1]] = $match[2];
            }
        }

        return $found;
    }

    private function bladeFiles(): Finder
    {
        return Finder::create()
            ->files()
            ->in(resource_path('views'))
            // The preserved reference mockups carry their own isolated CSS and
            // deliberately do not follow the design system — see CLAUDE.md.
            ->notPath('reference')
            ->name('*.blade.php');
    }
}
