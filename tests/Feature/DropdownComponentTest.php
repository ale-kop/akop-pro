<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * `x-forms.dropdown` and `x-forms.dropdown-item` — the menu behind an
 * "Opções"-style button.
 *
 * What is defended is the markup the behaviour rests on; placement is a
 * measurement in the browser (`header.js`) and cannot be asserted from PHP:
 *
 * - the trigger and the panel are tied by `popovertarget` / `id`, and the panel
 *   is a native `popover` — the reason it is not clipped by the breadcrumb
 *   row's `overflow-hidden`;
 * - an action row is a real **submit** button next to `data-ak-ajax` (`type="button"`
 *   there kills Enter, AGENTS.md), inside a form of its own;
 * - a row can be a link, or a label that opens a file input, without becoming a
 *   button that does nothing.
 */
class DropdownComponentTest extends TestCase
{
    public function test_the_trigger_points_at_a_native_popover_panel(): void
    {
        $html = Blade::render('<x-forms.dropdown id="menu-x" label="Opções" align="end">x</x-forms.dropdown>');

        $this->assertStringContainsString('popovertarget="menu-x"', $html);
        $this->assertMatchesRegularExpression('/<div id="menu-x" popover[^>]*data-ak-dropdown[^>]*data-align="end"/', $html);
        $this->assertStringContainsString('Opções', $html);
    }

    public function test_an_action_row_is_a_submit_button_in_its_own_form(): void
    {
        $html = Blade::render('<x-forms.dropdown-item action="/organization" :fields="[\'show_brand_name\' => 0]" icon="eye">Esconder</x-forms.dropdown-item>');

        $this->assertMatchesRegularExpression('/<form id="(dd-[A-Za-z0-9]+)">/', $html);
        $this->assertStringContainsString('name="show_brand_name" value="0"', $html);
        $this->assertStringContainsString('name="_method" value="PATCH"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('data-ak-action="/organization"', $html);

        preg_match('/<button[^>]*data-ak-ajax[^>]*>/', $html, $button);
        $this->assertStringContainsString('type="submit"', $button[0]);
        $this->assertStringNotContainsString('type="button"', $button[0]);

        // The button names its own form, so two rows in one menu never post each other's fields.
        preg_match('/<form id="([^"]+)"/', $html, $form);
        $this->assertStringContainsString('data-ak-ajax="'.$form[1].'"', $html);
    }

    public function test_a_disabled_action_cannot_be_clicked(): void
    {
        $html = Blade::render('<x-forms.dropdown-item action="/x" :disabled="true">Não</x-forms.dropdown-item>');

        $this->assertMatchesRegularExpression('/<button[^>]*disabled/', $html);
    }

    public function test_a_row_can_be_a_link_or_a_label_for_a_file_input(): void
    {
        $link = Blade::render('<x-forms.dropdown-item href="/clientes">Clientes</x-forms.dropdown-item>');
        $this->assertStringContainsString('<a href="/clientes"', $link);

        $label = Blade::render('<x-forms.dropdown-item for="logo-input">Enviar</x-forms.dropdown-item>');
        $this->assertStringContainsString('<label for="logo-input"', $label);
        $this->assertStringNotContainsString('<button', $label);
    }
}
