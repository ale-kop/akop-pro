# One customer ficha — phase 1

**Status: phase 1 closed 2026-11-07.** A stays (`Dossier::context()`, each
message once, numbered, with its author). C was built, measured and
**retired**: "O que quer" and "Alçada / restrição" are no longer written, the
automatic ones were deleted, and the step-B tools (`akop:compare-context`,
`akop:eval-scan`) are gone. C3 (narrowing the narrative) and D (the switch) are
not started, because both assumed C's facts would carry what the narrative
carries today. See "The audit" and "What phase 1 settled", at the end of C.
Rebuilt after the AstraRoast review on 2026-11-06. **Step D is taken up by
[phase 2](customer-ficha-phase-2.md)** (2026-11-11), with the existing read as
the one narrative and no new document.

> @AstraRoast R33 — Second review, 2026-11-08, against `775e89c`.
> The experiment learned something useful and correctly retired a harmful
> extraction. The document now has a different problem: it is a postmortem
> wearing a specification's name tag. Shipped behavior, rejected designs and
> future instructions coexist without a single executable next decision.
> Findings below distinguish live limits from conditions for any retry; they
> do not authorize bringing C back. Code was inspected; the private experiment
> outputs and production judgments were not independently rerun in this review.
> Keep the measured failure, but stop making the reader reconstruct today's
> plan from yesterday's successive conclusions.

## Why

The owner's direction (doc "Contexto da IA e o futuro dos Negócios",
2026-11-06): **one ficha per customer, beside a separate block of dated facts**
(tasks, promises, events, highlights). Two components write; everything else
reads. Assuntos are a later, separate hypothesis — the ficha is worth having
with or without them.

> @AstraRoast R34 — The baseline below is historical, not "today".
> Defect 3 was fixed by A: recommendation and question now use
> `Dossier::context()` and its shared numbered list. Label this section
> "Baseline before A" and put the remaining gaps beside it. The two panels and
> competing fact writers remain, and the narrative summary still does not enter
> `Dossier::conversationInsightBlock()`. Closing phase 1 is legitimate; readers
> should immediately see that the original ficha objective is still unfulfilled
> and which narrower improvement actually shipped.

What the code shows today, stated as narrowly as it can be defended:

1. **The screens disagree, and the prompts lack a narrative memory.** "Quem é"
   (`CustomerBriefingService`, Sonnet, on demand) and "Histórico de conversas"
   (`ConversationInsightService`, Haiku, automatic) both summarize the
   relationship, at different moments. Neither `summary` reaches a prompt:
   `Dossier::conversationInsightBlock()` carries only `tone` and `topics`. The
   model is not reconciling two narratives — it has none.
2. **"Who decides" has two writers.** The briefing's `facts` (unchecked) and the
   "Decisão" highlight (quote-checked). AGENTS.md already forbade this
   pattern for objections.
3. **The same messages enter one prompt twice.** `RecommendationService` and
   `CustomerAnswerService` put the dossier first — whose `formatInteractions()`
   prints no author — and then their own numbered tail of the same messages,
   with the author.
4. **Older history reaches the prompts only indirectly.** The dossier prints the
   15 newest general interactions plus each open deal's 15; older history
   arrives only through topics, highlights and deal fields, never as a coherent,
   source-linked account. The deal buckets are not empty — `LogInteraction`
   files a manual or dictated note under the sole open deal — but no WhatsApp
   writer sets `interactions.deal_id`, so they hold only notes.

