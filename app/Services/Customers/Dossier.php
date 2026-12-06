<?php

namespace App\Services\Customers;

use App\Enums\DealStatus;
use App\Enums\HighlightKind;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Support\Customers\CustomerContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Everything AKOP Pro knows about one customer, written out as prompt text.
 *
 * This was private to the on-demand briefing while that was the only thing
 * that needed it. It is a class of its own now because it stopped being one
 * caller's prompt and became the app's answer to "what do we know about this
 * person" — the recommendation asks it, and so does anything that has to
 * advise or answer a question about one customer. The briefing itself is gone
 * (docs-and-specs/customer-ficha-phase-2.md).
 *
 * Split out *before* the second caller exists rather than after, for the reason
 * this codebase gives whenever two copies of something appear: they drift. Two
 * dossiers mean the customer screen and the phone start disagreeing about the
 * same customer, and the disagreement is invisible — both answers look right on
 * their own, and neither is wrong in a way anybody can point at.
 *
 * **The freshness call is the caller's, because only the caller knows what it
 * may spend.** A conversation summary up to `DEBOUNCE_MINUTES` old is what the
 * dossier carries; `$refresh` brings it up to date first, through `runNow()`,
 * which is a fast no-op when nothing changed and a 90-second model call, run
 * inline, when the conversation *has* moved. That was affordable inside the
 * briefing's job and is not affordable anywhere a person is waiting:
 * `HandleAssistantCommand` allows 60 seconds for a whole reply, and the
 * recommendation panel's button is a browser request. Every caller today
 * passes `refresh: false` and takes the summary as it stands — which is the
 * same one they would have read a minute earlier anyway. The parameter stays
 * for a job that can afford the wait.
 *
 * Declining the refresh queues nothing, deliberately. `RecordWhatsAppEvent`
 * already calls `queueFor()` on every inbound message, so a re-read is always
 * either pending or inside its debounce by the time anybody reads a dossier,
 * and a second dispatch from here would only `touch()` the row and push that
 * debounce further out — the opposite of what the caller wanted.
 *
 * **Every message is printed once, numbered, with its author.** The prompt used
 * to list the general and per-deal messages with a date and no author, and the
 * recommendation and the question then appended their own numbered tail of the
 * same messages — two copies, one of which never said who was speaking. Now the
 * caller says how long a tail it needs, the tail joins the same list, and the
 * numbers in it are the ones the caller maps citations back through
 * ({@see CustomerContext}). The coverage is the union of what was read before,
 * deliberately not less: shrinking the window is its own decision.
 */
class Dossier
{
    /**
     * How many interactions each bucket contributes.
     *
     * Bounds the prompt on a long-running account: a Won context can span
     * months of support chatter, and the question a dossier answers is about
     * where the customer is now, not about everything ever said.
     */
    public const INTERACTIONS_PER_BUCKET = 15;

    /**
     * The ceiling on the message list, in characters.
     *
     * Counting messages bounds nothing when one of them is a transcribed
     * ten-minute audio. Past this, the oldest lines go first; the newest
     * {@see PROTECTED_NEWEST} and each open deal's latest line never do, and
     * the prompt says that it was cut rather than implying it read everything.
     */
    public const MESSAGE_BUDGET_CHARS = 24000;

    /** How many of the newest messages survive any cut. */
    public const PROTECTED_NEWEST = 10;

    /** The prompt text alone, for a reader that cites nothing. */
    public function for(Customer $customer, bool $refresh = false): string
    {
        return $this->context($customer, $refresh)->text;
    }

