# Proactive notices — phase 1

**Status, 2026-11-09: links shipped and proven; standalone notice not built.**
All three notices send with a button (`67f6eae`, deployed `8eb97eb`). The whole path
was confirmed in production: the 07:00 digest of 2026-11-09 was accepted by Meta and
opened after a sign-in (`opened_after_login` true).

## What is left

Written so this can be picked up cold.

**The digest, one entry per line (approved and switched 2026-11-17):**

The digest used to string its entries on " · " inside one parameter, because Meta
refuses a newline inside a parameter value. It now sends one template per count —
`agenda_do_dia_1_link`, `_2_link`, `_3_link` and `agenda_do_dia_mais_link` (three named
plus "• e mais N no app") — whose bodies put each entry on a line behind "• "
(`AssistantNotice::agendaBody()`), with one parameter per entry. `agenda_do_dia_link`
is still approved at Meta and nothing sends it.

- [x] **Confirm on the phone** after the deploy: the 07:00 digest of 2026-11-18
  arrived one entry per line, and its sends read `accepted`.

**Reading the numbers, from 2026-11-22** (the log keeps 14 days, so not much later):

```sql
-- inside the tenant; the sends before 2026-11-09 were the simulation, and the
-- "(simulado)" customers are the scan's, kept on purpose (owner, 2026-11-10)
SELECT notice, outcome, count(*), count(opened_at) AS abertos,
       count(*) FILTER (WHERE opened_after_login) AS depois_do_login
FROM notice_sends
WHERE created_at >= '2026-11-09'
  AND (customer_id IS NULL OR customer_id NOT IN (SELECT id FROM customers WHERE name LIKE '%(simulado)%'))
GROUP BY 1, 2;
```

```bash
grep -h "Notice link opened" storage/logs/laravel-*.log | grep '"signed_in":false'
```

A guest hit with no `opened_at` on its send is somebody who stopped at the login.

**Decisions on hold:**

- **Opening inside WhatsApp.** The button opens WhatsApp's own browser on iPhone, with
  no session. The owner chose to keep it (2026-11-08). The option studied, if it comes
  back: a page detecting the WhatsApp user agent, with an "Abrir no navegador" button
  (`intent://` on Android, established; `x-safari-https` on iPhone, undocumented and
  reported broken on recent versions), the "⋯" instruction, and "Entrar aqui mesmo".
- **"Novo para hoje"** (§5): failed its audit. It waits on
  [`scan-entry-quality.md`](scan-entry-quality.md).
- **"Not in this phase", below**, in the order it is listed.

## Why

The owner's direction (2026-11-06): AKOP Pro is an agent that brings things up
on its own, not only one that answers. The channel already exists — three
approved WhatsApp templates go out through `NotifySeller` — and it has two
holes: **no notice links anywhere**, so reading one and acting on it are
separated by finding the customer in the app; and **what appears after 07:00
waits until the next morning**, by which time something due today is already
late.

Decisions already taken by the owner:

| Question | Decision |
|---|---|
| May a notice spend AI nobody asked for? | Yes |
| Which channel? | The 07:00 digest is the main vehicle; a standalone notice only for what is due before the next morning |
| Must a notice link to the app? | Always, to the corresponding area |
| A credential in the link? | No: a plain link. The session, or a sign-in that returns to the page (shipped: `ReturnsToTheRequestedPage`) |

## What production says (read 2026-11-08, last 30 days)

| Figure | Value |
|---|---|
| Agenda entries created | 16, all `source = auto` (8 tasks, 8 promises) |
| With a time | 1 |
| Due the day they were created, written after 07:00 | **1** (a promise with a time) |
| Notices sent | 10, on 9 days, R$ 0.35 in total |
| People who can receive one (verified, opted in) | 3 in 2 organizations |
| Agenda today / "Para decidir hoje" today | 0 / 0, for all three |

