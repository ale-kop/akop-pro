<?php

namespace App\Enums;

use App\Support\Notices\NoticeTemplate;

/**
 * The proactive messages AKOP Pro sends a salesperson on WhatsApp.
 *
 * Each case is one **approved Meta template**, which is why the enum exists at
 * all: a template name is a string agreed with Meta days in advance and repeated
 * in three places — the creation command, the send, and the throttle key. A typo
 * in any of them fails at Meta with a generic error, hours later, with nobody
 * watching.
 *
 * `throttle()` is part of the case rather than the caller because the right
 * interval is a property of the notice: a digest is once a day by construction,
 * while a delivery failure can arrive twenty times in a minute and must still
 * reach the salesperson as one message.
 */
enum AssistantNotice: string
{
    /**
     * What today asks of the salesperson — every task and promise due today or
     * already past, plus today's events — read out once, before the selling day
     * starts.
     *
     * The promises are the half of it worth paying for: "o Marcos disse que
     * responde segunda" is a commitment nobody wrote down, read out of the
     * customer's own words by `ScanPendingRequests`, and Monday morning is the
     * only moment it is worth anything.
     *
     * It replaced `clientes_parados`, and the reason is worth keeping. That
     * notice said "you have 4 customers with no contact for over a week": true,
     * unactionable, and — because a customer stale for twenty days is stale
     * again tomorrow — very nearly the same sentence every morning. A message
     * that does not change is a message people stop opening, and it was
     * spending the one channel the product has for saying something urgent.
     *
     * The template still exists at Meta, approved and unused. Nothing sends it.
     */
    case TodayAgenda = 'agenda_do_dia';

    /**
     * A message the salesperson believes they sent, which Meta refused to
     * deliver. The one notice that is worth interrupting someone for.
     */
    case FailedMessage = 'mensagem_nao_entregue';

    /**
     * A negotiation that has sat on the same step past that step's patience,
     * asking the one question nobody ever answers on their own: did it close?
     *
     * It is the only notice that exists to *get a reply* rather than to tell
     * somebody something, and the whole design follows from that. One deal per
     * message, because "sim" against three questions means nothing. Three words
     * to choose from, because a salesperson standing in a corridor will tap one
     * and will not type a sentence. And a week of silence afterwards, because a
     * pipeline nag is the fastest way to teach somebody to mute the channel the
     * product needs most.
     */
    case DealClosing = 'negocio_parado';

    /**
     * The name at Meta. `_link` is the version with a button: the plain ones,
     * approved before it, are still there and nothing sends them. A name cannot
     * be reused or a template's button added without another review, which is
     * why the case's value did not move with it.
     */
    public function template(): string
    {
        // The digest has one template per count (`agendaTemplate()`) and names
        // its own on every send; the busiest day's stands for the notice
        // wherever a single name is asked for.
        return $this === self::TodayAgenda
            ? self::agendaTemplate(self::AGENDA_NAMED + 1)
            : $this->value.'_link';
    }

    /**
     * How long the same salesperson is spared a repeat of this notice.
     */
    public function throttle(): \DateInterval
    {
        return match ($this) {
            // The command runs once a day anyway; this only guards a second run
            // after a failed one, or an accidental manual invocation.
            self::TodayAgenda => new \DateInterval('PT20H'),
            self::FailedMessage => new \DateInterval('PT1H'),

            // Longer than the command's own daily cadence on purpose: it is a
            // question, and being asked another one before answering the first
            // is how somebody decides the channel is not worth reading. The
            // deal's own `closing_asked_at` is the per-deal half of the same
            // rule; this is the per-person half, and it holds even when the
            // salesperson has a dozen stale deals.
            self::DealClosing => new \DateInterval('P3D'),
        };
    }

    /**
     * The cache key that enforces `throttle()` for one salesperson.
     */
    public function throttleKey(int $userId): string
    {
        return "assistant-notice:{$this->value}:{$userId}";
    }

    /**
     * What the template body says, in the exact wording Meta approved.
     *
     * Kept beside the enum so `assistant:install-templates` and whoever reads
     * this later see the same text — the body cannot be changed after approval
     * without submitting it again.
     *
     * Both open with a literal word and close with a literal sentence on
     * purpose: Meta refuses a body that starts or ends on a variable ("As
     * variáveis não podem estar no início ou no fim do modelo"), which is why
     * neither of these begins with the salesperson's name alone.
     *
     * **The line breaks live here and can only live here.** Meta refuses a
     * newline inside a *parameter value* — which is what
     * `SendWhatsAppTemplate::sanitize()` enforces — but the body itself is free
     * to have them. The first version of the digest had none anywhere, so a
     * morning with three items arrived as one paragraph with semicolons in it
     * and was, in the words of the person who read it, "tudo meio que
     * misturado". The digest went further since: each entry is a parameter
     * of its own, on a line of its own ({@see agendaBody()}).
     */
    public function body(): string
    {
        return match ($this) {
            // One body per count; this is the busiest day's, the one
            // `template()` names.
            self::TodayAgenda => self::agendaBody(self::AGENDA_NAMED + 1),
            self::FailedMessage => "Oi {{1}}! Sua mensagem para {{2}} não foi entregue pelo WhatsApp.\n\nMotivo: {{3}}\n\nVale reenviar.",

            // The three words are named in the body because they *are* the
            // interface: the reply is matched against them before the
            // classifier ever runs, so a salesperson who answers "sim" pays for
            // no model call and gets an answer that cannot vary.
            self::DealClosing => "Oi {{1}}! O negócio {{2}} está parado há {{3}}.\n\nJá fechou? Responda SIM, NAO ou AINDA.",
        };
    }

