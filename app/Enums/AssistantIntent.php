<?php

namespace App\Enums;

/**
 * What a salesperson can ask AKOP Pro's WhatsApp for.
 *
 * Most cases are read-only, and the three that are not are the reason this
 * docblock changed. The original rule — a misread that shows the wrong briefing
 * costs a second question, while a misread that creates a task costs trust —
 * still stands, but it is a rule about *the model*, not about writing. A
 * message `Shortcuts` recognized was not interpreted by anything: a fixed word
 * matched and PHP did the rest. So a write reached through the grammar commits
 * straight away, and a write the classifier read is stated back and waits for a
 * yes. Either way `desfazer` takes it back.
 *
 * **Three vocabularies meet here, and keeping them apart is what this enum is
 * for.** The `value` is an identifier — English, like every other enum in the
 * app, and it is what reaches `assistant_messages.intent` and the offers in
 * `metadata`. {@see promptToken()} is the Portuguese word the classifier's
 * prompt teaches and the model answers with, because that prompt reads raw
 * pt-BR and a lone English token in a list of Portuguese ones is a needless
 * thing to ask a model to get right. {@see example()} is what a salesperson reads.
 *
 * They were one string until the three uses were told apart, which meant a
 * stored column in Portuguese and no way to add a case without choosing which
 * of the three to serve.
 *
 * The prompt token is the contract with the model: it answers one of those and
 * nothing else. {@see fromPromptToken()} is how it is read back, so a model
 * that invents a new intent falls through to the help reply instead of
 * throwing — the same treatment `MessageStatus::tryFromValue()` gives Meta's
 * own vocabulary.
 */
enum AssistantIntent: string
{
    /**
     * Who one customer is and what has been talked about — the same answer as
     * `ConversationSummary`, kept as an intent of its own because "briefing"
     * is what people type (`Shortcuts`), and the classifier was taught it.
     */
    case Briefing = 'briefing';

    /** Phone, e-mail, LinkedIn — the "how do I reach this person" question. */
    case Contact = 'contact';

    /** What the last conversations were about. */
    case ConversationSummary = 'conversation_summary';

    /**
     * When the last conversation was, and what was said in it.
     *
     * Answered from the row itself — no model, at any point. The question has
     * one right answer sitting in a timestamp, and a model reading dates is the
     * same trade `DueDate` refuses: unbounded cost and variance for something
     * PHP knows exactly.
     */
    case LastContact = 'last_contact';

    /**
     * What is open on the customer's agenda, and what to do about them now.
     *
     * The default answer on this channel: a message that is nothing but a
     * customer's name lands here. What used to happen to a bare name was the
     * help menu.
     */
    case NextStep = 'next_step';

    /** Customers with no contact in over a week. */
    case StaleCustomers = 'stale_customers';

    /** Everything on the agenda by the end of this week. */
    case Agenda = 'agenda';

    /**
     * Anything else somebody asks about one customer, in their own words.
     *
     * Deliberately not "the intent for everything the others missed": it is a
     * *question about a record*, answered out of that record. A message asking
     * what to **do** is `next_step`, however it is phrased — that answer has
     * one owner and it is `RecommendationService`.
     */
    case Question = 'question';

    /** What this assistant can do. */
    case Help = 'help';

    /** Turn the proactive notices off, without unpairing. */
    case Stop = 'stop';

    /** Turn them back on — the counterpart to Stop, and the reason Stop is cheap. */
    case Resume = 'resume';

    /** Create a task for one customer, with or without a due date. */
    case CreateTask = 'create_task';

    /** Put a meeting, a visit or a call on the customer's agenda. */
    case CreateEvent = 'create_event';

    /** Put something that happened off WhatsApp into the customer's history. */
    case LogInteraction = 'log_interaction';

    /**
     * Tick something off the agenda.
     *
     * The one intent that changes a record without being a {@see writes()} one,
     * and the reason is what gets interpreted. A write turns free text into a
     * *new* row, so it drafts and asks; this closes a row the salesperson has
     * already been shown, picked by number off a list this assistant printed or
     * by words that match exactly one of them. There is nothing to state back.
     *
     * It follows `Undo`, which changes a record the same way and is absent from
     * `writes()` for the same reason: neither resolves a customer from a name,
     * so neither can inherit an ability check made against one — both check the
     * record's own customer at the moment they touch it.
     */
    case CompleteTask = 'complete_task';

    /** Take back the last thing the assistant wrote. */
    case Undo = 'undo';