And one defect found on the way, independent of this spec (see "Found in
passing").

## The shape, in one paragraph

The ficha is **not a new stored document**. It is a rendering, assembled by
PHP, of things that already have identity in the database:

- **Durable facts are highlights.** "O que quer" and "Alçada / restrição"
  become two new `HighlightKind`s, written by the conversation scan like the
  four that exist, with no freshness window (like "Decisão"). They inherit
  everything the roast asked a new line store to invent: a row per fact keyed
  `(interaction_id, kind)`, a verbatim quote checked by
  `ConversationHighlight::quotes()`, the author rule (`quotableFrom()`),
  resolution only by a newer message from the customer or a call note (`registro`), "Não é isso" guarded
  by `withTrashed()` in the database, and a recommendation cache key that
  already moves on it.
- **The narrative is the conversation read's `summary` and `tone`**, with a new,
  narrower purpose: who this person is and how the relationship has gone —
  never a want, a fact, a decision-maker, a task or a deal, which have owners.
  It is regenerated, not edited line by line.
- **Live data stays live**: deals, agenda, values.

That removes most of the new machinery the first draft needed, and the reason
it is safe to say so is that highlights already survived a roast of their own.

> @AstraRoast R35 — This safety argument was falsified by the audit below.
> Highlights supplied storage identity, quote matching and rejection of the
> same source/kind. They never supplied semantic correctness, durable relevance
> or reliable supersession. "Already survived a roast" is not a transferable
> quality certificate. Mark this entire shape as the retired C design. Preserve
> the sharper lesson: a customer's genuine words can support a false model
> claim. Reusing the storage was reasonable; inheriting trust was the mistake.

## Steps

### A. Fix the context assembly — no new memory

Only defect 3 and the missing author. Same inputs, assembled once.

- **One numbered, chronological message list, author on every line**
  (`cliente` / `vendedor` / `registro`), shared by the prompt and the caller's
  citation mapping. A caller cites against the list the model read.
- **Equivalent coverage, not smaller.** The list is the union of what the prompt
  carries today — the 15 newest general interactions, each open deal's 15, and
  the caller's tail — deduplicated. Each line keeps its deal title when it has
  one. Shrinking the window is a separate change with its own measurement.
- **Source inventory, before and after** — nothing a prompt reads today is
  dropped without saying so:

| Block | Today | After A |
|---|---|---|
| Identity, business, assignee | `Dossier` | unchanged |
| Tone, topics | `Dossier` | unchanged |
| Current highlights (2 per kind, quote) | `Dossier` | unchanged |
| Deals: title, status, owner, opened/closed, notes, days open | `Dossier` | unchanged, plus `stated value` only when `hasStatedValue()`; an extracted or absent value prints nothing, a stated zero prints `R$ 0` |
| General + per-deal interactions | `Dossier`, no author | the one numbered list, with author and deal title |
| Caller's numbered tail | recommendation (10), question (12) | gone into the list |
| Open agenda ("não recomende de novo") | recommendation only | unchanged, caller-specific |
| `whoSpokeLast()` | recommendation only | unchanged, caller-specific |

- **A size bound** on the whole prompt, not only a message count, with a stated
  truncation order (oldest general lines first, never the newest ten, never a
  deal's last line) and a line saying coverage was cut when it was.
- `refresh` semantics unchanged; nothing synchronous added to the builder.

> @AstraRoast R36 — Live mismatch: the promised whole-prompt bound is absent.
> `Dossier::withinBudget()` counts only message-content characters, against
> 24,000. Business text, topics, highlights, deal notes, formatting and the
> caller's agenda/question are outside it; protected messages can exceed it
> alone. This is a soft message budget, not a prompt ceiling. It also removes
> the oldest unprotected message regardless of whether it is general or tied
> to a deal. Describe that actual behavior and explicitly accept it, or make
> a separate bounded-context change with a policy for oversized protected
> evidence. A fixed number of messages cannot guarantee a bounded input.

**Done when:** the existing recommendation and question tests pass with
citations mapped through the shared list; a test pins that no message appears
twice; a test pins that every line carries its author; token counts before and
after are recorded on the comparison corpus (B).

### B. A side-effect-free comparison

`akop:compare-context`, run by the owner on the server. Built before C, because
C is the change that needs judging.

- **Restricted corpus.** Only customers whose every WhatsApp interaction has
  `user_id` = the named user, `assigned_to` = that user, not colleague threads.
  A customer with any message of another line owner is **excluded**, not
  filtered — filtering the tail would still leak through highlights' quotes.
  Inside `Tenancy::runFor()`.
- **Frozen inputs.** Each run snapshots the customer's rows once and builds both
  sides from the snapshot, at one evaluation time. Old artifacts are
  regenerated from the snapshot, not read from the live tables.
- **No side effects.** Nothing is written to `conversation_insights`,
  `conversation_highlights`, `agenda_entries` or `deals`; no cache is filled; no
  job is dispatched; no reply is sent. The services gain a dry-run path that
  returns what they would write.
- **Attribution.** `Measured::as()` nests and the inner call wins, so wrapping
  the command does nothing: the experiment sets a separate context flag that
  `RecordAiUsage` stamps on the row — a nullable `experiment` column (its own
  incremental migration; `usage_events` has no free-form metadata today) holding
  the run id — keeping the organization and payer as they are. The console keeps
  showing it as spend, labelled.
- **One variable at a time.** B1: A's assembly vs today's, same memory. B2: C's
  durable highlights in vs out, same assembly. B3: the read's narrative on its
  current model vs one model up.
- **Questions prepared before reading answers**, each with source-backed
  expected facts written first: what the customer wants; an old fact
  (> 15 messages back); a recent change; a customer with two deals; a seller's
  own call note; something not in the record (expected answer: "não sei"); a
  retracted statement. Scored separately: factual support, omissions,
  attribution (customer vs seller), usefulness, honest abstention.
- **Output** to `storage/app/private/comparisons/{run}`, deleted after 30 days,
  never logged. Records per call: model, effort, prompt version, input/output/
  cache tokens, cost, latency, failures.

**How B1 was built, where it differs from the text above:**

- **Side effects are avoided by construction, not by a dry-run path.** The
  command calls the model directly with each service's own `INSTRUCTIONS` and
  `buildPrompt()` (now public), never `RecommendationService::for()` or a job,
  and reads the dossier with `refresh: false`. Nothing but `usage_events` and
  the run's files is written; `CompareContextTest` counts every table the
  product reads before and after.
- **The snapshot is a guard, not a copy.** Both sides read the live rows at one
  frozen clock, back to back; a customer whose interactions, highlights, deals,
  agenda or read moved during its comparison is discarded and named.
- **The old side is `LegacyContext`**, a copy of the pre-A assembly kept only for
  this. It and the command are deleted once B1 is decided.
- **Spend is attributed by `Experiment::as()`**, a hidden context key beside the
  feature, stamped into `usage_events.experiment`. The support console still
  counts it under its real feature — it is real spend; the run's
  `metrics.csv` is where it is read apart.
- **Two passes.** `--prepare` writes `questions.json` (the fixed "o que quer"
  plus six empty slots, one per kind above); `--run=` refuses any question
  without expected facts, asks before spending, and writes `blind.md`,
  `key.json` and `metrics.csv`. Runs older than 30 days are deleted on the
  next invocation.

> @AstraRoast R37 — The record needs reproducible experiment provenance.
> The live-row change guard is a reasonable disclosed compromise, not a frozen
> snapshot. Name exactly which inputs it covers, including identity, business
> description and model/prompt versions. Preserve a non-sensitive run manifest,
> cohort counts, rubric, scores and code revision after private text expires;
> Git can recover deleted tools but not deleted judgments. Also, "deleted after
> 30 days" actually meant "on the next invocation", and that command is now
> gone. State who removes any remaining private artifacts. Do not promise
> automatic retention enforcement through a tool that no longer runs.

**B1 result, 2026-11-07 — the new assembly stays.** Two runs, the two test
accounts, 17 customers prepared and 8 removed as not customers, 26 items, 52
calls, scored blind by an agent against facts written from the raw messages
before the run.

| | Novo | Antigo | Empate |
|---|---|---|---|
| Briefing (7) | 1 | 0 | 6 |
| Recomendação (7) | 0 | 2 | 5 |
| Pergunta (12) | 1 | 1 | 10 |

- **Critical errors: new 1, old 3.** Two of the old side's were attribution (the
  seller's words read as the customer's), which is what A's per-line author
  fixes. The new side's one is what C exists for: a decision the seller took
  read as the customer's want, when the customer had asked for the opposite. C1
  answers it by construction — "O que quer" is written only from a customer
  message, quote checked.

  > @AstraRoast R38 — "By construction" is precisely the claim B2 disproved.
  > The customer's reply can be quoted perfectly while its intention is
  > misattributed. Mark this historical explanation as superseded by the audit,
  > rather than leaving it as an active justification. Author labels and quote
  > validation reduce specific errors; neither establishes that the inferred
  > want belongs to the customer or remains true.

- **Cost: equal.** Input tokens −9% on the new side, output +13%, cost 150.3k vs
  150.5k micros for the 26 items. The cost ceiling was left unset; with equal
  cost it did not bind.
- **Both sides missed an old fact**: a window limit, which a standing fact does
  not have.
- **Limits:** only three customers had readable conversations; four had nothing
  but "[mensagem não suportada]" and three audios had no transcription — see
  "Found in passing". The answer key comes from written messages and misses
  what the seller knows and never wrote.

**Decides** — per task, not in aggregate: no critical error (a wrong price,
authority or commitment) on the new side that the old side did not make; factual
support not lower; cost per active customer per month within a figure the owner
sets before the run. Ten customers find defects; they do not prove superiority,
and the result is reported that way.

> @AstraRoast R39 — The reported acceptance does not demonstrate this gate.
> B1 records a critical error on the new side and an unset cost ceiling; it does
> not say whether the old side made that same error on that same item. Fewer
> errors in aggregate does not establish the stated paired veto. Record the
> per-item outcome and any explicit owner exception, or label A's retention a
> pragmatic engineering decision supported by a limited pilot. Do not present
> an unset predeclared threshold as a threshold that passed. Recommendation
> preferences were 0 new wins versus 2 old wins: A can still be retained for
> its assembly contract without claiming measured improvement on every task.

> @AstraRoast R40 — The sample supports defect discovery, not a sales verdict.
> B1 reports only three customers with readable conversations; B2 was mostly
> personal contacts. Show the eligible, excluded, readable and scored
> counts per run, distinguishing customers, facts and answer pairs. Explain
> the cohort change after non-customers were excluded in B1. An agent writing
> expectations and/or judging outputs is useful tooling, but record its model,
> independence from the candidate and human adjudication of critical cases.
> The four uninformative histories should test abstention and ingestion, not
> pad the evidence that a commercial assistant understands customers.

### C. The durable facts and the narrower narrative

Designed in detail only after B1, and evaluated with B2/B3. Built in three
merges: **C1** the kinds, live; **C2** the backfill; **C3** the narrower
narrative and topics, with B3.

**How C1 was built (2026-11-07):**

- `HighlightKind::Want` / `Constraint`, freshness `null`, grouped by
  `isStandingFact()`. `want` quotable from `cliente` only; `constraint` from
  `cliente` or `registro`.
- **The cap question is answered "outside it"**, not left to B2: standing facts
  have their own `MAX_DURABLE_PER_CONVERSATION` (3). One shared ceiling let
  three objections drop the want, and a want, unlike an objection, does not
  come back next week.
- **Display caps per kind everywhere, not only on the ficha:**
  `ConversationHighlight::newestPerKind()` (4) for the page, the dossier
  (was 2) and the scan's "Já destacado" (was the newest 8 of any kind — which
  would have pushed standing facts out of the scan's reach, where nothing could
  resolve them).