Every entry has a date, but that says nothing about quality:
`RecordPendingRequests::resolveDue()` writes D+3 when no date could be read.

**Read that before expecting much.** At this volume the standalone notice would
have fired once in a month, and the digest stays silent on most days. Phase 1
is cheap and is the right shape, but the binding constraint on "proactive"
today is how few signals exist, not how they are delivered. Nothing here should
be justified by volume.

**The triggers are SQL, and what they read is not all fact.** A `SELECT` decides
*whether* to send deterministically, but the row it reads came from the
conversation scan: that a commitment exists, its kind, and the phrase holding
its date are the model's reading. The 10% found on the ficha's facts is not the
precision of these entries, which nobody has measured. So the standalone notice
**waits for an audit of the real entries** (§5), and acts only on a date
somebody actually said.

## Design

### 1. One record per send

A new table, `notice_sends`, under RLS, written by the sender and never by the
public route. One row per notice that was attempted:

| Column | |
|---|---|
| `organization_id`, `user_id` | who it was sent to, frozen: a later change of the customer's seller does not rewrite it |
| `notice` | which `AssistantNotice` |
| `customer_id` | where the link goes; null means the home. `nullOnDelete` |
| `outcome` | `pending`, `accepted`, `refused`, `unknown` |
| `wa_message_id` | when Meta gave one |
| `opened_at`, `opened_after_login` | first open by its own recipient |

`agenda_entries.notice_send_id` (nullable, `nullOnDelete`) says which send
covered an entry. The unit of a send, its recipient and its entries are then one
fact each, and "three a day" counts rows of `notice_sends`, not entries.

**`NotifySeller` stays the only door** and writes the row, for every notice.
That makes sends by kind a query from the first deploy, before any template
changes.

### 2. What "it went out" means

`NotifySeller` today returns true after the HTTP answer and catches only
`WhatsAppApiException`. A timeout is a `ConnectionException`: it **leaves the
throttle key held and escapes the method**, despite the docblock's "nothing here
throws", and nothing above catches it. On the digest, that ends the loop for
every salesperson after the one it hit. This gets fixed regardless of the rest.

| Result | Meaning | `outcome` | Throttle | Entries |
|---|---|---|---|---|
| Meta answers 2xx | Accepted. **Not delivered**: delivery is not tracked on the assistant's number | `accepted` | held | linked |
| `WhatsAppApiException` | Refused | `refused` | released | not linked |
| Connection error, or anything else thrown | It may or may not have left | `unknown` | released | not linked |

An `unknown` may therefore be sent again on the next pass. That is chosen over
losing it: a repeated reminder costs R$ 0.035 and a moment's irritation, and a
lost one is a commitment missed. It counts against the daily cap, which bounds
the repeats. Anything thrown is reported and swallowed, so one person's failure
never reaches the next.

### 3. The link

One address for every notice, on the template's URL button:

```
https://akop.pro/aviso/{{1}}        {{1}} = the notice_sends id
```

`GET /aviso/{send}` (`whereNumber`), named, **with no `auth` middleware**, and
no model binding, since a guest has no tenant:

- **a guest:** one log line (`Notice link opened`, the id, `signed_in: false`),
  a flag in the session, and `redirect()->guest(route('login.create'))` with
  "Entre para ver o aviso." Same answer for any id, and nothing is read or
  written in the database. It never reaches the `AuthenticationException` handler,
  so nobody who has never signed in is told their session expired.
- **signed in:** reads the row inside the tenant, **404 unless it is this
  person's**, stamps `opened_at` the first time, with `opened_after_login` from
  the flag, and redirects to `customers.show`, or `profile.show` when
  `customer_id` is null. What the customer page shows is still decided there, by
  the policy and RLS.

Only the digits travel, because Meta lets the variable be only the end of the
URL and nothing we found says how a `?` or `=` inside it is encoded. No
fragment: the server never sees one, so it cannot survive the sign-in.

### 4. Templates: new ones, beside the old

