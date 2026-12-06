<?php

namespace App\Support\Assistant;

use App\Enums\AssistantIntent;
use Illuminate\Support\Str;

/**
 * The half of the command channel that never asks a model.
 *
 * Three shapes live here. A **whole-message synonym** is a message that *is*
 * the command — "parados", "minha agenda", "parar". A **prefixed shortcut** is
 * the power-user form, a command word followed by a customer: "br do Marcos",
 * "tel da Ana", "passo do João". A **write** is a prefixed shortcut with a
 * colon after the customer, and everything past the colon is what to write:
 * "tarefa do João: ligar sexta".
 *
 * The colon is doing real work rather than saving a keystroke. The name guards
 * below cap a customer at three words and reject anything containing a command
 * word, because a tail longer than a name is a sentence — and a write's tail is
 * *always* a sentence. Splitting on the colon is what lets both rules hold at
 * once: the left side is parsed exactly as a read shortcut is, and the right
 * side is never matched against anything at all. It is the salesperson's own
 * words, on their way to a column.
 *
 * Everything matched here skips the classifier entirely, which buys three
 * things at once: no paid call, no second of latency for somebody standing in a
 * corridor, and — the one that matters most — an answer that cannot vary. The
 * words a salesperson types fifty times a day should not be re-decided by a
 * language model fifty times a day.
 *
 * What this does **not** decide is which record. The parser returns an intent
 * and, at most, the text that followed the command word; `ResolveCustomer` and
 * the policy still do the lookup inside the tenant, exactly as they do for a
 * name the model read. A shortcut is a cheaper way to reach the same door, not
 * a way around it.
 *
 * The tables below are written already normalized — lowercase, no accents —
 * because that is what they are compared against. "Olá", "OLA" and "olá!" all
 * arrive here as `ola`.
 *
 * **`ok` and `beleza` are in two tables at once**, here and in
 * `HandleAssistantCommand::CONFIRMATIONS`, and they still confirm a draft only
 * because the pending-write check runs before anything reaches this class. The
 * order is what makes the overlap safe: a yes is read against an offer first,
 * and only a bare "ok" with nothing outstanding gets this far. Moving that
 * check after the classifier would stop "ok" from confirming anything, with
 * nothing raised anywhere.
 */
class Shortcuts
{
    /**
     * How long the tail of a prefixed shortcut may be and still be a name.
     *
     * "resumo das conversas com o Marcos" opens with a command word but is a
     * sentence, and treating its tail as a name would answer "não achei ninguém
     * com o nome conversas com o Marcos" — worse than the model's answer, which
     * is correct today. Anything longer than a name falls through to the model.
     */
    private const MAX_NAME_WORDS = 3;

    /**
     * Dropped between the command word and the name: "tel *da* Ana".
     */
    private const CONNECTORS = [
        'do', 'da', 'de', 'dos', 'das', 'd', 'com', 'o', 'a', 'os', 'as',
        'pro', 'pra', 'para', 'no', 'na', 'ao', 'meu', 'minha',
    ];

    /**
     * @return Understanding|null null when the model has to read it
     */
    public function parse(string $message): ?Understanding
    {
        [$head, $payload] = $this->split($message);

        [$original, $normalized] = $this->tokens($head);

        if ($normalized === []) {
            return null;
        }

        // A whole-message synonym is the whole message, so a colon anywhere
        // means this is not one.
        if ($payload === null) {
            foreach ($this->whole() as $intent => $synonyms) {
                if (in_array(implode(' ', $normalized), $synonyms, true)) {
                    return $this->answer($intent, null, null, null);
                }
            }
        }

        foreach ($this->candidates() as [$intent, $prefix, $length]) {
            if (array_slice($normalized, 0, $length) !== $prefix) {
                continue;
            }

            // The colon and the command word have to agree. "tarefa do João"
            // with nothing after it is a sentence somebody started, not a
            // write; "resumo: o que falamos ontem" is a sentence with a colon
            // in it, not a read shortcut. Both belong to the model.
            if (AssistantIntent::from($intent)->writes() !== ($payload !== null)) {
                continue;
            }

            $name = $this->name(
                array_slice($original, $length),
                array_slice($normalized, $length),
            );

            // The tail is a sentence rather than a name: let the model read the
            // whole thing instead of guessing at a customer.
            if ($name === false) {
                continue;
            }

            return $this->answer($intent, $name, $payload, implode(' ', $prefix));
        }

        return null;
    }

    /**
     * Cuts the message at the **first** colon.
     *
     * The first and not the last, because the payload is free text and a
     * salesperson writing "ligação com a Ana: pediu o preço: 3 mil" means all
     * of that to be the note. Splitting at the last colon would quietly move
     * half of what they said into the customer's name.
     *
     * A colon with nothing after it returns an empty payload rather than null,
     * and the difference matters: it still reads as a write, so the reply can
     * ask what to write instead of answering with the menu.
     *
     * @return array{0: string, 1: ?string}
     */
    private function split(string $message): array
    {
        if (! str_contains($message, ':')) {
            return [$message, null];
        }

        return [Str::before($message, ':'), trim(Str::after($message, ':'))];
    }