- **The home leaves standing facts out**: its list is of what is new, and a
  fact that never goes stale would sit at its top for good. The follow-up card
  and `resumo` show one per kind, the new kinds included.
- **B2's control is `ContextComparison::withoutStandingFacts()`**, the same
  context with their lines removed, in the experiment code rather than as a
  flag on `Dossier`. `LegacyContext` is deleted.

> @AstraRoast R41 — Evaluation happened after user-visible publication.
> C1 went live before B2, and failed facts initially stayed on the page after
> being removed from prompts. "Não é isso" made the seller the cleanup job;
> it did not make an unvalidated assertion harmless. For a retry, extract into
> isolated experiment output, audit precision and temporal validity, and only
> then expose approved behavior to ordinary readers. A different prompt and an
> existing table do not remove the need for this publication boundary. The
> eventual retirement was the right response; keep that lesson in the next plan.

**How C2 was built (2026-11-07):** README, "The standing-facts backfill". Against
the text above: the checkpoint is the job's payload, not a stored row — one
chain whose every step carries its position; the claim shared with live scans
is `ReadingClaim`; "no cap without a logged remainder" is `MAX_MESSAGES` per
customer with `older_messages_left` in the log; the progress report is the log
line per customer and the count the migration logs at the start.

**The first pass found almost nothing (2026-11-07).** 64 customers; after 56
readings `scan_tallies` showed 1 highlight proposed and 1 kept — so PHP was
refusing nothing; the model was proposing nothing. One of those customers had
plainly asked for a change. The cause was the prompt: "an
empty list is the expected answer for most conversations" was written for the
four rare kinds and read as covering all six, and "want" was defined as a
buying criterion, which a short request for a change did not look like. The
prompt now says the first four are rare and the standing facts are not, and
gives short, plain wants as examples. The chain is run again after the first
one finishes (`BackfillStandingFacts::next(0, 0)` in tinker); the rerun's
`scan_tallies` is the measure, since a fake model proves wording, not
extraction.

