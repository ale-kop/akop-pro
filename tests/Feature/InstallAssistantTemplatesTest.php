<?php

namespace Tests\Feature;

use App\Enums\AssistantNotice;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The command that submits AKOP Pro's notice templates — and, more usefully,
 * the one that notices when Meta has stopped agreeing with the code.
 *
 * It only ever *creates*: Meta refuses a second template under the same name,
 * so an existing one is reported and left alone. That is what made
 * `AssistantNotice::body()` able to drift — the enum was edited, the repository
 * read correctly, the command said APPROVED, and the WABA went on sending
 * wording approved weeks earlier. The only place the difference showed up was
 * somebody's phone.
 */
class InstallAssistantTemplatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', '1111');
        config()->set('services.whatsapp.assistant.token', 'tok');
    }

    public function test_it_fails_when_meta_is_sending_something_the_code_no_longer_says(): void
    {
        $this->fakeTemplates([
            $this->approved(AssistantNotice::TodayAgenda, 'Bom dia, {{1}}! Uma versão antiga sem quebras. {{2}} {{3}}'),
            $this->approved(AssistantNotice::FailedMessage),
            $this->approved(AssistantNotice::DealClosing),
            ...$this->approvedAgendaLines(),
        ]);

        $this->artisan('assistant:install-templates --status')
            ->expectsOutputToContain('no longer matches AssistantNotice::body()')
            ->assertExitCode(1);
    }

    public function test_a_template_that_matches_passes_quietly(): void
    {
        $this->fakeTemplates([
            $this->approved(AssistantNotice::TodayAgenda),
            $this->approved(AssistantNotice::FailedMessage),
            $this->approved(AssistantNotice::DealClosing),
            ...$this->approvedAgendaLines(),
        ]);

        $this->artisan('assistant:install-templates --status')
            ->doesntExpectOutputToContain('no longer matches')
            ->assertExitCode(0);
    }

    /**
     * Meta returns what it stored, and a difference in line endings is not a
     * difference in the message. Without this the command would cry drift on
     * every run against a WABA that is in fact correct — and an alarm that
     * fires wrongly twice gets muted, taking the real one with it.
     */
    public function test_line_endings_are_not_a_difference(): void
    {
        $this->fakeTemplates([
            $this->approved(
                AssistantNotice::TodayAgenda,
                str_replace("\n", "\r\n", AssistantNotice::TodayAgenda->body())."\n",
            ),
            $this->approved(AssistantNotice::FailedMessage),
            $this->approved(AssistantNotice::DealClosing),
            ...$this->approvedAgendaLines(),
        ]);

        $this->artisan('assistant:install-templates --status')
            ->doesntExpectOutputToContain('no longer matches')
            ->assertExitCode(0);
    }

    /**
     * `--update` turns the report into an edit — and only `--update` does.
     *
     * An edit puts the template back into review, so doing it because somebody
     * ran the status command would be a side effect nobody asked for.
     */
    public function test_update_submits_the_edit_and_status_alone_does_not(): void
    {
        Http::fake([
            '*/message_templates*' => Http::response(['data' => [
                $this->approved(AssistantNotice::TodayAgenda, 'Uma versão antiga sem quebras {{1}} {{2}} {{3}}.'),
                $this->approved(AssistantNotice::FailedMessage),
                $this->approved(AssistantNotice::DealClosing),
                ...$this->approvedAgendaLines(),
            ]]),
            '*' => Http::response(['success' => true]),
        ]);

        $this->artisan('assistant:install-templates --status')->assertExitCode(1);

        // Not `assertNothingSent`: reading the list is a request too. What must
        // not have happened is an *edit*, which is a POST addressed to the
        // template itself.
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');

        $this->artisan('assistant:install-templates --update')
            ->expectsOutputToContain('edit submitted for approval')
            ->assertExitCode(0);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/900agenda_do_dia_mais_link')
            && $request['components'][0]['text'] === AssistantNotice::TodayAgenda->body());
    }

    /**
     * The body carries the line breaks because a parameter value cannot: Meta
     * refuses a newline inside one, which `SendWhatsAppTemplate::sanitize()`
     * enforces on the way out. A body with none is how the digest arrived as a
     * single run-on paragraph.
     */
    public function test_every_notice_body_breaks_its_lines(): void
    {
        foreach (AssistantNotice::cases() as $notice) {
            $this->assertStringContainsString(
                "\n",
                $notice->body(),
                "{$notice->template()} would arrive as one paragraph.",
            );
        }
    }

    public function test_a_new_template_is_submitted_with_its_button(): void
    {
        config(['app.url' => 'https://akop.pro']);
        $this->fakeNothingAtMeta();

        $this->artisan('assistant:install-templates')->assertExitCode(0);

        Http::assertSent(function ($request) {
            if (($request['name'] ?? null) !== 'agenda_do_dia_mais_link') {
                return false;
            }

            $this->assertSame([
                'type' => 'BUTTONS',
                'buttons' => [[
                    'type' => 'URL',
                    'text' => 'Abrir no AKOP Pro',
                    'url' => 'https://akop.pro/aviso/{{1}}',
                    'example' => ['https://akop.pro/aviso/123'],
                ]],
            ], $request['components'][1]);

            return true;
        });
    }

    /** From a laptop this would ask Meta to approve a button pointing at localhost. */
    public function test_a_button_is_never_submitted_with_an_address_that_is_not_https(): void
    {
        config(['app.url' => 'http://localhost']);
        $this->fakeNothingAtMeta();

        $this->artisan('assistant:install-templates')
            ->expectsOutputToContain('app.url is not https')
            ->assertExitCode(1);

        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_a_changed_button_is_drift_and_an_edit_resends_it(): void
    {
        config(['app.url' => 'https://akop.pro']);

        $changed = $this->approved(AssistantNotice::TodayAgenda);
        $changed['components'][1]['buttons'][0]['url'] = 'https://outro.site/{{1}}';

        Http::fake([
            '*/message_templates*' => Http::response(['data' => [
                $changed,
                $this->approved(AssistantNotice::FailedMessage),
                $this->approved(AssistantNotice::DealClosing),
                ...$this->approvedAgendaLines(),
            ]]),
            '*' => Http::response(['success' => true]),
        ]);

        $this->artisan('assistant:install-templates --status')
            ->expectsOutputToContain('no longer matches the button')
            ->assertExitCode(1);

        $this->artisan('assistant:install-templates --update')->assertExitCode(0);

        // Meta replaces every component with the ones sent.
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/900agenda_do_dia_mais_link')
            && $request['components'][1]['buttons'][0]['url'] === 'https://akop.pro/aviso/{{1}}');
    }

    public function test_a_template_moved_to_another_category_fails_the_check(): void
    {
        $marketing = $this->approved(AssistantNotice::TodayAgenda);
        $marketing['category'] = 'MARKETING';

        $this->fakeTemplates([$marketing, $this->approved(AssistantNotice::FailedMessage), $this->approved(AssistantNotice::DealClosing), ...$this->approvedAgendaLines()]);

        $this->artisan('assistant:install-templates --status')
            ->expectsOutputToContain('category is MARKETING')
            ->assertExitCode(1);
    }

    /**
     * One entry per line is the point of these templates, and a parameter
     * cannot carry a newline — so the body has to hold one line per slot, and
     * the slots have to be exactly as many as the day sends: Meta refuses an
     * empty parameter.
     */
    public function test_each_agenda_entry_gets_a_line_of_its_own(): void
    {
        $this->assertSame(
            "Bom dia, {{1}}! Sua agenda de hoje tem 1 item:\n\n• {{2}}\n\nBom trabalho!",
            AssistantNotice::agendaBody(1),
        );
        $this->assertSame(
            "Bom dia, {{1}}! Sua agenda de hoje tem 3 itens:\n\n• {{2}}\n• {{3}}\n• {{4}}\n\nBom trabalho!",
            AssistantNotice::agendaBody(3),
        );
        $this->assertSame(
            "Bom dia, {{1}}! Sua agenda de hoje:\n\n• {{2}}\n• {{3}}\n• {{4}}\n• e mais {{5}} no app\n\nBom trabalho!",
            AssistantNotice::agendaBody(7),
        );

        // Every day past the named three shares one template.
        $this->assertSame('agenda_do_dia_mais_link', AssistantNotice::agendaTemplate(4));
        $this->assertSame('agenda_do_dia_mais_link', AssistantNotice::agendaTemplate(12));
        $this->assertSame('agenda_do_dia_2_link', AssistantNotice::agendaTemplate(2));
    }

    /**
     * Meta reviews a template against one example per variable, and refuses
     * the submission when the counts disagree.
     */
    public function test_every_template_has_one_example_per_variable(): void
    {
        foreach (AssistantNotice::cases() as $notice) {
            foreach ($notice->templates() as $template) {
                preg_match_all('/\{\{\d+\}\}/', $template->body, $variables);

                $this->assertCount(count($variables[0]), $template->examples, $template->name);
            }
        }
    }

    public function test_every_line_template_is_submitted(): void
    {
        config(['app.url' => 'https://akop.pro']);
        $this->fakeNothingAtMeta();

        $this->artisan('assistant:install-templates')->assertExitCode(0);

        // The one-paragraph `agenda_do_dia_link` is not among them: nothing
        // sends it, and submitting it again would be a review for nothing.
        Http::assertNotSent(fn ($request) => ($request['name'] ?? null) === 'agenda_do_dia_link');

        foreach (['agenda_do_dia_1_link', 'agenda_do_dia_2_link', 'agenda_do_dia_3_link', 'agenda_do_dia_mais_link'] as $name) {
            Http::assertSent(fn ($request) => ($request['name'] ?? null) === $name);
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The digest's line templates, as Meta holds them once approved.
     *
     * @return list<array<string, mixed>>
     */
    private function approvedAgendaLines(): array
    {
        return collect(AssistantNotice::TodayAgenda->templates())
            ->reject(fn ($template) => $template->name === AssistantNotice::TodayAgenda->template())
            ->map(fn ($template) => [
                'id' => '900'.$template->name,
                'name' => $template->name,
                'status' => 'APPROVED',
                'components' => [
                    ['type' => 'BODY', 'text' => $template->body],
                    ['type' => 'BUTTONS', 'buttons' => [[
                        'type' => 'URL',
                        'text' => 'Abrir no AKOP Pro',
                        'url' => rtrim((string) config('app.url'), '/').'/aviso/{{1}}',
                    ]]],
                ],
            ])
            ->values()
            ->all();
    }

    private function fakeNothingAtMeta(): void
    {
        Http::fake(fn ($request) => $request->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['id' => '1', 'status' => 'PENDING']));
    }

    /**
     * @param  array<int, array<string, mixed>>  $templates
     */
    private function fakeTemplates(array $templates): void
    {
        Http::fake(['*/message_templates*' => Http::response(['data' => $templates])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function approved(AssistantNotice $notice, ?string $body = null): array
    {
        return [
            'id' => '900'.$notice->template(),
            'name' => $notice->template(),
            'status' => 'APPROVED',
            'components' => [
                ['type' => 'BODY', 'text' => $body ?? $notice->body()],
                ['type' => 'BUTTONS', 'buttons' => [[
                    'type' => 'URL',
                    'text' => 'Abrir no AKOP Pro',
                    'url' => rtrim((string) config('app.url'), '/').'/aviso/{{1}}',
                ]]],
            ],
        ];
    }
}
