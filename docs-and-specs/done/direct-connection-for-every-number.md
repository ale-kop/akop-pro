# AKOP ZAP for every number — no Facebook login to connect

> **Delivered 2026-11-28 (merges `ee068b1`, `65dd14f`, `9098d05`, `3412a3e` and
> the public-copy merge that moved this file here). A historical document:** it
> shows the intent and the decisions of the time, roast included. The current
> behaviour is in [`README.md`](../../README.md) ("Setting up WhatsApp — one card
> on the home", "Renewing a Coexistence line", "The linked-device sidecar (AKOP
> ZAP)"), in [`linked-device/README.md`](../../linked-device/README.md) and in
> `AGENTS.md` ("Meta's Embedded Signup renews; it connects nothing new"). Where
> they disagree with this file, they win.
>
> **Edited once after delivery, on 2026-12-05,** for the open-source release:
> the production account table
> keeps its counts and no longer names user or organization ids, and the file
> was renamed from `akop-zap-for-every-number.md`. AKOP ZAP is now called the
> direct connection, and `linked-device/` is `direct-connection/`.

**Status: decided, 2026-11-28. Rebuilt the same day after one roast (see
[Roast, 2026-11-28](#roast-2026-11-28-what-changed)); the owner's answers are
in [Decisions taken by the owner](#decisions-taken-by-the-owner). Step 0 ships
first.**

## The problem

People stop at the connection. The setup flow's "Conexão" screen offers two
radios, **WhatsApp Business** (checked by default) and **WhatsApp Normal**, and
the first one is Meta's Embedded Signup: a popup that asks for a Facebook login
that administers a Business Portfolio. Most of our sellers have no Facebook
account they use, will not create one to try a CRM, and leave there.

The owner's reading of it (2026-11-28): *"a maioria trava na hora de fazer
login no facebook: ninguém mais usa e acaba desistindo, pois não quer criar uma
conta lá."*

Production on 2026-11-28 is four accounts, small enough that this is not a rate. All four
had confirmed their handset. One had a Coexistence line, one was connected through AKOP
ZAP, and the newest had stopped at the connection.

## The decision

**Owner, 2026-11-28: a Business app number and a personal one connect the same
way, through AKOP ZAP, and Embedded Signup leaves the setup flow.** Asked
whether to keep Meta's door as a secondary link, the owner chose to remove it.

AKOP ZAP already reads Business app numbers — that was [decision 5 of the
linked-device spec](whatsapp-linked-device.md#decisions-taken-by-the-owner),
2026-10-29, and the pairing records the kind (`platform = smbi`) without
refusing it. What changes is that the flow stops steering a Business number to
Meta, and the server stops accepting a *new* line through Meta at all.

## Step 0 — a message loss that ships first, whatever else is decided

The roast found it, and it is live today. While the pairing triage is open,
`Capture::route()` (`linked-device/src/service/capture.js:228`) holds **every**
row of a chat the history brought — live and offline messages included, not
only history — so that a chat cannot reach the CRM before the seller decided.
`expireIfDue()` (`:476`) then nulls every held row when 24 hours pass with no
submission. A seller who pairs and never opens the triage loses up to a day of
real customer messages in every active chat, silently. `test/capture.test.js`
checks the state after expiry and that later messages reach the outbox; it never
holds a live row first.

The fix: on expiry, rows whose `via` is not `history` go to the outbox (with
their media keys), in the order they were said; only history is dropped. A
Vitest holds a live and an offline message, expires, and finds both in the
outbox — red against today's code. This is a branch of its own, before
anything below, because it is a bug in production rather than part of the
change.

## What is given up, stated once

Nothing the product does today depends on the seller's line being on the Cloud
API: `SendWhatsAppMessage::from()`, the one send through a seller's line, has
no caller at all (`WhatsAppDemoController` calls `handle()`, AKOP Pro's own
number), and "Sim, abrir no WhatsApp" opens the seller's own app. What a new
connection loses:

- **The official channel.** AKOP ZAP is an unofficial client
  (`RiskNotice::PARAGRAPHS`, first paragraph), now on the number every seller
  sells from, Business or not. The notice already says the same words to both
  (decision 5); its words stay, and so does its version hash.
- **Fleet concentration grows.** Every session leaves from one server, one IP,
  one fingerprint ([the risk, stated once](whatsapp-linked-device.md#the-risk-stated-once)).
  More sessions means one detection reaches more sellers at once. At the
  current scale (one live session) this is a sentence, not a number.
- **History depth.** AKOP ZAP's pairing brings 90 days (`RECENT`); Meta's import
  window was 180.
- **Delivery receipts** on the timeline, which only Cloud API rows carry.
- **Sending on the seller's behalf, ever, without reconnecting.** A product
  decision that has not been taken ([the home asks; it does not act —
  yet](../../AGENTS.md#the-home-asks-it-does-not-act--yet)). If it is taken one
  day, those sellers go through Meta then, for that reason.
- **No fallback when AKOP ZAP is stopped.** Today a stopped channel leaves
  Meta's door open; afterwards a new person can connect nothing until it
  resumes. That makes a stop something Laravel has to *know*, which today it
  does not ([Knowing the channel is stopped](#knowing-the-channel-is-stopped)).

## The flow after the change

Two steps, **Telefone → Conexão**. `WhatsappSetup::screen()` becomes:

| Facts | Screen | Change |
|---|---|---|
| no verified handset | `phone` | unchanged |
| a device pairing | `linked-pairing` | copy only |
| a device `degraded` by a fleet stop | `linked-held` | **new**: the reading is paused and comes back when staff clear the stop, with nothing for the seller to do. No Desconectar |
| a device otherwise not connected | `linked-stopped` | copy; "o suporte já foi avisado" only where an alarm fired |
| a line connected, Coexistence or AKOP ZAP | `done` | unchanged |
| a Coexistence line `token_expired` / `silent` | `reconnect` | unchanged: Meta's popup, with the history choices — and its wait for an administrator — when undecided |
| nothing, channel on | `connect` | **the AKOP ZAP offer, directly** — risk notice, consent sentence, the history line, one button |
| nothing, channel off or fleet stopped | `unavailable` | **new**: "A conexão do WhatsApp está pausada. Avisamos por aqui quando voltar." No button |

An account with a Coexistence line and an ended device reads `done`, since
`WhatsappLinkedDevice::live()` leaves ended devices out; `paused` and
`degraded` were both `linked-stopped` until now.

Gone from the path of a new connection: the radios, the Meta half of `connect`,
the `history` and `waiting` screens and the "Ainda não usa o WhatsApp
Business?" link. The step bar loses "Histórico" except on `reconnect`. The
`signup` payload (`data-ak-wa-signup`) is built only for `reconnect`.

The home entry (`whatsapp-setup-entry.blade.php`) gains `unavailable` and
`linked-held`, each one line with no "Continuar"; and `autoOpen` does not open
the flow on either, since there is nothing in it to do.

### Knowing the channel is stopped

Two stops exist and Laravel sees one: `akop.direct.enabled` is config;
a fleet stop lives in the sidecar, where `LinkedDeviceDrain::pass()` already
calls `$sidecar->fleet()` every ten seconds and throws the answer away. It
also alerts nobody — `fleet_stop` is not among `LinkedDeviceAlarm::TYPES`.

- The drain keeps `fleet().stopped` (and its reason) in the cache for a short
  TTL; `screen()` reads it for `unavailable` and for `linked-held`. A cold
  cache reads as running, so the sidecar being down shows `connect` and the
  pairing refusal says what it says today — the pulse is that alarm already.
- The device's sidecar `reason` is synced beside its status, which is what
  tells `linked-held` from `linked-stopped`.
- A fleet stop does not clear itself (`Fleet::resumeAll()` is a person's
  act), and clearing it meant calling the control port by hand; it becomes
  `php artisan linked:resume-fleet`.
- A fleet stop becomes an alert mail, sent once per stop and not queued (the
  rule in [Nothing running in the background can report its own
  death](../../AGENTS.md#nothing-running-in-the-background-can-report-its-own-death)):
  the stop, its reason, and that new connections are refused until it resumes.

### Names

"WhatsApp Normal" was the name of the second door, and there is no second door
now. Every string that says it — the setup flow, the home entry, "Meu
WhatsApp", the number list badge, the triage header, the timeline note,
`LinkedDeviceController`'s toast (`:99`) and `PairLinkedDevice`'s refusals
(`:98`, `:117`) — says **WhatsApp** instead, or nothing when the sentence
reads without it. The number list keeps saying which channel reads each line:
"Conexão oficial" for Coexistence — no longer "Business", since AKOP ZAP reads
the Business app too — and "Aparelho conectado" for AKOP ZAP, which is what the
phone itself calls it.

`PairLinkedDevice`'s refusal for a number already on Coexistence becomes "Este
número já está conectado ao AKOP Pro pela conexão oficial da Meta."

## Meta, reduced to renewing what exists

The setup card was one of three ways a seller reached Embedded Signup, and the
roast showed that hiding the doors is not removing them: both `finish`
endpoints run `CompleteEmbeddedSignup`, which accepts any number equal to the
login handset. So the rule moves to the server.

1. **A completion may only renew a line the organization already has.**
   `ConnectWhatsappAccount` refuses, between the reads from Meta and the first
   write (where the handset guard already sits), a phone number that is not
   among the organization's `whatsapp_numbers`. Refused: "A conexão pela Meta
   agora serve só para reconectar um número que já estava conectado. Conecte
   pelo AKOP Pro." The `/whatsapp` App Review screen is superadmin-only and
   connects AKOP Pro's own number through its own card; whether it must be
   exempt is checked against `ConnectCard` while building, not assumed.
2. **The loginless page `/conectar-whatsapp/{user}` goes, whole.** It existed
   because a new salesperson had no password at the moment they stood next to
   the handset; every account now signs in from its handset ("Entrar com
   WhatsApp", the sign-up's `MagicLoginLink`). Its only remaining caller is a
   signed-in seller on their own home (`WhatsappSetup::signup()`), who needs no
   signature. So the seller's reconnect moves behind `auth`, onto
   `whatsapp.signup.*`, with `WhatsappAccountPolicy` gaining a reconnect
   ability for a line the person owns (`whatsapp_numbers.user_id`). Retired:
   the three signed routes, `SellerConnectController`, `SellerConnectLink`,
   `SendSellerConnectLink` (whose docblock names a join-flow caller that does
   not exist), `WhatsappConnectInvitation` and its view, `seller-connect.blade.php`,
   `MemberController::sendWhatsappLink` and its route, and the member panel's
   block. A link mailed in the last seven days answers 404 after the deploy;
   at four accounts, that is accepted rather than redirected.
3. **`whatsapp.business-help`** goes with its controller, view, the two
   `x-illustrations.business-*`, `akop.onboarding.whatsapp_business_video`
   and `WHATSAPP_BUSINESS_VIDEO_ID` in `.env.example`, and the tests that read
   it (`WhatsappSetupTest`, the explainer cases).

`FrontendContractTest` checks modules, hooks and menus only, so it will not
notice an orphaned view, illustration or config key: the build greps for each
retired name before merging.

The member panel reads the member's live device as well as
`whatsapp_numbers_count`, so it says "conectado pelo AKOP Pro" for somebody on
AKOP ZAP instead of telling them to connect, and the removal warning counts
both.

Untouched: the webhook, every Coexistence line in production, `/whatsapp`, and
the rule that Coexistence wins wherever both could read a number
(`PairLinkedDevice::guard()`).

[Mixed WhatsApp business portfolios](../mixed-whatsapp-portfolios.md): a reconnect
is a full Embedded Signup, so a renewal can still land in a wrong portfolio;
with no new number accepted, only an existing line can be affected. Its status
says so.

## The history decision

The organization's LGPD decision (`organizations.import_whatsapp_history`) is
asked of an administrator because "quem responde pelas conversas antigas é a
empresa". **AKOP ZAP has never read it.** Its pairing brings 90 days of every
1:1 chat and holds them for the seller's triage. As the only door, that would
mean an organization that chose "não importar" gets the history anyway.

- **The mode is fixed at pairing.** `PairLinkedDevice` sends `history: true |
  false` in the pair request, read from the organization at that moment; the
  sidecar keeps it in the session's triage state. No call after `connected`,
  so no window where the home shows "Escolher" for a history that is about to
  go, and nothing to retry.
- **"Não importar" keeps the triage, without the history.** The seller still
  gets the list of chats the history found and unticks the personal ones —
  that list is the only up-front way to keep family out, and an organization
  that refused history should not end up with less protection than one that
  accepted it. Submitting records the exclusions and drops the held history of
  the kept chats; their live rows go to the outbox. The triage screen says
  "Sua empresa decidiu não importar as conversas antigas: as conversas que
  ficarem entram a partir de agora." `RiskNotice::PARAGRAPHS[1]` ("Na conexão,
  você escolhe quais conversas ficam de fora") stays true, so its hash stays.
- **"Importar" and undecided are today's triage** (decision A).
- **The server holds it too.** `LinkedDeviceController::storeTriage` passes the
  device's recorded mode, never the request's; the sidecar refuses to enqueue
  history for a session paired with `history: false` whatever it is told.
- **A changed decision applies to the next pairing.** `/organizacao` already
  says "Vale para as conexões a partir de agora"; a triage already open keeps
  the mode it was paired with. Switching to "importar" afterwards recovers
  nothing, since AKOP ZAP never fetches history after pairing. What was
  imported before this change, in an organization that had said no, stays —
  [decision C](#decisions-taken-by-the-owner).
- **`/organizacao` can make the decision**, not only revise it. Today its form
  renders only `$decided && $canEdit`
  (`organization/partials/history-import.blade.php:16`), and an undecided
  administrator is told "a pergunta aparece na hora de conectar o primeiro
  número" — a question this change removes. The form shows undecided too, with
  its explicit Salvar, and the copy says what undecided means for AKOP ZAP.
  The line "Ainda não decidido — vale o padrão, que é não importar" is
  rewritten to match decision A: undecided, the seller triages with history.

## Public copy

Already stale today, and wrong the day this ships:

- Landing FAQ "Como funciona a integração com o WhatsApp?" promises "a
  integração oficial do WhatsApp Business" and offers the Chrome extension,
  removed on 2026-10-28. The next FAQ (`landing.blade.php:510`) says the history
  decision is taken "antes de conectar" and mentions the extension; the pricing
  one (`:511`) speaks of Meta's charges.
- The privacy policy has a section on that extension and none on AKOP ZAP. The
  new section states: a session held on AKOP Pro's server, linked like WhatsApp
  Web; 90 days of history at pairing, subject to the seller's triage and the
  organization's decision; push names; excluded numbers kept as a keyed hash;
  AI processing of the kept conversations; unlinking from the app or the phone.
- The data-deletion page covers Meta's connection only; it gains the
  unlinking.

The wording is shown to the owner before the merge
([decision B](#decisions-taken-by-the-owner)).

## Tests

- Step 0's Vitest, as above, red first.
- `WhatsappSetupTest`: `connect` shows the AKOP ZAP offer — asserted on
  `route('profile.linked-device.store')`, not on wording — and no Meta button,
  radios or business-help link, for a salesperson and an administrator, in a
  decided and an undecided organization; `unavailable` with the config off and
  with the cached fleet stop; `linked-held` with no Desconectar; `reconnect`
  still renders Meta's popup and its history choices.
- `LinkedDeviceCardTest`: the "not offered" cases rekeyed on the route, since
  after the rename the old string is absent everywhere and they would pass
  vacuously; the risk notice's hash pinned as a literal (new — today it is only
  recomputed).
- The history mode: pairing in a "não importar" organization sends `history:
  false`; submitting the triage there excludes the unticked and enqueues no
  history row; a forged request cannot turn it on. The sidecar Vitest for the
  same, plus: a `history: false` session never enqueues a `via: history` row.
  The undecided case needs an organization with the column false *and*
  `decided_at` null, or it passes on the column alone.
- `ConnectWhatsappAccount` refuses a number the organization does not have and
  renews one it does; red with the guard removed.
- The seller reconnect behind `auth`: their own line only; another member's
  line refused.
- `/organizacao` offers the decision when undecided.
- A grep test that no view and no `app/` string says "WhatsApp Normal".

## Docs

- README: "Setting up WhatsApp — one card on the home" rewritten to two steps;
  "Connecting a salesperson's WhatsApp without signing in" removed, its
  surviving rule (the line is the login handset) moved to the reconnect; "The
  linked-device sidecar (AKOP ZAP)" opens as *the* channel; the fleet-stop
  alert added where the pulses are.
- AGENTS.md: "The loginless connect page is a credential" removed; the
  Coexistence sections say a completion only renews.
- `linked-device/README.md`: who it is for, the history mode, the expiry fix.
- The AKOP ZAP User-Agent check runs, since this touches `linked-device/`.
- On delivery, this file moves to `done/`.

## Decisions taken by the owner

All on 2026-11-28:

- **A. "Undecided" means the triage with history, as today.** The seller's
  per-chat consent is finer than the all-or-nothing import ever was, and a wait
  for an administrator is the friction this change removes. `/organizacao`'s
  line for non-administrators ("vale o padrão, que é não importar") is
  rewritten to say so.
- **B. The privacy policy, data-deletion page and landing FAQ are rewritten**
  as in [Public copy](#public-copy), and the wording is shown to the owner
  before the merge.
- **C. History imported before this change stays**, in any organization.
  Production has no organization that chose "não importar".

## Not done on purpose

- **No migration of existing Coexistence lines.** The one in production is the
  owner's; it keeps working, and its reconnect stays on Meta.
- **No "move this line to AKOP ZAP" for an expired Coexistence line.** The
  number stays registered at Meta, both channels would read it, and their rows
  key on different ids. Worth building the day an expired line strands somebody.
- **No change to the risk notice's words.**
- **No redirect for connect links already mailed.**

## Roast, 2026-11-28: what changed

Fourteen findings, each opened in the code before being taken.

- **Accepted, and the largest:** expiry deletes held *live* messages (1) —
  confirmed at `capture.js:228` and `:476`; promoted to
  [Step 0](#step-0--a-message-loss-that-ships-first-whatever-else-is-decided),
  a fix of its own, since it is in production now. The first draft's skip
  reused exactly that path.
- **Accepted:** an undecided organization could no longer decide (2,
  `history-import.blade.php:16`); the skip removed the up-front exclusion and
  made the risk notice false under "não importar" (3); a skip after
  `connected` raced the home and was not enforced by `storeTriage` (4) — the
  mode is now fixed at pairing; Laravel cannot see a fleet stop and no alert
  for it exists (5, `LinkedDeviceDrain::pass()` discards `fleet()`); the
  stopped screen invited a destructive disconnect during a fleet stop (6);
  hiding Meta's doors left the server accepting new lines, and the signed
  endpoints had no remaining reason to be signed (7); `from()` has no caller
  (8); the retirement list was incomplete and `FrontendContractTest` would not
  catch it (9); the member panel is blind to AKOP ZAP (10); `unavailable` had no
  home entry and `reconnect` keeps its wait (11); tests that would pass
  vacuously after the rename (12); public copy beyond the two pages named (13);
  a changed decision (14).
- **Partly taken:** (7) proposed refusing any completion not matching an
  existing number; that is taken, with the App Review screen checked rather
  than assumed exempt. (9) proposed a one-week redirect for mailed links;
  refused at four accounts.
- **Checked and held:** 90 days of `RECENT` history; decision 5; the
  `PairLinkedDevice` strings; every account signs in from its handset; nothing
  sends the connect link on join; `GuardSupportSession` already refuses
  `profile.linked-device.*`.