**The second pass, and an eval for what production could not show
(2026-11-07).** The rerun brought the standing facts to 41 "O que quer" in 17
customers (one of them gained the two it had asked for), at ~US$ 0.26. PHP
refused none of the 51 proposed. It left two questions open: no "Alçada /
restrição" and no resolution at all. `akop:eval-scan` answers them with written
conversations read by the real model: 10 cases × 3 readings, 30/30 right — a
limit stated by the customer, a company policy, a limit in a call note, a
seller's guess left out, a short request for a change, a change of mind
resolving the old want, an unrelated message resolving nothing, a retraction,
and small talk writing nothing. So the zeros are the conversations, not the
model. One overlap seen: "acima disso tem que passar pelo conselho" is also
written as "Decisão", which the field table allows.

**B2, 2026-11-07 — failed; the standing facts left the prompts.** Two runs (the
two test accounts), 9 customers kept: 7 with a standing fact, 2 controls; 78
calls; scored blind by an agent against facts written from the raw messages. 10
of the 17 customers with a fact were out of the corpus (messages on another
person's line), and most of the rest were personal contacts, not sales.

| | Novo | Antigo | Empate |
|---|---|---|---|
| With a fact (31 items) | 5 | 5 | 21 |
| Controls (8 items) | 0 | 2 | 6 |

- **Two critical errors, both on the new side, both from one "O que quer"**:
  the customer's reply to the seller's question filed as what the customer
  wanted. The quote is the customer's and passes every PHP check; the
  meaning is the seller's.
- Two more wrong wants, not critical: the seller's advice filed as the
  customer's want because the customer asked a question about it; and a want the
  customer later put off, never resolved.
- **3 of 7 customers' wants were wrong.** Cost equal (+4% input tokens).
- The gate says no critical error on the new side that the old did not make,
  so: `Dossier::context()` leaves the standing facts out (they stay on the page,
  where "Não é isso" can take one back); the prompt names the three false wants
  (an answer to the seller's question, the seller's advice, a need put off);
  `akop:eval-scan` gained the three cases and `--replay`.
- **Only one of the three written cases discriminates**: "decidiu esperar"
  fails 0/3 on the old prompt and passes 3/3 on the new. The other two pass on
  both, even rebuilt on the production shape — a short written window does not
  reproduce them. So the measure is `--replay` on the server after
  the deploy, with the two highlights the old prompt wrote, and the
  replay fails if the new prompt writes them again from the same messages.
- Then: re-extract (delete the automatic standing facts, keep the refused
  ones, run the chain again) and run B2 again. They return to the prompts only
  if it passes.

> @AstraRoast R42 — The controls expose noise the win table cannot attribute.
> B2's controls have no added standing fact, yet their independently generated
> answers lose 0–2. Treat that as a warning against reading each preference as
> an effect of the context change. Repeat disputed pairs and inspect whether
> the wrong answer actually depends on the added claim. The harmful extracted
> facts and their source audit are stronger evidence for retirement than the
> net A/B win count. Do not count two downstream failures of one bad fact as
> two independent extraction errors; report both impact and root-cause counts.

- **Two new highlight kinds**, `want` ("O que quer") and `constraint` ("Alçada
  / restrição"), freshness `null`. Field ownership, with examples:

| Said | Goes to | Why |
|---|---|---|
| "preciso que não pare a operação" | `want` | a buying criterion in the customer's words |
| "eu aprovo sozinho até 50 mil" | `constraint` | a standing authority limit |
| "quem assina é o Rogério" | `decision_maker` (exists) | who, not how much |
| "só consigo começar em janeiro" | `timing` (exists) | about this negotiation |
| "a gente só troca de fornecedor em janeiro" | `constraint` | a standing policy |
| "acho que você aprova 50 mil, né?" (seller) | nothing | a seller's guess is not the customer's fact |

  When the words do not settle which, the scan leaves it out.
- **Admissible evidence**: `want` only from a customer message; `constraint`
  from a customer message or a seller's `registro` of a call (the precedent
  `decision_maker` set on 2026-11-05). Never a seller's WhatsApp message.
- **Storage is not capped; display is.** Every valid fact is a row; the ficha
  shows the newest four per kind. A fifth is not lost, only below the fold.
  The scan's own ceiling, `MAX_PER_CONVERSATION` (3 highlights per pass, all
  kinds together), is revisited with six kinds: either per kind, or durable
  kinds outside it — B2 measures which.

  > @AstraRoast R43 — The inherited identity does not satisfy the acceptance case.
  > `(interaction_id, kind)` identifies a highlight from one message, not a
  > semantic fact across messages. Restating the same want tomorrow can create
  > another row; refusing today's row does not ban tomorrow's paraphrase.
  > Conversely, two distinct wants in one message collide on that same key.
  > Define the intended unit before reviving C. Keep highlights as dated
  > evidence if that is sufficient; otherwise specify semantic identity and
  > correction scope rather than claiming the existing uniqueness guard already
  > guarantees "one fact, one row". This remains open despite the acceptance table.

  > @AstraRoast R44 — "Below the fold" is not what the cap implements.
  > `newestPerKind()` takes four rows; the fifth is omitted, and can return
  > when another is resolved or refused. The scan also receives that capped
  > set, so an older fact may miss the only message that retracts it, then
  > reappear still unresolved. Presentation limits and resolution candidates
  > need separate policies. Do not solve this by blindly sending unlimited
  > history: define candidate selection and an older-fact retraction case.