A URL button is a component Meta reviews. So each notice gets a **new template
name**, and the current one keeps sending until the new one is `APPROVED`.

| Notice | Today | New | Destination |
|---|---|---|---|
| Digest | `agenda_do_dia` | `agenda_do_dia_link` | home |
| Failed message | `mensagem_nao_entregue` | `mensagem_nao_entregue_link` | that customer |
| Did it close? | `negocio_parado` | `negocio_parado_link` | that deal's customer |

Button text: **"Abrir no AKOP Pro"**. The digest's closing sentence gets shorter,
since the button now says it, and a body still cannot end on a variable.
`negocio_parado_link` keeps SIM / NAO / AINDA: the word is still the answer.

The base URL comes from `config('app.url')` when `assistant:install-templates`
runs, and the command refuses one that is not `https`, or a run from a laptop
submits `localhost` to Meta.

Code this touches:

- `AssistantNotice`: `button()` and the new names.
- `CreateMessageTemplate`: a `BUTTONS` component, with the example Meta requires.
- `SendWhatsAppTemplate`: an optional URL suffix, sent as a `button` component,
  `sub_type: url`, `index: 0`.
- `InstallAssistantTemplates::reportDrift()` compares **buttons as well as the
  body**, or the drift it exists to catch comes back one component over.
- The same command reports a category that is not `UTILITY`: Meta can
  recategorize with a day's notice, and the price would then differ from
  `usage.whatsapp_prices.utility` with nothing saying so.

The payload shapes were checked against secondary documentation only. Meta's
own reference gets read when this is built, and the proof is
`assistant:install-templates` returning `APPROVED` and a real send.

**Cut-over**, with no flag. Deploy the sender and the route, the owner runs the
installer, and a later deploy switches each notice once its template is approved.
The links do not wait for §5.

### 5. "Novo para hoje" — the standalone notice

**The audit ran on 2026-11-08 and this section did not pass. It is not built.**

16 automatic entries of the last 30 days (10 customers, every message on the
test lines, the ones the seller deleted included), judged by an agent against
the raw messages:

| Verdict | Entries |
|---|---|
| Right | 8 |
| Wrong | 7: attribution 1, no commitment 3, already resolved 1, title unfaithful 2 |
| Doubtful | 1 |

The bar was 12 of 16 and no attribution error: 8, and one. The sample is small and
not from sales lines, so it is a signal and not the product's rate, but it is the
only measurement there is, and the bar was set before it.

**The date finding is the sharper one: 14 of 16 dates nobody said**, against 2
said. So even with right entries, the `due_quoted` trigger would almost never
fire. In three cases the customer meant now and the entry says three days from
now.

**That also bore on what shipped.** The digest printed "(atrasada)" or "(não
veio)" against the D+3 fallback, telling somebody a deadline passed that nobody
set. Fixed 2026-11-08: `agenda_entries.due_quoted` records whether a date was
said, and the digest lists a guessed one with no verdict. The home's "Venceu há…",
the red date on the customer's agenda and "Para decidir hoje" still read
`overdue()` as before.

The design below is kept for a second attempt, and that attempt starts with what
the scan writes, not with the notice.

**Gate: an audit first.** Before this is built, an agent judges the real
automatic entries (16 today) against the raw messages, on the lines the owner
owns: is the commitment real, is it the right kind, is the date one somebody
said. **The bar, set before the audit: at least 3 in 4 right, and no entry that
files the salesperson's words as the customer's promise.** Under it, this section
does not get built. It is the rule the ficha paid for.

What it is for: something **no notice has covered yet and that is due before the
next digest**. A customer writes at 10:00 "me liga às 16h"; the scan makes it an
entry at 10:30; tomorrow's digest would report it late.

**Coverage is a recorded fact, not an inference from `created_at`.** The digest
links every entry it counted (the "+N" included) to its send, when accepted.
Then the trigger, `assistant:notify-new-due`:

- `source = auto`. What somebody typed or dictated, they already know;
- task or promise, not done, `notADuplicate()`, not deleted;
- **`notice_send_id` null**;
- **`due_quoted` true**: a new column, set where `quoted()` found a date.
  The D+3 fallback is a guess, and never a reason to interrupt anybody;
- `due_date` today, or tomorrow with a `start_time` before 07:00. Never earlier:
  on the first day that would announce every old overdue entry at once;
- the customer's seller is verified and opted in (`NotifySeller` decides).

An entry written at 06:00 for tomorrow at 06:30 is not in today's digest, so it
stays unlinked and is announced. `bringForward()`, when it moves an entry to a
date somebody said, clears `notice_send_id` and sets `due_quoted`, so a moved
entry can be announced too.

Promises are included: the owner's rule is "due before the next morning", and
the only case last month was one.

**One message per customer**, so the button opens the place the message is
about. Up to three of that customer's entries, in `inAgendaOrder()`, then "+N".
Every entry it counted is linked to the send.

```
novo_para_hoje, UTILITY
Oi {{1}}! Surgiu algo depois do resumo da manhã:

{{2}}

Toque no botão para ver o cliente.

{{1}} Ana
{{2}} Ligar de volta — Marcos Silva, hoje às 16:00 · Enviar a proposta — Marcos Silva, hoje
```

`describe()` moves to one place both notices call, and takes the day it is
written for: "hoje às 16:00", "amanhã às 06:30". Never a bare hour, which would
read as today. The same character limits apply.

**Timing, stated as what it is.** Every 15 minutes from 07:15 to 20:45,
`withoutOverlapping()->onOneServer()`, entered in `ScheduleTest`. The most urgent
go first, ordered across customers by day and time. At most **three messages a
day per person**; the throttle in `AssistantNotice` is ten minutes, and only
guards a double run. There is no two-hour spacing: it would have held back the
very thing the notice exists for.

This is not an alarm, and it knowingly misses:

- what is due within about an hour of being said, since the scan waits for the
  conversation to go quiet (45 minutes) and then the sweep;
- what is written after 20:45 for before 07:00;
- the fourth customer of a day, which next morning's digest reports late.

The message links to that customer. No model call: the permission to spend AI
stays unused here, on purpose.

### 6. Privacy

Nothing new. Templates carry an entry's title and a customer's name, which the
digest sends today and which are not the message's words. No quote is ever
sent. The link holds a row id that opens nothing without the person it was sent
to.

## Measuring it

| Question | Where | When it can be read |
|---|---|---|
| How many went out, by kind and outcome | `notice_sends` | any time |
| Do people open them | `opened_at`, per row | any time |
| Did opening need a sign-in, and did it work | `opened_after_login`; guest hits with no `opened_at` | **14 days** |
| Does anybody turn them off | `users.whatsapp_notices` today | a snapshot |

Two limits, stated. A guest who gives up is only in the log, which keeps 14
days, so the login question is read at day 14 and not at 30. And the preference
is a state with no history: with three people, asking them is the better
instrument.

The login question is the one that matters. WhatsApp may open a link in its own
browser, with no session, where "Entrar com WhatsApp" has to leave and come back.
Many guest hits with few opens is what would reopen the plain-link decision.

**Seen on the first real send (2026-11-08).** On an iPhone the button
opened inside WhatsApp (`[WAiOS/…]` in the user agent), with no session, and
stopped at the login. A site cannot force the system browser: Android has an
established `intent://` route, and iOS only an undocumented scheme
(`x-safari-https`) reported as broken on recent versions. **The owner chose to
keep the opening as it is for now.** Meta also fetches the button's address by
itself (`facebookexternalhit`, four times in one second), which the controller
leaves out of the count.

## Not in this phase

- **A suggested message in the notice.** Permitted, and the obvious next use of
  AI. It waits for evidence that the links get opened.
