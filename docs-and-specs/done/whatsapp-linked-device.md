# Capturing the regular WhatsApp from a linked device

> **Delivered as AKOP ZAP, closed 2026-11-05 (commit `5815d65`). A historical
> document:** it shows the intent and the decisions of the time. The current
> behaviour is in [`linked-device/README.md`](../../linked-device/README.md) and
> in `AGENTS.md` ("AKOP ZAP"). Where they disagree with this file, they win.
>
> **Edited once after delivery, on 2026-12-06,** for the open-source release:
> the server's paths and proxy address became placeholders. AKOP ZAP is now
> called the direct connection, and `linked-device/` is `direct-connection/`.

**Status: draft, rebuilt 2026-10-27 after three adversarial reviews, then
re-scoped the same day to our own client (no Baileys as a running dependency;
it is read as a reference only). Deleted with the extension on 2026-10-28 and
restored 2026-10-29, when the owner chose to continue this channel on its own.
Phase 0 is done on the protocol side (pairing, decryption, history and the
unlink, live and on the server; see
[Phase 0, where it stands](#phase-0-where-it-stands)). Phase 1 is re-planned,
roasted and rebuilt, and waits on five decisions: see
[Phase 1, re-planned](#phase-1-re-planned).**

The 2026-10-09 capture spec listed "no server-side linked-device session: it
puts the seller's number at risk" under *Not done on purpose*. The owner
reopened it on 2026-10-27, on the conditions in
[The risk, stated once](#the-risk-stated-once). This file is the design that
has to hold before any of it is built.

### Since the extension was removed

The first drafts leaned on the Chrome extension's server side, which
`cf04d0a` removed. What this channel borrowed from it no longer exists, and is
phase 1 work of its own rather than a change to existing code:

- **The consent table** (`whatsapp_web_chats`) and the action that wrote it
  (`StartWebCapture`). The chats a seller said yes to need a table of this
  channel's own; it is called `whatsapp_linked_chats` below.
- **The writer** (`RecordCapturedMessages`), **the media pipeline**
  (`StoreCapturedMedia`), and the `source = web_capture` constant that kept
  captured rows out of `MessageLog` and out of `loggedByHand()`.
- **`CaptureCoverage`**, which told the extension a number was already covered
  by Coexistence.

One thing got simpler: there is no second channel left to agree with, so the
cross-channel dedup design (the `msg:` key migration, the second claim, the
backfill over extension rows) is gone. Every row this channel writes keys on
its stanza id; see [One key](#one-key-the-stanza-id).

And one thing needed the owner before phase 1: **this channel is a new writer
of `InteractionType::WhatsApp`.** AGENTS.md gives that type to the webhook and
our own sender and nothing else, because a row of it reads as a real WhatsApp
message. These rows *are* real messages, received rather than typed, so the
rule's reason holds for them; the owner approved the third writer on
2026-10-29 ([decision 6](#decisions-taken-by-the-owner)). AGENTS.md's list of
writers gains it in the commit that builds it, not before: a rule naming a
writer that does not exist yet would be read as one that does.

## Why

A session held on our server is linked to the seller's phone the way WhatsApp
Web is, and keeps receiving while every screen the seller owns is off. With the
extension gone it is the only way the regular WhatsApp reaches AKOP Pro at all,
and the [silence alert](../silence-alert.md) can only trust a quiet customer on a
channel that publishes when it was listening.

It exists for the sellers Coexistence does not reach: the regular WhatsApp
above all, and a WhatsApp Business app number that is not connected through
Coexistence. A number is read by one channel or the other, never both, and the
connected numbers say which (see [decision 5](#decisions-taken-by-the-owner)).
Coexistence is official, carries receipts and can reply, so where both could
read a number, it wins.

## The risk, stated once

A linked-device client that is not WhatsApp's own is against WhatsApp's terms.
WAHA's documentation says so about itself: "WhatsApp does not allow bots or
unofficial clients on their platform, so this shouldn't be considered totally
safe." The number at stake is the **seller's**: the one they sell from.

- **What lowers it.** Bans are mostly triggered by sending: volume, unknown
  recipients, reports. This client never sends a message, never marks one read
  and never shows the seller as online.
- **What does not.** It is still an unofficial client, and nobody publishes a
  ban rate for one that only reads. We do not claim it is safe. We claim it is
  the lowest-risk shape this approach has.
- **What we add by running a fleet.** Every session connects from the same
  server, so the same IP and the same client fingerprint. One detection can
  reach every seller at once. That is why a single ban signal stops the whole
  fleet (see [Session lifecycle](#session-lifecycle)), and why the
  fingerprint is kept as Brazilian as the sellers are (`BR` in the client
  payload, not the reference's default `US`).
- **What raises it, and is ours to prevent.** A client that misbehaves on the
  wire looks anomalous: retry storms, reconnect loops, re-pairing churn, prekey
  churn. Those come from bugs in *our* state handling. Most of this spec is
  about not having them, and about stopping when we do.

The conditions the owner accepted it under, and which are not negotiable inside
this design:

1. Read-only **by construction**, not by convention. See
   [Read-only by construction](#read-only-by-construction).
2. ~~The regular WhatsApp only. A Business app number is refused at
   pairing.~~ Replaced on 2026-10-29 by
   [decision 5](#decisions-taken-by-the-owner): any number Coexistence is not
   reading, each connected number flagged with the channel that reads it.
3. The seller links **their own login handset** and nothing else, after
   reading the risk in plain words, and the acknowledgement is recorded.
4. The seller can see the link on their phone and end it from there, and the
   product notices.
5. Every message that reaches us ends in a recorded state, including the ones
   that fail, and a period we cannot vouch for is published as such.

## Principles

- **Our own client, no third-party WhatsApp code.** The linked-device client is
  ours, built on the Node `crypto` and `sqlite` modules and `protobufjs`, its
  one runtime dependency. **No WhatsApp client library runs** — not Baileys, not WAHA.
  Baileys is read as a reference for what the protocol requires (its source, and
  through it WhatsApp Web's own behaviour); every `file:line` in this spec is a
  citation into that reference, at `baileys@7.0.0-rc14`, commit `81345be`, never
  a module we import. The reason is the whole security case: the most sensitive
  thing this product holds is a credential that can read and send as the seller,
  and the smaller and more auditable the code touching decrypted content, the
  better. A bundled WASM blob that decrypts everything
  (`whatsapp-rust-bridge`, which Baileys pulls in) is exactly what we are not
  willing to run.
- **The wire looks like WhatsApp Web.** Our client behaves on the wire the way
  the official client does, and we filter in our own code afterwards. We never
  make it behave differently from a normal client to save ourselves work (this
  is why groups are received and dropped in our handler, not refused on the
  wire; see [Message kinds](#message-kinds)).
- **Undecided content is never stored.** The process sees every chat, family
  included. Only chats the seller said yes to have their **content** written
  anywhere. Stated honestly, what *is* stored for every contact: the contact
  graph the protocol needs to function (Signal sessions, device lists, LID↔number
  mappings, keyed by every contact and group) and our undecided list (number,
  push name, first and last seen, a count, one message key). Both are personal
  data of the seller's: encrypted, readable only by the sidecar's own OS user,
  never sent to Postgres, wiped when the session ends.
- **The server enforces, the sidecar filters.** The sidecar's allowlist keeps
  undecided content from being stored. Laravel still refuses any message for a
  chat that is not active, a device that is not live, or a session whose own
  number does not match.
- **Every message ends in a recorded state.** `created`, `duplicate`,
  `skipped(reason)`, `undecryptable` or `dropped(reason)`. What cannot be
  accounted per message (a crash window, a quiet chat after one) is accounted
  per period: the coverage interval is published as `unverified`.
- **Signal state is never restored from a backup on purpose.** On loss, the
  seller pairs again. A client that sends would fail on a rolled-back ratchet;
  this one, which never sends, was measured to recover from one (see
  [Storage and secrets](#storage-and-secrets)), which is why a whole-disk
  restore is survivable and not why copying a store is allowed.
- **Read the reference before writing each piece.** Every protocol behaviour we
  implement — the Noise handshake, pairing, prekeys, the Signal session, LID
  mapping, history sync, retries, media download — is first read in the
  reference so our version matches what the server expects, then written against
  recorded fixtures (see [Phases](#phases)). The citations in this spec are
  where each behaviour was read. We own the consent filter, the durability, the
  trail and the brakes outright; the protocol layer is ours too, built to match
  the reference rather than to import it.

## Architecture

```
seller's phone ──► WhatsApp servers ──► linked-device sidecar (Node, our client)
                                         │  one socket per seller, in-process
                                         │  allowlist (persisted, loaded first)
                                         │  one transport exit (send allowlist)
                                         │  encrypted auth store + outbox (SQLite)
                                         ▼
                              Laravel internal API (loopback + HMAC)
                                         │  Tenancy::runFor(organization)
                                         │  device live? own number matches?
                                         ▼
                              the linked-device writer and media endpoint (phase 1)
```

- **The sidecar** is one Node process, `linked-device/` in this repo, run by
  supervisor as its own program under its own OS user (`<direct-user>`). It holds
  every seller's socket. Phase 0 measures memory and event-loop time per
  session before anything assumes one process is enough.
- **Laravel → sidecar**: commands (pair, pause, resume, unlink, allowlist
  change, status), over HTTP on loopback with an HMAC signature.
- **Sidecar → Laravel**: messages, media, events, over an internal route group
  that answers only on loopback and only with a valid HMAC (timestamp within
  60 s, nonce not reused). No session, no CSRF, no user.
- **The tenant comes from Laravel, not from the sidecar.** At pairing, Laravel
  hands the sidecar the session's `organization_id`, `user_id` and
  `linked_device_id`. Every call back carries them. The endpoint enters
  `Tenancy::runFor($organizationId)` and loads the `whatsapp_linked_devices` row
  **under RLS**. That proves the triple is consistent. It does not prove the
  messages belong to it: a bug inside a tenant-blind process (a reconnect
  closure holding the wrong session) could hand seller A's messages to seller
  B's triple. So every outbox row is stamped, **at receive time and from the
  socket that received it**, with that session's own paired number. A
  value read at batch time from the session object would fail the same way the
  triple can. Laravel matches it against the device's `phone` with
  `PhoneNumber::matches` and refuses a mismatch.
- **Refusals that cannot be trusted to a tenant are reported, not stored.** A
  triple that does not resolve, or a number that does not match, goes to
  `report()` (Flare) with ids only. Writing it into the claimed tenant's event
  table would put evidence of a cross-tenant bug where the wrong tenant reads it.
- **The writer is new, and phase 1's.** Its rows did not go through Meta, so
  they carry a source of their own (`metadata.source = linked_device`):
  `MessageLog` must leave them out, and `loggedByHand()` must be false, since a
  message a customer actually sent is a record of what was said. There is no
  overlap with the webhook to adopt: a number is read by one channel at a
  time, and Coexistence pauses this one (below). The open decision on
  `InteractionType::WhatsApp` is in
  [Since the extension was removed](#since-the-extension-was-removed).

## What the protocol requires, read from the reference

Every behaviour our client implements, with the reference citation where it was
read (`baileys@7.0.0-rc14`, commit `81345be`). These are not modules we import;
they are what our code is written to match.

| Behaviour | Reference | What our client does |
|---|---|---|
| Pair by QR | the `qr` ref from the Noise handshake | Desktop flow |
| Pair from the phone | the pairing-code request (reference: `socket.ts:764`) | Mobile flow: an 8-character code typed under *Aparelhos conectados → Conectar com número de telefone*. The code is bound to the number given, the login handset |
| Restart after pairing | `pair-success` (`socket.ts:914`) → 515 | Reconnect with the new creds. Normal, not an error |
| Retry a message that did not decrypt | retry receipt with count cap 5 and 250 ms delay, session re-creation, placeholder resend to the phone (`messages-recv.ts:574-720`, `:186-226`, `:1634-1695`) | We implement the same, observed. See [Decryption failures](#decryption-failures) |
| Prekeys | upload on connect, top-up on the server's `PreKeyLow` (`messages-recv.ts:723-781`), signed-prekey rotation | We implement, over our atomic key store |
| JID ↔ LID | the mapping store and its USYNC fallback (`Signal/lid-mapping.ts:108-240`), the `_alt` field on an incoming key | Each allowed number resolved to its LID up front |
| History at pairing | the history-sync notification and its payload | Allowed chats only; everything else dropped in memory |
| History on demand | the on-demand history request (`messages-recv.ts:164-184`): **messages older than the key given** | "Bring history" for a chat decided after pairing, and gap-fill |
| Missed while offline | `offline_preview` / the offline batch (`socket.ts:1006-1047`) | Marks "caught up" for coverage |
| Media | download, with a reupload request to the phone for expired media | Expired media asks the phone again instead of failing |
| Disconnect reasons | the stream-error codes (`Types/index.ts:28-39`) | Mapped to states in [Session lifecycle](#session-lifecycle) |

### Our client's behaviour, where it differs from a naive port

These are deliberate choices, each read against the reference:

- **Never shown online.** On connect the client sends presence `unavailable`,
  never `available` (the reference's default `markOnlineOnConnect: true` would
  announce the seller online: `chats.ts:1379`).
- **Brazilian fingerprint.** The client payload says `BR`, not the reference's
  default `US` (`validate-connection.ts:34`).
- **Groups are received, not refused on the wire.** Refusing a JID makes the
  client NACK the message (`messages-recv.ts:1984-1985`), which the official
  client never does; we take delivery and drop in our handler.
- **History depth and device label** are one `browser`-tuple decision measured
  in phase 0: the tuple both names the device on the phone and decides whether
  full history is offered (`validate-connection.ts:43-53`, `:111`). History
  wins; see [decision 3](#decisions-taken-by-the-owner).
- **History-sync scope** (`RECENT` vs `FULL`) is a phase-0 decision: `FULL` is a
  large synchronous decode (see [Process and deploy](#process-and-deploy)).
- **A retry receipt never makes us re-send.** The reference, when the phone asks
  it to resend a `fromMe` message, relays that message back from a cache
  (`messages-recv.ts:1521-1531`, `:1326-1356`). Our client has no send-message
  path at all (below), so it answers the retry receipt and resends nothing.

## Read-only by construction

Our client has **no function that sends a chat message** — no `sendMessage`,
no `relayMessage`, no message-relay path of any kind. There is nothing to
disable and nothing to patch, because the capability was never built. What the
protocol *does* require the client to send is a small, fixed set, and one place
sends it.

- **One transport exit.** Every outgoing stanza is built in one module and
  handed to one `send(node)` function. That function is an **allowlist**:
  anything not on it throws and records a `guard_refused` event. The allowlist,
  with the reference citation for why each entry is needed:

  | Stanza | Allowed |
  |---|---|
  | `message` | Only to the seller's own user (peer messages to the phone: history and placeholder-resend requests go to the self JID, `messages-send.ts:516-518`). Never to a contact |
  | `receipt` | Only reader types: delivery (none/`inactive`), `sender`, `peer_msg`, `hist_sync`, `retry`, `server-error`. Never `read` |
  | `ack` | Yes. A NACK with code 487 ("key used already or never filled": `messages-recv.ts:1629-1631`) is **counted here** for the breaker, being outbound where no inbound listener sees it |
  | `presence` | Only `unavailable`. No `chatstate` |
  | `call` | Never. Rejecting a call is a send (`messages-recv.ts:552-565`) |
  | `ib` | Yes: the offline-queue request (`offline_batch` answering `offline_preview`: `socket.ts:1006-1012`) and session reports. Refusing it stalls the backlog this channel exists to catch |
  | `iq` `get` | Yes, all of it (the keep-alive is a `get` on `w:p`: `socket.ts:708-716`) |
  | `iq` `set` | Only reader namespaces, **inspected by content**: `encrypt` (prekeys), `passive`, `md` (pairing `companion_finish` and our own unlink), `urn:xmpp:whatsapp:dirty` (dirty-bit clear, `chats.ts:526-540`), `w:sync:app:state` carrying only a `<sync>` fetch and no `<patch>` (`chats.ts:629-645`), and `privacy` carrying only `<tokens>` (trusted-contact token re-issue, `messages-recv.ts:735-760`). Blocklist, profile, app-state patches, privacy settings and group writes are refused |

- **A contract test** asserts that the source contains no message-send call and
  no second transport exit: every outgoing stanza is built through the one
  module, and nothing writes to the socket directly.
- This makes read-only a property of what the code *can* emit, not of a filter
  bolted onto a library that can do more. An allowlist too short breaks reading
  (the offline-batch request, the app-state fetch and the dirty-bit clear are
  all things a reading client must send), so the exit is tested against a
  **whole recorded session** from phase 0 — pairing, offline catch-up, history
  sync, a day of traffic — which must pass with zero refusals, as well as row by
  row. A refusal in production is an alert, never a silent drop.

Read-only does not make the client invisible. The table below is everything it
still puts on the wire.

**What the client still sends, because the protocol requires it.** Transparency
means listing this, not pretending it is zero:

| Sent | When | Visible to anyone? |
|---|---|---|
| Message acks and `inactive` receipts | Every message received (`messages-recv.ts:1740-1765`). `inactive`, because we never send active receipts | No blue ticks. Whether an `inactive` receipt shows the sender a delivered tick while the seller's phone is off is checked in phase 0 |
| Retry receipts | A message that did not decrypt | Only to the sender's device, automatically |
| Placeholder resend / history requests | To the seller's own phone (peer messages) | Only to the phone |
| Prekey uploads, signed-prekey rotation | Connect, and when the server asks | No |
| Presence `unavailable` | On connect | No: the seller is not shown online |
| Media reupload request | Expired media, to the seller's own phone | Only to the phone |

## Session lifecycle

`whatsapp_linked_devices` (RLS): `organization_id`, `user_id`, `phone` (the
seller's own, E.164), `status`, `platform`, `paired_at`, `caught_up_at`,
`last_connected_at`, `last_disconnected_at`, `last_disconnect_code`,
`last_message_at`, `risk_notice_version`,
`risk_acknowledged_at`, `ended_at`, `ended_by` (`seller` | `phone` |
`whatsapp` | `staff` | `system`), `end_reason`, `unlink_confirmed_at`.
Credentials are **not** here. See [Storage and secrets](#storage-and-secrets).

| Status | Meaning |
|---|---|
| `pairing` | QR or code shown, waiting |
| `refusing` | Paired with a phone we must refuse. Every event dropped until the unlink lands, then `ended` |
| `connected` | Socket open and caught up |
| `reconnecting` | Transient drop, backing off |
| `paused` | Stopped by us, creds kept (kill switch, Coexistence took over) |
| `degraded` | Stopped by a brake (the breaker, a 440, the fleet stop). Someone has to look |
| `ended` | Unlinked. Creds wiped. Terminal |

**Laravel decides `ended` first, and the sidecar catches up.** Two rules hold
it, and both are about the *moment*, not the status:

- **A message is refused by when it was received, not by what the device is
  now.** A row whose `received_at` is after the device's `ended_at`, or after
  its user was trashed, is `skipped(device_not_live)`. A row received while the
  device was live is accepted, even if it arrives after a pause, a breaker trip
  or a fleet stop. Refusing by status would turn every brake into deleted
  messages that were consented and received.
- **`ended` is absorbing, and `refusing` has one way out: to `ended`.** Laravel
  refuses every other transition from either. Otherwise the `connected` and
  `reconnecting` events a sidecar keeps posting until it hears about an unlink
  would bring a removed seller's device back to life.

A removed seller's WhatsApp therefore stops entering the organization at the
moment of removal, even if the sidecar is down.

| `DisconnectReason` | Code | What we do | Ends as |
|---|---|---|---|
| `restartRequired` | 515 | Reconnect now (normal after pairing) | — |
| `connectionClosed`, `connectionLost`/`timedOut`, `unavailableService` | 428, 408, 503 | Back off 2 s → 5 min with jitter | `reconnecting` |
| `badSession` | 500 | **Transient**, not a wipe. 500 is the reference's default for any stream error it does not recognize and for a `failure` without a reason (`generics.ts:363-366`, `socket.ts:997-1000`), so it names many things, few of them a dead session. Back off. Three 500s in a row after successful reconnects → `degraded`, not a wipe: a human decides whether to re-pair | `reconnecting` |
| `loggedOut` | 401 | If **we** asked, this proves nothing: our unlink sends the removal IQ and then closes with a 401 of its own (the reference's logout does the same, `socket.ts:738-761`). Confirmation comes from the IQ's result instead (see below). An unrequested 401 means the seller unlinked from the phone, or WhatsApp did (the phone offline ~14 days, by WhatsApp's own description). Wipe creds. Unrequested 401s alert staff: three across the fleet in 24 hours is a possible ban wave | `ended` (`seller`/`staff`/`system` if ours, else `phone`) |
| `forbidden` | 403 | Treated as a possible ban. Wipe that session's creds. **Fleet stop**: every other session is closed (`end()`, creds kept, `degraded`), pairing is refused, staff are alerted. Only a human resumes, and resuming reconnects the sessions **staggered** over minutes, never all at once from the same IP | `ended` (`whatsapp`) |
| `connectionReplaced` | 440 | Another socket has the same creds. Do not reconnect: two clients fighting is the worst traffic there is. Alert staff | `degraded` |
| `multideviceMismatch` | 411 | Wipe, ask the seller to pair again | `ended` (`system`) |
| anything else | — | Treated as transient once, then `degraded` | — |

**One socket per session, enforced inside the process.** A reconnect never
opens a second socket while the first is still closing. Supervisor never
overlaps a single program, so a 440 means a bug in our reconnect or a copy of
the store somewhere else, and either one is worth an alert.

**Things that end a session from our side.** Each one marks the device `ended`
in the same transaction as its cause, then queues an `UnlinkLinkedDevice` job
after commit:

- the seller unlinks in the app;
- the member is removed (`RemoveMember`), or moves (`MoveToOrganization`);
- the seller's login handset changes or is unpaired;
- staff end it from the support console (logged in `superadmin_audit_log`).

**The handset rule has a writer an observer cannot hear.**
`PairSellerNumber::bind()` releases a number from every other account with a
query-builder `update()` (`PairSellerNumber.php:188-196`), which fires no model
events, across organizations. If that were missed, a handset re-paired to user B
would leave user A's session linked to the same WhatsApp, capturing B's
messages into A's organization, with the own-number check passing because the
phone is the same. So:

- `bind()` ends the devices of the accounts it releases, explicitly, in its
  own transaction. It already selects them first (`:182-186`). Each one is
  ended inside **that account's** organization, with `Tenancy::runFor()`, since
  the caller stands in the new account's tenant and RLS would hide the old
  device.
- A model observer on `whatsapp_number` covers the writers that go through the
  model (`forceFill()->save()`), with the same tenant rule.
- The test drives `PairSellerNumber` itself, not a `save()`.

**`UnlinkLinkedDevice`** follows the job shape in AGENTS.md: it carries the
`organization_id` and enters with `Tenancy::runFor()` in `handle()` and in
`failed()`, uses `retryUntil()` 24 hours (the worker runs `--tries=3`), and keeps
`retry_after` above a reconnect plus an unlink. It asks the sidecar to unlink,
and the client sends the `remove-companion-device` IQ as a **request-reply**
that waits for the server's result, not a fire-and-forget. The reference shows
why the result cannot be trusted blindly: its request-reply turns a timeout into
a silent `undefined` (`socket.ts:170-237`, `:196-200`), and if the server
answers by closing the stream, the close handling tears down the listeners
first (`:639-641`) and the pending request also ends in `undefined`. So
**`unlink_confirmed_at` is set by any one of three things, and never by a silent
non-answer**:

1. an `iq type=result` for that id;
2. a stream error with 401 (or `device_removed`) arriving after the IQ was sent;
3. a later login with those creds refused with 401.

The creds are wiped only after one of them, so the third check stays possible.
How the server actually answers is a phase 0 question.

A session that was `paused` has no socket, so the unlink reconnects in the
sidecar's **silent mode** (every event dropped, nothing persisted) and sends the
IQ on `open`. That is a mode of the socket, not a device status: the device is
already `ended` in Laravel. Two cases where it does
**not** reconnect: while a fleet stop is set (the IP was just flagged), and for a
`degraded` session (reconnecting it produces the traffic its brake stopped). In
those cases, and whenever confirmation does not arrive within a day, the creds
are wiped and the seller is told, in their words, *remova "AKOP Pro" em
Aparelhos conectados no seu celular*. A seller who was removed or moved can no
longer see the card, so that sentence goes to their handset through the
assistant instead. A device left on a phone with no session behind it is
harmless, but nobody should be left guessing.

**Coexistence wins.** If the number gets connected through Coexistence (a
`whatsapp_numbers` row for it, in any organization), the session goes `paused`
(`covered`), the number's flag moves to Coexistence, and the seller is told the
official connection now records that number and offered the unlink. The check
that replaces `CaptureCoverage` is phase 1's.

## Pairing

1. The seller opens the setup card. They see what this is, the risk in plain
   words and what it never does. Draft copy (pt-BR, as it ships):

   > O AKOP Pro vai se conectar ao seu WhatsApp como um aparelho conectado,
   > do mesmo jeito que o WhatsApp Web. Essa forma de conexão **não é oficial**
   > do WhatsApp, e existe o risco de o WhatsApp restringir o seu número.
   >
   > O AKOP Pro **só lê**: nunca envia mensagens, nunca marca nada como lido e
   > nunca mostra você como online. Só guardamos o conteúdo das conversas que
   > você escolher. Você pode desconectar quando quiser, aqui ou no seu celular
   > em *Aparelhos conectados*.

   Clicking Connect accepts the notice displayed beside that action; there is
   no acknowledgement checkbox. The action records `risk_acknowledged_at` and
   `risk_notice_version`, a hash of the paragraphs and consent sentence, so a
   change of wording is a change of version.
2. QR and pairing code appear together after one Connect action, on one session. Refused before
   anything is shown when: the seller has no verified login handset; the
   handset is covered by Coexistence; pairing is stopped (kill switch or fleet
   stop); a support visit is in progress (`GuardSupportSession`'s refused list
   gains pairing and unlinking, because staff never link a seller's WhatsApp).
3. **At `pair-success` the link already exists on the phone**, and the client
   now has the creds (`socket.ts:914-933` in the reference). Nothing can be
   refused *before* that. What we can do is refuse before anything is **kept**:
   - The client reads the raw `pair-success` stanza. The reference keeps only
     `platform` and folds the `biz` node's `name` into the account name
     (`validate-connection.ts:172-180`, `:245-248`), which the push name later
     overwrites (`chats.ts:1216-1221`), so the presence of a `biz` node must be
     read from the raw stanza, not from the stored account.
   - The paired account's own number must be the seller's login handset
     (`User::forWhatsappNumber` resolves to this user). With a pairing code this
     holds by construction, since the code is bound to the number. With a QR it
     must be checked. This is the rule Coexistence already enforces ("the
     business line is the login handset"): it stops a seller from linking
     somebody else's phone.
   - The account kind is recorded, not refused: a `biz` node (phase 0 saw it
     beside `platform = smbi`; a personal iPhone sends `iphone` and no `biz`)
     marks the device as a Business app number. A number already read through
     Coexistence was refused before anything was shown (step 2).
   - A wrong number → status `refusing`. The 515 reconnect
     happens, because the unlink IQ needs a socket. Every event on it is dropped
     unread (the offline queue and history sync the reconnect pulls in
     included), then the unlink on `open`, wipe, and the screen says why.
     Dropping is not the same as never receipting: the protocol has the client
     acknowledge a message as it is taken off the wire (the reference receipts at
     `messages-recv.ts:1758`, before processing at `:1775`), so on the refusing
     reconnect those messages count as delivered to this device. For a refused
     phone that is harmless, because its other devices keep their copies.
   - **Reading a Business app number does not change the risk.** Nothing known
     makes a Business account likelier to be restricted for an unofficial
     companion than a personal one, but it is the number the seller sells from,
     and the risk screen says the same words to both.
4. WhatsApp allows four linked devices. A fifth fails on the phone's side, and
   the screen says so rather than timing out silently.

## Consent and the allowlist

Rewritten 2026-10-30 to the shape the owner chose in
[decision A](#decisions-phase-1-needs): **triage at pairing, automatic after.**
The draft's allowlist — content only for chats the seller said yes to, the
rest filled later by on-demand history — is gone with the reasons phase 0 gave:
the history of every chat arrives within seconds of pairing, filling a chat
later needs a peer `message` the exit refuses, and new leads waiting for a
manual yes is the tracking the product's pivot removed.

- **At pairing, the sidecar holds the history and asks.** Every 1:1 chat the
  history sync brings is held — its messages encrypted in that session's store,
  never in Postgres — and listed for the seller to triage: the push name, the
  number, when it last spoke and how many messages. Nothing names a chat the
  way the seller's address book does; phase 0 found the history never carries
  those names (0 of 173).
- **The seller unticks the personal chats and submits once.** Kept chats are
  written with their history (90 days); unticked ones are dropped and their
  number is kept as an HMAC under the session's key, enough to drop them from
  then on and nothing more. It is not anonymization: Brazilian mobile numbers
  are few enough to enumerate for whoever holds the key, so it is protected
  like the rest of the store.
- **While the triage is open, a triaged chat's live messages wait with its
  history**, so a chat cannot leak into the CRM through a message that arrived
  before the seller decided. A chat the history did not bring is new, and is
  written as it arrives.
- **The hold lasts 24 hours.** Unsubmitted by then, the held history is
  dropped and the session moves on as if the triage were submitted with
  nothing unticked from then on: every chat is written as it arrives, and a
  personal one is excluded with "pessoal" afterwards. The card says so before
  it happens, because silence would turn an unanswered question into consent.
- **After pairing, every chat that starts is written**, like Coexistence.
  "Pessoal" on a customer of an AKOP ZAP number deletes that chat's rows, the
  files one model at a time, and excludes its number in the sidecar.
- **Only the seller sees the triage**, never an administrator of the
  organization. Laravel asks the sidecar for the list while rendering the
  screen and never stores it.
- **Number matching is the same function on both sides.** A JID can carry a
  Brazilian mobile without its ninth digit; the sidecar's excluded set is
  checked against every variant `PhoneNumber::variants()` would produce, and one
  fixture file of numbers runs in both test suites so the two cannot drift.
- **A LID is resolved from what the protocol already carries**: the history's
  own `phoneNumberToLidMappings` and the `*_pn` / `*_lid` attributes of each
  envelope, kept in the session's store. A chat whose number stays unknown is
  sent as such and answered `skipped(unresolved_lid)` rather than guessed.
- **An existing customer is not an exception to the triage.** The seller's
  consent is per chat; the screen may sort known customers first.

## The message path

### Receipt only after the row is durable

The protocol has one fact that decides this whole section, and it is why a
naive client loses messages silently: **once the client acknowledges a message
to the server, the server will not deliver it to this device again.** The
reference acknowledges a message as it takes it off the wire — the receipt goes
out (`messages-recv.ts:1758`) before the message is even handed to the app
(`:1775`) — and it buffers those hand-offs and discards the buffer on any close
(up to 30 s of them, `event-buffer.ts:83`, dropped unflushed by the `end()`
path at `socket.ts:667`, `:240-260`). A port that kept that ordering would ack
first and persist second, and a crash in between would be a message the server
considers delivered and we never wrote.

**Because the client is ours, we invert the order.** For every message:

1. decrypt;
2. classify and, if it is for an allowed chat, write the outbox row and `fsync`
   it (`better-sqlite3`, synchronous);
3. **only then** send the delivery receipt.

A crash before step 3 means the receipt never went out, so the server
re-delivers on reconnect — no loss, and the dedup keys turn the re-delivery into
a `duplicate`. The receipt is a little later than the reference sends it, which
is within normal client timing and not a wire anomaly.

Two things this ordering still needs:

- **Classification uses only in-memory maps.** Allowed-or-not and LID → number
  are answered from the allowlist and the cached mappings, never from an awaited
  USYNC lookup (`lid-mapping.ts:212-213`) that a crash could interrupt before
  the row is written. An unknown LID takes the held path and its tombstone
  instead.
- **Batched delivery** (the offline queue, history sync) acks per message after
  that message's row is durable, not once for the batch. A crash mid-batch
  leaves the un-acked tail to be re-delivered. A close while a batch is still
  draining is recorded as a `lossy_close`: no clean-shutdown marker is written,
  and the coverage interval up to it is published as `unverified`, because the
  ack/persist ordering bounds single-message loss but not a half-processed
  history chunk.

### Outbox

One row per allowed message: `linked_device_id`, `received_by` (the receiving
socket's own number, stamped at receive time: see
[Architecture](#architecture)), chat JID, the bare message id, `from_me`,
timestamp, kind, `received_at`, `via` (`live` | `offline` | `history` |
`gap_fill` | `back_fill`), the payload (encrypted), `state`, `attempts`,
`last_error`, `terminal`, `terminal_at`.

- Forwarded in batches of up to 50 to the internal endpoint, each row carrying
  its `received_by`. Laravel answers per message:
  `created`, `duplicate`, `skipped(reason)`.
- **The payload is deleted at the terminal state.** The metadata row is kept 7
  days for the trail, then pruned.
- Laravel down: exponential backoff, rows wait. A backlog older than 30 minutes
  → alert.
- `409 not_captured` (the chat was removed while a batch was in flight) is
  terminal: `skipped(not_captured)`, payload deleted. Removing a chat stops the
  data.

### Gap-fill

After a lossy close (the marker missing, or a close while buffering), messages
may be missing per chat between the last one Laravel recorded and the first
one after the restart.

- The on-demand history request only goes backwards from a key we hold. So the gap in
  a chat is filled **when that chat's next message arrives**: page back from it
  until the last message **Laravel** recorded for the chat. The anchor comes from
  Laravel (the bare id in `metadata.wa_stanza_id`, see
  [One key](#one-key-the-stanza-id)), not from the 7-day outbox.
- **A chat that stays quiet cannot be gap-filled**: there is no key newer than
  the gap to page back from. So the period is not claimed. The coverage interval
  covering the lossy close is published as `unverified`, and the silence alert
  does not read silence inside an unverified interval as the customer's.
- One `gap_fill` event per chat records what was asked for and what came back.

### Terminal states

| State | Meaning | Where it is counted |
|---|---|---|
| `created` | Written as an `Interaction` | Laravel's answer |
| `duplicate` | Already there (a re-delivery, a history page, a gap-fill) | Laravel's answer |
| `skipped(reason)` | Refused by Laravel: `before_consent`, `in_the_future`, `not_captured`, `covered`, `device_not_live` | Laravel's answer |
| `undecryptable` | Retries exhausted. See below | Sidecar |
| `dropped(reason)` | Never sent: `unresolved_lid`, `kind_ignored`, `revoke_not_sender`, `edit_not_sender`, `anchor_expired`, `anchor_unanswered` | Sidecar |
| `lost_unresolved_lid` | A held LID message lost to a crash, from its tombstone | Sidecar |
| *(not counted per message)* | Undecided chats and groups | Counted per hour as a number, nothing else |

## Decryption failures

The protocol part is in
[What the protocol requires](#what-the-protocol-requires-read-from-the-reference):
a failed-decrypt placeholder, up to 5 retry receipts, session re-creation, and a
resend request to the phone, all of which our client implements. What is ours on
top:

- **Hold, do not write.** A failed-decrypt stub in an allowed chat goes to the
  outbox as `pending_decrypt`. If the client decrypts the message within 10
  minutes, it replaces the stub and continues normally.
- **After the window**, the message becomes `undecryptable` and Laravel writes a
  marker row (`[mensagem não pôde ser lida pelo AKOP Pro — veja no celular]`)
  keyed by the bare message id. The seller sees there was a message, when, and
  that it is not readable here. The silence alert reads it as traffic.
- **A decryption that succeeds after the marker** updates that row in place,
  found by its bare id: content, `metadata.late_decrypt_at`. An update, not an
  insert, so there is no second row to merge.
- **What the breaker counts.** Only failures that point at *our* state:
  - pairwise (`pkmsg`/`msg`) failures in 1:1 chats;
  - **not** `NO_MESSAGE_FOUND` stubs, which are emitted in normal operation, for
    example by click-to-WhatsApp ad messages (`messages-recv.ts:1634-1695`);
  - **not** group and Status sender-key (`skmsg`) failures, routine on a new
    companion;
  - **plus** the failure the stubs never show: "key used already or never
    filled" is NACKed with code 487 without being emitted
    (`messages-recv.ts:1629-1631`), and it is the most likely symptom of a
    key-store bug. That NACK is **outbound**, so the client counts it at the
    one transport exit (see [Read-only by construction](#read-only-by-construction)),
    not on an inbound listener.
- **When it opens.** Per session: 5 or more counted failures in 10 minutes; or
  more than 20% of at least 20 counted messages in an hour; or more than 10
  reconnects in an hour. Then: flush, `end()` (never `logout()`), status
  `degraded`, alert staff. It does **not** reconnect on its own, because a
  session failing in a loop is the traffic we promised not to produce. Someone
  resumes it after reading the trail. Nothing captures that seller meanwhile,
  and the card says so.
- **The likely causes are ours**, and each one has a guard:

  | Cause | Guard |
  |---|---|
  | Two sockets with the same creds | One socket per session in-process. Creds never leave the sidecar's OS user |
  | Key store write lost on a crash | Every `keys.set` in one SQLite transaction |
  | Creds written apart from keys | A prekey upload advances the next-prekey counter (part of the creds) in the same step it generates the keys (the reference does both inside one key transaction, `socket.ts:502-507`), and a cache-backed store updates memory before disk (`auth-utils.ts:87-98`). Our store writes the creds and the keys of one step as a single atomic unit and synchronously; a failed commit stops the session instead of running on memory the disk does not have |
  | Store restored from a backup | Generation counter, below |

## History

- **At pairing**, `messaging-history.set` brings what the phone sends. Only
  allowed chats are kept, from `captured_since` on. Everything else is dropped
  in memory and counted.
- **A chat allowed later** is paged backwards from the newest key, 50 at a time,
  never looped hot. One `history_request` event per page, with the count that
  came back.
- **A history import must not stall the fleet.** A full history decode is
  heavy synchronous CPU (the registration advertises a 10 GB quota,
  `validate-connection.ts:113-115`), and the keep-alive drops a socket after
  35 s. Skipping a notification does not help: it was already receipted, and the
  download and decode are inline in the receive path (the reference does both at
  `history.ts:33-44`, `:142-154`); an inline bootstrap payload skips even the
  download. Because the decode is our code, phase 0 measures its time on a real
  import, and if it threatens the keep-alive we put a fleet-wide semaphore
  around the download-and-decode, handle the inline case separately, or move the
  decode to a worker thread. Until phase 0 says which,
  this is an open risk, not a solved one.
- What a personal account delivers with `RECENT` versus `FULL`, how reliably
  the phone answers on-demand requests, and whether the browser label changes
  it, are phase 0 questions. The 90-day promise is shown only if the spike
  confirms it.

## Media

Laravel answers `media: true` for a message it wrote, and the sidecar keeps
the file's keys for the job that fetches it (built in phase 1, step 3 — Laravel
pulls the bytes; the sidecar never uploads). From there the file goes through
the webhook's own jobs: bytes sniffed rather than the claimed type trusted, a
16 MB cap, a voice note transcribed once and the recording never stored, and
the file stored on the tenant's private disk through `media.show` like every
other attachment. What the protocol adds:

- On expired media the reference asks the phone to reupload. **Deferred:** the
  request is a `receipt` to the seller's own phone, which the exit refuses; a
  file the host no longer has (404/410) ends as `skipped` with its marker, and
  is counted as `media_unavailable`.
- The media descriptor (`mediaKey`, `directPath`) is kept in the session's
  encrypted store, apart from the outbox row, until the job releases it or
  three days pass, so a restart does not lose the ability to fetch it.

## Message kinds

| Kind | Decision |
|---|---|
| Text, image, audio, document | Captured |
| Video, sticker, location, contact | Marker |
| View-once | Marker `[visualização única]`. A companion never receives the content (the stanza is `<unavailable type="view_once">`, which sets `key.isViewOnce`: `decode-wa-message.ts:286-287`). Detected by that flag |
| Disappearing-mode messages | Text and markers captured. **Media never downloaded.** The decision screen says so for that chat |
| Edited | Same sender rule as a revoke: the protocol delivers an edit as an update on the target id with no proof the editor wrote the original (reference: `process-message.ts:513-528`), so the editor's `fromMe` must match the row's direction, or it is `dropped(edit_not_sender)`. Then the row gets the new text in place, with `metadata.edited_at`. Its `dedup_key` does not change. |
| Deleted for everyone | **Honoured.** See [Deleted for everyone](#deleted-for-everyone) |
| Reactions, polls, protocol messages | `dropped(kind_ignored)`, counted |
| Calls | Ignored. Never rejected: rejecting is a send |
| Groups, Status, broadcast, newsletters | Received and decrypted as the official client would, dropped in our handler, counted per hour, never written |

### Deleted for everyone

Decided by the owner on 2026-10-27: the sender's command stands. The protocol
delivers a revoke as an update on the target id, carrying the revoker's own key
(reference: `process-message.ts:443-452`), with **no** proof the revoker sent
the original. So before anything is touched:

- **Only the original sender can revoke.** The row is found by the bare id
  (`metadata.wa_stanza_id`), always scoped to the chat's customer and seller, never by
  the id alone. That scoping holds for every bare-id lookup here: revoke, edit
  and late decryption. The revoker must match the row's direction: the customer
  may revoke an `in` row, the seller's own devices an `out` row. Both the
  emitted key and `update.key` carry the revoker's `fromMe`
  (`process-message.ts:443-452`). A mismatch is `dropped(revoke_not_sender)`
  with a `revoke_refused` event. Otherwise a contact on a modified client could
  erase the seller's own promise from the CRM.

Then:

- `content` becomes `[mensagem apagada]` and the body leaves `metadata`. The
  row stays, with its time and its direction, so the timeline still shows that
  something was said and when.
- The message's files are deleted one model at a time (a soft delete does not
  remove MediaLibrary files), and a voice note's transcript with them. The
  row's media status becomes `revoked`, so a later duplicate is not asked for
  its file again.
- The `dedup_key` stays: it is built from the stanza id, never from the body
  (see [One key](#one-key-the-stanza-id)), so nothing left on the row can be
  guessed back into the deleted text, and a re-delivered copy of the original
  lands on the same key as a `duplicate` instead of resurrecting it.
- In a history import a revoke can arrive before its original. The outbox keeps
  revoked ids for 7 days and the original lands already deleted.

What it cannot undo: a conversation analysis or briefing already generated
while the message was readable. The revoke queues a re-read of the customer's
insight, as a new message does, so the next version no longer draws on it.

## One key: the stanza id

A message reaches the sidecar more than once in ordinary operation — a
re-delivery after a crash before the receipt, the same message inside a history
chunk, a gap-fill page, a retry that finally decrypts — and every copy carries
the same stanza id. So that is the key, for every kind, text included:

- every row stores the bare stanza id as `metadata.wa_stanza_id` (never
  `wa_id`: Meta uses `wa_id` for a *phone number*, and copying one into this
  key would be an invisible mistake);
- `dedup_key` is `ld:` + `sha1(customer|direction|wa_stanza_id)`, under the
  existing partial unique index on `(organization_id, dedup_key)`. A violation
  is a `duplicate`, and the insert runs inside a savepoint, as
  `RecordWhatsAppEvent::createClaimed` does, because in Postgres a violation
  aborts the surrounding transaction otherwise;
- **a duplicate upgrades a marker.** If the row holding the key is the
  "não pôde ser lida" placeholder and the arriving copy has content, the row is
  updated in place, as a late decryption does, and the answer is still
  `duplicate`;
- the body is never part of the key. A content hash would be a guessable
  fingerprint of a short text, which matters the day it is
  [deleted for everyone](#deleted-for-everyone).

Every bare-id lookup (revoke, edit, late decryption, the gap-fill anchor) is
scoped to the chat's customer and seller, never by the id alone.

## Storage and secrets

- **Auth state** (creds plus Signal keys) is the most sensitive thing this
  product would hold: it lets whoever has it read and *send* as the seller.
  - It lives in the sidecar's SQLite, in a directory outside the release and
    outside `storage/`, mode `0700`, owned by `<direct-user>`. Not `www-data`,
    not PHP.
  - Rows are encrypted with AES-256-GCM under a key readable **only** by
    `<direct-user>`. Not in Laravel's environment: an encrypted `.env` is
    decrypted to plaintext on the same disk, readable by PHP, which would put
    the key next to the data in practice.
  - One process holds send-capable creds for every seller. That concentration
    is accepted at the soft launch's scale and is the reason for the outbound
    guard and the separate OS user.
  - Wiped on `ended`.
- **A rolled-back store recovers; it is still never restored on purpose.** The
  server's backups are full-disk images, so a restore brings back every
  session's Signal state as it was on the image's day. The first draft answered
  that with a generation counter kept off the box. Phase 0 measured the case
  instead (2026-10-30): a store snapshotted, run forward — three messages from
  an established contact, one from a contact whose session began *after* the
  snapshot — then restored and run again **decrypted everything, with zero
  failures and zero retry receipts.** The reason is the one this client's shape
  gives it: we never send, so no remote ever ratchets; each sender keeps one
  sending chain, and an older receiving chain only has to skip forward. A
  sender that began after the snapshot keeps sending `pkmsg` naming a prekey
  the snapshot still holds. So the counter is **not built**. What is left, and
  covered by the retry path and the breaker rather than by a counter: a sender
  more than 2,000 messages past the restored chain, and a prekey uploaded
  after the image that a new sender then used. The rule that matters stays:
  nobody copies or restores a store on purpose; on loss, pair again.
- **Outbox payloads** are encrypted the same way and deleted at their terminal
  state.
- **Logs.** WhatsApp JIDs turn up wherever a stanza or an error context is
  logged, and the reference logs them freely at `warn`/`error` (`sender`,
  `senderAlt`, `errorContext`, `fromJid`, `participant`, `key`, `ids`…), a trap
  we avoid by never logging a raw node. Our pino serializer is an **allowlist**:
  level, `msg`, `err.message`, `code`, `linked_device_id`, our own counters.
  Every other field is dropped, and any remaining value matching
  `@s.whatsapp.net`, `@lid` or `@g.us`, or any run of ten or more digits (a
  Signal address is `user.device`, with no domain to match), is masked.
  `uncaughtException` and `unhandledRejection` go through the same logger,
  because an uncaught protocol error can carry a stanza in its data. Errors reach
  Flare with the session id and the code, never with a node. A test runs the
  production logger over fixture errors and asserts that neither message text
  nor any JID appears.
- **Supply chain.** The client has **one runtime dependency, `protobufjs`**
  (with its own one, `long`). Curve25519, AES, HKDF, the store, TLS and the
  WebSocket are `node:` modules and code of ours. `@signalapp/libsignal-client`
  was in an earlier build and is gone (see finding 5 in
  [Phase 0, where it stands](#phase-0-where-it-stands)). There is **no
  WhatsApp-specific package** in the
  tree — in particular not `whatsapp-rust-bridge`, the unattested WASM blob that
  decrypts everything and that a WhatsApp client library would pull in. Each
  dependency is pinned exactly and installed with `npm ci --ignore-scripts` from
  a committed lockfile; its install scripts and any native component are read
  before the first install and on every bump, and provenance is checked with
  `npm audit signatures`. Package names are verified against their source
  repositories, because malicious look-alikes have been published.

## Process and deploy

- `[program:akop-pro-linked]` in `deploy/supervisor/`, user `<direct-user>`, one
  process, **not** in `[group:akop-pro]`: a Laravel deploy must not reconnect
  every seller. It restarts only when `linked-device/` changes.
- **On SIGTERM**: stop accepting, flush every buffer, `end()` every socket,
  wait for the handlers, write the clean-shutdown marker. **Never `logout()`**:
  a shutdown that logs out unlinks every seller. The contract test pins this.
  `stopwaitsecs` is sized for that. A SIGKILL past it leaves no marker, which is
  exactly what makes the next start lossy-by-definition and gap-fill.
- **`LinkedDevicePulse`**, a third `App\Support\Pulse`: the sidecar beats
  through the internal API, `WatchBackgroundWork` reads it, and its alert
  Mailable is not `ShouldQueue`, as AGENTS.md requires for a background
  process.
- CI gains the sidecar's test suite next to PHPUnit, Pint and Vitest, plus the
  shared phone-number fixtures run on both sides.

## Traceability

**The question this section exists to answer**: for any seller, at any time,
*what did we receive, what did we write, what did we fail to write and why*,
without reading a single message's content.

- **`whatsapp_linked_device_events`** (RLS, append-only): `linked_device_id`,
  `type`, `code`, `counts` (JSON), `occurred_at`. Types: `paired`,
  `pair_refused(reason)`, `connected`, `caught_up`, `disconnected(code)`,
  `lossy_close`, `reconnecting`, `paused(reason)`, `resumed`,
  `breaker_open(reason)`, `fleet_stop`, `guard_refused`,
  `ended(by, reason)`, `unlink_confirmed`, `history_sync(chunk, kept, dropped)`,
  `history_request(asked, received)`, `gap_fill(asked, received)`,
  `back_fill(asked, received)`, `revoke_refused`, `hourly(counts)`.
- **`hourly`** is the reconciliation, and it needs an input the handlers do not
  produce, or it can only agree with itself. At the very bottom of the client,
  right where frames come off the socket decrypted into stanzas, it counts every
  `message` node before any routing, decryption of the payload or buffering (the
  reference's dispatch point is `socket.ts:588-625`). The raw stream is not one
  message per node, so before it is compared it is:
  - **deduplicated by `(from, id)`**, because redeliveries and retry resends
    share an id;
  - **classified**: 1:1 content, groups, Status, newsletters, peer and protocol
    traffic (history notifications, app-state key shares, PDO responses),
    reactions, edits, revokes. Only 1:1 content is reconciled per message;
  - **given slack at the hour boundary**, so a message received at :59 and
    written at :00 is not a mismatch.

  The 1:1 count is set against what the handlers saw (allowed, undecided, stubs)
  and what Laravel answered (created, duplicate, skipped by reason), plus
  undecryptable, dropped, lost and still pending. When they do not add up,
  messages left the pipeline without a state: alert, and the hour's coverage is
  `unverified`. Phase 1 runs this on the owner's session first. An alarm that
  fires every hour is the failure this design cannot afford, because it gets
  ignored.
- **Coverage intervals** come from `connected`/`caught_up` →
  `disconnected`/`lossy_close`, each `verified` or `unverified`. This is what
  the silence alert reads before it accuses a customer of silence.
- **The seller sees** a status card: connected or not, since when, and the
  last 24 hours in two numbers ("132 mensagens capturadas, 2 não puderam ser
  lidas"). When it drops, the card says why, in their words, with the way back.
- **Staff see** every session's status and last event through the sidecar's own
  loopback status endpoint (ids, states and counts only, no numbers and no
  names), named with `akop_organizations()`. No new `SECURITY DEFINER` function.
- **Alerts, by exception** (the shape AGENTS.md asks of scheduled checks):

  | Event | Who is told |
  |---|---|
  | `forbidden` (403) on any session | Staff at once. Fleet stop |
  | Three unrequested 401s across the fleet in 24 h | Staff at once |
  | `connectionReplaced` (440) | Staff at once |
  | `guard_refused` | Staff at once: the client tried to emit a stanza the send allowlist refuses |
  | Breaker open | Staff, plus the seller's card |
  | Reconciliation mismatch | Staff |
  | Outbox backlog over 30 min | Staff |
  | Unlink not confirmed within a day | The seller's card |
  | Sidecar silent (pulse) | Staff, not queued |
  | Canary failed | Staff |
  | Canary not run (no window that day, fallback mode only) | Staff |
  | Unlink not confirmable (none of the three signals) | Staff |
  | Upstream changed | Staff, weekly, only when something changed |
  | An unrequested `loggedOut` (401) | The seller's card |

## Watching upstream, and the canary

- **`akop:protocol-upstream`** (weekly, report by exception) reads the GitHub
  API of the reference project for releases and for commits since the pinned
  one (`81345be`) that touch the receive path, the socket, the Signal layer or
  the defaults, and mails the list. The reference's maintainers notice a
  WhatsApp protocol change before we do; the diff tells us what in *our* client
  to re-check. We update nothing automatically — we read the change and adjust
  our code — and each adjustment re-runs the live checklist. Watching the
  reference is cheaper than discovering a protocol change from captures going
  quiet.
- **The canary, as built (2026-11-03):** no message is sent for it. The
  owner pointed out that the 24-hour window is not free either — since
  2026-10-01 every Cloud API message is billed past the first 1,000 a month —
  and that the assistant already writes to sellers every morning. So every
  notice `NotifySeller` sends arms the canary on that seller's connected
  device (`canary_sent_at`); the device hearing the assistant's number answers
  it (`canary_seen_at`, and the row is never a customer); `linked:drain`
  reports `canary_missed` to Flare once when fifteen minutes pass unheard. A
  day with nothing on the agenda sends no notice and tests nothing, and is not
  an alarm. What it proves and does not prove is as below. The design it
  replaced, kept for the reasoning:
- **The canary, as first drafted**: the owner's own session. Once a day the AKOP assistant number
  (Cloud API, official) sends the owner a message carrying a nonce. The sidecar
  recognises it and reports it to a canary endpoint instead of the capture
  path. It must arrive and decrypt within 15 minutes, or staff are told. Metered
  under a new `UsageFeature` case through `Measured::as`, like every send.
  - **What it proves:** the session stays connected, a 1:1 message from an
    established sender arrives and decrypts, and the sidecar forwards it.
  - **What it does not:** first-contact (`pkmsg`) and prekey paths, LID
    addressing, a personal sender, or the write path. Those are covered by the
    breaker, the reconciliation and the test suites, not by the canary.
  - Whether Meta approves a utility template whose purpose is a nonce is
    checked before phase 1. If it does not, the canary runs inside a 24-hour
    window the owner already has open: any message the owner sends the
    assistant in the ordinary course opens one. No special word: a canary word
    would reach the assistant's pending-write check first, which treats
    anything but *sim*/*não* as a new command and drops a draft the assistant is
    waiting on (`HandleAssistantCommand.php:80-93`). That fallback depends on the
    owner using the assistant that day, so a day without a window alerts as
    **canary not run**, distinct from canary failed.

## Kill switches

| Switch | Mechanism | Effect |
|---|---|---|
| Hard stop | `supervisorctl stop akop-pro-linked` | Flush, `end()` everything, marker written. Creds kept. Nothing reconnects |
| Soft stop | A command over the HMAC channel, set from the support console | Every session `paused` with flush and `end()`. Pairing refused. Resumes, staggered, when cleared |
| Fleet stop | Set by the sidecar itself on a 403, and reported | As the soft stop, sessions `degraded`. Only a human clears it |
| Per session | Staff or seller | `paused` or `ended` |

The sidecar **has no Redis access at all.** Reading a key there would mean
giving `<direct-user>` Laravel's Redis credentials, and that Redis holds sessions,
cache and queue payloads, which are serialized PHP that `www-data` runs. The
sidecar parses untrusted input from every contact, so it is the process that
must not hold them. The stop state lives in the sidecar's own store, so a
restart respects it, and Laravel keeps the authoritative copy.

Marking every device row `paused` in Postgres follows the AGENTS.md shape for
work across tenants: `akop_organizations()`, then `Tenancy::runFor()` per
organization. `paused` keeps the link on the seller's phone, so resuming needs
no pairing. Only `ended` removes the device.

## Tests

**PHPUnit**, in the conventions of the suite:

- The internal API refuses without HMAC, with an old timestamp and with a reused
  nonce. Proven red by removing the middleware.
- The endpoint enters the tenant itself: `Tenancy::forget()` first, as
  `GenerateCustomerBriefingTest` does. The wrong organization for a
  `linked_device_id`, or a session number that does not match the device →
  refused and `report()`ed, nothing written to any tenant.
- A message received after the device's `ended_at`, or after its user was
  trashed → `skipped(device_not_live)`, even with the sidecar unaware. A message
  received while live and delivered after a pause or a breaker trip is
  accepted.
- `ended` and `refusing` are absorbing: a `connected` event after them changes
  nothing.
- A message for a chat that is not active → `skipped(not_captured)`, whatever
  the sidecar believes.
- Pairing refused for a number that is not the login handset, for a covered
  number, during a support visit and while stopped.
- `RemoveMember`, `MoveToOrganization` and a model save of
  `users.whatsapp_number` end the device in the same transaction and queue the
  unlink. **`PairSellerNumber::bind()` is driven itself**, re-pairing a handset
  that another account in another organization held, and that account's device
  ends, inside its own tenant. A test that only calls `save()` would pass with
  the mass release unhandled.
- `UnlinkLinkedDevice` enters its tenant in `handle()` and `failed()`, with
  `Tenancy::forget()` before invoking it. It sets `unlink_confirmed_at` on each
  of the three signals and **not** on an `undefined` query result.
- `refusing` → `ended` is allowed. Every other transition out of `refusing` or
  `ended` is refused.
- The stanza-id key: the same message delivered live, in a history chunk and
  by a gap-fill ends as one row. A marker holding the key is upgraded in place
  by a copy with content. A re-sent revoked message is a `duplicate`.
- `undecryptable` writes the marker. A late decryption updates it. A message
  that decrypted within the window writes no marker.
- A revoke or an edit from the wrong side is refused. A revoke from the right
  side empties the row, deletes the files and leaves no content hash. A bare-id
  lookup never reaches another customer's row.
- The phone-number fixtures give the same answers as the JavaScript port.

**Sidecar** (JavaScript, Vitest, `npm test` in `linked-device/`), against a fake socket replaying **recorded**
event sequences from the owner's session (phase 0), scrubbed:

- Undecided chats and groups leave no outbox row and no log line with content
  or a JID.
- The allowlist is loaded before connect. Without it, no connect.
- A close while buffering is flushed, recorded `lossy_close`, and leaves no
  clean marker. `end()` never runs before a flush.
- LID resolved up front, resolved later, never resolved, and lost to a crash
  (the tombstone).
- `CIPHERTEXT` resolved in time, late, and not. The breaker counts only what it
  should (no `NO_MESSAGE_FOUND`, no `skmsg`), counts the 487 NACKs at the
  transport exit, respects the minimum denominator, and does not reconnect.
- Every `DisconnectReason` maps to the state in the table. 500 does not wipe.
  440 never reconnects. Our own 401 confirms nothing. Only the unlink IQ's
  result does. A foreign 401 ends. 403 stops the fleet, and clearing it
  reconnects staggered.
- The unlink never reconnects a `degraded` session or one under a fleet stop.
- A message's receipt is sent only after its outbox row is durable; a crash
  before the receipt leaves the message to be re-delivered, not lost.
- Classification on the receive path awaits nothing.
- The anchor of a back-fill is fetched with a placeholder resend. One older than
  14 days ends `dropped(anchor_expired)`. One that gets no answer ends
  `dropped(anchor_unanswered)`.
- The reconciliation deduplicates by `(from, id)`, classifies, and stays quiet
  over an hour of recorded normal traffic.
- A restored store (an older snapshot of the same session) decrypts what
  arrives after it, from established senders and from ones that began after
  the snapshot, without a retry — the case phase 0 measured, kept as a test.
- Gap-fill pages back from the next message to Laravel's anchor. A quiet chat
  produces an `unverified` interval, not a claim.
- The send allowlist, row by row: a `message` to a contact, a `read` receipt,
  presence `available`, a `call`, an app-state `set` carrying a `<patch>`, and a
  `privacy` `set` carrying a setting are refused. A peer message to the seller's
  own number or LID, an `inactive` receipt, a retry receipt, an ack, a prekey
  upload, `ib offline_batch`, the app-state fetch, the dirty-bit clear and a
  `privacy` `<tokens>` pass. **And a whole recorded session passes with zero
  refusals.**
- Contract: the source has no message-send call and exactly one transport exit;
  nothing writes to the socket directly; the client is never shown online; the
  unlink module is the only caller of logout.
- The production logger leaks no message text and no JID.
- The client imports no WhatsApp-specific package: the dependency tree is
  asserted against the allowlist in [Storage and secrets](#storage-and-secrets),
  and `whatsapp-rust-bridge` in particular is absent.

**Live, with the owner's number** (phase 0, and after any change to our client
or the protocol it tracks):

| Check | Expected |
|---|---|
| Pair by code on the phone, and by QR | `paired`, then `connected`, `caught_up` |
| Pair a Business app number not on Coexistence | Paired, flagged AKOP ZAP, `biz` recorded |
| Pair a number Coexistence already reads | Refused before a code or QR is shown |
| Pair a number that is not the login handset (QR) | Refused, same |
| Text, image, audio, document, in and out | One row each, right direction |
| Same message live and in a history chunk | One row. Same stanza id on both |
| Edit and revoke, from each side | As in [Message kinds](#message-kinds) |
| Unlink from the phone | `ended(phone)` within a minute. Card says so |
| Unlink from the app | Device gone from the phone. `unlink_confirmed` |
| Restart the sidecar | No pairing asked. No duplicate rows |
| Kill -9 mid offline catch-up | `lossy_close`. Gap-fill recovers on the next message. Quiet chats `unverified` |
| Delete one contact's Signal session from the store | Retries, then recovers, or ends `undecryptable` with a marker. No storm |
| Laravel deploy | The sidecar does not restart |
| Seller's phone off, customer writes | Note which tick the customer sees |

## Phases

0. **Spike: our own minimal client, the owner's number only.** No seller data.
   This phase builds the protocol floor of our client — the Noise handshake,
   pairing, the receive loop, Signal decryption of a 1:1 message — reading the
   reference for each wire shape, and runs it once against the owner's number
   behind the proxy and the send allowlist. It is both the first real test of
   our code and how every later fixture is recorded: there is no Baileys in the
   process to record from, so the frames come from our own client.
   It answers: the `platform` and `biz` values for personal and Business
   accounts; the device label the phone shows for each `browser` tuple and the
   history each gets (`RECENT` and `FULL`); whether a message's stanza id is
   the same live and inside a history chunk; whether on-demand history requests are answered; how many 1:1 chats arrive by
   LID with no number alongside; memory and event-loop time per session during a
   history import; the tick an `inactive` receipt shows; whether the server's
   backups are whole-disk; how the server answers `remove-companion-device` (a
   result, a stream error, or both); whether the phone answers a placeholder
   resend for a key the client already received, its own outgoing messages
   included; and every stanza a reading session sends, which becomes the send
   allowlist's recorded-session test. It records the fixtures the client's unit
   tests replay. If the protocol floor cannot be reached, the whole channel is
   reconsidered before any seller work.
1. **The owner only, end to end** — re-planned on 2026-10-30 from what phase 0
   measured; see [Phase 1, re-planned](#phase-1-re-planned). It replaces the
   first draft's phases 1–3.
2. **The soft launch's sellers**, by invitation, one organization at a time,
   once phase 1 has run on the owner's number long enough to trust its counts.

### Phase 0, where it stands

**Built (2026-10-29), in `linked-device/`.** One runtime dependency,
`protobufjs`, pinned. Everything else is `node:crypto`, `node:sqlite` and a WebSocket
client of our own over a TLS tunnel of our own, so the egress proxy and the one
transport exit hold with no library in between.

| Module | What it is |
|---|---|
| `src/net/tunnel.js`, `src/net/websocket.js` | TLS to a WhatsApp host, direct or by CONNECT through the egress proxy; RFC 6455, binary frames only |
| `src/noise.js` | Noise XX with WhatsApp's prologue; the server's certificate chain is verified up to WhatsApp's root key |
| `src/binary/` | The binary node codec and JIDs |
| `src/payload.js` | Registration and login payloads; `BR`, `pt`, the browser tuple a parameter |
| `src/pairing.js` | Pairing by code and by QR; `pair-success` checked (HMAC under our ADV secret, the account's signature over our identity) and countersigned; the `biz` node read from the raw stanza |
| `src/signal/session.js` | X3DH as responder and the receiving half of the Double Ratchet. **No encrypt function exists** |
| `src/signal/keys.js`, `src/store.js` | Creds, prekeys, sessions and the LID map in SQLite, each value AES-256-GCM-sealed to its slot; synchronous, atomic commits |
| `src/transport.js` | The one exit. Narrowed to what phase 0 emits: no `message` at all, not even to the seller's own phone |
| `src/receive.js` | Decrypt on copies → commit → receipt; retry receipts up to 5, 487 NACK on a spent counter |
| `src/client.js`, `spike/run.mjs` | One connection per client, closing with a `DisconnectReason`; the phase-0 runner, which counts kinds and records stanza shapes and never keeps content |

90 tests (`npm test`). The receipt-after-commit tests were proven red by moving
the receipt ahead of the commit.

**Found while building**, each now pinned by a test:

1. **libsignal 0.106.1 cannot read a WhatsApp first message.** Every bundle
   needs a Kyber prekey and the binary carries "X3DH no longer supported", so
   the session layer is ours.
2. **The reference's own `hkdf` comes out of `whatsapp-rust-bridge`**, the WASM
   blob this design refuses to run: even its primitives route through it.
   `node:crypto`'s HKDF gives the same result.
3. **A sender we never answer keeps sending `pkmsg`.** It never learns the
   session exists, so every message stays in the prekey envelope and names the
   one-time prekey we spent on the first. The session has to be found by its
   base key under any address the sender is known by, number or LID, or the
   second message asks for a prekey that is gone.
4. **protobufjs answers an absent optional field with its default**, which read
   "no one-time prekey" as "prekey 0". Presence is asked of the decoded object.
5. **`@signalapp/libsignal-client` is AGPL-3.0-only**, and so is the
   `@signalapp/types` it pulls in, which is also published without provenance
   and declares Node ≥ 24.18.1 (types only; it is never loaded at runtime, and
   the suite passes on the server's Node 22). The earlier drafts chose the
   library for being Signal's own and attested and never weighed its license.
   **Resolved the same day: the library is gone.** It served three primitives.
   X25519 generation and agreement are `node:crypto`'s; XEdDSA is assembled from
   `node:crypto`'s Ed25519 with no curve arithmetic of ours — each key pair is
   born as an Ed25519 seed whose SHA-512 half is the X25519 scalar, so an
   Ed25519 signature plus the sign bit is an XEdDSA one, and verifying maps the
   Montgomery key to its Edwards form over public values (`src/crypto.js` says
   it in full). Before removal it was the judge: 64 checks, its signatures
   verified by us and ours by it, the same public key from the same scalar and
   the same X25519 results, kept as `test/fixtures/xeddsa-vectors.json`. Live,
   the Noise handshake verified WhatsApp's real certificate chain with the new
   code. With it went the AGPL question, the unattested types package, its
   engine warning and the four advisories `npm audit` reported.

**Live, 2026-10-29, from a development machine, nothing paired.** The current
client revision was read from `sw.js`, then the WebSocket upgrade, the Noise
handshake and the certificate chain went through, the registration payload was
accepted, and the server sent `pair-device` with six QR refs. Our answer went
out through the allowlist.

**Live, paired with a Business app number, 2026-10-29** (pairing code, tuple
`Mac OS / Chrome`, no full history):

- **A Business app number says so**: `pair-success`
  carried `platform = smbi` and a `biz` node. (This first read it as a session
  to refuse; [decision 5](#decisions-taken-by-the-owner) accepts it instead.)
- **Pairing by code, login, Signal and history all work against the real
  server.** The phone's nine `pkmsg` (history notifications) decrypted with our
  session layer, as did live 1:1 traffic in both directions; 812 prekeys went
  up; the offline queue was empty.
- **Zero `guard_refused`** across pairing, login, offline catch-up and history:
  every stanza the session sent was on the allowlist. What it received and
  did not answer, and so is a question for the wire: `ib dirty` (account_sync),
  `server_sync` notifications (app state), `privacy_token`.
- **History without `FULL`**: an `INITIAL_BOOTSTRAP` of 385 chats and 717
  messages (oldest chat activity 1,660 days back), then `RECENT` in two chunks,
  386 chats and 7,052 messages, reaching back **90 days**. The 90-day promise
  holds on the Chrome tuple. About a quarter of the chats (97 of 380) arrive
  keyed by LID with no `pnJid`; whether the chunks' own mappings name them is
  counted from the next run on (`lidUnmapped`).
- **A history import does not threaten the keep-alive at this size**: the
  largest chunk (1.5 MB, 5,000 messages) decoded in 17 ms; its 4.2 s were the
  download.
- **The server sent `pair-device` twice while the first hello went
  unanswered (35 s apart)**, and the client issued a second code. It worked
  because the second code was the one shown; answered in the other order it
  would have shown one code and unwrapped with another. Fixed and pinned
  (`test/client.test.js`): a shown code is never replaced, and only the code
  still stored when its answer arrives is shown.

**Live, paired with a personal number, the same day** (an iPhone, same tuple):

- **`platform = iphone` and no `biz` node.** With the Business run that gives
  both kinds: `smbi` + `biz` against `iphone` without it. The
  `biz` node alone separates them; the platform values for Android are still
  unseen.
- **The `inactive` receipt does not show "delivered".** With the phone in
  airplane mode a contact's message reached us and the contact saw **one
  tick**. Our delivery receipt is invisible to the sender, so the client's
  presence cannot be read off the ticks.
- **`RECENT` reached 90 days again** (three chunks, 11,304 messages, at most
  16 ms to decode each), and **every LID-only chat was mapped to a number by
  the chunks themselves** (`lidUnmapped: 0` across 37). A chat with a hidden
  number is not a real case on this account.
- Zero decrypt failures, NACKs or refusals; a group's sender key, arriving
  pairwise, decrypted and was dropped as designed.
- Seen on the Business run and worth measuring in phase 1: **one message
  arrived `unavailable`, with no ciphertext.** WhatsApp Web asks the phone to
  resend those (a placeholder resend), which is a `message` to the seller's own
  phone and refused by the exit today, so that message is lost to us. If phase
  1 finds them common, that one peer message is the case to open, on purpose.

**On the server, behind the proxy, the same day.** Installed as root into
`<direct-dir>/app` (owned `root:<direct-user>`, so the process cannot rewrite
its own code) with `npm ci --ignore-scripts --omit=dev` on Node 22.23.1, and run
as `<direct-user>` with `--proxy <proxy>`:

- pairing, login, the 812 prekeys and every history chunk went through the
  proxy, the media download from `mmg.whatsapp.net` included, with the same
  history as on the development machine (90 days, no unmapped LID);
- **zero `<deny-prefix>` lines in the kernel log**: the process never
  tried a way out other than the proxy;
- the slowest chunk decoded in 68 ms on the server's two vCPUs, against 17 ms
  on the development machine — still nowhere near the keep-alive.

**The unlink, live.** Our `remove-companion-device` was answered with an
**`iq type=result`**, under a second after it was sent: the first of the three
confirmations, and the one the design hoped for. The other path was seen too:
a session whose device had already been removed on the phone was refused at
login with a `failure` carrying 401, and the store was wiped.

**The label and the history, answered** (the personal number, on the server,
the same day):

- **With a pairing code the label is not ours.** `AKOP Pro / Chrome / 1.0`
  (`Chrome (AKOP Pro)`) and `Mac OS / AKOP Pro / 14.4.1` (`AKOP Pro (Mac OS)`)
  were both refused with `bad-request` at `companion_hello`, before a code was
  shown; `Mac OS / Chrome` in a clean directory, with the same code, was
  accepted and the phone lists the device as **"Google Chrome (macOS)"**. That
  control run is also the phone accepting our `node:crypto` signatures.
- **The desktop tuple is refused at the handshake.** `Mac OS / Desktop` with
  full history (the `DARWIN` sub-platform) had the socket closed 80 ms after
  the registration payload, with nothing said (`1006`), on every attempt.
- **`requireFullSync` on the Chrome tuple changes nothing**: the same 90 days
  and the same 11,276 `RECENT` messages as without it.

So [decision 3](#decisions-taken-by-the-owner) lands on its fallback: the
tuple is `Mac OS / Chrome`, history is the 90 days `RECENT` gives, and the
pairing screen and the status card say *"aparece como Google Chrome (macOS) em
Aparelhos conectados"*. Two client fixes came out of these runs: a refused
pairing request ends with its reason instead of waiting for a code, and a
close during the handshake fails it at once — before, the handshake's own
20-second timeout fired after the `close` had already scheduled a reconnect,
and a caller reconnecting on both ran two loops. The spike now stops, rather
than retries, when the server closes without having answered.

**Still open from the list above**: stanza-id equality live versus in a
history chunk (the summary's `ids: { live, history, both }`, HMACs under a key
that never leaves the process; every run so far had `live: 0` — a message has
to arrive while the first history is still syncing), and whether on-demand
history and placeholder resends are answered (both need a peer `message`).
Answered: the server's backups are whole-disk images (see
[Storage and secrets](#storage-and-secrets)). Run it with:

```bash
cd linked-device && npm ci --ignore-scripts
node spike/run.mjs --pair 55DDNNNNNNNNN        # type the code under Aparelhos conectados
node spike/run.mjs                              # every later run logs in
# on the server, as <direct-user>: add --proxy <proxy>
```

The store, its key and `stanzas.jsonl` live in `~/.akop-linked-spike` (0700).

**Not in the floor yet, on purpose or for later**, so nobody reads the spike
as more than it is: group and Status content (`skmsg`) is taken delivery of and
not decrypted; app-state sync is not fetched and dirty bits are not cleared;
WhatsApp Web's `unified_session` telemetry and init queries are not sent;
presence `unavailable` goes out only once a push name is known (the reference
does the same); no placeholder resends or history requests (they would need a
`message` to the seller's phone, which the exit refuses); signed-prekey
rotation is not written (the store generation counter is not needed; see
[Storage and secrets](#storage-and-secrets)). Each of these is a
question for the live run first: whether its absence looks anomalous on the
wire.

**Two measurements for phase 1, 2026-10-30** (the personal number, on the
development machine):

- **The history never carries the seller's address-book names.** Of 173 1:1
  chats: `name` on none, `displayName` on 3, a push name (what the contact
  calls themselves) on 158, nothing on 15. Address-book names live in the app
  state, which this client does not sync. The customer names the webhook gives
  Coexistence numbers are push names too, so the CRM is no worse off; a screen
  asking the seller to recognize chats is.
- **A restored store recovers** (above, in
  [Storage and secrets](#storage-and-secrets)): zero failures, zero retries.

### Phase 1, re-planned

Written 2026-10-30, after phase 0, then rebuilt the same day after a roast and
the two measurements above. Each step is a branch, a merge and a run on the
owner's number, and the next starts after the counts from the last are read.

#### Decisions phase 1 needs

**A. What gets stored.** The Coexistence webhook stores every chat that
writes and creates a customer for each; this design inherited a per-chat yes
from the extension. Phase 0 settled three facts that decide between the shapes:
the history of *every* chat arrives within fifteen seconds of pairing (90
days); a chat decided after that can only be filled by an on-demand history
request, a `message` to the seller's own phone that the exit refuses and phase
0 could not test; and the history names chats by push name, never by the
seller's address book.

| | What is stored | Against it |
|---|---|---|
| 1. **Allowlist, as drafted** | Chats the seller said yes to | Back-fill needs on-demand history (unproven, opens the exit); every new lead waits for a manual yes |
| 2. **Everything, like Coexistence** | Every 1:1 chat; a "pessoal" action deletes one and drops it from then on | On a personal phone, the family becomes customers and is read by the AI, billed, before anybody excludes it |
| 3. **Hold, then decide** | Nothing until a yes; undecided messages held encrypted in the sidecar up to 30 days | Every new lead waits for a manual yes — the auto-CRM pivot ruled manual tracking out; it holds *more* undecided content than the allowlist did; a chat decided on day 31 has lost its history |
| 4. **Triage at pairing, automatic after** | At pairing, the seller sees the chats the history brought (push name, number, last message, how many) and unticks the personal ones; those are never written. Everything else is written, history included, and **every chat that starts after pairing is written as it arrives**, like Coexistence. "Pessoal" on a customer excludes a chat later | A new personal chat after pairing is written until excluded — the case is real but rarer than at pairing, where the family already is |

**Recommended: 4.** New leads arrive by themselves, as the pivot wants; the
moment with the most personal chats is the one the seller triages; the pairing
history is held only until the triage is submitted, at most 24 hours, then
written or dropped; and nothing needs on-demand history, a peer message or
the address book. The [consent section](#consent-and-the-allowlist) is
rewritten to the chosen shape before step 2 is built.

**B. Laravel pulls; the sidecar never calls Laravel.** A long-running
`linked:drain` (supervisor, `www-data`) asks the sidecar's loopback port for
outbox rows, writes them, and acknowledges each with its terminal state. No
Laravel route exists for the most exposed process on the box to call,
`<direct-user>`'s egress stays proxy-only, and Laravel down is the outbox waiting.
What it costs, written down so nobody finds it later:

- `www-data` must reach the sidecar's port, so the `<direct-user>` REJECT needs
  an `ESTABLISHED,RELATED` accept ahead of it — checked with `iptables -S
  OUTPUT` before step 1a ships;
- the HMAC key exists twice: in Laravel's encrypted environment, and in
  `<direct-dir>/control.key` (`0640 root:<direct-user>`), rotated by
  replacing both and restarting both programs;
- `linked:drain` is a third background process: a `Pulse` of its own, its alert
  Mailable not `ShouldQueue`, its program in `deploy/supervisor/` where
  `QueueConfigurationTest` reads every program's `stopwaitsecs`.

**Recommended: pull.**

**C. An AKOP ZAP number is a number on the price ladder.** Assumed yes. Worth
one sentence on the pricing page if so: it does not reply, shows no receipts,
and carries the restriction risk the seller accepts at pairing.

**D. The pairing card is the owner's alone in phase 1**, behind
`config('akop.direct.enabled')` and an allowlist of user ids.
*Reversed by the owner on 2026-10-30, after step 3:* the allowlist is gone,
and any account may pair its own login handset while the channel is enabled.
`AKOP_LINKED_ENABLED=false` stays the kill switch.

**E. "Coexistence reads this number" is checked inside the organization.** The
check reads `whatsapp_numbers`, which is under RLS; across organizations it
needs an eighth `SECURITY DEFINER` function, which AGENTS.md treats as a
decision of its own, and the case it covers — a seller's personal handset
being another organization's WABA number — is not one this product has.
**Recommended: same organization only**, with that gap stated.

#### The steps

**Step 1a — the sidecar as a service, paired by artisan.** Nothing written,
no screen.

- One process, every session in it, each in
  `<direct-dir>/sessions/<linked_device_id>/` with its own store and key.
  The control port (HMAC, timestamp within 60 s, nonce not reused): `pair`,
  `status`, `unlink`, `pause`, `resume`, `stop`.
- Reconnects per the [lifecycle table](#session-lifecycle), the 440 and 403
  brakes, the fleet stop, and the two the spike taught: **stop, do not retry,
  when the server closes without having answered**, and **refresh the client
  revision** before every connect and every six hours — phase 0 saw it change
  three times in one afternoon (`1052208262`, `1052220853`, `1052228158`).
  An outdated revision (the reference's 405) refreshes once and connects once;
  a second refusal is `degraded`.
- SIGTERM ends every socket and never unlinks. `[program:akop-pro-linked]`
  outside `[group:akop-pro]`; installed with the README's `rsync`.
- *Laravel:* `whatsapp_linked_devices` and `whatsapp_linked_device_events`
  (RLS), and `php artisan linked:pair {user}` / `linked:unlink {device}` driving
  the control port, so the owner pairs before a screen exists.
- *Proof it ran:* the owner's device pairs from artisan, stays connected
  across a sidecar restart for a day, and unlinks with `result`.
- *Built 2026-10-30.* Sidecar: `src/service/` — `lifecycle.js` (the table as
  one pure function), `session.js`, `fleet.js` (the registry outlives a wiped
  session, so Laravel can still read how it ended), `control.js`, `version.js`,
  `main.js`; `deploy/supervisor/akop-pro-linked.conf`. Laravel: the two tables,
  `App\Support\LinkedDevice\Sidecar` (verifies every answer's signature
  before believing it — proven red without the check, after a first version of
  the test passed for the wrong reason behind an accumulated `Http::fake`),
  `PairLinkedDevice`, `SyncLinkedDevice`, `UnlinkLinkedDevice`, and
  `linked:pair`, `linked:status`, `linked:unlink`. Two simplifications, stated:
  an unconfirmed unlink wipes the creds at once instead of keeping them for a
  later 401 (the seller is told to remove the device by hand), and in 1a
  everything received is acknowledged and dropped — the owner pairs again in
  step 2 to get the triage.

**Step 1b — the screens and the ends.**

- The pairing card on the home setup (`WhatsappSetup`), behind D: the risk
  copy, the recorded acknowledgement, and code or QR pairing for **the login
  handset's own number only**. A code is bound to that number; QR pairing
  checks the authenticated `pair-success` identity against the verified handset
  before saving or countersigning it (including Brazil's ninth-digit variants).
  The card says *"aparece como Google Chrome (macOS) em Aparelhos conectados"*.
  Refused before a code or QR is
  shown when Coexistence reads the number (E), during a support visit
  (`GuardSupportSession` gains pairing and unlinking), or under the kill switch.
- **Pairing control contract (updated 2026-11-04):**
  `POST /sessions/{id}/pair` keeps `{phone}` → `{code}` as its default for
  artisan. `{phone, method: "qr"}` returns `{qr, expiresAt}`.
  The web card always requests `{phone, method: "both"}`: it returns the first
  QR promptly and `GET /sessions/{id}/pair` supplies both `qr`/`expiresAt` and
  `code`/`codeExpiresAt` as they become available. Expiries are absolute Unix
  milliseconds. Unknown methods return 422 before opening a connection.
  Credentials disappear on expiry, completion, cancellation or refusal;
  both routes retain request/response HMAC and `Cache-Control: no-store`.
  Credentials live only in session memory, never in fleet status or events.
  A QR lasts 60 seconds initially and 20 seconds thereafter; the session and
  code last at most three minutes. The phone's code handshake replaces the ADV
  secret, so its start withdraws the QR immediately. A delayed or refused code
  request leaves QR usable; running out of QR refs leaves a valid code usable.
  The handset check still applies to either method before accepting its identity.
- **Scanner compatibility (2026-11-04):** the QR now contains the four raw
  registration fields (`ref,noisePublic,identityPublic,advSecret`) used by the
  [established in-app scanner format](https://github.com/WhiskeySockets/Baileys/blob/v6.7.18/src/Socket/socket.ts#L583).
  It previously contained a `wa.me/settings/linked_devices#` deep link and a
  fifth platform field, as the newer reference does. An iPhone scan reported
  "Check your connection and try again"; the service log only established that
  the session timed out without `pair-success`, not that the phone's network
  failed or which field it rejected. Removing the deep-link envelope is a
  compatibility fix; a real phone scan is still needed to confirm the reported
  failure is resolved. Tests pin the raw field order and matching key bytes,
  either method winning, QR withdrawal on the code handshake, partial failure,
  expiry, cleanup and the signed HTTP contract.
  Laravel's existing card poll renders the QR locally with BaconQrCode.
  The card has one Connect button, the notice beside it, and QR/code together
  (stacked on narrow screens), with no method selector or checkbox. Posting
  that action records the server's notice version; browser-supplied method,
  number and acknowledgement fields are ignored. Deploy Laravel and the
  service together using `envoy run deploy --linked`, by the owner only.
- The flag: `Organization\NumberList` lists linked devices beside the
  Coexistence numbers, each marked **Coexistence** or **AKOP ZAP**;
  `Profile\WhatsappChannel` says which reads the seller's line. A
  `whatsapp_numbers` row appearing later pauses the device.
- The ends: `RemoveMember`, `MoveToOrganization`, `PairSellerNumber::bind()`
  (driven itself, ending each released account's device inside that account's
  tenant) and unpairing the handset end the device in the same transaction
  and queue `UnlinkLinkedDevice`, which records which of the three
  confirmations phase 0 saw arrived.
- `linked:drain` with its `Pulse` (B), beating even though nothing drains yet.
- *Built 2026-10-30, the first half (the ends and the drain).*
  `EndLinkedDevices` is called from `RemoveMember::retire()` (which the
  change of organization goes through), from `PairSellerNumber::bind()` for
  every account it releases and for the account's own previous number, and
  from `PairSellerNumber::forget()`; each device is ended inside its owner's
  organization, and `UnlinkLinkedDeviceFromPhone` (tenant in `handle()` and
  `failed()`, `retryUntil` a day) unlinks after commit. The cross-organization
  `bind()` test drives `bind()` itself and goes red without the release loop.
  `linked:drain` runs as `akop-pro-linked-drain`, exits on `queue:restart`,
  and beats `LinkedDevicePulse` only on a pass the sidecar answered.
- *Built 2026-10-30, the second half (the card and the flag).* Step 2 of the
  home's setup card offers AKOP ZAP where Coexistence has no line and phase 1
  lets the account in, with `RiskNotice`'s three paragraphs and a checkbox;
  the version agreed to (a hash of the words) is recorded on the device. The
  code is shown from the cache for its three minutes and the card polls the
  ordinary route while pairing; `linked:drain` turns it to connected.
  Disconnecting ends the device at once and queues the unlink. The number
  list marks every row **Coexistence** or **AKOP ZAP**; the profile says which
  reads the line. `GuardSupportSession` refuses `profile.linked-device.*`
  during any visit — tested by the guard's own sentence, since the policy
  refuses the agent as well and a bare 403 proved nothing (it passed with the
  rule removed).

**Step 2 — the triage and the writer.** One step, so there is never a run that
writes chats nobody triaged.

- *Sidecar.* The pairing history held encrypted until the triage arrives or 24
  hours pass; the outbox row written inside the receive commit (where
  `onMessage` already runs), payload encrypted, `received_by` from the socket;
  excluded chats kept as an HMAC of the number and dropped in the handler.
- *Laravel.* The triage screen (A, shape 4): only the seller sees it, push
  name and number per chat, personal ones unticked, submitted once. Then
  `RecordLinkedDeviceMessages` behind the drain: the tenant from the device
  row, refused by the moment of receipt, `received_by` matched with
  `PhoneNumber::matches`, untrustworthy rows `report()`ed with ids only. The
  customer from a `ResolveWhatsAppCustomer` **extracted from**
  `RecordWhatsAppEvent::customer()` rather than copied — its seller argument
  becomes explicit, since today it is derived from the WABA number — so both
  channels answer "who is this number" identically. Rows are
  `InteractionType::WhatsApp`, `metadata.source = linked_device`, keyed as in
  [One key](#one-key-the-stanza-id), inserted inside a savepoint; touched
  customers get `AnalyzeConversationHistory::queueFor()`, as the webhook's do
  (so a submitted triage reads every kept chat once — the same AI cost a
  Coexistence history import already has).
- "Pessoal" on a customer of an AKOP ZAP number: its rows deleted (files one
  model at a time), the number excluded in the sidecar.
- `MessageLog` filters these rows out (it selects every `WhatsApp` row today);
  AGENTS.md's list of writers gains this one in the same commit.
  `loggedByHand()` already answers false for a source it does not list.
- The hourly reconciliation: raw 1:1 count at the bottom of the client
  against handler states and Laravel's answers.
- *Proof it ran:* a message each way lands once on the right customer; a
  sidecar killed between commit and receipt gives a `duplicate`, not a second
  row; the reconciliation is quiet for a day.
- *Built 2026-10-30, the sidecar's half (2a).* `src/service/capture.js`:
  `accept()` runs in the receive commit and sends a message to the outbox,
  the triage's hold or nowhere, with the webhook's markers and captions;
  `holdHistory()` keeps each 1:1 chat the pairing history brings, with its
  push name, count and recency; `submitTriage()` writes the kept chats'
  history in the order it was said and keeps an HMAC of every spelling of an
  excluded number; the hold expires after a day. `src/phone.js` ports
  `PhoneNumber::normalize/matches/variants`, and
  `test/fixtures/phone-numbers.json` — generated from the PHP — runs in both
  suites (`PhoneNumberParityTest`). The control port serves `outbox`,
  `outbox/ack`, `triage` and `exclude`. Nothing drains the outbox yet: that is
  2b, with the writer and the screen.
- *Built 2026-10-30, Laravel's half (2b).* `ResolveWhatsAppCustomer` is
  extracted from `RecordWhatsAppEvent::customer()` with its reasoning, the
  seller now an explicit argument, and the webhook's 435 tests unchanged.
  `RecordLinkedDeviceMessages` answers every row (`created`, `duplicate`,
  `skipped:device_not_live|not_this_device|unresolved_lid|reserved`), keys it
  `ld:` + the stanza id (`MessageFingerprint::stanza()`), writes
  `InteractionType::WhatsApp` with `metadata.source = linked_device`, and queues
  the conversation re-read for every customer it touched; refusing by the
  moment of receipt was proven red. `linked:drain` drains each device's outbox
  after its sync and acknowledges only what is written — the test of one pass
  caught the drain's closure missing the sidecar before anything ran on the
  server. The triage screen (`#main-modal`, the seller's alone) lists the
  chats live, known customers first and numberless ones never; the card asks
  for it with its deadline. `MessageLog` leaves these rows out, and AGENTS.md
  lists the writer.
- *Built 2026-10-30, the last two pieces (2c).* "É pessoal?" on the timeline,
  offered to the seller whose AKOP ZAP wrote the rows: `MarkChatPersonal`
  excludes the number in the sidecar **first** — so a sidecar that cannot take
  it leaves everything in place (proven red with the order swapped) — then
  force-deletes those rows one model at a time; a customer left with nothing
  goes, with the AI summaries written from them, and one that is a customer
  through another door is re-read. The hourly reconciliation counts every 1:1
  `message` node where it comes off the socket and every one the handlers
  gave a state to, keyed by (sender, id); a node with no state is a
  `reconciliation_mismatch`, which `SyncLinkedDevice` reports to Flare once, as
  it does `guard_refused`. **Step 2 is complete.**

**Step 3 — media.** The sidecar downloads and decrypts (phase 0's history
code), the drain fetches the bytes into a `DownloadedMedia` — the seam the
webhook's `TranscribeWhatsAppAudio` and `StoreWhatsAppAttachment` already read
through, once each job's download is split from its processing.
- *Built 2026-10-30.* The keys never leave the sidecar. `capture.js`'s
  `mediaOf()` splits a live image, voice note or document into what Laravel is
  told (`media`: type, file name, voice or not, size) and the keys
  (`mediaKey`, `directPath`, `fileEncSha256`), stored apart under the row's
  seq **when the row is queued** — the job may ask before the drain has
  acknowledged the row. Nothing is fetched for history (the webhook does not
  fetch an import either), a video or sticker, a file over 16 MB, or a
  message inside an `ephemeralMessage` wrapper (the disappearing-chat rule).
  Laravel's ack says `media: true` for a written or duplicate row with a file,
  which keeps the keys; anything else drops them, and keys nobody came for go
  after three days. The control port serves `GET /sessions/{id}/media/{ref}`
  (decrypted bytes, base64 inside the signed JSON, so the signature covers the
  file; 404 no keys, 410 the host no longer has it, which drops the keys and
  logs `media_unavailable`) and `POST …/forget`. Laravel:
  `FetchInteractionMedia` is the download half of both jobs — Meta's two hops
  for the webhook, the sidecar for AKOP ZAP — so a file from either channel
  goes through one allowlist, one sniff and one transcription; the jobs release
  the keys once the file is processed, and a sidecar that cannot answer is a
  retry that keeps them. `RecordLinkedDeviceMessages` writes the webhook's
  metadata shape with `media.ref` where the webhook has Meta's id, and queues
  the same jobs. **Not built:** the reupload request for expired media — it is
  a `receipt` to the seller's own phone, which the exit's allowlist refuses;
  live files are fetched seconds after they arrive, so the count of
  `media_unavailable` decides whether it is worth opening.

- *Fixed 2026-10-30, after the owner's first run.* Customers were born named
  by their number: AKOP ZAP passed no name. Rows now carry the contact's push
  name — from the stanza's `notify` on their own messages, from the history's
  `pushnames` and messages — and `ResolveWhatsAppCustomer` gets it the way it
  gets the webhook's profile name, replacing a number that stands in for one.
  Still never the seller's address book, which no linked device receives. The
  pairing history went back years on an old phone ("há 5 anos" at the top of
  "Aguardando você"); messages older than 180 days — Coexistence's import
  window — are neither offered in the triage nor written. `linked:status` prints
  each device's counts (`scope:kind:where it went`, with `outbox:no_number`
  apart) and `linked:drain` logs what it did not write, by state.

- *Cleared 2026-11-03.* The owner chose to start again rather than live with
  the first run: `purge_akop_zap_first_run` deletes every row AKOP ZAP wrote
  (files through MediaLibrary) and hard-deletes every customer born only from
  them, so their automatic tasks, negócios and AI summaries go too. A customer
  is kept at the first sign of anybody else — another channel's message, a task
  that is not automatic, a company, an e-mail, notes, a confirmed deal value.
  Then the owner unlinks and pairs again.

**Step 4 — what the soft launch needs.** Decrypt-failure markers and late
decryption, the breaker, revoke and edit with the sender rule, coverage
intervals for the silence alert, the canary, the upstream watch — the draft's
sections as written.

- *Built 2026-11-03, the first half (4a).* A 1:1 message that does not
  decrypt waits as a stub (`capture.failed()`); a retry that decrypts within
  ten minutes removes it, and past that the next outbox read turns it into a
  `undecryptable` row with the marker text. A later decryption reaches Laravel
  under the same key and `RecordLinkedDeviceMessages` fills the marker in,
  in place (`updated`, `metadata.late_decrypt_at`). Revokes and edits reach
  Laravel as rows naming their `target`; `ApplyLinkedDeviceChange` finds the
  target by the key it was written under — customer, direction, stanza id —
  so only the original's sender can change it (`skipped:revoke_not_sender`,
  `skipped:edit_not_sender` otherwise), and never creates a customer. A
  revoke clears the words, the file and a voice note's transcript, keeps the
  row, its time and its key, and a queued media job does nothing for it. A
  revoke that arrives first is remembered for seven days, and an original
  from the same sender lands already deleted. Every change re-reads the
  conversation, as a new message does. The breaker, the coverage intervals,
  the canary and the upstream watch are 4b.
- *Built 2026-11-03, the second half (4b).* **The breaker** (`breaker.js`)
  counts 1:1 messages, not attempts — a message retried five times is one
  failure, one a retry decrypted is none — and trips at five in ten minutes or
  above 20% of at least twenty in an hour. Group and Status failures never
  reach it; the 487 NACK does, because our receiver reports that failure
  before NACKing it. Tripping ends the socket (never an unlink), leaves the
  session `degraded` with `breaker_open` in its trail, which reaches Flare as
  a `LinkedDeviceAlarm`; it does not reconnect, and `linked:resume {user}` is
  how a person brings it back after reading the trail. The reconnect storm
  (more than ten an hour) was already the lifecycle's. **The upstream watch**
  is `akop:protocol-upstream --mail`, Mondays at 08:30: GitHub's compare of
  `akop.direct.upstream.pinned` against the branch, filtered to the
  files our client was read from, plus releases since; mailed to the ops inbox
  only when something changed, every week until the pin moves. On its first
  run the pin was still the tip of `master`. **Coverage intervals are not
  built, on purpose:** the silence alert that would read them does not exist
  yet (`silence-alert.md`), and the device's trail already holds every
  `connected`, `disconnected` and `breaker_open` with its time — the alert
  derives its intervals from that when it is built. **The canary** rides on the
  assistant's own notices instead of a send of its own (see "Watching
  upstream, and the canary").

#### Measured while phase 1 runs

- How often a message arrives `unavailable` (one in phase 0's first session);
  recovering it is a placeholder resend, the one peer `message` worth opening
  if the count is high.
- Memory and event-loop time per session, with more than one in the process.
- Stanza-id equality live and in history (`ids.both`, still 0: no message has
  yet arrived while a history was syncing).
- Whether staying silent to `ib dirty`, `server_sync` and `privacy_token` shows
  on the wire, as disconnects, refusals or a drop in what arrives.

## Decisions taken by the owner

All on 2026-10-27:

1. **Messages deleted for everyone are honoured.** See
   [Deleted for everyone](#deleted-for-everyone).
2. **Disappearing-mode chats**: text and markers captured, media never, and the
   decision screen says so for that chat.
3. **History comes first; the label says AKOP Pro only if that costs nothing.**
   The name the phone shows and the history the client asks for come from the
   same `browser` tuple. The phone's label is `os: browser[0]`
   (`validate-connection.ts:111`), and `"${browser[1]} (${browser[0]})"` when
   pairing by code (`socket.ts:814`). The desktop sub-platform, the one that asks
   for full history, is sent only for `Mac OS`/`Windows` + `Desktop`
   (`validate-connection.ts:43-53`). Phase 0 pairs once each way and compares
   what arrives:
   - **No loss with "AKOP Pro"** → the label is AKOP Pro.
   - **Loss** → the desktop tuple, and transparency moves to our side: the
     pairing screen and the status card say exactly how the device appears
     under *Aparelhos conectados* and when it was linked, so the seller can
     always tell which entry is ours and remove it.
   - **Measured 2026-10-29: neither.** The server refuses "AKOP Pro" in the
     tuple when pairing by code, and refuses the desktop tuple at the
     handshake. The tuple is `Mac OS / Chrome`, shown as "Google Chrome
     (macOS)", with 90 days of history, and transparency is on our side as
     above.
4. **New chats are decided on a screen in the app**, with a count on the home
   card.

On 2026-10-29:

5. **Business app numbers are read too; each connected number says who reads
   it.** The owner's own number turned out to be a Business app number, and
   refusing it at pairing was not what the product needed. Instead, every
   connected number carries a flag — **Coexistence** or **AKOP ZAP** (the
   owner's codename for this channel) — and a number is read by exactly one of
   them. Coexistence wins wherever both could, as above.
6. **This channel writes `InteractionType::WhatsApp`.** Its rows are messages a
   customer or a seller actually sent, which is what the type means; AKOP ZAP
   becomes the third writer beside the webhook and our own sender, under the
   same two rules AGENTS.md states for every writer of an `Interaction`.

## Not done on purpose

- No sending, of any kind, through this channel. See
  [Read-only by construction](#read-only-by-construction).
- No number read by both channels: Coexistence wins and pauses this one.
- No WAHA, and no Baileys as a running dependency. WAHA wraps Baileys behind a
  REST API we do not need, and its multi-session support is paid; Baileys itself
  pulls in `whatsapp-rust-bridge`, an unattested WASM blob that sees all
  decrypted content. Both are read as references only.
- No third-party WhatsApp client code in the process. The client is ours, on
  general-purpose crypto libraries. The reference is consulted as source, never
  imported. (This reverses an earlier draft of this spec, which built on Baileys
  as a library; the owner ruled that out on 2026-10-27.)
- No restoring Signal state from a backup.
- No automatic consent for a chat whose number is already a customer.
- No WhatsApp Web extension beside it: that channel was removed on 2026-10-28,
  and this one is designed to stand alone.