    /**
     * The prompt text and the numbered messages it printed.
     *
     * **The retired standing facts never go in**
     * (`HighlightKind::isStandingFact()`: "O que quer", "Alçada / restrição").
     * With them in, the prompts made critical errors the version without them
     * did not, and an audit found 4 of 40 right (docs-and-specs/customer-ficha.md).
     * Nothing writes them any more; the filter is for a row that predates that.
     *
     * @param  int  $tail  how many of the newest messages, of any deal or none, the caller needs to be able to cite
     */
    public function context(Customer $customer, bool $refresh = false, int $tail = 0, ?bool $narrative = null): CustomerContext
    {
        if ($refresh) {
            AnalyzeConversationHistory::runNow($customer);
        }

        $customer->loadMissing(['company', 'assignedTo', 'organization']);

        // load(), not loadMissing(): a caller that already had this relation
        // loaded before runNow() ran above would otherwise keep serving the
        // stale copy — the whole point of calling runNow() is a fresh read.
        $customer->load('latestReadConversationInsight');

        // LLMs are unreliable at date arithmetic across many dates in a
        // prompt — "today" plus a precomputed "days since" per context
        // (below) replace that with a number the model just reads.
        $lines = ['Data de hoje: '.now()->format('d/m/Y'), "Cliente: {$customer->name}"];

        if ($customer->company) {
            $lines[] = "Empresa: {$customer->company->name}";
        }

        // Independent of the company above: a cargo is worth knowing with
        // no company attached ("arquiteto", "dono da padaria"), and who
        // this person is at the company is what decides how to write to
        // them — the same pitch does not go to the user and the signer.
        if (filled($customer->job_title)) {
            $lines[] = "Cargo: {$customer->job_title}";
        }

        // The customer's own "stage" is gone — a person is not in a stage. What
        // the model is told instead is where the live negotiation stands, which
        // is the thing that actually changes how to approach them. Null when
        // there is no single open deal, which `soleOpenDeal()` decides.
        $lines[] = 'Etapa do negócio em aberto: '.($customer->soleOpenDeal()?->stage?->name ?? 'nenhum negócio único em aberto');
        $lines[] = 'Origem: '.($customer->source?->label() ?? 'não definida');
        $lines[] = $this->businessBlock($customer);

        if ($customer->assignedTo) {
            $lines[] = "Responsável pela conta: {$customer->assignedTo->name}";
        }

        $lines[] = $this->conversationInsightBlock($customer, $narrative ?? (bool) config('akop.ai.narrative_in_prompts'));
        $lines[] = $this->highlightsBlock($customer);

        $deals = $customer->deals()->with('user:id,name')->get();
        $lines[] = $this->contextsBlock($customer, $deals);

        $messages = $this->messages($customer, $deals, $tail);
        $lines[] = $this->messagesBlock($messages, $deals);

        return new CustomerContext(implode("\n", array_filter($lines)), $messages['kept']);
    }

    /**
     * The union of what the prompt has always read — the newest general
     * messages, each open deal's newest, and the caller's tail — each once,
     * oldest first, then cut to the budget.
     *
     * @param  Collection<int, Deal>  $deals
     * @return array{kept: Collection<int, Interaction>, dropped: int}
     */
    private function messages(Customer $customer, Collection $deals, int $tail): array
    {
        // The seller's line only: another seller's conversation with this number
        // is theirs, and is not this customer's dossier (`onTheSellersLine()`).
        $base = fn () => Interaction::where('customer_id', $customer->getKey())->onTheSellersLine($customer)->latest('occurred_at')->latest('id');

        $pool = $base()->whereNull('deal_id')->limit(self::INTERACTIONS_PER_BUCKET)->get();

        foreach ($deals->where('status', DealStatus::Open) as $deal) {
            $pool = $pool->concat($base()->where('deal_id', $deal->getKey())->limit(self::INTERACTIONS_PER_BUCKET)->get());
        }

        if ($tail > 0) {
            $pool = $pool->concat($base()->limit($tail)->get());
        }

        $all = $pool->unique('id')
            ->sortBy([['occurred_at', 'asc'], ['id', 'asc']])
            ->values();

        return $this->withinBudget($all, $deals);
    }