- **"Para decidir hoje" in the digest**, a count with the link. Worth doing, but
  it is zero today for all three people.
- **New signals** (silence on an open deal, a repurchase window). The guardião
  do cliente's territory, and the reason the link and the noise rules come first.
- **Delivery status on the assistant's number.** `wa_message_id` is kept so it
  can be added.

## Order of work

1. `NotifySeller`: the failure table (§2) and `notice_sends`. A fix on its own.
2. Route, controller, log line. Sender and installer support for a button.
3. The owner deploys and runs `assistant:install-templates`.
4. Once approved: switch the notices whose template came back `UTILITY`.
5. The audit of the real entries. **Done 2026-11-08: failed the bar.**
6. ~~`novo_para_hoje`, `due_quoted`, the command, the schedule.~~ Not built.

## Acceptance cases

**Sender**

- A timeout on one person: their row is `unknown`, the throttle is released, and
  the digest still reaches the next person.
- A refusal: `refused`, throttle released, nothing linked.
- An acceptance: `accepted`, `wa_message_id` kept, entries linked.

**Link**

- Signed in, `/aviso/{id}` of one's own lands on the customer, or home when
  `customer_id` is null, and stamps `opened_at` once.
- Somebody else's send, or another organization's: 404.
- A guest gets the same redirect for an id that exists and one that does not,
  sees "Entre para ver o aviso.", not "Sua sessão expirou", and after every way
  of signing in (password, handset, hardened handset, magic link) lands on the
  destination with `opened_after_login` true.
- A customer since deleted goes home.

**Templates**

- `reportDrift` fails on a changed button and on a category that is not `UTILITY`.
- The installer refuses a base URL that is not `https`.

**Novo para hoje**

- Written today at 06:00, due tomorrow at 06:30: announced.
- In today's digest: not announced, wherever it sits in the "+N".
- Due today, the digest refused or unknown: announced.
- Typed by hand, a duplicate, D+3 fallback, due tomorrow at 15:00, overdue from
  before: none announced.
- `bringForward()` to a date somebody said: announced.
- Two entries of one customer: one message, both linked. Of two customers: two
  messages, the earlier deadline first.
- Five entries of one customer: three named, "+2", all five linked.
- "amanhã às 06:30" and "hoje às 16:00" appear as such.
- The fourth customer of the day waits, and is not sent at 21:00.
- `unknown` counts against the cap and may repeat on the next pass.
- A person who turned notices off gets nothing and nothing is linked.
- A tenant is entered per person, and left (`Tenancy::runFor`).

## Roast, 2026-11-08 (Astra, 9 findings) — what changed

All nine checked against the code and accepted.

| Finding | Verdict | Where |
|---|---|---|
| 1 — "before 07:00 the digest has it" is false | Accepted. An entry at 06:00 for tomorrow 06:30 fell through. `created_at` was replaced by recorded coverage | §5 |
| 2 — the cap counted entries, the record was per entry | Accepted, with the table proposed | §1 |
| 3 — "it left" promises more than the code | Accepted, and worse than reported: a timeout escapes `NotifySeller` and ends the digest for everybody after it | §2 |
| 4 — the instrumentation could not answer | Accepted: the link now names the send | §1, §3 |
| 5 — 30-day question on 14-day logs | Accepted: the opens moved to the table, the login question is read at 14 days, the preference is declared a snapshot | "Measuring it" |
| 6 — a `SELECT` does not make the reading a fact | Accepted: an audit gates §5, and D+3 no longer triggers anything | "What production says", §5 |
| 7 — a three-customer notice opens one | Accepted, **with a different fix**: one message per customer, so no batch page is needed; the volume does not justify one | §5 |
| 8 — `describe()` loses "amanhã", no body written | Accepted | §5 |
| 9 — the throttle ignores the deadline | Accepted: the two-hour spacing is gone, the order is by urgency, and what it misses is listed | §5 |

Also taken from the closing notes: the links ship without waiting for the fourth
template.