    /**
     * The shortcut line in the help reply.
     *
     * Built from the tables rather than written out, because a menu that
     * advertises a shortcut the parser no longer accepts is worse than no menu:
     * the person types it, gets the menu back, and stops trusting the channel.
     *
     * @return array<int, string>
     */
    public function hints(): array
    {
        // A write advertised without its colon is a form the parser rejects,
        // which is the exact failure this method exists to prevent — so each
        // one is shown with a tail that reads like what it writes.
        $tails = [
            AssistantIntent::CreateTask->value => ': ligar sexta',
            AssistantIntent::CreateEvent->value => ': reunião quinta às 15h',
            AssistantIntent::LogInteraction->value => ': pediu desconto de 10%',
        ];

        $named = collect($this->prefixes())->map(
            fn (array $words, string $intent) => $words[0].' do João'.($tails[$intent] ?? ''),
        );

        $bare = collect($this->whole())
            ->only([AssistantIntent::StaleCustomers->value, AssistantIntent::Agenda->value])
            ->map(fn (array $words) => $words[0]);

        return $named->merge($bare)->values()->all();
    }

    /**
     * Messages that are the whole command, with nothing left over.
     *
     * "ajuda" and "parar" are what somebody types when something has gone wrong
     * or they want it to stop, which is the worst possible moment to depend on
     * an AI call succeeding. The rest are here because they are what people
     * actually type — and a fixed phrase deserves a fixed answer.
     *
     * @return array<string, array<int, string>>
     */
    private function whole(): array
    {
        return [
            // The second group is not politeness handling. Every one of those
            // words is one or two tokens with no command in it, which is
            // exactly the shape of a bare customer name — and a bare name is
            // about to mean "what do I do about this person". Left to the
            // classifier they are one misread away from `ResolveCustomer`,
            // whose last rung matches at 72% similarity: the good outcome is
            // "não achei ninguém com o nome tudo bem", and the bad one is the
            // right answer about the wrong customer. Naming them here takes
            // them out of reach for nothing.
            AssistantIntent::Help->value => [
                'ajuda', 'help', 'menu', 'comandos', 'oi', 'ola', 'bom dia',
                'boa tarde', 'boa noite', 'o que voce faz', 'o que vc faz',
                'valeu', 'vlw', 'obrigado', 'obrigada', 'tudo bem', 'tudo bom',
                'de nada', 'ok', 'blz', 'beleza',
            ],
            AssistantIntent::Stop->value => [
                'parar', 'sair', 'stop', 'cancelar', 'silenciar', 'para',
            ],
            AssistantIntent::Resume->value => [
                'avisos', 'voltar', 'religar', 'reativar', 'religa',
            ],
            // Never sent to the model, and that is the whole point of it being
            // here: "desfazer" is what somebody types when the assistant just
            // wrote the wrong thing, which is the worst possible moment to
            // depend on a paid call succeeding. Deliberately not a synonym of
            // "cancelar", which already means Stop.
            AssistantIntent::Undo->value => [
                'desfazer', 'desfaz', 'apagar isso', 'apaga isso',
                'nao era isso', 'errado',
            ],
            AssistantIntent::StaleCustomers->value => [
                'parados', 'parado', 'quem esta parado', 'quem ta parado',
                'quem esfriou', 'sem contato', 'esquecidos',
            ],
            AssistantIntent::Agenda->value => [
                'agenda', 'minha agenda', 'tarefas', 'minhas tarefas',
                'o que tenho hoje', 'o que tenho pra hoje', 'minha semana',
                'o que tenho essa semana',
            ],
            // Bare only, and never a prefix: `CompleteTask` needs no customer,
            // so "concluir do Marcos" parsed here would match, hand the name
            // nowhere, and quietly list everything — a shortcut that ignores
            // half of what was typed. Anything past the word goes to the
            // classifier, which returns it as a payload the command filters on.
            //
            // "feito", "pronto" and "ok" are deliberately absent. Each is an
            // acknowledgement far more often than an instruction — "ok" is
            // already routed to Help a few lines above for exactly that reason —
            // and a word that closes a task by accident is the one mistake this
            // command must not make.
            AssistantIntent::CompleteTask->value => [
                'concluir', 'concluir tarefa', 'concluida', 'conclui',
                'fechar', 'fechar tarefa', 'finalizar', 'finalizar tarefa',
                'marcar como feito', 'marcar como concluida',
            ],
        ];
    }