    /**
     * @param  Collection<int, Interaction>  $all  oldest first
     * @param  Collection<int, Deal>  $deals
     * @return array{kept: Collection<int, Interaction>, dropped: int}
     */
    private function withinBudget(Collection $all, Collection $deals): array
    {
        $size = fn (Collection $messages) => $messages->sum(fn (Interaction $message) => mb_strlen((string) $message->content));

        if ($size($all) <= self::MESSAGE_BUDGET_CHARS) {
            return ['kept' => $all, 'dropped' => 0];
        }

        $protected = $all->sortByDesc(fn (Interaction $message) => [$message->occurred_at, $message->id])
            ->take(self::PROTECTED_NEWEST)
            ->pluck('id');

        foreach ($deals->where('status', DealStatus::Open) as $deal) {
            $latest = $all->where('deal_id', $deal->getKey())->last();

            if ($latest) {
                $protected->push($latest->id);
            }
        }

        $kept = $all;
        $dropped = 0;

        // Oldest unprotected first, until it fits or only protected lines are left.
        foreach ($all as $message) {
            if ($size($kept) <= self::MESSAGE_BUDGET_CHARS) {
                break;
            }

            if ($protected->contains($message->id)) {
                continue;
            }

            $kept = $kept->reject(fn (Interaction $kept) => $kept->id === $message->id);
            $dropped++;
        }

        return ['kept' => $kept->values(), 'dropped' => $dropped];
    }

    /**
     * What is being sold — purely optional context, so it is simply omitted
     * when the organization has not filled it in, the same way the `company`
     * line above is.
     */
    private function businessBlock(Customer $customer): string
    {
        $organization = $customer->organization;

        if (! $organization || (! $organization->business_description && ! $organization->products_services)) {
            return '';
        }

        $lines = ["\nSobre o negócio:"];

        if ($organization->business_description) {
            $lines[] = $organization->business_description;
        }

        if ($organization->products_services) {
            $lines[] = "Produtos e serviços: {$organization->products_services}";
        }

        return implode("\n", $lines);
    }

    /**
     * Optional, like businessBlock — omitted rather than stated as missing,
     * since a customer with too little history for this simply has none yet,
     * not a deliberate absence worth flagging to the model.
     *
     * **The narrative (`summary`) enters only when asked** — by the caller, or
     * by `akop.ai.narrative_in_prompts`. It is what came before the messages
     * the window holds, and it is also a model's paragraph with no claim tied
     * to a message and no correction but "Reler do zero", so it sits behind a
     * switch: on in production since 2026-11-12, by the owner, over gate B's
     * unmet benefit row (docs-and-specs/customer-ficha-phase-2.md, step 2,
     * "The owner's decision"). The heading tells the model what wins when the two disagree,
     * which is the three-clocks rule stated to the model: the read will say
     * "aguardando a proposta" on the day that was true.
     */
    private function conversationInsightBlock(Customer $customer, bool $narrative = false): string
    {
        $content = $customer->latestReadConversationInsight?->content;

        if (! $content) {
            return '';
        }

        $lines = [];

        if ($narrative && ! empty($content['summary'])) {
            $lines[] = "\nResumo das conversas anteriores, escrito por uma leitura automática do histórico. As mensagens numeradas abaixo e os dados do negócio prevalecem sobre ele em qualquer divergência; ele nunca diz como a negociação está hoje:";
            $lines[] = $content['summary'];
        }

        $lines[] = "\nComo esse cliente se comunica nas conversas:";

        if (! empty($content['tone'])) {
            $lines[] = "Tom: {$content['tone']}";
        }
        if (! empty($content['topics'])) {
            $lines[] = 'Tópicos recorrentes: '.implode(', ', $content['topics']);
        }

        return implode("\n", $lines);
    }

