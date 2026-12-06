<?php

namespace Tests\Feature;

use App\Actions\Assistant\Commands\HelpCommand;
use App\Ai\TunedAgent;
use App\Enums\AssistantIntent;
use App\Enums\InsightSource;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Services\Assistant\IntentClassifier;
use App\Support\Assistant\Shortcuts;
use App\Support\Tenancy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The two halves of the channel that answer without a model: the shortcut table
 * and the carried subject.
 *
 * Almost every test here fakes the classifier with an answer that would be
 * *wrong*, then asserts the right thing came out anyway. That is the point —
 * a shortcut that merely happens to agree with the model proves nothing, while
 * one that overrules a deliberately wrong stub proves the model was never
 * consulted.
 */
class AssistantShortcutTest extends TestCase
{
    use DrivesTheAssistant;
    use RefreshesTenantDatabase;

    /**
     * The stub every test installs: an answer nothing here should ever produce.
     */
    private function fakeAWrongAnswer(): void
    {
        TunedAgent::fake([json_encode(['intent' => 'agenda', 'customer_name' => null])]);
    }

    // ----------------------------------------------------------- power user

    /**
     * @param  string  $message  what gets typed one-handed
     */
    #[DataProvider('prefixedShortcuts')]
    public function test_a_prefixed_shortcut_resolves_without_the_model(string $message, string $expected): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();

        // Briefed up front so asking for one answers from the record instead of
        // dispatching a generation, which under `sync` would run inline and eat
        // the stub this test is asserting goes unused.
        $this->briefed($seller, 'Marcos Aurélio Pinto', [
            'phone' => '5520987770001',
            'email' => 'marcos@autocenter.example',
        ]);

        $reply = $this->deliver($seller, $message);

        $this->assertStringContainsString($expected, $reply);

        TunedAgent::assertNeverPrompted();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function prefixedShortcuts(): array
    {
        return [
            'briefing, short form' => ['br do Marcos', 'Marcos Aurélio Pinto'],
            'briefing, spelled out' => ['briefing do Marcos', 'Marcos Aurélio Pinto'],
            'contact, short form' => ['tel da Marcos', '+55 20 98777-0001'],
            'contact, another word' => ['contato do Marcos', 'marcos@autocenter.example'],
            'next step' => ['passo do Marcos', 'Marcos Aurélio Pinto'],
            'full name, accents intact' => ['br do Marcos Aurélio Pinto', 'Marcos Aurélio Pinto'],
        ];
    }

    /**
     * @param  string  $message  the whole command, nothing left over
     */
    #[DataProvider('wholeMessageSynonyms')]
    public function test_a_synonym_for_an_action_never_reaches_the_model(string $message, AssistantIntent $expected): void
    {
        TunedAgent::fake([json_encode(['intent' => 'briefing', 'customer_name' => 'Marcos'])]);

        $this->assertSame($expected, app(IntentClassifier::class)->classify($message)->intent);

        TunedAgent::assertNeverPrompted();
    }

    /**
     * @return array<string, array{0: string, 1: AssistantIntent}>
     */
    public static function wholeMessageSynonyms(): array
    {
        return [
            'help' => ['ajuda', AssistantIntent::Help],
            'help, greeting' => ['Bom dia!', AssistantIntent::Help],
            'stop' => [' PARAR ', AssistantIntent::Stop],
            'stop, another word' => ['silenciar', AssistantIntent::Stop],
            'resume' => ['avisos', AssistantIntent::Resume],
            'stale, accents dropped' => ['quem ta parado?', AssistantIntent::StaleCustomers],
            'stale, another word' => ['sem contato', AssistantIntent::StaleCustomers],
            'agenda' => ['minha agenda', AssistantIntent::Agenda],
            'agenda, another word' => ['tarefas', AssistantIntent::Agenda],
        ];
    }

    /**
     * A bare name is the classifier's to read, never the table's.
     *
     * Typing just a name is the shortest way to ask what to do about somebody,
     * and it is tempting to answer it here — the words are short, no model is
     * needed, and it would be free. It would also be wrong: this class is a
     * grammar parser, and "a short message with no command in it" is not a
     * grammar, it is a guess that a message *names a record*. `ResolveCustomer`
     * would then take that guess as far as a 72% similarity match.
     *
     * So the table stays silent on it and the model decides, which it does
     * easily — telling a name from a greeting is what a model is actually for.
     * What the table does instead is take the words most easily mistaken for a
     * name out of the model's reach first, which is the test above this one.
     */
    public function test_a_bare_name_is_left_for_the_model_to_read(): void
    {
        $this->assertNull(app(Shortcuts::class)->parse('marcos'));
        $this->assertNull(app(Shortcuts::class)->parse('Ana Prado'));

        $instructions = (new \ReflectionClassConstant(IntentClassifier::class, 'INSTRUCTIONS'))->getValue();

        $this->assertStringContainsString(
            'só o nome de uma pessoa',
            $instructions,
            'O classificador precisa saber que um nome sozinho é um pedido de próximo passo.',
        );
        $this->assertStringContainsString('"marcos" -> {"intent": "proximo_passo"', $instructions);

        // And the other half of the same instruction: the shapes that are not
        // names, stated to the model as well as caught by the table.
        $this->assertStringContainsString('nunca são nome', $instructions);
    }