    /**
     * Command words that take a customer after them.
     *
     * The first entry of each list is the canonical short form, and it is the
     * one the help reply advertises — so put the shortest usable word first.
     *
     * @return array<string, array<int, string>>
     */
    private function prefixes(): array
    {
        return [
            AssistantIntent::Briefing->value => [
                'br', 'brief', 'briefing', 'dossie', 'perfil',
            ],
            AssistantIntent::Contact->value => [
                'tel', 'telefone', 'fone', 'celular', 'contato', 'email', 'e-mail', 'zap',
            ],
            AssistantIntent::ConversationSummary->value => [
                'conversas', 'conversa', 'resumo', 'historico', 'falei com', 'papo',
            ],
            // Longer than `resumo`'s "falei com" on purpose: both are matched
            // longest-first, so "quando falei com o Marcos" reaches this and
            // "falei com o Marcos" still reaches the summary.
            AssistantIntent::LastContact->value => [
                'ultimo contato', 'ultima conversa', 'quando falei com', 'quando falei',
            ],
            AssistantIntent::NextStep->value => [
                'passo', 'proximo passo', 'proximo', 'fazer com', 'pendencias',
            ],
            AssistantIntent::CreateTask->value => [
                'tarefa', 'lembrete', 'lembrar', 'agendar',
            ],
            // Deliberately short, and deliberately not "reuniao": that word is
            // already `LogInteraction`'s, where it means a meeting that
            // *happened*, and a longer prefix would win the match and quietly
            // turn every account of a meeting into a future one. "agendar"
            // stays with the task for the same reason — it was that word's
            // meaning before events existed, and a shortcut somebody types
            // every day should not change what it does under them.
            AssistantIntent::CreateEvent->value => [
                'evento', 'compromisso', 'marcar',
            ],
            // The word chosen is also the kind of interaction it becomes —
            // `LogInteractionCommand` reads it back off `Understanding::$hint`,
            // so "liguei pro João: ..." lands as a Ligação and not a Nota.
            AssistantIntent::LogInteraction->value => [
                'nota', 'anotar', 'anota', 'registrar', 'registro',
                'ligacao', 'liguei', 'reuniao', 'visita', 'conversei',
            ],
        ];
    }

    /**
     * Every prefix as `[intent, words, length]`, longest first.
     *
     * The order is what makes "proximo passo" win over "proximo", and it is
     * decided here rather than by the order somebody happened to type the table
     * in.
     *
     * @return array<int, array{0: string, 1: array<int, string>, 2: int}>
     */
    private function candidates(): array
    {
        $candidates = [];

        foreach ($this->prefixes() as $intent => $words) {
            foreach ($words as $word) {
                $parts = explode(' ', $word);

                $candidates[] = [$intent, $parts, count($parts)];
            }
        }

        usort($candidates, fn (array $a, array $b) => $b[2] <=> $a[2]);

        return $candidates;
    }

    /**
     * What followed the command word, if it can be a customer's name.
     *
     * @param  array<int, string>  $original  keeps the accents, because this is what gets searched
     * @param  array<int, string>  $normalized  what the guards below read
     * @return string|null|false the name, null for a bare shortcut, false when this is not a shortcut at all
     */
    private function name(array $original, array $normalized): string|null|false
    {
        while ($normalized !== [] && in_array($normalized[0], self::CONNECTORS, true)) {
            array_shift($normalized);
            array_shift($original);
        }

        if ($original === []) {
            // "br" on its own. A legitimate shortcut — the customer is whoever
            // the previous message was about, which HandleAssistantCommand
            // fills in.
            return null;
        }

        if (count($original) > self::MAX_NAME_WORDS) {
            return false;
        }

        // A command word inside the "name" means this was a sentence that
        // happened to open with one: "resumo das conversas com o Marcos".
        if (array_intersect($normalized, $this->vocabulary()) !== []) {
            return false;
        }

        return implode(' ', $original);
    }

    /**
     * Every word that means something to this parser.
     *
     * @return array<int, string>
     */
    private function vocabulary(): array
    {
        return collect($this->whole())
            ->merge($this->prefixes())
            ->flatten()
            ->flatMap(fn (string $phrase) => explode(' ', $phrase))
            ->unique()
            ->values()
            ->all();
    }

    private function answer(string $intent, ?string $name, ?string $payload, ?string $hint): Understanding
    {
        return new Understanding(
            AssistantIntent::from($intent),
            $name,
            $payload,
            $hint,
            // Nothing read this message but the tables above, so there is
            // nothing to have misread — which is what lets a write reached
            // this way commit without asking first.
            deterministic: true,
        );
    }

    /**
     * Splits the message twice: once keeping what was typed, once flattened for
     * comparison.
     *
     * Two lists rather than one flattened string, because the name has to come
     * back out with its accents intact — `ResolveCustomer` matches "Antônio"
     * exactly and only falls back to fuzzy scoring for "Antonio", so folding the
     * name here would quietly demote every correctly typed name to the last
     * rung of that ladder.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function tokens(string $message): array
    {
        $original = collect(preg_split('/\s+/u', trim($message), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->map(fn (string $token) => trim($token, " \t\n\r\0\x0B?!.,;:()[]\"'"))
            ->filter(fn (string $token) => $token !== '')
            ->values();

        $normalized = $original->map(fn (string $token) => Str::of($token)->ascii()->lower()->value());

        return [$original->all(), $normalized->all()];
    }
}