    /**
     * What stood out in the conversations and still counts
     * ({@see ConversationHighlight::scopeCurrent()}) — the one answer to "what
     * did this customer push back on, who decides, what is the deadline",
     * shared with the screens, so a "Não é isso" there leaves every prompt too.
     *
     * The newest per kind, as the page shows them
     * ({@see ConversationHighlight::newestPerKind()}): three kinds never leave
     * the current set, and newest-first under one cap would let a busy week of
     * "Atenção" push them out.
     * The quote goes in, because a prompt is a model input and the messages
     * below already go in verbatim; who may *see* the words is decided where a
     * person reads them.
     */
    private function highlightsBlock(Customer $customer): string
    {
        $highlights = ConversationHighlight::newestPerKind($customer->conversationHighlights()
            ->current()
            ->whereNotIn('kind', HighlightKind::standingFacts())
            ->with('interaction:id,occurred_at')
            ->get());

        if ($highlights->isEmpty()) {
            return '';
        }

        $lines = ["\nDestaques das conversas (os mais recentes primeiro):"];

        foreach ($highlights as $highlight) {
            $when = array_filter([
                $highlight->saidOn() ? "dito em {$highlight->saidOn()}" : null,
                $highlight->dueOn() ? "para {$highlight->dueOn()}" : null,
            ]);

            $line = '- '.implode(', ', [$highlight->kind->label(), ...$when]).": {$highlight->text}";

            if (filled($highlight->quote)) {
                $line .= " — \"{$highlight->quote}\"";
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Deal>  $deals
     */
    private function contextsBlock(Customer $customer, Collection $deals): string
    {
        if ($deals->isEmpty()) {
            return "\nNenhum contexto registrado ainda.";
        }

        $lines = [
            "\nContextos ({$deals->count()}):",
            '(As datas "aberto em"/"fechado em" marcam quando a negociação começou e quando foi decidida —'
                .' não o período de vigência do serviço depois disso. Um negócio "Ganho" pode ter sido decidido'
                .' rapidamente mesmo que o contrato tenha durado meses depois.)',
        ];

        foreach ($deals as $deal) {
            $lines[] = "\n- {$deal->title}";
            $lines[] = "  Status: {$deal->status->label()}";

            if ($deal->user) {
                $lines[] = "  Responsável pela negociação: {$deal->user->name}";
            }

            $lines[] = '  Aberto em: '.$deal->opened_at->format('d/m/Y');

            if ($deal->closed_at) {
                $lines[] = '  Fechado em: '.$deal->closed_at->format('d/m/Y');
            }
            // Only a value somebody stated: an extracted one is as likely to be
            // the competitor's price as ours (`hasStatedValue()`), and an
            // absent one is printed as nothing rather than as zero.
            if ($deal->hasStatedValue()) {
                $lines[] = '  Valor: R$ '.number_format($deal->value_cents / 100, 2, ',', '.');
            }

            if ($deal->notes) {
                $lines[] = "  Notas: {$deal->notes}";
            }

            // Won/Lost deals contribute only their own fields; an open one adds
            // its age and how long since it last moved — a number to read
            // beats arithmetic to perform. Its messages are in the one list
            // below, tagged with its title.
            if ($deal->status === DealStatus::Open) {
                // Carbon 3 returns a float here; "70.0048 dias" reached the prompt.
                $lines[] = '  Aberto há '.(int) $deal->opened_at->diffInDays(now()).' dias.';

                $last = $deal->interactions()->onTheSellersLine($customer)->max('occurred_at');

                $lines[] = $last
                    ? '  Última interação nesta negociação: há '.(int) Carbon::parse($last)->diffInDays(now()).' dias.'
                    : '  Nenhuma interação registrada nesta negociação ainda.';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * One line per message, numbered for citation, with who wrote it.
     *
     * The author is the fact a model reading a list of messages gets wrong most
     * easily and costs the most when wrong: a seller's "você aprova até 50
     * mil?" read as the customer's own limit. `registro` is the seller's
     * account of something — a call, a note — never the customer speaking.
     *
     * @param  array{kept: Collection<int, Interaction>, dropped: int}  $messages
     * @param  Collection<int, Deal>  $deals
     */
    private function messagesBlock(array $messages, Collection $deals): string
    {
        if ($messages['kept']->isEmpty()) {
            return '';
        }

        $titles = $deals->pluck('title', 'id');

        $lines = ["\nMensagens (mais antigas primeiro; cite pelo número entre colchetes):"];

        if ($messages['dropped'] > 0) {
            $lines[] = "({$messages['dropped']} mensagens mais antigas ficaram de fora por tamanho; esta lista não é o histórico inteiro.)";
        }

        foreach ($messages['kept']->values() as $position => $interaction) {
            $who = match (true) {
                $interaction->outbound() => 'vendedor',
                $interaction->inbound() => 'cliente',
                default => 'registro',
            };

            $about = $interaction->deal_id && $titles->has($interaction->deal_id)
                ? ' · '.Str::limit($titles[$interaction->deal_id], 60)
                : '';

            $lines[] = sprintf(
                '[%d] [%s] (%s, %s%s) %s',
                $position + 1,
                $interaction->occurred_at->format('d/m/Y H:i'),
                $interaction->type->label(),
                $who,
                $about,
                $interaction->content,
            );
        }

        return implode("\n", $lines);
    }
}