    /**
     * The word the classifier's prompt teaches for this intent, and the only
     * string the model is allowed to answer with.
     *
     * **Null means the model is never taught this one**, and that is a property
     * rather than an omission: `evento`, `avisos` and `desfazer` belong to the
     * shortcut table, which matches a fixed word and asks nothing. A model that
     * answers one of them anyway resolves to nothing and falls to help — it
     * cannot reach an intent it was not taught, including a write.
     *
     * `AssistantIntentTest` holds this against `IntentClassifier`'s own
     * instructions in both directions. A token that drifts on one side has no
     * symptom of its own: the intent simply stops being reachable, forever, and
     * every message meant for it is answered with the menu.
     */
    public function promptToken(): ?string
    {
        return match ($this) {
            self::Briefing => 'briefing',
            self::Contact => 'contato',
            self::ConversationSummary => 'resumo',
            self::LastContact => 'ultimo_contato',
            self::NextStep => 'proximo_passo',
            self::StaleCustomers => 'parados',
            self::Agenda => 'agenda',
            self::CreateTask => 'tarefa',
            self::LogInteraction => 'registro',
            self::Question => 'pergunta',
            self::Stop => 'parar',
            self::Help => 'ajuda',
            self::CompleteTask => 'concluir',
            self::CreateEvent, self::Resume, self::Undo => null,
        };
    }

    /**
     * Reads back what the model answered.
     *
     * Null for anything that is not a taught token — an invented intent, a
     * shortcut-only one, prose instead of a word. The caller turns that into
     * the help reply, which is the honest answer to a message nothing
     * understood.
     */
    public static function fromPromptToken(?string $token): ?self
    {
        if (blank($token)) {
            return null;
        }

        foreach (self::cases() as $case) {
            if ($case->promptToken() === $token) {
                return $case;
            }
        }

        return null;
    }

    /**
     * Whether the intent is about one particular customer, and therefore needs
     * a name resolved before it can run.
     */
    public function needsCustomer(): bool
    {
        return in_array($this, [
            self::Briefing,
            self::Contact,
            self::ConversationSummary,
            self::LastContact,
            self::NextStep,
            self::Question,
            self::CreateTask,
            self::CreateEvent,
            self::LogInteraction,
        ], true);
    }

    /**
     * Whether answering this intent changes anything.
     *
     * Three things read it: the policy ability below, whether a confirmation is
     * asked for, and whether `CommandRegistry` resolves an `AssistantCommand`
     * or a `WriteCommand` — which take different arguments because a write has
     * a payload to carry and a record to hand back for `desfazer`.
     */
    public function writes(): bool
    {
        return in_array($this, [self::CreateTask, self::CreateEvent, self::LogInteraction], true);
    }

    /**
     * The ability the customer has to pass before this intent runs.
     *
     * Derived here rather than named at the call site, so a write added later
     * cannot reach the customer through the check meant for a read. `Undo` is
     * absent on purpose: it resolves no customer from a name — it reads back a
     * record this assistant itself wrote minutes ago, and checks that record's
     * own customer at that point.
     */
    public function ability(): string
    {
        return $this->writes() ? 'update' : 'view';
    }

    /**
     * The line this intent contributes to the help reply.
     */
    public function example(): ?string
    {
        return match ($this) {
            self::Briefing => '"briefing do João" — quem é o cliente e o que já foi falado',
            self::Contact => '"telefone da Ana" — contato do cliente',
            self::ConversationSummary => '"resumo das conversas com o Marcos" — o que já foi falado',
            self::LastContact => '"quando falei com o João?" — a última conversa e o que foi dito',
            // The bare name leads, because it is the shortest thing that works
            // and the only place it can be taught: it is a name and nothing
            // else, so it is in neither `Shortcuts::hints()` nor any table a
            // menu could be built from.
            self::NextStep => '"João" — só o nome: o que fazer agora, ou se é melhor esperar',
            self::Question => '"o que a Ana achou do preço?" — pergunte à vontade sobre um cliente',
            self::StaleCustomers => '"quem está parado?" — clientes sem contato há mais de uma semana',
            self::Agenda => '"minha agenda" — o que você tem na semana',
            self::CreateTask => '"tarefa do João: ligar sexta" — cria uma tarefa, com prazo se você disser um',
            self::CompleteTask => '"concluir" — lista o que está em aberto pra você marcar; "concluir a proposta do João" fecha direto',
            self::CreateEvent => '"evento do João: reunião quinta às 15h" — marca na agenda, sem nada pra concluir',
            self::LogInteraction => '"ligação com a Ana: ela vai levar pro comitê" — entra no histórico do cliente',
            self::Stop => '"parar" — desligar os avisos automáticos',
            // Neither is advertised, for the same reason: each only means
            // anything to somebody who has just done the thing it undoes, and
            // that reply says so at the exact moment it becomes useful.
            self::Resume, self::Undo, self::Help => null,
        };
    }
}