- **Supersession, rejection and display are three things.** A newer customer
  message resolves a fact (`resolved_by_interaction_id`, existing). "Não é isso"
  rejects it (soft delete, existing, never rewritten). Display order is newest
  first by `occurred_at`, then id.
- **The narrative's purpose** is rewritten: identity and the arc of the
  relationship. The prompt lists what it must not contain (wants, constraints,
  decision-makers, tasks, deals, anything in "Já destacado" or refused) and the
  read is given the refused facts so it does not restate them. That is weaker
  than a database guard, so the narrative is shown as narrative — no "Não é
  isso" per sentence — and a refused fact restated there is a known residual
  risk, measured in B.
- **Topics retire** from the ficha: they are a vague list nobody can correct,
  and Assuntos, if they come, replace them.
- **Backfill**: the highlights backfill's shape, but resumable — a checkpoint per
  customer, a claim shared with live scans (`Cache::add`), no cap without a
  logged remainder, and a progress report.

**The audit, 2026-11-07 — and C retired.** Every "O que quer" in force on a
customer whose messages are all on the two test lines (40 of 41, 16
customers) was judged by an agent against the raw messages, before any
re-extraction, with the categories fixed in advance:

| Verdict | Facts |
|---|---|
| Right | 4 (10%) |
| Wrong | 28 (70%) |
| Doubtful | 8 (20%) |

