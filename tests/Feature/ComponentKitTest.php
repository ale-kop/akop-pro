<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `/components` — the showcase of the real Blade components.
 *
 * The page's whole claim is that it renders the actual components rather than a
 * copy of their markup, so it cannot describe a version of them that no longer
 * exists. Two things have to hold for that claim to be worth anything, and
 * neither shows up in the browser of whoever changed a component:
 *
 * - **It still renders.** A required prop added to a component, or a renamed
 *   one, breaks this page and nothing else — it is the only screen that mounts
 *   every control at once, and nobody visits it on the way to a feature.
 * - **It covers everything.** A component nobody added a section for is a
 *   component the next person writes from scratch instead of reusing, which is
 *   exactly what the page exists to prevent.
 *
 * And a third thing, about who may see it. It is a development tool rather than
 * a screen of the product — it renders every component in every state, which
 * tells a stranger what the app is built out of and does nothing at all for a
 * salesperson. `EnsureSuperadmin` answers **404** to everybody else, guest
 * included: a redirect to the login form is an answer too, and says there is
 * something here to come back for.
 */
class ComponentKitTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_renders_every_component_at_once(): void
    {
        $this->actingAs($this->superadmin());

        $this->get(route('reference.kit'))
            ->assertOk()
            ->assertSee('x-forms.inline-edit')
            ->assertSee('x-forms.smart-select');
    }

    /**
     * An ordinary salesperson does not get a 403, which would confirm the page
     * is there. Same answer a guest gets, and the same answer `/superadmin`
     * gives: 404.
     */
    public function test_a_member_of_an_organization_cannot_reach_it(): void
    {
        $this->actingAs($this->member());

        $this->get(route('reference.kit'))->assertNotFound();
        $this->patch(route('reference.kit.demo'))->assertNotFound();
    }

    public function test_a_visitor_is_not_told_it_exists(): void
    {
        $this->get(route('reference.kit'))->assertNotFound();
    }

    /**
     * The nav offered it to everybody, and a hidden link is not a permission —
     * the middleware above is what refuses it. This is about not handing every
     * salesperson a menu item that answers 404.
     */
    public function test_the_navigation_offers_it_only_to_a_superadmin(): void
    {
        $this->actingAs($this->member());
        $this->get(route('customers.index'))->assertOk()->assertDontSee('Componentes');

        $this->actingAs($this->superadmin());
        $this->get(route('customers.index'))->assertOk()->assertSee('Componentes');
    }

    /**
     * Every `x-forms.*` component appears in the kit's source.
     *
     * Against the source and not the rendered HTML on purpose: a component's own
     * markup carries no trace of the component's name, so rendering can only
     * prove that *something* was drawn. What is being asserted here is that
     * somebody wrote the section.
     */
    public function test_every_form_component_has_a_section(): void
    {
        $kit = (string) file_get_contents(resource_path('views/reference/kit.blade.php'));

        $missing = [];

        foreach (Finder::create()->files()->in(resource_path('views/components/forms'))->name('*.blade.php') as $component) {
            $tag = 'x-forms.'.str_replace('.blade.php', '', $component->getFilename());

            if (! str_contains($kit, '<'.$tag)) {
                $missing[] = $tag;
            }
        }

        $this->assertSame([], $missing, 'Componentes sem seção em /components: '.implode(', ', $missing));
    }

    private function member(): User
    {
        return User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);
    }

    /**
     * Both halves, because either one alone passes every test written against
     * the other: the column is the identity and the domain is the second
     * condition ({@see User::isSuperadmin()}).
     */
    private function superadmin(): User
    {
        config(['akop.superadmin_domains' => ['akop.pro']]);

        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'suporte@'.config('akop.superadmin_domains')[0],
        ]);

        $user->forceFill(['is_superadmin' => true])->save();

        return $user;
    }
}
