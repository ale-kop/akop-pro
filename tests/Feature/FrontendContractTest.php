<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Tests the front end's wiring rather than the product, the way
 * `TenancyContractTest` does for jobs: both halves of the failure it guards
 * have no symptom of their own.
 *
 * A module nothing imports is dead weight that reads as a feature — twenty
 * of them sat in `resources/js/modules` (masks, tabs, a second smart-select,
 * a rich-text editor whose ProseMirror chunk shipped on every page), each
 * documented in frontend.md as something the app could do. A `data-ak-*`
 * hook nothing handles is the mirror image: markup that promises a behaviour,
 * renders, and silently does nothing.
 */
class FrontendContractTest extends TestCase
{
    /**
     * Hooks that are not a module's business, with the reason.
     */
    private const EXCUSED_HOOKS = [
        // An anchor InlineEditComponentTest finds the editor by.
        'data-ak-inline-edit-editor',
        // Handled by the component kit's own page script — a demo, not a module.
        'data-ak-demo-spin',
    ];

    public function test_every_module_is_imported_by_something(): void
    {
        $sources = $this->jsSources();

        foreach ($this->files(resource_path('js/modules'), '*.js') as $path => $source) {
            $name = basename($path, '.js');
            $pattern = '/(from|import)\s+[\'"]\.{1,2}\/(modules\/)?'.preg_quote($name, '/').'(\.js)?[\'"]/';

            $importers = array_filter(
                $sources,
                fn (string $code, string $file) => $file !== $path && preg_match($pattern, $code),
                ARRAY_FILTER_USE_BOTH,
            );

            $this->assertNotEmpty($importers, "resources/js/modules/{$name}.js is imported by nothing: delete it or register it in app.js.");
        }
    }

    public function test_every_hook_in_a_view_has_a_handler(): void
    {
        $js = implode("\n", $this->jsSources());

        $hooks = [];
        foreach ([resource_path('views'), app_path()] as $dir) {
            foreach ($this->files($dir, '*.php') as $source) {
                // A Blade comment is not markup — the ones saying why a hook
                // is gone name it.
                $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source);
                preg_match_all('/data-ak-[a-z0-9-]+/', $source, $matches);
                $hooks = [...$hooks, ...$matches[0]];
            }
        }

        foreach (array_diff(array_unique($hooks), self::EXCUSED_HOOKS) as $hook) {
            // Read either by its attribute name or through `dataset`.
            $dataset = lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', substr($hook, 5)))));

            $this->assertTrue(
                str_contains($js, $hook) || preg_match('/\b'.$dataset.'\b/', $js) === 1,
                "{$hook} is in a view, but no JS module reads it.",
            );
        }
    }

    /**
     * One mechanism for every menu: the native `popover`, which
     * x-forms.dropdown wraps. The header and the mobile section nav used to
     * run on a second, hand-written one.
     */
    public function test_no_menu_runs_on_a_private_open_close(): void
    {
        $everything = implode("\n", [
            ...$this->jsSources(),
            ...$this->files(resource_path('views'), '*.blade.php'),
        ]);

        // An attribute or a selector — the comments that say why it is gone
        // name it too.
        $this->assertDoesNotMatchRegularExpression('/data-ak-pop(-panel)?(=|\])/', $everything);
    }

    /**
     * @return array<string, string> path => source
     */
    private function jsSources(): array
    {
        return $this->files(resource_path('js'), '*.js');
    }

    /**
     * @return array<string, string> path => source
     */
    private function files(string $dir, string $pattern): array
    {
        $files = [];
        foreach (Finder::create()->files()->in($dir)->name($pattern) as $file) {
            $files[$file->getRealPath()] = $file->getContents();
        }

        return $files;
    }
}