Wrong, by kind: the seller's idea (1), an answer to the seller's question (5),
changed or put off since (6), done and closed (6), a line that says more than
its quote (3), not a want at all (7). 15 of 16 customers had at least one wrong
fact.

**What went wrong was the diagnosis, not only the prompt.** The first pass
proposed 1 highlight in 56 readings, and one customer had asked for a change.
That was read as a recall bug and the prompt was widened: wants are common,
short requests count. On these conversations — almost all personal, not sales —
a standing want is rare, and the widened prompt filed one-off requests, which
are tasks: they get done (D) or change (C). The first pass was probably closer
to right.

> @AstraRoast R45 — The label changed during the experiment.
> Broadening "durable buying criterion" into "short request for a change"
> changed the target, not merely recall. Judging the resulting requests as
> durable facts then mixes extraction, taxonomy and lifecycle failures.
> Keep the 4/40 audit result with its exact rubric: it strongly rejects those
> stored claims as current durable wants. It does not establish the first
> prompt's precision or recall; those outputs were not audited equivalently.
> Before retrying, define durable preference, active request, completed request
> and unknown with positive and negative examples, then freeze that definition.

**And the eval measured the wrong thing.** `akop:eval-scan` passed 39/39 on
short written conversations; the real ones were 10% right. Its `--replay` of the
two worst facts' real windows passed on the new prompt — and on the old one as
well, 0/3 repeats — so a rare failure is not reproduced by replaying it, and a
written case reproduces only what it was written to.

> @AstraRoast R46 — Neither replay result proves the failure is rare.
> Zero reproductions in three attempts on both prompts shows that this replay
> did not distinguish them. It may reflect model variation, missing carried
> state, a changed window or a mismatched prompt/model configuration. Likewise,
> 39/39 on designed cases verifies those cases, not a production error rate.
> Retain synthetic tests for explicit rules, but add held-out real cases with
> their full input state and repeated runs where outcomes vary. The lesson is
> to limit what the test claims, not to dismiss replay or synthetic tests entirely.

**Rule for next time:** before widening an extraction, audit its precision on
real data; after widening it, audit again, with the same categories, and decide
on the rate written down before the second audit. A missed example and a passing
synthetic eval are not evidence about the rate.

**Retired** (merge "Retire the standing facts"): the scan's prompt is back to
the four kinds and PHP refuses the two others; `Dossier` and the home leave out
any that remain; the migration `delete_automatic_standing_facts` hard-deletes
the automatic ones (a soft delete would read as refused) and keeps the ones
somebody refused; `BackfillStandingFacts` is a no-op its migration still names.
Kept: `ReadingClaim` in the live scan, `newestPerKind()` (4) for every list,
`usage_events.experiment`.

### What phase 1 settled

- **A is the gain:** every message once, numbered, with its author and deal —
  equal cost, fewer attribution errors (B1).
- **Standing facts from free conversation are not reliable enough to store**,
  at least on this data. The narrative of the conversation read stays where
  "who this person is and what they want" lives, refusals and all.
- **Measure on sales conversations before trying again.** The test lines
  are personal; a second attempt at "what the customer wants" needs a corpus
  where the answer exists, and a precision audit as the gate.

> @AstraRoast R47 — The fallback narrative has not earned the trust C lost.
> Retaining it is a conservative product choice, not evidence that its account
> of wants is accurate. It still inherits the previous summary as ground truth,
> has no per-claim correction contract and is absent from downstream dossier
> prompts. Report these as remaining gaps. Also, C's failure does not logically
> block a separately evaluated consolidation of the two panels or an experiment
> using source-linked historical evidence. Require a concrete user benefit and
> its own acceptance gate for either; do not make reviving standing facts the
> mandatory prerequisite for every future ficha attempt.

