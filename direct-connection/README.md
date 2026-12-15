# The direct connection — the linked-device client

This is how the direct connection is built: our own WhatsApp linked-device client, and the way
every new number connects to AKOP Pro. How to install, run and deploy it is in the
main README, under "The direct connection (the linked-device sidecar)". This file is the
design, and it describes what runs. What was designed and not built is listed
apart, in [Designed, not built](#designed-not-built).

It was built in two phases. Phase 0 (2026-10-29) was a spike on the owner's
number. Phase 1 ran from 2026-10-30 to 2026-11-04 in steps 1a to 4b: the
service, the screens, the triage and writer, media, failures and brakes. After
that the channel was opened to every account, and QR pairing was added. The
design document it was built from was closed into this file on 2026-11-05.

Protocol behaviour cites the reference it was read from, as `file:line`. The
client was written against `baileys@7.0.0-rc14` at commit `81345be`, and a bare
`src/…` citation names that commit. It was last checked against the reference
at `5224ba5` (after `v7.2.2`), by then a monorepo, and a citation under
`packages/…` names that one. That is a citation, never an import: no Baileys
code runs here.

## Why

A session held on our server is linked to the seller's phone the way WhatsApp
Web is, and keeps receiving while every screen the seller owns is off. Since
2026-11-28 it is how every new number connects, a WhatsApp Business app and a
regular WhatsApp the same way (owner's decision, recorded in
[`../docs-and-specs/done/direct-connection-for-every-number.md`](../docs-and-specs/done/direct-connection-for-every-number.md)):
Meta's Embedded Signup asked for a Facebook login, and sellers gave up there.

That makes a stop of this channel a stop of every new connection. The setup flow
reads it (`FleetState`, fed by `direct:drain` from `GET /fleet`) and says the
connection is paused rather than offering a pairing the sidecar would refuse; a
fleet stop is mailed to staff once, and `php artisan direct:resume-fleet` clears
it.

**A number is read by one channel, never both.** Every connected number is
flagged **Coexistence** or **The direct connection** (the number list, the profile).
Coexistence is official, carries receipts and can reply, so where both could
read a number it wins: a `whatsapp_numbers` row for the number pauses the
device. The check runs inside the organization only (decision E). Across
organizations it would need another `SECURITY DEFINER` function, for a case
this product does not have: a seller's handset being another organization's
WABA number.

## The risk, stated once

A linked-device client that is not WhatsApp's own is against WhatsApp's terms,
and the number at stake is the one the seller sells from.

- **What lowers it.** Bans are mostly triggered by sending. This client never
  sends a message, never marks one read and never shows the seller online.
- **What does not.** It is still an unofficial client, and nobody publishes a
  ban rate for one that only reads. We do not claim it is safe, only that it is
  the lowest-risk shape this approach has.
- **What a fleet adds.** Every session connects from the same server, so the
  same IP and the same client fingerprint, and one detection can reach every
  seller at once. That is why one ban signal stops the whole fleet (see
  [Session lifecycle](#session-lifecycle)). It is also why the fingerprint is
  Brazilian (`BR` in the client payload, not the reference's default `US`).
- **What is ours to prevent.** Retry storms, reconnect loops, re-pairing churn
  and prekey churn look anomalous on the wire, and they come from bugs in our
  state handling. Most of this file is about not having them, and about
  stopping when we do.

The conditions the owner accepted it under (2026-10-27), not negotiable here:

1. Read-only **by construction** ([Read-only by construction](#read-only-by-construction)).
2. Any number Coexistence is not reading, each flagged with its channel
   (decision 5, which replaced "the regular WhatsApp only").
3. The seller links **their own login handset**, after the risk in plain words,
   and the acknowledgement is recorded.
4. The seller can see the link on their phone and end it from there, and the
   product notices.
5. Every message that reaches us ends in a recorded state, including the ones
   that fail.

## Principles

- **Our own client, no third-party WhatsApp code.** One runtime dependency,
  `protobufjs` (with its own one, `long`). Everything else is `node:crypto`,
  `node:sqlite` and code of ours. The most sensitive thing the product holds is
  a credential that can read and send as the seller, and the smaller and more
  auditable the code touching decrypted content, the better. The bundled WASM
  blob a WhatsApp client library pulls in (`whatsapp-rust-bridge`, which
  decrypts everything) is exactly what we will not run.
- **The wire looks like WhatsApp Web.** We filter in our own code afterwards;
  we never make the client behave differently from a normal one to save
  ourselves work. That is why groups are received and dropped in the handler,
  not refused on the wire.
- **The server enforces, the sidecar filters.** The sidecar decides what reaches
  the outbox. Laravel still refuses a message for a device that is not live, or
  from a socket whose own number does not match.
- **Every message ends in a recorded state** (see
  [Terminal states](#terminal-states)).
- **Signal state is never restored from a backup on purpose.** On loss, the
  seller pairs again.
- **Read the reference before writing each piece.** Every protocol behaviour is
  read there first, so it matches what the server expects, then written against
  recorded fixtures from our own client.

## Architecture

```
seller's phone ──► WhatsApp servers ──► sidecar (Node, our client, user <direct-user>)
                                          │  one socket per seller, in one process
                                          │  one transport exit (send allowlist)
                                          │  encrypted store + outbox (SQLite)
                                          ▼
                              loopback control port 127.0.0.1:18450 (HMAC both ways)
                                          ▲
                                          │  pulled by direct:drain (www-data)
                              Laravel: Tenancy::runFor(organization) → writer
```

- **The sidecar** is one Node process (`src/service/main.js`), run by supervisor
  as `akop-pro-direct` under its own OS user. It holds every session, each in
  `<direct-dir>/sessions/<linked_device_id>/` with its own store and key.
- **Laravel pulls; the sidecar never calls Laravel** (decision B). A
  long-running `direct:drain` (supervisor, `akop-pro-direct-drain`, `www-data`)
  asks the control port for outbox rows, writes them, and acknowledges each with
  its terminal state. No Laravel route exists for the most exposed process on
  the box to call, `<direct-user>`'s egress stays proxy-only, and Laravel being
  down only means the outbox waits. The costs, accepted:
  - `www-data` reaches the sidecar's port, so the firewall's `<direct-user>`
    REJECT has an `ESTABLISHED,RELATED` accept ahead of it;
  - the HMAC key exists twice, in Laravel's encrypted environment
    (`AKOP_DIRECT_CONTROL_KEY`) and in `<direct-dir>/control.key`
    (`0640 root:<direct-user>`). Rotating it means replacing both and restarting
    both programs;
  - `direct:drain` is a background process with a `Pulse` of its own
    (`LinkedDevicePulse`), beating only on a pass the sidecar answered.
- **The control port** (`src/service/control.js`) signs every request and every
  answer (timestamp within 60 s, nonce not reused). `App\Support\LinkedDevice\Sidecar`
  verifies each answer's signature before believing it. Routes cover `pair`,
  `status`, `unlink`, `pause`, `resume`, `outbox` and its `ack`, `triage`,
  `exclude`, `media`, and the fleet stop.
- **The tenant comes from Laravel, and the number proves the session.** Laravel
  knows each device's `organization_id`, `user_id` and id, and the drain enters
  `Tenancy::runFor()` and loads the device under RLS. That does not prove the
  messages belong to it: a bug inside a tenant-blind process could hand seller
  A's messages to seller B's device. So every outbox row is stamped **at receive
  time, from the socket that received it**, with that session's own number
  (`received_by`). Laravel matches it against the device's `phone` with
  `PhoneNumber::matches` and refuses a mismatch.
- **Refusals that cannot be trusted to a tenant are reported, not stored.** A
  device that does not resolve, or a number that does not match, goes to
  `report()` with ids only. Writing it into the claimed tenant's trail would put
  evidence of a cross-tenant bug where the wrong tenant reads it.

## What the protocol requires, read from the reference

| Behaviour | Reference | What our client does |
|---|---|---|
| Pair by QR | the `qr` ref from the Noise handshake | QR, rendered by Laravel |
| Pair from the phone | the pairing-code request (`socket.ts:764`) | An 8-character code typed under *Aparelhos conectados → Conectar com número de telefone*, bound to the login handset |
| Restart after pairing | `pair-success` (`socket.ts:914`) → 515 | Reconnect with the new creds. Normal |
| A message that did not decrypt | retry receipts, cap 5, session re-creation (`messages-recv.ts:574-720`) | The same; see [Decryption failures](#decryption-failures) |
| Prekeys | upload on connect, refill on `PreKeyLow` (`messages-recv.ts:723-781`); WhatsApp Web's batch of 812 (`packages/baileys/src/Socket/socket.ts`) | A full batch at login when the server holds five or fewer, and on every `<count>` notification without reading the number. Keys generated and not uploaded are reused; one upload in flight at a time |
| JID ↔ LID | the mapping store (`Signal/lid-mapping.ts`), `_alt` on a key | From what the protocol carries: the history's mappings and each envelope's `*_pn`/`*_lid` |
| History at pairing | the history-sync notification | Held for the triage; see [Consent](#consent-triage-at-pairing-automatic-after) |
| Missed while offline | the offline batch (`socket.ts:1006-1047`); WhatsApp Web asks again per batch (`packages/baileys/src/Socket/socket.ts`) | Asked for 100 at a time, the next batch once the last stops arriving, until the end marker. The server holds the rest, live messages included, until it is asked |
| Disconnect reasons | the stream-error codes, in WhatsApp Web's order (`packages/baileys/src/Utils/generics.ts`, `getErrorCodeFromStreamError`) | A `<conflict>` decides first: `replaced` is 440, any other type 401. Then the code, with 516 read as 401. Neither is 408. Mapped in [Session lifecycle](#session-lifecycle) |
| Server certificate | the chain in the Noise hello (`packages/baileys/src/Utils/noise-handler.ts`) | The intermediate issued and signed by WhatsApp's root, the leaf issued and signed by the intermediate, and the leaf's key the server's static key. A leaf with no key is refused |
| A contact's status | a top-level `<status>` stanza, shaped like a message to `status@broadcast` (`packages/baileys/src/Socket/messages-recv.ts`) | Taken through the message path and answered with a receipt marked `class="status"`. Unanswered, it holds the backlog and every live message behind it, and the server ends the stream |
| Keep-alive | a `w:p` ping every 30 s | Any answer, an error one included, proves the line; none within 35 s ends it as 408, as does 35 s with no frame at all |

**Where our client differs from a naive port, on purpose:**

- **Never shown online.** Presence `unavailable` only, once a push name is
  known. The reference defaults to `markOnlineOnConnect: true` (`chats.ts:1379`).
- **Brazilian fingerprint**: `BR`, `pt` (`validate-connection.ts:34`).
- **Groups are received, not refused.** Refusing a JID NACKs the message
  (`messages-recv.ts:1984-1985`), which the official client never does.
- **The device label is "Google Chrome (macOS)"** (decision 3). The browser
  tuple both names the device on the phone and decides how much history is
  offered (`validate-connection.ts:43-53`, `:111`). Measured on 2026-10-29: a
  tuple naming AKOP Pro is refused at `companion_hello` when pairing by code,
  and the desktop tuple is refused at the handshake. `Mac OS / Chrome` is
  accepted and gives 90 days of `RECENT` history, and `requireFullSync` adds
  nothing to it. Transparency is therefore on our side: the pairing card and the
  status card say *"aparece como Google Chrome (macOS) em Aparelhos
  conectados"*.
- **The client revision is refreshed** before every connect and every six hours,
  since it changed three times in one afternoon. An outdated revision (405)
  refreshes once and connects once; a second refusal is `degraded`.
- **A retry receipt never makes us re-send.** The reference relays a `fromMe`
  message back from a cache (`messages-recv.ts:1521-1531`). Our client has no
  send path, so it answers the receipt and resends nothing.
- **Stop, do not retry, when the server closes without having answered.**

## Read-only by construction

The client has **no function that sends a chat message**: no `sendMessage`, no
relay path, no encrypt function in the Signal layer. Nothing is disabled,
because the capability was never built. What the protocol requires it to send
goes through **one exit** (`src/transport.js`), and that exit is an
**allowlist**. Anything not on it throws and records `guard_refused`, which
reaches Laravel's log once.

| Stanza | Allowed |
|---|---|
| `message` | **None**, not even to the seller's own phone. That is why placeholder resends, on-demand history and media reupload are not done |
| `receipt` | Reader types only: delivery (`inactive`), `sender`, `peer_msg`, `hist_sync`, `retry`, `server-error`. Never `read` |
| `ack` | Yes. A 487 NACK ("key used already or never filled", `messages-recv.ts:1629-1631`) is counted here for the breaker, since no inbound listener sees it |
| `presence` | `unavailable` only. No `chatstate` |
| `call` | Never. Rejecting a call is a send |
| `ib` | The offline batch and session reports |
| `iq get` | All |
| `iq set` | Reader namespaces only, inspected by content: `encrypt` (prekeys), `passive`, `md` (pairing and our own unlink), the dirty-bit clear, an app-state `<sync>` fetch with no `<patch>`, a `privacy` set carrying only `<tokens>`. Everything else is refused |

A contract test (`test/contract.test.js`) asserts there is no message-send call
and no second exit, that nothing writes to the socket directly, that nothing
logs out on its own and the unlink is built in one place, and that the client is
never shown online. The allowlist is also tested against a whole recorded session
(pairing, offline catch-up, history), which must pass with zero refusals.
Phase 0's live sessions did.

**What still goes out, because the protocol requires it:** message acks and
`inactive` receipts, retry receipts, prekey uploads and presence `unavailable`.
None of these is visible as reading. Measured: with the seller's phone in
airplane mode, a contact whose message reached us saw **one tick**, so our
delivery receipt does not reveal the client.

## Session lifecycle

`whatsapp_linked_devices` (RLS): `organization_id`, `user_id`, `phone`,
`status`, `platform`, `paired_at`, `caught_up_at`, connection timestamps and the
last disconnect code, `last_message_at`, `risk_notice_version`,
`risk_acknowledged_at`, `ended_at`, `ended_by`, `end_reason`,
`unlink_confirmed_at`, the canary's two timestamps. Credentials are never here.

| Status | Meaning |
|---|---|
| `pairing` | QR and code shown, waiting |
| `refusing` | Paired with a phone we must refuse. Everything dropped until the unlink lands, then `ended` |
| `connected` | Socket open and caught up |
| `reconnecting` | Transient drop, backing off |
| `paused` | Stopped by us with the creds kept (Coexistence took the number over) |
| `degraded` | Stopped by a brake. Somebody has to look; `direct:resume {user}` brings it back |
| `ended` | Unlinked, creds wiped. Terminal |

**Laravel decides `ended` first, and the sidecar catches up.** Two rules about
the moment, not the status:

- **A message is refused by when it was received, not by what the device is
  now.** Received after the device's `ended_at`, or after its user was trashed:
  `skipped:device_not_live`. Received while live and delivered after a pause or
  a brake: accepted. Refusing by status would turn every brake into deletion of
  messages that were consented and received.
- **`ended` is absorbing, and `refusing` has one way out, to `ended`.**
  Otherwise the `connected` events a sidecar keeps posting until it hears of an
  unlink would bring a removed seller's device back.

The disconnect table is one pure function (`src/service/lifecycle.js`):

| Reason | Code | What happens | Ends as |
|---|---|---|---|
| restart required | 515 | Reconnect now | — |
| closed, lost, timed out, unavailable | 428, 408, 503 | Back off 2 s → 5 min with jitter. 408 includes a stream error with no code and no conflict: WhatsApp ends a healthy socket that way about every 50 minutes | `reconnecting` |
| bad session | 500 | **Transient, not a wipe**: the server's own internal error, or a frame we could not read. WhatsApp Web reconnects and keeps the creds. Three in a row after good reconnects: `degraded` | `reconnecting` |
| logged out | 401 | Ours, if we asked; otherwise the seller unlinked from the phone, or WhatsApp did. Also a `<conflict>` stream error of any type but `replaced`, and code 516. Creds wiped | `ended` |
| forbidden | 403 | A possible ban. **Fleet stop**: every other session closed with creds kept and set `degraded`, pairing refused. Only a person resumes it, and resuming reconnects staggered, never all at once from one IP | `ended` (`whatsapp`) |
| replaced | 440 | `<conflict type="replaced">`: another socket holds the same creds. Never reconnect: two clients fighting is the worst traffic there is | `degraded` |
| more than ten reconnects in an hour | — | `reconnect_storm` | `degraded` |
| anything else | — | Transient once, then `degraded` | — |

**One socket per session**, enforced in the process. Supervisor never overlaps
one program, so a 440 means a bug in our reconnect or a copy of the store
elsewhere.

**What ends a device from our side** marks it `ended` in the same transaction as
its cause, then queues `UnlinkLinkedDeviceFromPhone` after commit (tenant in
`handle()` and `failed()`, `retryUntil` a day):

- the seller disconnects on the card;
- the member is removed or moves organization (`RemoveMember::retire()`);
- the login handset changes or is unpaired (`PairSellerNumber::bind()` and
  `forget()`).

`EndLinkedDevices` is the one place that does it. **`bind()` is the case that
needs care.** It releases a number from every other account with a
query-builder `update()`, across organizations, which no model event hears.
Missed, a handset re-paired to user B would leave user A's session capturing
B's messages into A's organization, with the own-number check passing. So
`bind()` ends the released accounts' devices explicitly, each inside its own
organization, and the test drives `bind()` itself.

**The unlink is confirmed, never assumed.** The client sends
`remove-companion-device` as a request-reply. The reference turns a timeout into
a silent `undefined` (`socket.ts:170-237`), so `unlink_confirmed_at` is set by
an `iq type=result` or by a 401 after the request, and never by a non-answer.
Live, the result arrived within a second. **An unlink that is not confirmed
wipes the creds at once**, a simplification taken in step 1a, and the seller is
told to remove the device by hand. A session that is `degraded` or under a
fleet stop is not reconnected just to unlink, since that would produce the
traffic its brake stopped.

## Pairing

One action on the home's setup card (`WhatsappSetup`), and the profile.

- **Refused before anything is shown** when the account has no verified login
  handset, Coexistence reads the number, the channel is off
  (`AKOP_DIRECT_ENABLED=false`, the kill switch), the fleet is stopped, or a
  support visit is in progress: `GuardSupportSession` refuses
  `profile.linked-device.*` throughout a visit, because staff never link a
  seller's WhatsApp.
- **The notice is accepted by pressing Connect.** The card shows
  `RiskNotice`'s paragraphs beside the one button, with no checkbox. The
  server records `risk_acknowledged_at` and `risk_notice_version`, a hash of
  the words, so a change of wording is a new version. Fields the browser sends
  about method, number or acknowledgement are ignored.
- **QR and code together, on one session** (since 2026-11-04). The card asks
  for `method: both`. The first QR comes back at once, and polling supplies
  the QR and the code as each becomes available. A QR lasts 60 s at first and
  20 s after; the code and the session at most three minutes. The phone's code
  handshake replaces the ADV secret, so it withdraws the QR. Before that, the
  server can retire the secret the QR carries (`companion_reg_refresh`): a new
  one is drawn and the same ref is shown again under it, so a scan still links.
  Only the code handshake's `primary_hello` stage is answered. Credentials live
  only in session memory, never in the fleet status or the trail, and every
  answer is `no-store`. The QR carries the four raw registration fields
  (`ref,noisePublic,identityPublic,advSecret`) in the established scanner
  format. An earlier deep-link envelope made an iPhone scan fail.
- **At `pair-success` the link already exists on the phone**, so refusal can
  only come before anything is kept. The account's number must be the login
  handset: by construction with a code, and checked against the authenticated
  identity with a QR, ninth-digit variants included. A wrong phone goes
  `refusing`: the 515 reconnect happens because the unlink needs a socket,
  everything on it is dropped unread, then the unlink and the wipe.
- **The account kind is recorded, not refused.** A `biz` node, read from the
  raw stanza, marks a Business app number (`platform = smbi`). A personal
  iPhone sends `iphone` and no `biz`.
- WhatsApp allows four linked devices, and a fifth fails on the phone.

## Consent: triage at pairing, automatic after

Decision A, shape 4. It replaced the draft's per-chat allowlist, because
phase 0 showed the history of every chat arrives within seconds of pairing, and
filling a chat later needs a peer `message` the exit refuses. Leads waiting for
a manual yes would also be the tracking the auto-CRM pivot removed.

- **At pairing, the sidecar holds the history and asks.** Every 1:1 chat the
  history brings is held encrypted in that session's store, never in Postgres,
  and listed for the seller with push name, number, last activity and count.
  Messages older than 180 days (Coexistence's import window) are neither offered
  nor written. Known customers come first; numberless chats are never listed.
- **The seller unticks the personal chats and submits once.** Kept chats are
  written with their history. An unticked chat's number is kept as an HMAC of
  every spelling, under the session's key, which is enough to drop it from then
  on and nothing more. It is not anonymization: Brazilian mobile numbers are few
  enough to enumerate for whoever holds the key, so it is protected like the
  rest of the store.
- **While the triage is open, a held chat's live messages wait with its
  history.** A chat the history did not bring is new and is written as it
  arrives.
- **Only the seller's own phone sends history.** A history notification is read
  when its author is the paired account (`historyNotificationOf()`) and ignored
  from anybody else: a contact on a modified client could otherwise write
  conversations between the seller and other people. What it carries inflates to
  at most 256 MB, since every seller's session shares the process.
- **The organization's "não importar" pairs without history.** Laravel sends
  `history: false` with the pair request when the organization decided not to
  import (`PairLinkedDevice::importsHistory()`); "importar" and undecided send
  true. The session keeps it in its triage state from pairing, and
  `submitTriage()` reads it from there, never from the request: the seller still
  gets the list and unticks the personal chats, and a kept chat writes only
  what arrived while the triage was open. A request that says nothing about
  history keeps it, as every session paired before this did.
- **The hold lasts 24 hours.** Unsubmitted by then, the held history is
  dropped, and every chat is written as it arrives from then on. Only the
  history goes: the live and offline messages a triaged chat held while waiting
  are written then, in the order they were said (`Capture::expireIfDue()`).
  They were held so nothing reached the CRM before the seller decided, and
  with no decision coming they are exactly what "written as it arrives" means.
  The card says so before it happens: silence must not turn an unanswered
  question into consent.
- **After pairing, every chat that starts is written**, like Coexistence.
  "É pessoal?" on the timeline (`MarkChatPersonal`) excludes the number in the
  sidecar **first**, so a sidecar that cannot take it leaves everything in place,
  then force-deletes those rows one model at a time. A customer left with
  nothing goes, with the AI summaries written from it.
- **Only the seller sees the triage**, in `#main-modal`. Laravel asks the
  sidecar for the list while rendering and never stores it.
- **Names are push names.** The history never carries the seller's address-book
  names: of 173 chats measured, none had `name`, 3 had `displayName` and 158 a
  push name. Those live in the app state, which this client does not sync.
  Rows carry the push name, and `ResolveWhatsAppCustomer` takes it the way it
  takes the webhook's profile name.
- **Number matching is one function on both sides.** `src/phone.js` ports
  `PhoneNumber::normalize/matches/variants`, and
  `test/fixtures/phone-numbers.json`, generated from the PHP, runs in both
  suites (`PhoneNumberParityTest`).

## The message path

**The receipt goes only after the row is durable.** Once a client acknowledges
a message, the server will not deliver it to that device again. The reference
receipts as it takes a message off the wire (`messages-recv.ts:1758`), before
handing it to the app (`:1775`). A port that kept that order would lose a
message on every crash in between. Our order is: decrypt, write the outbox row
in the same commit, **then** receipt. A crash before the receipt means
re-delivery, and the key turns it into a `duplicate`. Classification on that
path awaits nothing, so a crash cannot land between the decision and the row.
This was proven red by moving the receipt ahead of the commit.

**The outbox** holds one row per message to write: the receiving socket's own
number (`received_by`), the chat, the bare stanza id, direction, time, kind and
the encrypted payload. `direct:drain` pulls batches, and Laravel answers each
row. The payload is deleted at the terminal state.

**The writer** is `RecordLinkedDeviceMessages`, the third writer of
`InteractionType::WhatsApp` beside the webhook and our own sender (decision 6,
2026-10-29). Its rows carry `metadata.source = linked_device`, so `MessageLog`
leaves them out and `loggedByHand()` answers false. The customer comes from the
same `ResolveWhatsAppCustomer` the webhook uses, extracted rather than copied,
so both channels answer "who is this number" identically, colleague threads
included. Every touched customer gets the conversation re-read, as the
webhook's do.

### Terminal states

| State | Meaning |
|---|---|
| `created` | Written as an `Interaction` |
| `duplicate` | Already there: a re-delivery, a history copy, a late decryption |
| `skipped:device_not_live`, `not_this_device`, `unresolved_lid`, `reserved` | Refused by Laravel |
| `skipped:malformed`, `unwritable` | A number or a moment no column holds; a value PostgreSQL refused (SQLSTATE class 22), logged without the message |
| `skipped:revoke_not_sender`, `edit_not_sender` | A change from the wrong side; see [Deleted for everyone](#deleted-for-everyone) |
| `undecryptable` | Retries exhausted; a marker row is written |
| *(counted, not per message)* | Groups, Status and excluded chats, per hour |

**No row can hold up the ones behind it.** The sender writes most of a row, and
an exception leaves the whole batch unacknowledged, to be served again on every
pass. So NUL bytes are removed before anything is written (one in a file name is
enough for PostgreSQL to refuse the row), and a row refused for what it holds is
answered. A deadlock or an outage still throws: it says nothing about the row,
and answering it would lose the message.

`direct:status` prints each device's counts (`scope:kind:where it went`), and
`direct:drain` logs what it did not write, by state.

## Decryption failures

- **Hold, do not write.** A 1:1 message that does not decrypt waits as a stub.
  A retry that decrypts within ten minutes replaces it.
- **The retry receipt is the whole answer**, as WhatsApp Web sends it: no NACK
  after it, and the reason in its `error` (no session 1, malformed 4, too far
  ahead 6, bad MAC 7), left out for any other failure. Five asks per message;
  a spent count stays spent for the connection, so a redelivery of the same
  message is refused rather than asked about five times more.
- **Past the window** it becomes an `undecryptable` row with the marker text,
  so the seller sees there was a message and when.
- **A later decryption fills the marker in place**, under the same key
  (`metadata.late_decrypt_at`): an update, so there is never a second row.
- **The breaker** (`src/service/breaker.js`) counts **messages, not
  attempts**: one retried five times is one failure, and one a retry decrypted
  is none. It counts only failures that point at our state: pairwise failures in
  1:1 chats, plus the 487 NACK counted at the exit. It does not count
  `NO_MESSAGE_FOUND` stubs, which normal traffic produces (click-to-WhatsApp
  ads), or group and Status sender-key failures, which are routine on a new
  companion. It trips at five in ten minutes, or above 20% of at least twenty
  in an hour. **One contact counts for at most two failures**, so it takes at
  least three to trip: a contact can send unreadable messages on purpose, and a
  stopped session waits for a person. A contact past five failures in ten
  minutes is sent no more retry receipts until the window moves. The seller's
  own devices are not capped. Tripping ends the socket (never an unlink) and leaves the session
  `degraded` with `breaker_open` in its trail, which reaches Laravel's log as a
  `LinkedDeviceAlarm`. It does not reconnect: a session failing in a loop is
  the traffic we promised not to produce. `direct:resume {user}` brings it back
  after somebody reads the trail.
- **The likely causes are ours**, each with a guard: two sockets on the same
  creds (one socket per session, creds never leave the OS user); a key write
  lost on a crash (every write in one SQLite transaction); creds written apart
  from keys (one atomic, synchronous unit per step, and a failed commit stops
  the session rather than run on memory the disk does not have).

## History

- **At pairing**, `RECENT` brings 90 days, held for the triage. Measured live:
  385 chats in the bootstrap, then about 7,000 to 11,000 messages in two or
  three chunks, every LID-only chat mapped to a number by the chunks
  themselves on the personal account.
- **Decoding does not threaten the keep-alive** at this size: the largest
  chunk (1.5 MB, 5,000 messages) decoded in 17 ms on a laptop and 68 ms on the
  server. The time is in the download.
- **No history afterwards.** On-demand history would be a peer `message`,
  which the exit refuses.

## Media

The keys never leave the sidecar. For a live image, voice note or document,
`capture.js`'s `mediaOf()` splits what Laravel is told (type, file name, voice
or not, size) from the keys (`mediaKey`, `directPath`, `fileEncSha256`), which
are stored apart **when the row is queued**, since the job may ask before the
drain acknowledged the row. Laravel's ack says `media: true` for a row with a
file it wants, which keeps the keys; anything else drops them, and keys nobody
came for go after three days.

`FetchInteractionMedia` is the download half of the webhook's own jobs: Meta's
two hops for the webhook, the control port for the direct connection
(`GET /sessions/{id}/media/{ref}`, decrypted bytes inside the signed JSON).
So a file from either channel goes through one allowlist, one sniff and one
transcription. A 404 means no keys; a 410 means the host no longer has the file,
which drops the keys and logs `media_unavailable`.

**The sender writes `directPath`, and never chooses the host.** `mediaUrl()`
accepts only a path on WhatsApp's media host: pasted after the host name,
`@evil.example/x` would be another server. The egress proxy refuses other hosts
too, where there is one. An answer has two minutes to finish.

Nothing is fetched for history (the webhook does not fetch an import either),
for a video or sticker, for a file over 16 MB, or inside an
`ephemeralMessage` wrapper. That last one is the disappearing-chat rule:
text and markers are captured, media never.

## Message kinds

| Kind | Decision |
|---|---|
| Text, image, audio, document | Captured, with the webhook's markers and captions |
| Video, sticker, location, contact | Marker |
| View-once | Marker. A companion never receives the content |
| Disappearing-mode chats | Text and markers; media never |
| Edited | The same sender rule as a revoke. The row gets the new text in place, with `metadata.edited_at`, and keeps its key |
| Deleted for everyone | Honoured, below |
| Reactions, polls, protocol messages | Ignored, counted |
| A business's template (`templateMessage`, `interactiveMessage`, `buttonsMessage`, `highlyStructuredMessage`) | Passed on live with no text, only so the assistant's notice answers [the canary](#watching-upstream-and-the-canary); Laravel drops every other one (`skipped:template`). Never in the pairing history |
| Calls | Ignored, never rejected: rejecting is a send |
| Groups, Status, broadcast, newsletters | Received and decrypted as the official client would, dropped in the handler, counted per hour, never written. A status arrives as a `<status>` stanza or a message to `status@broadcast`, and either way gets its receipt |

### Deleted for everyone

Decided by the owner on 2026-10-27: the sender's command stands. The protocol
delivers a revoke as an update on the target id with **no** proof the revoker
sent the original (`process-message.ts:443-452`). So:

- **Only the original sender can revoke.** `ApplyLinkedDeviceChange` finds the
  target by the key it was written under (customer, direction, stanza id), never
  by the id alone, and the revoker's side must match the row's direction.
  Otherwise it is `skipped:revoke_not_sender`, and an edit from the wrong side
  is `skipped:edit_not_sender`. Without this, a contact on a modified client
  could erase the seller's own promise from the CRM. A change never creates a
  customer.
- A revoke clears the words, the file and a voice note's transcript, and keeps
  the row, its time and its key, so the timeline still shows something was said
  and when. A queued media job does nothing for it.
- **A revoke that arrives before its original** is remembered for seven days,
  and the original lands already deleted.
- Every change re-reads the conversation, as a new message does, so the next
  summary no longer draws on the deleted text. A summary already generated
  while it was readable cannot be undone.

## One key: the stanza id

A message reaches the sidecar more than once in ordinary operation: a
re-delivery after a crash before the receipt, a history copy, a retry that
finally decrypts. Every copy carries the same stanza id, so that is the key,
for every kind, text included:

- `metadata.wa_stanza_id` holds the bare id. It is never called `wa_id`, which
  Meta uses for a phone number;
- `dedup_key` is `ld:` + a hash of customer, direction and stanza id
  (`MessageFingerprint::stanza()`), under the existing partial unique index,
  inserted inside a savepoint because a violation aborts a Postgres transaction;
- **a duplicate upgrades a marker**: when the key holds the "não pôde ser lida"
  placeholder and the arriving copy has content, the row is updated in place;
- **the body is never part of the key.** A content hash would be a guessable
  fingerprint of a short text, which matters the day it is deleted for everyone.

## Storage and secrets

- **Auth state** (creds plus Signal keys) lets whoever holds it read and *send*
  as the seller, and it is the most sensitive thing the product holds. It lives
  in the sidecar's SQLite, outside the release and outside `storage/`, mode
  `0700`, owned by `<direct-user>`; not `www-data`, not PHP. Each value is sealed
  with AES-256-GCM to its slot, under a key readable only by `<direct-user>` and
  never in Laravel's environment. An encrypted `.env` is decrypted to plaintext
  on the same disk, which would put the key next to the data. One process
  holding send-capable creds for every seller is accepted at this scale, and is
  why the exit and the separate OS user exist. Wiped on `ended`.
- **A rolled-back store recovers, and is still never restored on purpose.** The
  server's backups are whole-disk images. Measured on 2026-10-30: a store
  snapshotted, run forward, then restored decrypted everything with zero
  failures and zero retries. Since we never send, no remote ever ratchets, and
  an older receiving chain only has to skip forward. So no generation counter
  was built. What is left is covered by retries and the breaker: a sender more
  than 2,000 messages past the restored chain, and a prekey uploaded after the
  image that a new sender then used. The rule stays: nobody copies or restores a
  store on purpose; on loss, pair again.
- **Logs.** JIDs turn up wherever a stanza or an error context is logged, and
  the reference logs them freely. The serializer (`src/log.js`) is an
  allowlist: level, message, error message, code, device id and our counters.
  Anything else is dropped, and any remaining value matching `@s.whatsapp.net`,
  `@lid`, `@g.us` or a run of ten or more digits is masked. Uncaught errors go
  through the same logger, then the process exits for supervisor to restart. A
  test runs the production logger over fixture errors and asserts that no
  message text and no JID survive.
- **Supply chain.** One runtime dependency, pinned exactly, installed with
  `npm ci --ignore-scripts` from the committed lockfile. Install scripts and
  native components are read before the first install and on every bump, and
  provenance is checked with `npm audit signatures`. There is no
  WhatsApp-specific package in the tree, and a test asserts the dependency
  allowlist.

## Process and deploy

- `[program:akop-pro-direct]` and `[program:akop-pro-direct-drain]` in
  `deploy/supervisor/akop-pro-direct.conf`, **outside `[group:akop-pro]`**: a
  Laravel deploy must not reconnect every seller. The sidecar restarts only when
  `direct-connection/` changes (`envoy run deploy --direct`, the owner's).
- **On SIGTERM** the service closes the control port and ends every socket.
  **It never logs out**: a shutdown that logged out would unlink every seller.
  The contract test pins this.
- The egress proxy (WhatsApp hosts only) is the process's only
  way out. Live on the server, the kernel log showed zero deny lines.

## Traceability

The question it answers: for any seller, at any time, what did we receive, what
did we write, what did we fail to write and why, without reading any message's
content.

- **`whatsapp_linked_device_events`** (RLS, append-only): pairing, connection,
  pauses, brakes, ends, unlink confirmations, and the hourly counts.
- **The hourly reconciliation** counts every 1:1 `message` node where it comes
  off the socket, before any routing, deduplicated by (sender, id), and every
  one the handlers gave a state to. A node with no state is a
  `reconciliation_mismatch`, which `SyncLinkedDevice` logs as an error once, as
  it does `guard_refused`.
  The hour belongs to the session, not to a connection: WhatsApp closes a
  healthy socket every ~50 minutes, and a clock restarted on each reconnect
  never reached the hour — from 2026-11-09 to 2026-11-14 no `hourly` event was
  written at all. Only a close that ends the session stops it.
- **The seller sees** a status card: connected or not, since when, and why when
  it dropped, in their words, with the way back.
- **Staff see** `direct:status`: ids, states and counts, never a number or a
  name.
- **Alerts that exist:** the drain's pulse alerts by mail when it stops, and the
  upstream watch mails weekly when something changed. `guard_refused`,
  `reconciliation_mismatch`, `breaker_open` and a missed canary are written once
  to Laravel's log as errors, and tell nobody on their own.

## Watching upstream, and the canary

- **`akop:protocol-upstream --mail`**, Mondays at 08:30, compares
  `akop.direct.upstream.pinned` against the reference's branch on GitHub,
  filtered to the files our client was read from, plus new releases. It mails
  the ops inbox only when something changed, every week until the pin moves.
  The reference's maintainers notice a WhatsApp protocol change before we do,
  and the diff says what in *our* client to re-check. Nothing updates itself.
- **The files are compared blob by blob between the two git trees**, never
  taken from the compare's list, which GitHub cuts at 300 files: across a large
  range it names a few watched files and drops the rest, and a moved or deleted
  file is what goes missing first. A truncated tree fails the run. A watched
  path that names nothing on the branch is mailed under its own heading, since
  a path left behind by a move watches nothing and every later week would read
  as quiet. Moving the pin past a move means moving the paths with it.
- **The canary sends nothing of its own.** Every notice `NotifySeller` sends
  arms it on that seller's connected device (`canary_sent_at`). The device
  hearing the assistant's number answers it (`canary_seen_at`), and that row is
  never a customer. The notice is an approved template, so it is heard only
  because the sidecar knows the template shapes; before that it was dropped as
  an unknown kind and the canary was answered only on days the assistant also
  wrote free text. `direct:drain` logs `canary_missed` as an error once when
  fifteen minutes pass unheard. A day with nothing on the agenda sends no
  notice, tests nothing, and is not an alarm. It proves the session stays
  connected and a 1:1 message from an established sender arrives, decrypts and
  is forwarded. It does not prove the first-contact paths, LID addressing or the
  write path; the breaker, the reconciliation and the suites cover those.

## Kill switches

| Switch | Mechanism | Effect |
|---|---|---|
| Channel off | `AKOP_DIRECT_ENABLED=false` | No pairing card, pairing refused |
| Hard stop | `supervisorctl stop akop-pro-direct` | Every socket ended, creds kept. Nothing reconnects |
| Fleet stop | Set by the sidecar on a 403 | Every session `degraded`, pairing refused. Only a person clears it, and resuming is staggered |
| Per session | The seller's card, `direct:unlink`, `direct:resume` | `ended`, or back from `degraded` |

**The sidecar has no Redis access at all.** That Redis holds sessions, cache and
queue payloads (serialized PHP that `www-data` runs), and the sidecar parses
untrusted input from every contact, so it is the process that must not hold
those credentials. Its stop state lives in its own store, so a restart respects
it.

## Designed, not built

Kept so the next person does not re-derive them, and so nobody reads the
design above as covering them:

- **Gap-fill, `lossy_close` and the clean-shutdown marker.** After a crash, a
  chat's missing messages would be paged back from its next message using
  on-demand history. That is a peer `message`, which the exit refuses. Today a
  crash before the receipt is covered by re-delivery, and a crash elsewhere is
  not accounted per period.
- **Coverage intervals** (`verified`/`unverified`), which the
  [silence alert](../docs-and-specs/silence-alert.md) would read before
  calling a customer silent. Not built because nothing reads them yet. The
  trail already holds every `connected`, `disconnected` and `breaker_open`
  with its time, and the alert can derive its intervals from that.
- **Placeholder resends and media reupload.** Both are a `message` or a
  `receipt` to the seller's own phone. Measure first how often a message
  arrives `unavailable`, or a file is `media_unavailable`; if either is common,
  that one peer message is the case to open, on purpose.
- **A soft stop from the support console.** `Sidecar::stopFleet()` exists and
  nothing calls it; a fleet stop comes only from the sidecar's own ban signal.
  Clearing one is `php artisan direct:resume-fleet`.
- **Alerts on an outbox backlog, three unrequested 401s across the fleet, and a
  440**, as the draft listed them. They exist only as statuses and trail
  entries.

## Decisions taken by the owner

1. **Deleted for everyone is honoured** (2026-10-27).
2. **Disappearing-mode chats:** text and markers captured, media never
   (2026-10-27).
3. **History first; the label says AKOP Pro only if that costs nothing**
   (2026-10-27). It costs everything, so the label is "Google Chrome (macOS)"
   and transparency is on our screens.
4. **New chats are decided on a screen in the app** (2026-10-27). This became
   the triage at pairing, with everything automatic after it.
5. **Business app numbers are read too; each connected number says which
   channel reads it** (2026-10-29).
6. **This channel writes `InteractionType::WhatsApp`**, as the third writer
   (2026-10-29).

And phase 1's (2026-10-30): **A** triage at pairing, automatic after; **B**
Laravel pulls; **C** a direct-connection number is a number on the price ladder;
**D** the card is open to every account (first only the owner's); **E**
"Coexistence reads this number" is checked inside the organization only.

## Not done on purpose

- No sending of any kind through this channel.
- No number read by both channels: Coexistence wins and pauses this one.
- No WAHA, and no Baileys as a running dependency. Both are read as references
  only.
- No third-party WhatsApp client code in the process.
- No restoring Signal state from a backup.
- No WhatsApp Web extension beside it: that channel was removed on 2026-10-28.

## Still being measured

- How often a message arrives `unavailable`, and how often a file is
  `media_unavailable` (see [Designed, not built](#designed-not-built)).
- Memory and event-loop time per session, with more than one in the process.
- Whether a stanza id is the same live and inside a history chunk (`ids.both`
  in the spike's summary; still 0, because no message has arrived while a
  history was syncing).
- Whether staying silent to `ib dirty`, `server_sync` and `privacy_token` shows
  on the wire, as disconnects, refusals or a drop in what arrives.

## What building it found

Each is pinned by a test:

1. **libsignal could not read a WhatsApp first message**: every bundle needs a
   Kyber prekey, and the binary says "X3DH no longer supported". The session
   layer is ours: X3DH as responder and the receiving half of the Double
   Ratchet, with no encrypt function.
2. **`@signalapp/libsignal-client` was AGPL-3.0-only**, and so was a types
   package it pulled in. It was removed the day this was noticed. X25519 is
   `node:crypto`'s, and XEdDSA is built from `node:crypto`'s Ed25519 with no
   curve arithmetic of ours (`src/crypto.js`). 64 vectors checked against the
   library before its removal are kept as `test/fixtures/xeddsa-vectors.json`.
3. **The reference's own HKDF routes through `whatsapp-rust-bridge`.**
   `node:crypto`'s gives the same result.
4. **A sender we never answer keeps sending `pkmsg`**, naming the one-time
   prekey we spent on its first message. The session is found by its base key
   under any address the sender is known by, number or LID.
5. **protobufjs answers an absent optional field with its default**, which
   read "no one-time prekey" as "prekey 0". Presence is asked of the decoded
   object.
6. **The server sent `pair-device` twice while the first hello went
   unanswered**, and the client issued a second code. A shown code is never
   replaced, and only the code still stored when its answer arrives is shown.
7. **A close during the handshake fails it at once.** Before, the handshake's
   own timeout fired after the close had already scheduled a reconnect, and two
   loops ran.

## Live checklist

Run with the owner's number after any change to the client or to the protocol
it tracks:

| Check | Expected |
|---|---|
| Pair by code, and by QR | `connected`, then caught up |
| Pair a Business app number not on Coexistence | Paired, flagged the direct connection, `biz` recorded |
| Pair a number Coexistence already reads, or one that is not the login handset | Refused before a code or QR is shown |
| Text, image, audio, document, in and out | One row each, right direction |
| Edit and revoke, from each side | As in [Message kinds](#message-kinds) |
| Unlink from the phone | `ended` within a minute; the card says so |
| Disconnect from the app | The device is gone from the phone; `unlink_confirmed_at` set |
| Restart the sidecar | No pairing asked, no duplicate rows |
| Sidecar stopped while more than 100 messages arrive, then started | Every one recorded, and `caught_up` logged |
| A contact posts a status while connected | Nothing written, and the session stays connected past the next live message |
| Laravel deploy | The sidecar does not restart |
