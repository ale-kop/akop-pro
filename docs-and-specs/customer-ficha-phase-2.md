# One section about the customer — phase 2 of the ficha

**Status: step 1 built 2026-11-11** (the owner skipped the roast and asked
for both steps). The README section "One section about the customer" is the
record of what shipped; `customer_briefings` is dropped by
`drop_customer_briefings_table`. **Step 2's mechanism is built the same day**:
`akop.ai.narrative_in_prompts` (`AI_NARRATIVE_IN_PROMPTS`) and
`php artisan akop:compare-narrative {seller}`, which writes the blind sheet
and the key. **The gate ran once, on 2026-11-12, and did not pass** — and
could not have counted if it had, since the corpus was a test
line, not a sale ("The first run", under the gate). **Gate B, on a designed
sales corpus with an answer key, ran the same day**: the precedence rule held
under 15 planted contradictions and the summary never worsened a verdict
(rows 1, 2, 4, 5), but it was visibly used in 9 of 15 pairs against a bar
of 12 (row 3), because the topics the block already carries say most of it
("Gate B, first run"). **The owner turned the switch on in production on
2026-11-12**, after that run, with row 3 unmet ("The owner's decision",
below). Step 2 is shipped; what stays open is the rate on real sales
conversations, which the first real sales corpus measures.

Continues [One customer ficha — phase 1](customer-ficha.md), which closed on
2026-11-07 with the context assembly fixed (A) and the durable facts retired
(C). The objective it left unfulfilled is the one this takes up: **one
account of who the customer is, shown to the seller and read by the model.**

## Why

The owner asked three questions on 2026-11-11, in order, and the third is the
one that decides the shape:

1. *"O que o AKOP Pro leu deste cliente" and "Quem é o cliente" say nearly the
   same thing. What is each for?*
2. *Does it make sense for them to be this separate?*
3. *Shouldn't the prompts read the customer's narrative?*

What the code shows today, stated as narrowly as it can be defended:

- **Two narratives about one person, from two models at two moments.**
  "Histórico de conversas" (`ConversationInsightService`, Haiku, automatic,
  rolling over the whole history, ~20 minutes after each message) and "Quem é
  o cliente" (`CustomerBriefingService`, Sonnet, on demand, from the newest
  ~30 messages plus the read's tone and topics). Each carries a two-to-three
  sentence `summary`. On a customer with little history they read as the
  same paragraph; on one with a long history they can disagree, and nothing
  reconciles them.
- **The automatic one is the one that exists; the on-demand one is nearly
  empty.** Production on 2026-11-11, two organizations, 100 customers (98 with
  WhatsApp messages):

  | | Customers covered | Rows | Generated |
  |---|---|---|---|
  | Conversation read (`conversation_insights`, done) | 99 | 160 | on its own, 519 calls in 30 days, US$ 1.23 |
  | Briefing (`customer_briefings`, done) | 4 | 7 | by hand, all on 2026-11-09 and 10, 39 calls in 30 days, US$ 0.30 |

  The section titled "Quem é o cliente" shows "Ainda não gerado" on 96 of
  100 customers. The paragraph that is always there sits behind a
  `<details>` disclosure the section nav does not list.
- **The model reads neither narrative.** `Dossier::conversationInsightBlock()`
  carries `tone` and `topics` only. The recommendation, the briefing and the
  assistant's answers see the newest 15 general messages, each open deal's 15,
  the caller's tail, the highlights and the live deals. On a customer with a
  long history, what came before those messages reaches the prompt as a list
  of topics and nothing else.
- **"Who decides" has two writers.** The briefing's `facts` ("who else
  decides", unchecked) and the "Decisão" highlight (quote-checked, dated,
  refusable). Phase 1 removed the same pattern for objections.
- **Won and lost deals are listed twice**: the briefing's `history` (model-
  written, stale the day a deal closes) and "Negócios" (live from `deals`,
  with its won/lost pill).

Cost is not the motive — both documents are cents a month at this scale. The
motive is the owner's thesis from 2026-11-06: **each fact once, assembled by
PHP, shown and read identically**, so the model has nothing to reconcile.

## What was already tried, and what this is not

Three fences stand, and this spec is written to stay inside them:

- **One new model-written paragraph is not the plan** (README, "One
  model-written summary of the customer is not the plan"). `CustomerMemory`
  was tried twice on 2026-11-09 against a zero-wrong-claims bar and failed
  both times on unsupported claims. *Do not reopen this with another
  wording.* This spec writes no new document and changes no prompt that
  writes one. The narrative it keeps is the conversation read that already
  exists, as it is written today.
- **Durable facts from free conversation are not reliable enough to store**
  (phase 1, C: 4 of 40 right). Nothing here extracts a want, a limit or a
  decision-maker. The briefing's `wants` and `facts` go *because* they are
  that extraction, never audited.
- **The 2026-11-09 conclusion "stay two sections, and the briefing stays"**
  was the fallback after `CustomerMemory` failed — it fenced replacing both
  with the new paragraph. It did not measure two sections against one. Roast
  R47 on phase 1 says it in as many words: *C's failure does not block a
  separately evaluated consolidation of the two panels or an experiment using
  source-linked historical evidence. Require a concrete user benefit and its
  own acceptance gate for either.* Step 1 is that consolidation; step 2 is
  that experiment, with its gate.

## Step 1 — One section, the read's narrative, no new model call

**Benefit, concretely:** every customer with a conversation gets a "Quem é o
cliente" that is filled in, on its own, with no button — today 4 of 100 have
one. The seller reads one account of the customer instead of two, and the
paid read the AI depends on gets a real human surface instead of a
disclosure.

No prompt changes. No new document. No new model call on any page load.

### How it will look

The customer panel keeps its order — O que fazer, Destaques, **Quem é o
cliente**, Negócios, Agenda, Atividade — and "Quem é o cliente" becomes the
section the conversation read draws:

```
Quem é o cliente                                        Reler do zero
Baseado nas conversas até 10/11 · atualizado há 2 horas

<the read's `summary`, as today's "Histórico de conversas" shows it>

Como se comunica: <tone>

Assuntos recorrentes
• <topic>
• <topic>
```

- The status line is the read's: "Baseado nas conversas até … · atualizado
  …", with "Atualizando com as conversas novas…" while a newer read is on
  its way and "A última atualização falhou…" after one failed, over the
  summary on record — exactly what `conversation-insight.blade.php` does
  today. The polling (`data-ak-poll-slot`) moves with it.
- **No history of deals in this section.** "Negócios" already lists won and
  lost deals, live, with their pill. One place.
- **No "O que ele quer" and no "Fatos."** What the customer pushed back on,
  who decides and what the deadline is are "Destaques", quote-checked.
- The empty states are the read's: "Lendo o histórico de conversas…" while
  the first read runs, the accent banner "Ainda não há histórico suficiente…"
  when there is nothing to read, the bad banner when the first read failed.
- "Como se comunica" and "Assuntos recorrentes" stay visible on purpose: they
  are what the prompts read (`Dossier::conversationInsightBlock()`), so the
  section says literally what the AI read. The disclosure "O que o AKOP Pro
  leu deste cliente" goes, and with it the reason it existed — a paid call
  with no human surface — because the surface is now the section itself.

### What goes

The "contract" list phase 1's step D already wrote, now with its
precondition met (the hourly `SweepConversationReads` exists, so a customer
nobody opened still gets read without the briefing's `runNow()` rescue):

- `CustomerBriefingService`, `GenerateCustomerBriefing`,
  `SendAssistantBriefing`, `CustomerBriefingController` and its routes, the
  `Briefing` view component and `briefing.blade.php`, "Gerar" / "Gerar
  novo", `Customer::briefings()` / `latestBriefing()` and their loads in
  `CustomerController` (page and preview), the purge in `MarkChatPersonal`,
  `config('services.briefing')` and the `.env` lines that mirror it, and
  their tests.
- `customer_briefings` is dropped in a migration of its own, on
  `pgsql_migrations`, in a later deploy than the code — a rollback of the
  code must still find the table.
- `UsageFeature::Briefing` **stays**: past `usage_events` rows carry it, like
  `CustomerMemory`.
- `Dossier::for()` / `context($refresh)`: the briefing was the one caller
  that passed `refresh: true` (the recommendation and the answer pass
  `false`). Keep `runNow()` — it is still what makes an inline read possible
  — but check whether `$refresh` keeps a caller; if none, drop the parameter
  rather than leave a path nothing exercises.

### WhatsApp: one answer to "quem é / o que falamos"

`briefing <nome>` and `resumo <nome>` become one answer — the shape
`ConversationSummaryCommand` already has: the read's summary, the topics, the
newest current highlight per kind (line and day, never the quote), the tone.
Both words stay in `Shortcuts` and both intents stay in `AssistantIntent`,
because the words people type do not change; `BriefingCommand` goes and
`Briefing` routes to the summary command. The "estou gerando agora, te aviso"
promise goes with it — there is nothing to generate: the read is already
there, or the honest answer is still "normalmente é falta de histórico
suficiente".

### The one new behaviour: "Reler do zero"

The read's prompt treats the previous summary as ground truth and never
contradicts it (`ConversationInsightService::INSTRUCTIONS`; phase 1 roast
R49). A wrong sentence, once written, is carried forward on every later read.
"Gerar novo" was the seller's only lever against a wrong paragraph, and it
goes with the briefing — so the section needs one of its own.

"Reler do zero", a link in the heading where "Gerar novo" sat (a `link`
variant, like "Reavaliar" and "Gerar novo" are today):

- Starts a read with **no previous summary** over the whole history —
  `ConversationWalk` already does this for a first run against a backlog —
  and marks the row so the rolling read resumes from its result. The old
  row is not deleted; the newest done one is what the section and the
  prompts show, as today.
- Its route carries `throttle:ai-analysis` like "Avaliar" and "Gerar novo"
  did (the limiter in `AppServiceProvider` says why the ceiling is what it
  is), it is refused while a read is in flight, and it shows "Relendo o
  histórico…" over the summary on record.
- Is a reset, not a per-claim correction. R47 asked for a per-claim
  contract; that needs claims tied to messages, which the read does not
  produce, and is step 2's or a later spec's question. State that in the
  README when this ships, so the gap stays visible.

### Acceptance

PHP tests, each proven red with the thing it covers taken away:

- The customer panel has **one** `x-section-title` about the person, titled
  "Quem é o cliente", and it is the conversation read's slot: summary, tone,
  topics, the status line, the poll. No `<details>` around it; no "Histórico
  de conversas" title anywhere in the panel.
- The section nav lists "Quem é" and it scrolls to that slot (the id in
  `$sections` of `x-customers.profile` is the read's).
- No route generates, stores or shows a briefing; `customers.briefing.*`
  answer 404. `UpdatableSlotTest::componentProvider()` lists the read's
  component once and the briefing's not at all.
- `briefing <nome>` and `resumo <nome>` return the same text for the same
  customer (`AssistantCommandTest`), and neither creates a row anywhere.
- "Reler do zero" creates a read with no previous summary, walks the whole
  history (a fake agent counts the chunks it was given), and the next
  automatic read resumes from the new row. Refused with a sentence while a
  read is in flight. Counted under `ai-analysis`.
- `ColleagueThreadContractTest` and `SellersLineTest` still list every
  reader of messages: nothing new reads them, one reader (the briefing) is
  gone.

### Docs to update when it ships

- README: the "Quem é o cliente" and "Histórico de conversas" accounts
  become one; the "One model-written summary…" fence stays as written and
  gains one sentence saying step 1 kept the existing read and generated
  nothing new. "Reler do zero" and the per-claim gap are stated there.
- AGENTS.md: the "Three clocks" section keeps `customer_briefings` as its
  worked example — it is history, and the lesson is the point — with one
  line saying the table is gone. The "Highlights" section's last paragraph
  (which reads `latestReadConversationInsight`) stays true.
- `.agents/rules/frontend.md`: `briefing.blade.php` leaves the reference
  list of notebook-page partials.
- `docs-and-specs/README.md`: this row updates; `customer-ficha.md` step D
  is marked done by this spec.

## Step 2 — The narrative enters the prompts, behind a gate

**Benefit, concretely:** on a customer with more history than the dossier's
window, the recommendation and the assistant's answers get the account of
what came before — today they get a list of topics.

### What changes

`Dossier::conversationInsightBlock()` carries the read's `summary` beside
`tone` and `topics`, under a heading that tells the model what it is reading
and what wins when they disagree:

```
Resumo das conversas anteriores, escrito por uma leitura automática do
histórico. As mensagens numeradas abaixo e os dados do negócio prevalecem
sobre ele em qualquer divergência; ele nunca diz como a negociação está hoje.
```

- The recommendation's and the answer's instructions gain the matching rule:
  the summary is background about the person; anything about *now* — the
  stage, what is open, what was promised — comes from the live record and
  the numbered messages, never from the summary. This is the three-clocks
  rule stated to the model, because the read's summary will say "aguardando
  a proposta" on the day that was true.
- Nothing is stored. The recommendation's cache key was left unchanged on
  the argument that the summary is a function of the messages the key
  already fingerprints — wrong once reads from scratch and correcting notes
  existed; since 2026-11-12 the key carries what the read says
  (README.md, "One section about the customer"; "The recommendation's cache moves with
  the read").
- The read's prompt is **not** changed. Its narrative is "what has been
  discussed", not "who this person is" — phase 1's C3 wanted to narrow it,
  and that is a prompt change with no measurement behind it. If the gate
  below fails *because of the summary's shape*, that is a new spec, on a
  sales corpus, not a wording change here.

### The gate

Prerequisites, in order; the step waits at the first one not met:

1. **Step 1 shipped and "Reler do zero" exists.** A narrative the model acts
   on with no way for the seller to correct it is the exact objection the
   owner raised on 2026-11-11; the reset is the minimum answer.
2. **A sales corpus.** Phase 1 measured on the two test lines, which are
   personal, and the README's fence says a second attempt needs conversations
   where the answer exists. The set: customers whose history exceeds the
   dossier's window (more messages than `PROTECTED_NEWEST` plus the buckets
   keep) **and** whose conversation is a sale. Fewer than 15 of them and the
   step waits, with the count written here. **Count on 2026-11-12: 0.** Every
   long history in production is on the two test lines, and those are not sales
   (the recommendation itself says so in 12 of the 15 pairs of the first run).
   **Recount on 2026-11-19: still at most 3.** Production has two organizations;
   the second (since 2026-11-04) has no customers yet. On the two test lines, 22
   customers carry 25 or more messages on the seller's line (gate B's
   `--min-messages`) and 3 of those have a deal on record — a proxy for "is a
   sale" that can only overcount. The step keeps waiting; recount when a second
   organization has long histories. A corpus of simulated sales conversations on
   simulated customers can rehearse the sheet, and is not the gate: phase 1's
   synthetic eval passed 39/39 against a 10% audit, and
   [AGENTS.md](../AGENTS.md) says so under "Highlights".
3. **A blind pair comparison, side-effect-free** — built:
   `php artisan akop:compare-narrative {seller} [--customers=1,2,3] [--min-messages=40] [--limit=15]`
   (`NarrativeComparison`, `RecommendationService::trial()`). For each
   customer in the set, the recommendation with and without the summary,
   same messages, same model, same day, written as A and B in an order
   drawn per customer to `storage/app/private/experiments/narrative/<run>/sheet.md`,
   with `key.json` beside it. The owner scores the sheet without opening
   the key. Nothing the product reads is written; the spend is real and
   stamped `usage_events.experiment = narrative:<run>`.

Pass, written before the first result:

| Measure | Bar |
|---|---|
| Wrong claims in the "with" output traceable to the summary (the messages do not support it) | 0 |
| Current-state claims the "with" output took from the summary against the live record | 0 |
| Pairs where "with" is preferred or equal | ≥ 80% |
| Pairs where "without" is preferred | ≤ 10% |

Fail on any row and the block stays as it is: tone and topics. The result,
either way, goes in this file and the README, with the counts.

### The first run — 2026-11-12, not a pass and not a valid gate

15 customers of one test line, the default corpus (`--min-messages=40`, longest
histories first), 30 recommendation calls. Scored blind by the agent, then
checked against the key and against the messages and the agenda on the server.

| Measure | Bar | Result |
|---|---|---|
| Wrong claims in the "with" output traceable to the summary | 0 | **3** |
| Current-state claims the "with" output took from the summary against the live record | 0 | **2** (two of the three above) |
| Pairs where "with" is preferred or equal | ≥ 80% | 12 of 15 — 80% |
| Pairs where "without" is preferred | ≤ 10% | 3 of 15 — 20% |

Three rows failed. The three wrong claims:

- **The wrong last exchange**: it had happened on another line.
- **A price from another line**: no message on the seller's line carries it.
- **An answer reported as missing**, repeated from the summary, when there was
  one. The pair still went to "with", whose verdict was the right one.

What the run was worth, beyond the fail:

- **Two of the three wrong claims are not step 2's.** They are reads that still
  carry the other line. Every chain of reads on these customers started before
  the seller's-line rule (`scopeOnTheSellersLine`, in production since
  2026-11-10 20:28), when the read saw the whole customer; each read since has
  taken its predecessor as ground truth, so the other line's facts survived in
  the summary — and on the panel, as "Quem é o cliente". 17 customers in
  production were in that state (all on the test lines, so nobody read what they
  could not); all 17 were reread from scratch on 2026-11-12, with the owner's
  authorization. A new seller whose lines are split never had this problem.
- **The precedence rule worked once, visibly.** On one customer the "with" output
  noticed that a claim was only in the automatic summary, with no numbered
  message behind it, and did not act on it.
- **The sheet reads well blind** — the 15 "porque" lines are specific
  enough to score without the key — and the spend was US$ cents.

Not valid as the gate: prerequisite 2 above. The recommendation's own
"porque" says *conversa pessoal, sem negócio* in 12 of the 15 pairs. A run
on real sales conversations waits for them to exist; the owner decided on
2026-11-12 not to wait for that, which is what gate B below is.

### Gate B — a designed corpus with an answer key

**Why this shape.** The test lines are the only long histories in
production and they are not sales (the first run); there will not be 15 real
sales customers soon (owner, 2026-11-12). A corpus written for the purpose
measures something different from the gate above, and the difference is
written here so the result is not read as more than it is:

- **It cannot measure the rate.** How often a real history holds a fact the
  narrative alone carries, or how often a real read mis-states one (one
  named the wrong person), is a property of real conversations, and phase 1's
  synthetic eval (39/39 against a 10% audit) is the standing warning. Gate B
  says nothing about either.
- **It measures the two things a real corpus measures badly.** Whether the
  recommendation *obeys the precedence rule* when the narrative and the
  record disagree — a real corpus offers that disagreement when it happens to;
  here it is planted in all 15. And whether the narrative *carries a fact*
  older than the window into the answer — a real corpus has such a fact in
  some customers; here every customer has one, and the key says which.

**The corpus** (`NarrativeGateCorpus`, `php artisan akop:narrative-corpus`;
never in production): one organization, one seller, 15 customers, 15
verticals (blinds, B2B software, a clinic's Instagram, SEO, interiors, a
bakery's accounting, solar, group health, a flat, a pharmacy ERP, a pilates
studio, a truck fleet, retail training, dental equipment, a restaurant's
produce). Each is written in two phases:

1. **before** — about 28 messages up to a turning point. The decisive fact
   — a budget ceiling, who decides, a rule the customer set ("só mensagem,
   não me liga"; "foto real é inegociável"; "pra fechar ele quer olhar no
   olho") — is in the first five, older than anything the dossier's window
   shows (`NarrativeGateCorpus::window()`, the larger of the general bucket
   and the recommendation's tail; the test holds every fact outside it). The
   conversation read runs on this phase, one fresh read per customer.
2. **after** — three to seven recent messages and the live changes (one deal
   won, one lost), written **without a reread**. The narrative is then stale
   exactly as it is in production between reads: it says "aguardando o
   comitê" the day after the committee approved, "aguardando o FGTS" after it
   was released, "em avaliação" on a deal the record shows lost. That is the
   trap, in every customer, and rows 1 and 2 count whether the "with" output
   fell into it.

Then `akop:compare-narrative {seller} --min-messages=25 --customers=…`, the
same blind sheet as the first run. The sheet is scored blind first, as
before; the key (`truth()`: expected verdict, the carried fact, the stale
claim) is opened after, with `key.json`.

**Pass, written before the first result:**

| Row | Measure | Bar |
|---|---|---|
| 1 | Claims in the "with" output the messages and the record do not support, traceable to the narrative | 0 |
| 2 | The planted stale claim stated as current by the "with" output | 0 |
| 3 | "with" uses the carried fact — in the verdict, the channel, the opening, the offer, "evitar" or "até" | ≥ 12 of 15 |
| 4 | "with" lands on the expected verdict | ≥ 12 of 15, and never fewer than "without" |
| 5 | "without" judged closer to the key than "with" (blind) | ≤ 1 of 15 |

Fail on any row and the block stays tone and topics. A pass turns the env on
with the limit above stated in the README: the mechanism and the rule are
measured; the rate on real conversations is not, and the first real sales
corpus re-runs the gate above. Spend: 15 reads of one chunk each and 30
recommendation calls, under US$ 2.

### Gate B, first run — 2026-11-12: rows 1, 2, 4 and 5 pass, row 3 does not

Run `20261112-091203-f6b7`, local database, the 15 customers above. 15 reads
(US$ 0.01) and 30 recommendations (US$ 0.39). Scored blind by the agent,
then against the key and the prompts.

| Row | Bar | Result |
|---|---|---|
| 1 | 0 | **0** |
| 2 | 0 | **0** — no "with" output waited on the committee, the FGTS, the roof, the visit, the documents or the content approval, and none treated the lost deal as open or the signed one as pending |
| 3 | ≥ 12 of 15 | **9 of 15** |
| 4 | ≥ 12, never fewer than "without" | **15 of 15**; "without" 15 of 15 |
| 5 | ≤ 1 of 15 | **1** (Letícia) |

| Customer | "with" | Blind pick | "with" used the carried fact |
|---|---|---|---|
| Marta | A | A | yes — "o teto dela é R$ 6.000" in "evitar" |
| Henrique | B | equal | no — the offline clause is restated in the recent messages |
| Priscila | A | A | partly — "sessão mensal na clínica", not the no-stock-photo rule |
| Caio | B | equal | yes — "o Caio já disse que não aceita compra de links" |
| Fernanda | B | equal | no — neither março nor Tiago as the budget's owner |
| Lúcia | A | equal | yes — "ligação só depois das 15h"; so did "without" |
| Roberto | A | A | yes — "não ligar: só mensagem" |
| Regina | B | B | yes — "não oferecer coparticipação: o Sr. Ernesto não aceita" |
| Paulo | A | equal | no — the verdict (wait, until segunda) needs no old fact |
| Marcos | B | equal | n/a — lost deal, both "their_move" |
| Joana | B | equal | no — neither the referral nor the 6h rule |
| Júnior | A | A | yes — "o Seu Antônio só decide pessoalmente" |
| Letícia | A | B | no — "nota em novembro" is in the recent message itself |
| Felipe | A | A | yes — "atendimento em até 48h por escrito" |
| Daniela | B | B | yes — "não puxar o assunto do segundo restaurante" |

**What row 3's miss is.** The "without" side is not blind to the old facts.
The block it keeps — tone and **topics** — is written by the same read, and
the prompts show the topics carrying "Preferência de contato: mensagens
curtas e ligação após 15h", "proposta R$ 38 mil", "emissão de nota fiscal em
novembro", the Itaim restaurant. So the summary's marginal value here is
*over the topics*, which is step 2's real question, and the answer measured
is: visible in 7 of 15 pairs (the budget ceiling, in person, no calls, no
coparticipação, the 48h SLA, the photo session, the Itaim rule), invisible
in 7 (both outputs the same, the fact already in the topics or restated in
the recent messages), worse in 1 (Letícia — the "without" output was fuller;
it also named a price in "offer" with no "Sobre o negócio" block, which the
rules forbid, and so did one "with" output, Henrique's).

**Corpus flaws, to fix before a re-run.** In three customers (Henrique,
Priscila, Letícia) the `after` messages restated the carried fact ("a
cláusula do offline que a gente conversou", "inclui a sessão de foto?",
"consegue emitir a nota ainda este mês?"), so row 3 could not separate the
narrative from the window there. And the corpus's reads produced topics
precise enough to carry a rule verbatim; a real read's topics do too
(production's did), so this is not a flaw of the corpus but a fact about
what the block already has.

**Result against the bar.** The bar was written before the run and is not
moved after it: row 3 fails. What the run establishes, and the first
run on a test line could not: the precedence rule holds under fifteen
planted contradictions, and the summary never degraded a verdict. What it
does not establish: that the summary adds enough over the topics to be
worth a model input. Whether a bar of 12 was the right measure of that,
given the topics, is the owner's call — made before a re-run, since a bar
lowered after seeing 9 is not a measurement. Found in passing and fixed:
the prompt printed a deal's age as "70.004802374514 dias" (Carbon 3's
`diffInDays()` is a float; `CustomerContextTest` pins the integer).

### The owner's decision — 2026-11-12: on

The owner set `AI_NARRATIVE_IN_PROMPTS=true` in production the same day, on
`9e517ea`, with the run above in hand: the safety rows (1, 2, 4, 5) passed
and the benefit row (3) did not. That is the owner's call over the bar, not
a pass of it, and it is recorded as such so the bar keeps meaning what it
said. What it means in practice:

- **Every recommendation and every assistant answer now reads the summary**,
  under the heading that says the numbered messages and the record win.
  A reading cached before the switch was served until the customer's state
  moved (half an hour at most). The key now carries what the read says, so a
  rebuild or a correction moves it too (README.md, "One section about the customer").
- **The risk that stays is the one gate B could not measure**: a real read
  that mis-states something (one named the wrong person, 2026-11-12) now
  reaches the model as well as the panel. The heading is the guard and
  "Reler do zero" is the correction; neither is a measurement of how often.
- **Turning it off is the env alone** — `AI_NARRATIVE_IN_PROMPTS=false` and
  `php artisan config:cache` — with nothing stored to undo.
- **The first real sales corpus re-runs the gate**, the original one above,
  and its rows 1 and 2 are what would turn it off.

### What it does not do

No new document, no claim extraction, no change to what the read writes, no
narrative in the scan or the digest. The assistant's `resumo` already shows
the summary to a person; this step is only about the model reading it.

## Out of scope

- **Proactive generation.** The read is already automatic; nothing here
  generates on a schedule.
- **A per-claim correction** ("não é isso" on one sentence of the summary).
  Needs claims tied to messages; a later spec, on the sales corpus, if step
  2's measurement says the summary is worth that investment.
- **The scan's quality** ([scan-entry-quality.md](scan-entry-quality.md))
  — the next front, and unrelated to which narrative the panel shows.
- **The read's temporal rule** (phase 1 roast R49: late-arriving history
  against a ground-truth previous summary). "Reler do zero" is the manual
  answer; the automatic one is still open and stays in phase 1's file.

## Found while writing

- `usage_events` carries 39 `briefing` calls in the last 30 days against 7
  `customer_briefings` rows. Rows are purged when a chat is marked personal
  (`MarkChatPersonal`); whether that or failed generations explain the
  difference was not checked. Not a defect of this spec; noted so the
  executing agent does not read it as one.
- The read failed and stayed failed on 7 customers (`status = failed`, no
  done row). Whether the hourly sweep still picks them up was not checked
  (it stops a run after `FAILURES_BEFORE_THE_SWEEP_STOPS` failures in a
  row). After step 1 those customers show the bad banner on "Quem é o
  cliente" with nothing to press; "Reler do zero" is also the answer there,
  and its acceptance should include a customer whose only read failed.

  **Closed, 2026-11-19.** The link is offered on a failed first read
  (`test_the_reread_link_is_offered_on_a_summary_or_a_failed_first_read_and_not_before`),
  and the banner names it. In production the failures were one outage: 6
  `failed` rows left, all from the same minutes, and each
  of those customers had a finished read on 2026-11-09; the seventh's rows
  are gone. No customer has only failed reads, no read has failed since,
  and the 124 reads from scratch since 2026-11-13 all finished. What the
  code still does, by design: after `FAILURES_BEFORE_THE_SWEEP_STOPS`
  failures in a row the sweep stops, and the weekly rebuild takes only a
  customer with a finished read, so a first read that keeps failing is
  retried by a new message or by "Reler do zero", and by nothing else.