    /**
     * The template of this notice, as `assistant:install-templates` submits and
     * compares it. A list because the digest has one per count, and because a
     * new version waits for approval beside the one sending, whenever one is
     * being replaced. `agenda_do_dia_link`, the one-paragraph digest, is still
     * approved at Meta and nothing sends it.
     *
     * The button opens `/aviso/{send}` (`NoticeLinkController`).
     *
     * @return list<NoticeTemplate>
     */
    public function templates(): array
    {
        if ($this !== self::TodayAgenda) {
            return [new NoticeTemplate($this->template(), $this->body(), $this->exampleValues(), $this->buttonUrl())];
        }

        return array_map(
            fn (int $named) => new NoticeTemplate(
                self::agendaTemplate($named),
                self::agendaBody($named),
                self::agendaExamples($named),
                $this->buttonUrl(),
            ),
            [1, 2, 3, self::AGENDA_NAMED + 1],
        );
    }

    /**
     * How many of the day's entries the digest names, one per line, before the
     * rest becomes "e mais N".
     */
    public const AGENDA_NAMED = 3;

    /**
     * The digest's template for a day with this many entries: one per count up
     * to {@see AGENDA_NAMED}, and one for every busier day.
     *
     * **One template per count is the only shape that puts each entry on a line
     * of its own.** Meta refuses a newline inside a parameter value, so the list
     * cannot carry its own breaks; the body can, but then each line is a
     * parameter, and Meta also refuses an empty one — so a body with three slots
     * cannot be sent on a day with one entry. A morning in one paragraph, items
     * strung on " · ", is what this replaces ("tudo meio que misturado" was the
     * first version, and the dots were only a partial answer).
     */
    public static function agendaTemplate(int $entries): string
    {
        $suffix = $entries > self::AGENDA_NAMED ? 'mais' : (string) max(1, $entries);

        return self::TodayAgenda->value."_{$suffix}_link";
    }

    /**
     * The body of {@see agendaTemplate()}, in the wording submitted to Meta.
     *
     * Each entry sits behind a literal "• ", which is also what keeps two
     * variables from touching: Meta refuses adjacent ones, and refuses a body
     * that starts or ends on one. The busy day's last line names how many are
     * left rather than the total, so the total is still on the message (three
     * plus that) without spending a sixth variable on a short body — Meta
     * refuses a template whose variables outweigh its words.
     */
    public static function agendaBody(int $entries): string
    {
        $named = min(max(1, $entries), self::AGENDA_NAMED);

        $lines = implode("\n", array_map(fn (int $slot) => '• {{'.($slot + 1).'}}', range(1, $named)));

        if ($entries > self::AGENDA_NAMED) {
            return "Bom dia, {{1}}! Sua agenda de hoje:\n\n{$lines}\n• e mais {{".($named + 2)."}} no app\n\nBom trabalho!";
        }

        $count = $named === 1 ? '1 item' : "{$named} itens";

        return "Bom dia, {{1}}! Sua agenda de hoje tem {$count}:\n\n{$lines}\n\nBom trabalho!";
    }

    /**
     * @return array<int, string>
     */
    private static function agendaExamples(int $entries): array
    {
        $entriesExamples = [
            'Enviar a proposta revisada (Marcos Silva, atrasada)',
            'Reunião de apresentação (Ana Souza, às 15:00)',
            'Retornar sobre o prazo de entrega (Carlos Lima)',
        ];

        $named = array_slice($entriesExamples, 0, min(max(1, $entries), self::AGENDA_NAMED));

        return ['Ana', ...$named, ...($entries > self::AGENDA_NAMED ? ['2 itens'] : [])];
    }

    private function buttonUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/aviso/{{1}}';
    }

    /**
     * @return array<int, string>
     */
    public function exampleValues(): array
    {
        return match ($this) {
            self::TodayAgenda => self::agendaExamples(self::AGENDA_NAMED + 1),
            self::FailedMessage => ['Ana', 'Marcos Silva', 'a janela de 24 horas fechou'],
            self::DealClosing => ['Ana', 'Plano anual — 12 pessoas (Marcos Silva)', '12 dias'],
        };
    }
}
