<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\EmailAddressChanged;
use App\Mail\EmailVerificationCode;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\View\Components\Organization\HistoryImport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

class OrganizationManagementTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_an_admin_sees_the_team_and_the_connected_numbers(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Ana Admin']);
        $seller = $this->seller($admin, 'Bruno Vendedor');
        $number = $this->number($admin, '2222', $seller);

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('Ana Admin')
            ->assertSee('Bruno Vendedor')
            ->assertSee($number->display_phone_number)
            ->assertDontSee('Portfólio diferente');
    }

    /**
     * A salesperson's Embedded Signup can land on a fresh personal Business
     * Portfolio instead of the company's own, with no error from Meta — this is
     * the only signal the admin gets that it happened.
     */
    public function test_it_flags_a_number_connected_from_a_different_business_portfolio(): void
    {
        $admin = User::factory()->admin()->create();

        $mainAccount = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'waba_id' => 'WABA-DA-EMPRESA',
            'business_id' => 'portfolio-da-empresa',
            'access_token' => 'token',
        ]);

        $strayAccount = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'waba_id' => 'WABA-PESSOAL',
            'business_id' => 'portfolio-pessoal',
            'access_token' => 'token',
        ]);

        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'whatsapp_account_id' => $mainAccount->id,
            'phone_number_id' => '1111',
            'display_phone_number' => '+55 20 90000-1111',
        ]);

        $stray = WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'whatsapp_account_id' => $strayAccount->id,
            'phone_number_id' => '2222',
            'display_phone_number' => '+55 20 90000-2222',
        ]);

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSeeInOrder([$stray->display_phone_number, 'Portfólio diferente']);
    }

    public function test_a_salesperson_cannot_open_the_management_screen(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('organization.index'))
            ->assertForbidden();
    }

    /**
     * The panels only exist over AJAX: without a test that renders them, a Blade
     * error in one would never surface before a click in production.
     */
    public function test_it_renders_the_side_panels(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = $this->seller($admin, 'Bruno Vendedor');
        $this->number($admin, '2222', $seller);

        // The panel arrives inside a JSON field: `assertSee` would compare
        // against the escaped body, so the assertion is on the already-decoded
        // HTML.
        $edit = $this->actingAs($admin)->getJson(route('organization.members.edit', $seller))->assertOk();
        $this->assertStringContainsString('Bruno Vendedor', $edit->json('content'));
        $this->assertStringContainsString('Remover', $edit->json('content'));
    }

    /**
     * `SetCurrentOrganization` runs before `SubstituteBindings` (see
     * bootstrap/app.php), so the global scope already filters at binding time: a
     * member from another organization does not exist for this request and the
     * response is a 404 — which also does not confirm the id exists. The explicit
     * `organization_id` check in `UserPolicy::manage()` remains the second
     * barrier, for the day someone fetches the model without the scope.
     */
    public function test_it_refuses_to_manage_a_member_from_another_organization(): void
    {
        $admin = User::factory()->admin()->create();
        $stranger = User::factory()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.members.update', $stranger), [
                'name' => 'Invadido',
                'email' => $stranger->email,
                'role' => UserRole::Admin->value,
            ])
            ->assertNotFound();

        Tenancy::useId($stranger->organization_id);

        $this->assertNotSame('Invadido', $stranger->fresh()->name);
    }

    /**
     * With no admin, nobody can manage the team or the numbers any more — not
     * even undo their own demotion.
     */
    public function test_it_refuses_to_demote_the_last_admin(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.members.update', $admin), [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => UserRole::Salesperson->value,
            ])
            ->assertStatus(422);

        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    public function test_it_demotes_an_admin_when_another_one_remains(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->patchJson(route('organization.members.update', $other), [
                'name' => $other->name,
                'email' => $other->email,
                'role' => UserRole::Manager->value,
            ])
            ->assertOk();

        $this->assertSame(UserRole::Manager, $other->fresh()->role);
    }

    /**
     * An address an administrator types is not one the member proved. Written
     * straight onto the account, editing a colleague's e-mail and then asking
     * for "esqueci a senha" would be the administrator choosing somebody else's
     * password.
     */
    public function test_an_address_an_admin_types_waits_for_the_members_code(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $member = User::factory()->create([
            'organization_id' => $admin->organization_id,
            'email' => 'joao@empresa.example',
        ]);

        $this->actingAs($admin)
            ->patchJson(route('organization.members.update', $member), [
                'name' => 'João Novo',
                'email' => 'joao.novo@empresa.example',
                'role' => UserRole::Manager->value,
            ])
            ->assertOk()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'joao.novo@empresa.example'));

        $fresh = $member->fresh();
        $this->assertSame('João Novo', $fresh->name);
        $this->assertSame(UserRole::Manager, $fresh->role);
        $this->assertSame('joao@empresa.example', $fresh->mailableAddress());
        $this->assertSame('joao.novo@empresa.example', $fresh->pending_email);

        Mail::assertQueued(EmailVerificationCode::class, fn (EmailVerificationCode $mail) => $mail->hasTo('joao.novo@empresa.example'));
        Mail::assertNotQueued(EmailAddressChanged::class);
    }

    /**
     * Anybody can open an organization and be its administrator, so a refusal
     * here would tell anybody who has an account.
     */
    public function test_an_address_another_account_holds_is_answered_like_any_other(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['organization_id' => $admin->organization_id, 'email' => 'joao@empresa.example']);
        User::factory()->create(['email' => 'ocupado@empresa.example']);

        $answers = collect(['ocupado@empresa.example', 'livre@empresa.example'])
            ->map(fn (string $email) => str_replace($email, '', $this->actingAs($admin)
                ->patchJson(route('organization.members.update', $member), [
                    'name' => $member->name,
                    'email' => $email,
                    'role' => UserRole::Salesperson->value,
                ])
                ->assertOk()
                ->json('message')));

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame('joao@empresa.example', $member->fresh()->email);
    }

    public function test_saving_a_member_with_the_same_address_keeps_it_confirmed(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->patchJson(route('organization.members.update', $member), [
                'name' => 'Nome novo',
                'email' => strtoupper($member->email),
                'role' => UserRole::Salesperson->value,
            ])
            ->assertOk();

        $this->assertSame($member->email, $member->fresh()->mailableAddress());
        Mail::assertNothingQueued();
    }

    /**
     * A member who joined from the handset has no address, and renaming or
     * promoting them must not require inventing one. A blank field is no
     * address — never an empty string, which the `LOWER(email)` index would
     * let only one member hold.
     */
    public function test_a_member_with_no_address_can_be_saved_with_the_field_blank(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $first = User::factory()->create(['organization_id' => $admin->organization_id, 'email' => null, 'email_verified_at' => null]);
        $second = User::factory()->create(['organization_id' => $admin->organization_id, 'email' => null, 'email_verified_at' => null]);

        foreach ([$first, $second] as $member) {
            $this->actingAs($admin)
                ->patchJson(route('organization.members.update', $member), [
                    'name' => 'Nome novo',
                    'email' => '',
                    'role' => UserRole::Manager->value,
                ])
                ->assertOk();

            $this->assertNull($member->fresh()->email);
            $this->assertSame(UserRole::Manager, $member->fresh()->role);
        }

        Mail::assertNothingQueued();
    }

    /**
     * Removing a confirmed address tells it so, the same as replacing one.
     */
    public function test_removing_a_members_address_tells_the_address_it_left(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['organization_id' => $admin->organization_id, 'email' => 'joao@empresa.example']);

        $this->actingAs($admin)
            ->patchJson(route('organization.members.update', $member), [
                'name' => $member->name,
                'email' => '',
                'role' => UserRole::Salesperson->value,
            ])
            ->assertOk();

        $this->assertNull($member->fresh()->email);
        Mail::assertQueued(EmailAddressChanged::class, fn (EmailAddressChanged $mail) => $mail->hasTo('joao@empresa.example')
            && $mail->newAddress === null);
    }

    /**
     * With no address, the list names the member by their handset — an empty
     * line under the name would read as a broken row.
     */
    public function test_the_member_list_names_somebody_with_no_address_by_their_handset(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create([
            'organization_id' => $admin->organization_id,
            'email' => null,
            'email_verified_at' => null,
            'whatsapp_number' => '5520988880001',
            'whatsapp_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('+55 20 98888-0001');
    }

    /**
     * `users` uses SoftDeletes, so the FK's nullOnDelete does not fire: without
     * releasing it by hand, the number would stay stuck to somebody off the
     * team.
     */
    public function test_removing_a_member_frees_the_numbers_they_answered(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = $this->seller($admin);
        $number = $this->number($admin, '2222', $seller);

        $this->actingAs($admin)
            ->deleteJson(route('organization.members.destroy', $seller))
            ->assertOk();

        $this->assertSoftDeleted($seller);
        $this->assertNull($number->fresh()->user_id);
    }

    public function test_an_admin_cannot_remove_themselves(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->deleteJson(route('organization.members.destroy', $admin))
            ->assertForbidden();

        $this->assertNotSoftDeleted($admin);
    }

    /**
     * A line's owner reads every message on it (`Interaction::textVisibleTo()`),
     * so an owner somebody could choose was a way to read somebody else's
     * conversations — an administrator or a manager assigning themselves a
     * colleague's line. Nothing chooses it now: whoever pairs the handset takes
     * it (`PairSellerNumber::bind()`).
     */
    public function test_no_route_sets_a_numbers_owner(): void
    {
        $this->assertFalse(Route::has('organization.numbers.edit'));
        $this->assertFalse(Route::has('organization.numbers.update'));

        $setsAnOwner = collect(Route::getRoutes()->getRoutes())
            ->reject(fn ($route) => $route->methods() === ['GET', 'HEAD'])
            ->filter(fn ($route) => str_contains($route->uri(), 'numbers'))
            ->map(fn ($route) => $route->getName() ?? $route->uri())
            ->values()
            ->all();

        $this->assertSame([], $setsAnOwner);
    }

    /**
     * The list says how a line gets an owner instead of offering to give it
     * one.
     */
    public function test_a_line_with_no_owner_says_how_it_gets_one(): void
    {
        $admin = User::factory()->admin()->create();
        $this->number($admin, '2222');
        $this->number($admin, '3333', $this->seller($admin, 'Bruno Vendedor'));

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('Sem responsável')
            ->assertSee('A pessoa que usa este celular entra no AKOP Pro pelo WhatsApp dele e a linha passa a ser dela.')
            ->assertSee('Bruno Vendedor')
            ->assertDontSee('Atribuir +55');
    }

    public function test_an_admin_renames_the_organization(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['name' => 'ACME Vendas'])
            ->assertOk();

        $this->assertSame('ACME Vendas', Organization::withoutGlobalScopes()->find($admin->organization_id)->name);
    }

    /**
     * The screen saves in independent pieces — the logo picker submits on its
     * own, the name is an inline edit. A save that carries no `name` therefore
     * means "the name was not touched", not "blank it": the rule is
     * `sometimes|required`, and the hidden copy of the name the logo form used
     * to carry would go stale the moment someone renamed inline, silently
     * reverting the rename on the next logo change.
     */
    public function test_saving_without_the_name_leaves_it_untouched(): void
    {
        $admin = User::factory()->admin()->create();

        Organization::withoutGlobalScopes()
            ->find($admin->organization_id)
            ->update(['name' => 'ACME Vendas']);

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['business_description' => 'Só isto mudou.'])
            ->assertOk();

        $organization = Organization::withoutGlobalScopes()->find($admin->organization_id);

        $this->assertSame('ACME Vendas', $organization->name);
        $this->assertSame('Só isto mudou.', $organization->business_description);
    }

    /**
     * Absent is "untouched"; present and empty is still a mistake.
     */
    public function test_it_refuses_an_empty_name(): void
    {
        $admin = User::factory()->admin()->create();

        $original = Organization::withoutGlobalScopes()->find($admin->organization_id)->name;

        // 422 with `{message, title, type}`, not Laravel's `errors` bag: the
        // ValidationException renderer in bootstrap/app.php shapes it for Toast.
        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['name' => ''])
            ->assertStatus(422);

        $this->assertSame($original, Organization::withoutGlobalScopes()->find($admin->organization_id)->name);
    }

    /**
     * Connecting moved to the setup card on the home, where each person sees
     * both steps together. The screen keeps the organization's side of it: the
     * team's numbers and the history decision.
     */
    public function test_the_organization_screen_no_longer_connects_a_number(): void
    {
        $admin = User::factory()->admin()->create([
            'whatsapp_number' => '5520988880001',
            'whatsapp_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('Histórico do celular')
            ->assertDontSee('Conectar WhatsApp Business')
            ->assertDontSee('data-ak-wa-signup-start', escape: false);
    }

    /**
     * The setup flow no longer asks it before a connection, so this is where
     * an undecided organization decides: the form, with both radios unchecked
     * — pre-checking one would read as a choice nobody made — and a sentence
     * saying what undecided means meanwhile.
     */
    public function test_an_undecided_history_is_decided_from_the_organization_screen(): void
    {
        $admin = User::factory()->admin()->create();

        $html = $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('history-import-form', false)
            ->assertSee('Ainda não decidido.')
            ->assertSee('conversa por conversa')
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/name="import_whatsapp_history"[^>]*\schecked\b/', $html);
    }

    /**
     * Once decided, an administrator revises it here, with a Salvar of its own.
     */
    public function test_an_admin_revises_a_decided_history_from_the_organization_screen(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Ana Admin']);

        $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => false])
            ->assertOk()
            ->assertJsonPath('updatableSlots.1.id', HistoryImport::SLOT_ID);

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('history-import-form')
            ->assertSee('Salvar decisão')
            ->assertSee('Decidido por Ana Admin');
    }

    /**
     * A manager manages the team and the numbers, but does not connect a WABA:
     * the card carries the Embedded Signup configuration id and the button that
     * spends it.
     */
    public function test_a_manager_does_not_see_the_connect_card(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->get(route('organization.index'))
            ->assertOk()
            ->assertDontSee('data-ak-wa-signup-start', escape: false);
    }

    public function test_a_manager_cannot_rename_the_organization(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->patchJson(route('organization.update'), ['name' => 'ACME Vendas'])
            ->assertForbidden();
    }

    public function test_an_admin_saves_the_business_profile(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), [
                'name' => 'ACME Vendas',
                'business_description' => 'Consultoria de SEO para clínicas odontológicas.',
                'products_services' => 'Auditoria técnica, produção de conteúdo e link building.',
            ])
            ->assertOk();

        $organization = Organization::withoutGlobalScopes()->find($admin->organization_id);

        $this->assertSame('Consultoria de SEO para clínicas odontológicas.', $organization->business_description);
        $this->assertSame('Auditoria técnica, produção de conteúdo e link building.', $organization->products_services);
    }

    /**
     * Importing the phone's history is the organization's LGPD decision — the
     * default is not to import, and turning it on is an explicit act by an
     * administrator.
     */
    public function test_an_admin_decides_whether_to_import_the_whatsapp_history(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertFalse($this->organizationOf($admin)->import_whatsapp_history);

        $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => true])
            ->assertOk();

        $organization = $this->organizationOf($admin);

        $this->assertTrue($organization->import_whatsapp_history);
        $this->assertSame($admin->id, $organization->import_whatsapp_history_decided_by);
        $this->assertNotNull($organization->import_whatsapp_history_decided_at);
    }

    /**
     * "Never asked" and "chose not to import" store the same `false` — only the
     * date separates the two, and it is the date the connect screen looks at.
     */
    public function test_choosing_not_to_import_still_records_the_decision(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertFalse($this->organizationOf($admin)->hasDecidedAboutHistoryImport());

        $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => false])
            ->assertOk();

        $organization = $this->organizationOf($admin);

        $this->assertFalse($organization->import_whatsapp_history);
        $this->assertTrue($organization->hasDecidedAboutHistoryImport());
        $this->assertSame($admin->id, $organization->import_whatsapp_history_decided_by);
    }

    /**
     * Reaffirming the same choice is a new act: whoever answers for the decision
     * is whoever made it last, on the date they made it.
     */
    public function test_it_records_the_latest_author_of_the_decision(): void
    {
        $first = User::factory()->admin()->create();
        $second = User::factory()->admin()->create(['organization_id' => $first->organization_id]);

        $this->actingAs($first)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => true])
            ->assertOk();

        $decidedAt = $this->organizationOf($first)->import_whatsapp_history_decided_at;

        $this->travel(1)->minutes();

        $this->actingAs($second)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => true])
            ->assertOk();

        $organization = $this->organizationOf($first);

        $this->assertSame($second->id, $organization->import_whatsapp_history_decided_by);
        $this->assertTrue($organization->import_whatsapp_history_decided_at->greaterThan($decidedAt));
    }

    /**
     * The control is two radios, unchecked until a decision exists, and the
     * screen offers them to an organization that never decided. An empty
     * submit must not record a "não importar" nobody chose.
     */
    public function test_an_empty_answer_records_no_decision(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), [])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Escolha se as conversas antigas devem ser importadas'));

        $this->assertFalse($this->organizationOf($admin)->hasDecidedAboutHistoryImport());
    }

    /**
     * A manager opens the screen and sees the decision, but read-only — that is
     * the Blade's `@else` branch, which without a test would only break on first
     * access.
     */
    public function test_a_manager_sees_the_history_decision_without_the_form(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('Histórico do celular')
            ->assertSee('Só um administrador pode alterar esta decisão.')
            ->assertDontSee(route('organization.history-import.update'));
    }

    public function test_a_manager_cannot_decide_about_the_whatsapp_history(): void
    {
        $manager = User::factory()->manager()->create();

        $this->actingAs($manager)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => true])
            ->assertForbidden();

        $this->assertFalse($this->organizationOf($manager)->import_whatsapp_history);
    }

    private function organizationOf(User $user): Organization
    {
        return Organization::withoutGlobalScopes()->find($user->organization_id);
    }

    private function seller(User $admin, string $name = 'Vendedor'): User
    {
        return User::factory()->create([
            'organization_id' => $admin->organization_id,
            'name' => $name,
        ]);
    }

    private function number(User $owner, string $phoneNumberId, ?User $seller = null): WhatsappNumber
    {
        $account = WhatsappAccount::withoutGlobalScopes()->firstOrCreate(
            ['waba_id' => 'WABA-'.$owner->organization_id],
            ['organization_id' => $owner->organization_id, 'user_id' => $owner->id, 'access_token' => 'token'],
        );

        return WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $seller?->id,
            'phone_number_id' => $phoneNumberId.'-'.$owner->organization_id,
            'display_phone_number' => '+55 20 90000-'.$phoneNumberId,
        ]);
    }
}