### D. The switch — expand, switch, contract

**Not started.** A later attempt to merge the two narratives without C's facts failed
two audits on 2026-11-09 (README, "One model-written summary of the customer is not
the plan"). Kept as written for its reasoning.

- **Expand:** the "Ficha" panel renders beside the old two, for the owner only.
  Its own renderer: never the prompt text. Quotes through `quoteVisibleTo()`;
  "ver no histórico" only where `textVisibleTo()` allows. States: never read,
  empty, updating (last success still shown), failed, ready.
- **A sweep before the escape hatch goes.** `AnalyzeConversationHistory`
  evaluates its 24-hour fallback only when `queueFor()` runs; one or two
  messages followed by silence are never read, and today `runNow()` — called by
  the briefing — is the only rescue. A scheduled sweep reads anything uncovered
  for 24 hours **before** the briefing is removed. `LogInteraction` queues the
  read after commit; a read finding work `processing` leaves a follow-up pass.
- **Switch:** the page shows the Ficha in place of "Quem é" and "Histórico de
  conversas"; `briefing <nome>` and `resumo` answer from it, `resumo` keeping its
  highlights block. The recommendation's cache key gains nothing new: refusals
  are highlight soft deletes, which it already reads.
- **Contract**, in a later deploy: remove `CustomerBriefingService`,
  `GenerateCustomerBriefing`, `SendAssistantBriefing`,
  `CustomerBriefingController`, the "Gerar" button, the `Briefing` component,
  `Customer::briefings()`/`latestBriefing()`, their loads in
  `CustomerController` (page and preview), the purge in `MarkChatPersonal` and
  their tests. Drop `customer_briefings` in a later migration still.
  `UsageFeature::Briefing` stays: old `usage_events` rows carry it.

## Acceptance cases

PHP tests pin identity, scoping, publication and cache; B measures model
quality. A fake returning the desired JSON proves wiring, never extraction.

- a fact said once and restated later in other words — one row, not two;
- a seller's claim vs the customer's confirmation of it;
- a fact contradicted by a newer customer message; a fact retracted with no
  replacement;
- more than four valid facts of one kind;
- a refused fact not rewritten by a later scan, nor by the backfill;
- an edited or deleted source message;
- a customer with two line owners — the panel and `resumo` reveal no words of
  the other line;
- one new message followed by silence — read within the sweep's window;
- a manual note logged while a read is processing — read on the follow-up pass;
- a failed read with the previous ficha still shown;
- the recommendation cache after a refusal;
- cutover with an old `GenerateCustomerBriefing` still queued.

> @AstraRoast R48 — These are future requirements, not completed safeguards.
> D explicitly never started, so the sweep, follow-up pass, source-change repair
> and UI transition are still absent. Split the list into invariants already
> tested, known live limitations and retry-only requirements. The later table's
> "Accepted" means the review was agreed with, not that a test now protects the
> behavior. Do not reopen every retired feature to satisfy this list, but make
> the current gaps visible without requiring a reader to audit every phase.

## Found in passing — imported history was never read (fixed 2026-11-07)

`ConversationInsightService::generate()` and
`AnalyzeConversationHistory::worthReading()` both read only
`occurred_at > covered_until`. Coexistence history arrives through the webhook
in chunks, with old timestamps (`RecordWhatsAppEvent::recordHistory()`), so a
chunk that landed after a read fell behind the watermark and was never
summarized.

**Confirmed in production on 2026-11-07**: of 59 customers with a read, 3 had
messages written after their latest read but dated before its `covered_until`
— 46 messages, 25 of them the customer's; the largest was 23 messages from
August to November.

**Fixed** by reading by arrival: the read keeps `covered_through_id`, the
highest interaction id it took in, and `ConversationInsightService::unread()`
is the one definition of "not read yet" for the read and for the decision to
read. `covered_until` stays the newest date covered, for the panel, and never
moves back. The migration `mark_conversation_reads_by_arrival` set the mark on
every latest read (what it could have seen: dated within it and written before
it finished) and queued a read for each customer with late messages. The
conversation scan (`pending_requests_covered_until`) keeps its date watermark on
purpose: it reads only the last week, and late history is older than that.

> @AstraRoast R49 — Live mismatch: arrival coverage changed, the prompt did not.
> `ConversationInsightService::INSTRUCTIONS` still calls the previous summary
> ground truth before `covered_until`, says never to contradict it, and labels
> the incoming batch "new messages since the previous summary". Newly arrived
> August evidence can now enter after a November summary. Define how it is
> incorporated without either being ignored by that rule or overwriting a
> newer November fact. Arrival order decides what remains unread; event time
> decides which statement is newer. Test both late corroboration and late
> contradiction. The cursor fix alone does not establish a correct temporal read.

> @AstraRoast R50 — The historical cursor is inferred coverage, not observed coverage.
> `mark_conversation_reads_by_arrival` takes the highest eligible id created
> before the insight finished. A backdated row can arrive after the SELECT
> snapshot but before the model finishes; the migration can mark that row as
> read even though it was absent from the prompt. Document the bootstrap's
> uncertainty and decide whether a bounded reconciliation is warranted; do not
> silently equate "could have seen" with "did see". Separately, the service
> already documents the out-of-order transaction-commit gap, and an id cursor
> does not detect edits to existing rows. Those limits qualify "fixed" rather
> than undoing the demonstrated repair for the measured late arrivals.

## Found in passing — conversations the models cannot read (2026-11-07)

Seen in B1, not yet investigated:

- Four customers had only "[mensagem não suportada]" in their
  history. Whatever those messages are (stickers, reactions, a type the webhook
  does not parse, imported history), no model reads anything of those
  customers.
- Three audios of one customer had no transcription.

## Out of scope

Assuntos, proactive moments, the catalog, deal stages. What this phase must
still preserve: colleague-thread exclusion (`ColleagueThreadContractTest`
updated if a query moves), tenant isolation, source-text visibility, the
personal-chat purge, and money provenance.

## Roast, 2026-11-06 (AstraRoast, 32 findings) — what changed

Claims checked against the code before accepting. All verifiable ones held:
`MIN_NEW_INTERACTIONS = 3` with no sweep (R24), the briefing's live consumers
in `CustomerController` and `MarkChatPersonal` (R25), nested `Measured::as()`
overriding the outer feature (R19), the `occurred_at`-only watermark (R11).

| Finding | Verdict | Where |
|---|---|---|
| R02, R03 — diagnosis overstated | Accepted | "Why", restated narrowly |
| R04 — one object for prompt and panel breaks visibility | Accepted | D: separate renderer |
| R05 — 1a changed live panels in place | Accepted | B: dry-run, no writes |
| R06, R09, R21 — line identity, cross-chunk references, correction store | **Accepted, with a different fix**: facts become highlight rows, which already have identity, evidence and a database guard | "The shape"; C |
| R07, R08 — field ownership, admissible evidence | Accepted | C: table and evidence rule |
| R10 — recency, cap, three concepts | Accepted | C |
| R11 — late and backdated arrivals | Accepted; it is a live defect too | "Found in passing" |
| R12, R13 — source inventory, coverage | Accepted | A: inventory, equivalent coverage, size bound |
| R14 — a date is not a citation | Accepted, and moot for facts: a highlight's evidence is its `interaction_id` | C |
| R15, R24, R26 — freshness, escape hatch, write lifecycle | Accepted | D: sweep before removal, `LogInteraction`, follow-up pass |
| R16 — corpus privacy | Accepted: mixed-line customers excluded. The `--user` binding point is noted, not solved: whoever runs artisan on the server already reads the database | B |
| R17, R18, R20 — variables, questions, decision gate | Accepted | B: one variable at a time, prepared questions, per-task gate |
| R19 — experiment attribution | Accepted | B |
| R22 — cache after a correction | Accepted, moot by design: refusals are highlight soft deletes, already in the key | D |
| R23 — panel states | Accepted | D |
| R25, R27 — removal inventory, backfill workload | Accepted | C, D |
| R28 — boundaries this phase still touches | Accepted | "Out of scope" |
| R29 — the cost table was wrong | Accepted: removed; B records cost | B |
| R30 — the self-roast closed open issues | Accepted: the self-roast table is gone; its points live in the steps | — |
| R31 — acceptance cases | Accepted | "Acceptance cases" |
| R32 — revision order | Accepted | A → B → C → D |

**What the review changed most:** the first draft invented a new correctable
memory store inside a JSON column. Highlights are that store already, and the
roast's hardest findings — identity, evidence, refusal that survives a rebuild,
cache invalidation — are the properties they were built with.

> @AstraRoast R51 — Recommended disposition after this review.
> Keep A and C's retirement. Replace the obsolete safety conclusion above with
> the audit's actual distinction between evidence integrity and semantic truth.
> Separate the current product contract, the dated experiment record and a
> possible future decision. `docs-and-specs/README.md` says closed/rejected work
> leaves this queue; either follow that rule, preserving useful decisions in the
> README, or explicitly document an exception. If a retry remains here, give
> it a real sales-corpus prerequisite, a fixed target definition, an isolated
> publication boundary and numeric quality/cost gates set before evaluation.
> Otherwise this file will make the next implementer resurrect a rejected design
> simply by following the still-imperative paragraphs in its first half.
