<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `x-forms.inline-edit` — the text that becomes editable in place.
 *
 * **What is being defended is that it has no size of its own.** The editor was
 * an `x-forms.input`: 40px tall, `w-64` wide, `text-sm`, with a confirm and a
 * cancel button beside it. Against the customer's 25px name it rendered
 * *smaller* than the text it replaced; against a phone number in the fact row
 * it was 344×40 where the value was 108×21, so clicking a field pushed the
 * whole row down a line. The fix is that the control inherits its typography
 * and is sized to its own text.
 *
 * None of that can be asserted from PHP — it is CSS and a measurement in the
 * browser, and this project does not click through a browser. What *can* be
 * asserted is the markup the behaviour rests on, and each test below is one
 * mistake that would put the box back or break saving silently:
 *
 * - a fixed width or a nested `x-forms.input` returning to the editor;
 * - the save button being anything other than a real submit, which kills Enter
 *   with no visible error (AGENTS.md, and `PublicPagesTest` guards the same
 *   rule on the guest forms);
 * - the confirm button coming back, which would make blur-to-save a second way
 *   to do the same thing.
 */
class InlineEditComponentTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * The editor may not carry a width, and may not be an `x-forms.input`.
     *
     * Those are the two ways the box comes back. `w-64` is what made the field
     * three times wider than the phone number it replaced, and the input
     * component brings a height, a border and `text-sm` with it — which is what
     * made the same control render smaller than the customer's name.
     */
    public function test_the_editor_carries_no_width_and_no_height_of_its_own(): void
    {
        $html = $this->render();

        $editor = $this->tag($html, 'data-ak-inline-edit-editor');

        $this->assertDoesNotMatchRegularExpression('/\bw-\d/', $editor, 'The editor got a fixed width back.');
        $this->assertDoesNotMatchRegularExpression('/\bh-\d/', $editor, 'The editor got a fixed height back.');

        // The mark of `x-forms.input`: it is the only thing here that would
        // bring `h-10`, a border and its own `text-sm`.
        $this->assertStringNotContainsString('rounded-field border', $editor);
    }

    /**
     * The input inherits its typography instead of declaring one.
     *
     * `font: inherit` lives in app.css because Tailwind has no utility for it,
     * and it is the single line that lets one component serve a 25px heading
     * and a 14px value. A `text-sm` (or any `text-*`) on this input is the
     * regression.
     */
    public function test_the_input_declares_no_type_scale_of_its_own(): void
    {
        $input = $this->tag($this->render(), 'data-ak-inline-edit-input');

        $this->assertMatchesRegularExpression('/\btext-inherit\b/', $input);
        $this->assertDoesNotMatchRegularExpression('/\btext-(xs|sm|base|lg|xl|2xl)\b/', $input);

        $css = (string) file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression(
            '/\[data-ak-inline-edit-input\]\s*\{[^}]*font:\s*inherit/',
            $css,
            'font: inherit is what makes the component size-less — nothing else does it.',
        );
    }

    /**
     * The one button that saves is a submit button.
     *
     * `type="button"` on the control carrying `data-ak-ajax` keeps the click
     * working and kills Enter, with nothing in the console: implicit submission
     * only happens when a form has a submit button. Here Enter is one of the
     * two ways to save, so the failure would be half the feature, silently.
     */
    public function test_the_control_that_saves_is_a_submit_button(): void
    {
        $save = $this->tag($this->render(), 'data-ak-inline-edit-submit');

        $this->assertStringContainsString('data-ak-ajax=', $save);
        $this->assertStringNotContainsString('type="button"', $save);
    }

    /**
     * Confirming is Enter or leaving the field, and there is no third way.
     *
     * A ✓ coming back would not be a spare affordance — it would be a second
     * path into the same save, with its own loading state and its own idea of
     * whether anything changed.
     */
    public function test_there_is_no_confirm_button(): void
    {
        $html = $this->render();

        $this->assertStringNotContainsString('data-ak-inline-edit-confirm', $html);
        $this->assertStringContainsString('data-ak-inline-edit-cancel', $html);
    }

    /**
     * A refused value has somewhere to say so, and it is inside the component.
     *
     * The alternative that was rejected is a modal in the middle of the screen:
     * it takes the person away from the field holding the value they have to
     * correct. `role="alert"` because the message appears without the reader
     * having asked for it.
     */
    public function test_it_carries_its_own_place_for_a_validation_message(): void
    {
        $message = $this->tag($this->render(), 'data-ak-inline-edit-error');

        $this->assertStringContainsString('role="alert"', $message);
        $this->assertStringContainsString('absolute', $message, 'A message that reflows would move the field out from under the cursor.');
        $this->assertStringContainsString('group-data-[error=true]/ie:block', $message);
    }

    /**
     * The value travels in `data-value`, never in the text.
     *
     * An empty field renders the placeholder, and reading the text back as the
     * value would put the word "Adicionar" into the input — and then into the
     * database.
     */
    public function test_an_empty_field_shows_the_placeholder_without_adopting_it_as_its_value(): void
    {
        $html = $this->render(value: '');

        $display = $this->tag($html, 'data-ak-inline-edit-display');

        $this->assertStringContainsString('data-value=""', $display);
        $this->assertStringContainsString('data-empty="true"', $html);
        $this->assertStringContainsString('Adicionar', $html);
    }

    /**
     * The screen that made this worth fixing still renders it.
     *
     * Four of these sit in one wrapping row on the customer page — the context
     * where the old editor was three times too wide.
     */
    public function test_the_customer_screen_still_renders_the_fields(): void
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'assigned_to' => $user->id,
            'created_by' => $user->id,
            'name' => 'Marcos Silva',
            'phone' => '20 3333-4408',
        ]);

        $this->actingAs($user)
            ->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee('data-ak-inline-edit-input', escape: false)
            ->assertSee('20 3333-4408');
    }

    private function render(string $value = 'Marcos Silva'): string
    {
        return Blade::render(
            '<x-forms.inline-edit name="name" :value="$value" action="/x" form-id="f" />',
            ['value' => $value],
        );
    }

    /**
     * The opening tag carrying $hook, so an assertion about the editor cannot
     * accidentally pass on a class that belongs to the display span.
     */
    private function tag(string $html, string $hook): string
    {
        $this->assertMatchesRegularExpression("/<[a-z]+[^>]*\b{$hook}\b[^>]*>/", $html, "No element carries {$hook}.");

        preg_match("/<[a-z]+[^>]*\b{$hook}\b[^>]*>/", $html, $matches);

        return $matches[0];
    }
}