    /**
     * The words that most look like a bare customer name, and are not one.
     *
     * A bare name means "what do I do about this person", so a one- or two-word
     * message with no command in it is about to be read as a name. Every word
     * below has that exact shape. Left to the classifier, one misread hands
     * "valeu" to `ResolveCustomer`, whose last rung matches at 72% similarity —
     * so the answer is either "não achei ninguém com o nome valeu" or the right
     * advice about the wrong customer.
     *
     * The classifier here is faked to answer with a *name*, which is what a
     * misread looks like. Reaching Help anyway is the proof that it was never
     * asked.
     */
    #[DataProvider('courtesiesThatAreNotNames')]
    public function test_a_courtesy_is_answered_without_asking_whether_it_is_a_customer(string $message): void
    {
        TunedAgent::fake([json_encode(['intent' => 'proximo_passo', 'customer_name' => $message])]);

        $this->assertSame(AssistantIntent::Help, app(IntentClassifier::class)->classify($message)->intent);

        TunedAgent::assertNeverPrompted();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function courtesiesThatAreNotNames(): array
    {
        return [
            'thanks' => ['valeu'],
            'thanks, abbreviated' => ['vlw'],
            'thanks, spelled out' => ['Obrigado!'],
            'thanks, inflected' => ['obrigada'],
            'small talk' => ['tudo bem?'],
            'small talk, variant' => ['Tudo bom'],
            'acknowledgement' => ['ok'],
            'acknowledgement, slang' => ['beleza'],
            'acknowledgement, abbreviated' => ['blz'],
            'you are welcome' => ['de nada'],
        ];
    }

    /**
     * The guard that keeps the shortcut table from swallowing real sentences.
     *
     * "resumo das conversas com o Marcos" opens with a command word, and taking
     * its tail as a name would answer "não achei ninguém com o nome conversas
     * com o Marcos" — a confident wrong answer where the model gives a right
     * one.
     */
    #[DataProvider('sentencesThatOnlyLookLikeShortcuts')]
    public function test_a_sentence_that_opens_with_a_command_word_still_reaches_the_model(string $message): void
    {
        TunedAgent::fake([json_encode(['intent' => 'resumo', 'customer_name' => 'Marcos'])]);

        $classified = app(IntentClassifier::class)->classify($message);

        $this->assertSame(AssistantIntent::ConversationSummary, $classified->intent);
        $this->assertSame('Marcos', $classified->customerName);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sentencesThatOnlyLookLikeShortcuts(): array
    {
        return [
            // Short enough to be a name, so only the vocabulary guard catches it.
            'a command word inside the name' => ['resumo do papo com Marcos'],
            // No command word in the tail, so only the length guard catches it.
            'longer than a name' => ['br do amigo daquele cliente antigo'],
            'both guards at once' => ['resumo das conversas com o Marcos'],
        ];
    }

    public function test_a_shortcut_keeps_the_accents_it_was_typed_with(): void
    {
        $this->fakeAWrongAnswer();

        $parsed = app(Shortcuts::class)->parse('br do Antônio Gonçalves');

        $this->assertSame(AssistantIntent::Briefing, $parsed->intent);
        $this->assertSame('Antônio Gonçalves', $parsed->customerName);
    }

    /**
     * A shortcut nobody knows about is a shortcut nobody uses, and a menu that
     * advertises a form the parser rejects is worse than no menu at all.
     */
    public function test_the_help_reply_advertises_the_shortcuts_it_accepts(): void
    {
        $seller = $this->pairedSeller();

        $reply = app(HelpCommand::class)->handle($seller, null);

        foreach (app(Shortcuts::class)->hints() as $hint) {
            $this->assertStringContainsString($hint, $reply);

            $this->assertNotNull(
                app(Shortcuts::class)->parse($hint),
                "A ajuda anuncia \"{$hint}\", que o parser não aceita.",
            );
        }
    }

    // ------------------------------------------------------- carried subject

    /**
     * The message from the screenshot that started this: a follow-up that names
     * a customer but not what to send. In isolation it means nothing, which is
     * why the classifier is right to answer "ajuda" — the missing half is the
     * previous question, and it is filled in here rather than shown to a model.
     */
    public function test_a_follow_up_inherits_the_previous_intent(): void
    {
        $seller = $this->pairedSeller();
        $this->briefed($seller, 'Marcos Aurélio Pinto');
        $this->briefed($seller, 'João Silva');

        $this->deliver($seller, 'br do Marcos');

        $reply = $this->ask($seller, 'Manda do João também', 'ajuda', 'João');

        $this->assertStringContainsString('João Silva', $reply);
        $this->assertStringContainsString('Comprador técnico', $reply);
    }

    /**
     * The other half: the mode is new, the customer is the one already under
     * discussion.
     */
    public function test_a_follow_up_inherits_the_previous_customer(): void
    {
        $seller = $this->pairedSeller();
        $this->briefed($seller, 'Marcos Aurélio Pinto', ['phone' => '5520987770001']);

        $this->deliver($seller, 'br do Marcos');

        $this->fakeAWrongAnswer();

        // A bare prefix: the shortcut carries the intent, the subject the name.
        $reply = $this->deliver($seller, 'tel');

        $this->assertStringContainsString('Marcos Aurélio Pinto', $reply);
        $this->assertStringContainsString('+55 20 98777-0001', $reply);
    }

    /**
     * Without a subject there is nothing to inherit, and inventing one is worse
     * than asking.
     */
    public function test_a_bare_shortcut_with_nothing_to_inherit_asks_who(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $this->customer($seller, 'Marcos Aurélio Pinto');

        $this->assertStringContainsString('De qual cliente?', $this->deliver($seller, 'tel'));
    }

    /**
     * "E o telefone?" ten seconds after a briefing is a follow-up. The same
     * words tomorrow morning are a new question about somebody else, and
     * answering them with yesterday's customer is exactly the kind of confident
     * wrong answer this channel cannot afford.
     */
    public function test_the_subject_expires(): void
    {
        $seller = $this->pairedSeller();
        $this->briefed($seller, 'Marcos Aurélio Pinto', ['phone' => '5520987770001']);

        $this->deliver($seller, 'br do Marcos');

        $this->travel(31)->minutes();

        $this->fakeAWrongAnswer();

        $this->assertStringContainsString('De qual cliente?', $this->deliver($seller, 'tel'));
    }

    /**
     * A subject is what the conversation is about, not a question waiting to be
     * answered — so one unrelated reply in the middle must not erase it, the way
     * a numbered list is erased by being ignored.
     */
    public function test_the_subject_survives_an_unrelated_reply(): void
    {
        $seller = $this->pairedSeller();
        $this->briefed($seller, 'Marcos Aurélio Pinto', ['phone' => '5520987770001']);

        $this->deliver($seller, 'br do Marcos');
        $this->deliver($seller, 'minha agenda');

        $this->fakeAWrongAnswer();

        $this->assertStringContainsString('+55 20 98777-0001', $this->deliver($seller, 'tel'));
    }

    /**
     * An action that names nobody leaves nothing behind. Otherwise a follow-up
     * to a list gets answered about a person.
     */
    public function test_an_action_without_a_customer_records_no_subject(): void
    {
        $seller = $this->pairedSeller();

        $this->deliver($seller, 'minha agenda');

        Tenancy::useId($seller->organization_id);

        $this->assertNull(AssistantMessage::lastSubjectFor($seller));
    }

    /**
     * The stored id is minutes old and the record may be gone. `lastSubject()`
     * re-reads inside the tenant rather than trusting it — this asserts the
     * re-read actually happens.
     */
    public function test_a_deleted_subject_is_not_carried(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->briefed($seller, 'Marcos Aurélio Pinto', ['phone' => '5520987770001']);

        $this->deliver($seller, 'br do Marcos');

        Tenancy::useId($seller->organization_id);
        $customer->delete();

        $this->fakeAWrongAnswer();

        $this->assertStringContainsString('De qual cliente?', $this->deliver($seller, 'tel'));
    }

    /**
     * Each salesperson's thread carries its own subject. Reading a colleague's
     * would be the whole feature turned into a leak.
     */
    public function test_the_subject_belongs_to_one_salesperson(): void
    {
        $seller = $this->pairedSeller();
        $this->briefed($seller, 'Marcos Aurélio Pinto', ['phone' => '5520987770001']);

        $this->deliver($seller, 'br do Marcos');

        $colleague = User::factory()->create([
            'organization_id' => $seller->organization_id,
            'whatsapp_number' => '5520988880002',
            'whatsapp_verified_at' => now(),
        ]);

        Tenancy::useId($seller->organization_id);

        $this->assertNull(AssistantMessage::lastSubjectFor($colleague));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A customer whose conversations were already read, so asking for a
     * briefing answers with the summary instead of "falta de histórico".
     */
    private function briefed(User $seller, string $name, array $attributes = [])
    {
        $customer = $this->customer($seller, $name, $attributes);

        $customer->conversationInsights()->create([
            'status' => 'done',
            'generated_by' => InsightSource::AI,
            'content' => [
                'summary' => 'Comprador técnico, decide rápido.',
                'topics' => ['Expansão'],
                'tone' => 'direto',
            ],
        ]);

        return $customer;
    }
}
