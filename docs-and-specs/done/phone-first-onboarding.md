# Phone-first sign-up and sign-in

> **Delivered 2026-10-23, closed into the README 2026-11-05 (commit `fd06507`).
> A historical document:** it shows the intent and the decisions of the time.
> The current behaviour is in [`README.md`](../../README.md#one-door-the-handset)
> ("One door: the handset" and the sections after it) and in `AGENTS.md`.
> Where they disagree with this file, they win.

**Status: built — all six steps, the last on 2026-10-23, and the e-mailed invitation retired the same day.**

AKOP Pro is a layer of intelligence over what happens on WhatsApp. Every piece
of data it holds comes from a handset, yet the account still *begins* at an
e-mail address: three of the four ways in ask for one, the password is set
through a link mailed to it, and an unconfirmed one eventually switches the
assistant off. The e-mail is the key of the account, and it is the one
identifier the product does not otherwise use.

Three decisions:

1. **Every account is created from a handset.** No path creates one from an
   e-mail address.
2. **Signing in is done from the handset by default.** A password is optional,
   and having one is what the hardened mode is.
3. **E-mail is optional contact data** — recovery and notices — **and becomes
   mandatory at checkout.**

The first is mostly deletion. The second carries a real security cost and is
most of this document. The third is mostly guards.

## What already exists

- `AdvanceWhatsappOnboarding` / `CompleteWhatsappOnboarding` create a company
  (`ENTRAR`) or a team member (`ENTRAR <code>`) from a conversation, binding and
  verifying the handset on the way (`PairSellerNumber::bind()`).
- `ChallengeWhatsappLogin` is a login proved **inbound**: the screen shows a
  code, the person sends `LOGIN <code>`, the browser polls. Nothing is sent
  out, so it costs nothing. Today it is a second factor behind a password.
- `User::forWhatsappNumber()` resolves a handset to an account, verified
  handsets only, through `PhoneNumber::variants()`.
- `auth/join.blade.php` already offers *Entrar pelo WhatsApp*
  (`OrganizationInvite::whatsappUrl()`) beside its form.

What makes the e-mail the key today:

| Where | Today |
|---|---|
| `users.email` | `NOT NULL`, unique on `LOWER(email)` |
| Account creation by e-mail | `register.store` (through `RegisterAdminAccount`); `JoinController::store` (the form on `/entrar/{code}`); `members.store` (`InviteMember`, an admin typing an address) |
| `OnboardingStep` | `AwaitingName → AwaitingEmail → AwaitingBusinessNumber` |
| Sign-in | `Auth::validate(email, password)` in `LoginController` |
| Password | set only through a mailed signed link (`invitation.store`, `password.update`) or changed knowing the current one |
| `User::needsEmailConfirmation()` | past `ConfirmSignupEmail::EXPIRES_IN_DAYS` unconfirmed, `RecordAssistantEvent` stops answering the seller |
| Mail to a user | `PasswordResetLink`, `MemberInvitation`, `WhatsappSignupWelcome`, `SignupEmailConfirmation`, `WelcomeMail`, `WhatsappConnectInvitation`, `AgendaDuplicatesFound` (`$seller->email`), the token-expiry alerts (admins' addresses) |
| Display | the member list and the layout header show `$user->email` as the account's name |

## Decision 1 — every account starts at a handset

**Three doors close, one stays.**

| Door | Becomes |
|---|---|
| `register.create` / `register.store` | a page whose only action is the `wa.me` link with `ENTRAR` prefilled. `RegisterRequest`, `RegisterAdminAccount`, `WelcomeMail` and their tests are deleted |
| `/entrar/{code}` form (`JoinController::store`, `JoinOrganizationRequest`) | removed; the page keeps only *Entrar pelo WhatsApp*, which already sends `ENTRAR <code>` |
| `members.store` (`InviteMember`) | removed; the team screen leads with the join link, for the admin to share |
| `ENTRAR` / `ENTRAR <code>` on WhatsApp | **the one door** — for a number with no account. A number that already has one gets the move flow below |

Consequences, accepted:

- **An admin can no longer create a member, only invite one through the link.**
  The join link hard-codes `UserRole::Salesperson`, so making somebody an admin
  becomes a promotion after they join (`members.update`) rather than a choice at
  invitation. That is the property `OrganizationJoinLinkTest` already guards for
  the link — a bearer URL never confers authority — now true of every
  invitation.
- **The link never moves anybody by itself.** `JoinOrganization` documents why:
  a link that silently relocated a person would take their customers'
  visibility with it. That stays true — a change of organization happens only
  through the confirmed move below, never by tapping a link.
- **Pending invitations keep working.** Members created by `InviteMember` before
  this ships still hold a live signed link; `members.invitation.resend` stays
  until `User::pendingInvitation()` is empty in production, then goes with
  `SendMemberInvitation` and `MemberInvitation`.
- **`akop:setup` and `akop:superadmin` are exempt.** They create staff accounts
  from the command line, and a superadmin needs an address anyway — the domain
  is the second condition of `User::isSuperadmin()`.

**The script is one question: the name.** `AwaitingEmail` and
`AwaitingBusinessNumber` both leave the sequence, and `answerName()` completes
the sign-up (`CompleteWhatsappOnboarding::handle()`) instead of asking the next
thing. `OnboardingStep` keeps `AwaitingName` and `Completed`. The business-number
question existed only to decide whether the welcome offered a connection; with
the login handset the only line that can be connected (*The business line is the
login handset*), it separated nothing, and it is gone with its column
(`business_number_confirmed`) and `readYesNo()`. The `invalid_answers` ceiling and
the redelivery guard stay: they protect the one question that is left.

Conversations parked mid-script when this ships are **deleted** by the migration,
not translated: they hold a name at most, they go stale in six hours anyway, and
translating them would mean completing a sign-up from a migration. The person
sends `ENTRAR` again. `whatsapp_onboardings.email` is already nullable and stops
being written; it is dropped with `business_number_confirmed`.

**The completion message** stops saying "confira o e-mail e defina sua senha"
and says how to open the site: the login page, *Entrar com WhatsApp*. It also
offers the connection **to everybody**, since nothing at sign-up says whether
the line runs the Business app: *"Se este número usa o WhatsApp Business, você
pode conectá-lo ao AKOP Pro — {where}."* For a founder, *where* is
Organização → WhatsApp (the history-import decision is theirs to make and cannot
be redone); for a joiner it is the loginless link when the organization has made
that decision, and a note to ask the administrator when it has not — what
`joinedMessage()` already says, minus the condition on a yes. A link in
the reply that signs the person in was **rejected**: it is a bearer credential
in a chat thread that can be forwarded, the property the join link is pinned
never to have. The first visit costs one inbound step instead.
`WhatsappSignupWelcome` goes — there is no address to send it to.

> **Changed after it was built (2026-10-23), at the owner's request.** The
> welcome now carries a one-time sign-in link after all (`MagicLoginLink`:
> fifteen minutes, single use, GET shows a button and only the POST redeems,
> refused for an unpaired handset or the hardened mode, announced with
> `ENCERRAR`), says *AJUDA* opens the help menu, and only names the next step —
> connecting the account to the person's WhatsApp — with no connect link and no
> Organização → WhatsApp explanation. See the README, "The sign-up ends with a
> sign-in link".

**The assistant's gate is removed** — `needsEmailConfirmation()`,
`remindEmailConfirmation()` and the branch in `RecordAssistantEvent`. An
optional field must not be able to switch the product off. Sellers silenced by
it today start being answered again, which is the intent.

**As built (step 6).** The three doors are closed: `register.store`, the
`/entrar/{code}` form (`join.store`, `join.sent`) and `members.store` with its
panel are gone, along with `RegisterAdminAccount`,
`InviteMember`, `WelcomeMail` and `WhatsappSignupWelcome`. The script is the name;
the migrations delete unfinished conversations and drop `email` and
`business_number_confirmed`. Where it departs from or settles what is above:

- **"Pending" became no password *and* no handset** before the invitation was
  retired. With handset sign-in, no password alone marked every account born from
  a handset as a pending invitation — and the resend that went with the badge let
  an administrator who edited such a member's address choose their password. That
  hole dated from step 3. Production then had no member waiting on an invitation
  (`pendingInvitation()` was 0 on 2026-10-23), so the resend, `SendMemberInvitation`,
  `MemberInvitation`, the badge and the pending notion went the same day; the
  signed link and its route stay, serving `SendPasswordSetupLink`.
- **The member's address is optional on the team screen** (`UpdateMemberRequest`),
  so a member with none can be renamed or promoted; a blank field is no address,
  never an empty one, and removing an address sends the old one the change notice.
- **`JoinOrganization` takes no address** and sends nothing: both of its callers
  are the handset.
- **The landing page is unchanged.** It offers the waitlist and no sign-up link
  today, so `/register` is where both doors are named.

### One person, one organization — and how to change it

The model is flat: a person belongs to exactly one organization
(`users.organization_id`), and what decides which one is the **code** in the
`ENTRAR` message — a bare `ENTRAR` founds an organization, `ENTRAR <code>` joins
the one the code names. Three people, three outcomes:

| Who | Sends | Result |
|---|---|---|
| N1 | `ENTRAR` | founds organization N1, administrator |
| N2 | `ENTRAR` | founds organization N2, invisible to N1 (another tenant) |
| N3 | `ENTRAR <code from N1>` | joins N1 as a salesperson |

The gap: **N3 already has an account** — a test, a mistake, a bare `ENTRAR` from
the landing page. `RecordAssistantEvent` resolves the sender with
`forWhatsappNumber()` *before* it reaches onboarding, so `ENTRAR <code>` from a
known handset goes to the assistant: no join, no explanation. The door is
closed for exactly the person who needs it.

**The move.** A known sender's `ENTRAR` is read by the same anchored matcher as
today (`AdvanceWhatsappOnboarding::matches()`), ahead of the classifier, and
leads to a confirmed change of organization:

1. **A bare `ENTRAR` from a known number is not a move**, only a sentence: *"Esse
   número já tem conta no AKOP Pro, na organização {X}. Para entrar na equipe de
   outra empresa, use o link do convite."* The sender is the person it
   describes, so nothing leaks.
2. **`ENTRAR <code>`** resolves the code the way a stranger's does
   (`resolveInvite()`, the `SECURITY DEFINER` door, then a read inside the
   tenant). A dead code gets the same "convite não está mais válido" it gets
   today. A code for the organization the person is already in gets *"Você já
   faz parte da equipe da {X}."*
3. **The rule for leaving** is positive and has one sentence: *after the move,
   the old organization is either empty or still has an administrator.* So a
   salesperson may go, an administrator may go if another remains, and the only
   member may go — which is the test account, and the case this exists for.
   What is refused is the sole administrator of an organization that has other
   people in it: *"Você é a única pessoa administradora da {X}, que tem outras
   pessoas na equipe. Passe a administração para alguém antes de sair."*
   Two things are refused beside it, both about a Meta connection left with
   nobody behind it, which keeps recording customers' traffic into an
   organization nobody opens, with token alerts that reach nobody: a person who
   **owns a connected line** (their login handset *is* that line), and an
   organization that would be left **empty** while it has a connected
   `WhatsappAccount`. *"Desconecte o WhatsApp da {X} antes de trocar."*
   (When billing exists, an active subscription is the same kind of reason; that
   belongs to its spec.)
4. **A confirmation that names both sides**, because this is the one step of the
   flow that cannot be undone from the handset: *"Você já tem conta na {X}.
   Entrar na equipe da {Y} tira você de lá: o que você cadastrou na {X} fica lá,
   não vai com você, e você começa do zero na {Y}. Responda TROCAR para
   confirmar."* The pending request is held in the cache for ten minutes, keyed
   by user, one per person — a second `ENTRAR <code>` replaces it.
5. **`TROCAR`** is anchored to the whole message and recognised before the
   classifier, like `PAREAR`, `LOGIN` and `ENCERRAR`. It does something **only
   when a live pending request exists**; otherwise it is ordinary text and takes
   the ordinary path. A bare "sim" is not accepted: a security-relevant act does
   not borrow the word that confirms a draft.

**A new action, `MoveToOrganization`**, because it orchestrates two tenants and
two existing actions — it does not reimplement them:

- It consumes the pending request first with `Cache::pull()`, so a redelivered
  `TROCAR` cannot run it twice (the webhook's `wa_message_id` guard is the
  second line).
- **Join first, remove second.** Inside `Tenancy::runFor()` for the new
  organization it re-reads the invitation (a link replaced during the ten
  minutes must not still work) and calls `JoinOrganization` with the person's
  name and no address; that binds the handset to the new row, taking it from the
  old one (`PairSellerNumber::bind()`). Then, inside `Tenancy::runFor()` for the
  old organization, `RemoveMember` retires the old row. **If the second step
  fails the person has two accounts and the handset on the new one — never zero
  accounts.** The reverse order fails into a person with no way in at all.
- **`RemoveMember` needs two changes**, both small. Its last-administrator guard
  stays as it is for the team screen — a sole administrator must not be able to
  empty an organization by clicking *remover* on themselves — and gains an
  explicit, named way for the move to declare "the organization will be empty",
  which is the only caller allowed to. And its `releaseIdentity()` appends a
  suffix to `$member->email`, which breaks on a null address once the column is
  nullable; with no address there is nothing to release.

What the move carries and what it does not:

| Carried | Not carried |
|---|---|
| name, the handset | everything created in the old organization — customers, agenda, history |
| | the password and the hardened mode: the new account starts handset-only |
| | the address, which `RemoveMember` frees by rewriting the old row's; it can be added again and verified on the new account |
| | the role: a joiner is a salesperson |

The old organization is **left standing, not deleted**, with its data intact and
no members. Deleting it would turn a mistaken move into data loss on the
strength of one word typed in a chat.

Everything an old session or token held ends: the retired row is soft-deleted,
so binding drops its sessions, and a move is a trigger of the revocation lever
(Decision 2).

**Cost.** Two replies — the question and the result — as service messages from
AKOP's number, metered under their own `UsageFeature`. The prompt is throttled
per handset, because a known sender repeating `ENTRAR <code>` could otherwise
make AKOP emit billed messages on demand.

**On the web.** `/entrar/{code}` stays outside `guest`, so a signed-in person
sees it. It says *"Você já faz parte dessa equipe"* when that is true, and
otherwise shows the same *Entrar pelo WhatsApp* button — the move happens on the
handset, so the page has nothing else to do.

**As built (step 4).** `RequestOrganizationMove`, `MoveToOrganization`,
`RemoveMember::retireLastMember()`, `UsageFeature::OrganizationMove`. Where it
departs from or settles what is above:

- **Both connection refusals ship here**, including the one *The business line is
  the login handset* lists for step 5 (a person who owns a connected line), so step
  5 has nothing to add to the rule.
- **The sole-administrator refusal applies to administrators only.** A salesperson
  leaving an organization that somehow has no administrator is not making it
  worse, and is not held there.
- **`TROCAR` is recorded under the account the handset belongs to after the move.**
  The redelivery guard reads under RLS, the unique index on `wa_message_id` does
  not, and recorded under the old account a redelivered `TROCAR` missed the guard
  and broke the index.
- **A failed join changes nothing and says so**; a failed removal is reported to
  Flare and leaves two accounts, as the order intends.
- **`PairSellerNumber::bind()` takes the old account as `previousAccount`**, so a
  move is not reported as a handset changing hands between organizations.
- **Replies are capped at five an hour per account**, refusals and the bare
  `ENTRAR` sentence included.

### Telling the two doors apart

The most likely mistake is a person who was invited, found the product through
the landing page instead of the link, and founded an organization of their own.
The move makes that recoverable; it should also make it rare:

- **The landing and `register.create` name both things.** The action is *Criar a
  conta da minha empresa*, and under it: *Foi convidado para a equipe de alguém?
  Não crie uma conta nova — abra o link que a pessoa te enviou.*
- **The first reply to a bare `ENTRAR` says what it is doing**: *"Isto cria uma
  organização nova. Se você foi convidado para a equipe de alguém, use o link do
  convite no lugar."* It rides in a message that is sent anyway, so it costs
  nothing. The script's promise changes with it: `AdvanceWhatsappOnboarding::start()`
  says "em três perguntas rápidas" today, and becomes *"só preciso do seu nome"*.

### The business line is the login handset

**The number connected through Coexistence is the connecting person's login
handset, and nothing else.** One person, one number, one line. It replaces what
`ClaimNumberForSeller` assumes today ("in Coexistence they are the same phone by
definition") with something the application enforces.

Nobody types a number *into AKOP Pro* to do it, which is the simplification
being bought. Who connects what:

| Who connects | Which number | How the person is chosen |
|---|---|---|
| Any member, for themselves | their own login handset | they are signed in, or hold their signed link |
| An administrator, for a seller | that seller's login handset | picked from the **list of members** on the team screen, which shows the number about to be connected (`PhoneNumber::display()`); the action produces the seller's loginless link (`/conectar-whatsapp/{user}`) |
| An administrator, for themselves | their own login handset | the organization screen; there is no free field |

The seller still has to be the one standing at their phone: Meta's flow scans a
QR from the WhatsApp Business app on that line. Choosing the member decides
*whose* link is made, not who completes it. The link is shown for copying;
`SendSellerConnectLink` mails it today and **only** mails it, which cannot stand
once an address is optional.

**What cannot be done is prevent a different number — only refuse it.** The
number is entered inside Meta's popup, not on our screen, and Embedded Signup v3
documents no way to pre-fill or restrict the line (it can pre-fill business
details, and v3 no longer lets a partner skip screens). So AKOP Pro tells the
person which number to use, and **verifies afterwards**.

**Where the check sits is already prepared.** `ConnectWhatsappAccount::handle()`
does every read from Meta first — token, `debug_token`, the WABA ids,
`phoneNumbers()` with each `display_phone_number` — and only then
`subscribeApp()` and the transaction that writes. The check goes between those
two halves, with nothing to restructure:

- The number the popup reported must match the connecting person's login handset
  (`PhoneNumber::matches()`, so both Brazilian 9th-digit spellings pass).
- If the popup reported none, the WABA must hold a number that does.
- Otherwise it **throws before anything is kept**: no token stored, no
  `whatsapp_numbers` row, no webhook subscription, and — because
  `CompleteEmbeddedSignup` dispatches the history import only after the connect
  returns — no import. The 24-hour import window is not spent on a line that was
  never going to be ours.

**What cannot be undone from here.** Meta's documentation says a number running
on both the Cloud API and the WhatsApp Business app cannot be deregistered
through the API; the person has to disconnect it in the app. So a refused
connection leaves the line connected *at Meta* even though AKOP holds nothing of
it. The refusal says so plainly, naming both numbers — the one connected and the
one expected — and where to disconnect (in the app, under the Business Platform
settings; the exact menu wording is Meta's and is to be confirmed when building).
**To verify in the sandbox:** that no webhook reaches us for a WABA we refused to
subscribe, and that `RecordWhatsAppEvent` drops one it does not know if it does.

**Consequences, all of them in this spec's scope:**

- **`ClaimNumberForSeller::pairSeller()` is removed.** With equality enforced it
  can only repeat what sign-up already did, and the day a mismatch gets through
  by a bug it would again rewrite the login number in silence — the failure this
  rule exists to close. `ClaimNumberForSeller` keeps writing
  `whatsapp_numbers.user_id`.
- **Any number can sign in; not every number can be connected.** A person may
  sign in with a regular WhatsApp or a Business one. Whether the line can go
  through Coexistence is Meta's to decide — it needs the WhatsApp Business app on
  it — and AKOP Pro cannot tell the two apart beforehand. A regular number fails
  inside Meta's flow, and that is an accepted outcome, not a fault of the
  account: the person keeps the assistant. Nothing in AKOP Pro is written to
  detect or special-case it —
  which is also why sign-up no longer asks which kind of number this is.
- **A person who owns a connected line cannot move organization** until it is
  disconnected: the line would stay in the old organization's WABA, recording
  customers' traffic for somebody who now signs in elsewhere. This is one more
  refusal in the leaving rule of the move, beside the empty-organization one.
- **Changing the login number releases the lines the person owned**
  (`whatsapp_numbers.user_id` to null, what `RemoveMember` already does for a
  removal). The old handset's line no longer corresponds to anybody; connecting
  the new number goes through the ordinary flow.
- **A shared line is one account's.** A reception or sales-desk number used by
  several people can be connected by making it an account of its own — whoever
  sits at that phone signs in with it, and it is then that account's login
  handset. `users.whatsapp_number` is unique, so the line cannot also be
  several people's login. Nothing prevents it; it only means a shared line
  belongs to one account, not to a team.
- **Lines already connected are untouched.** The rule applies to new connections;
  a legacy line whose owner's login handset differs stays as it is until it is
  reconnected. A reconnection of an already-stored number checks only the number
  the popup reports — to be reconciled with `cheaper-reconnect.md`, which touches
  the same path.

**As built (step 5).** The check is
`ConnectWhatsappAccount::guardTheLineIsTheLoginHandset()`. Where it departs from or
settles what is above:

- **It runs on every connection**, not only when the payload says Coexistence: the
  flag comes from the browser, and every connection the product makes is one.
- **A number the popup reports but the WABA listing does not show yet is read
  directly** (`GET /{phone_number_id}`), so Meta's lag does not refuse a real line.
- **"A reconnection checks only the number the popup reports"** became: with
  nothing reported and every authorized WABA already the organization's, the
  connection is a token renewal and passes; with a number reported, that number
  is checked like any other.
- **Unpairing releases the lines too**, not only a change of number: either way the
  old line no longer corresponds to the person's handset.
- **The menu wording for disconnecting** is Meta's documented English path,
  *Settings → Account → Business Platform → Disconnect Account* (developers docs,
  *Onboard WhatsApp Business app users*), written as such in the refusal; the
  Portuguese labels of the app are not verified.
- **Ownership on creation is unchanged**: whoever connects is still the
  provisional owner of a WABA's numbers new to AKOP Pro, as before.
- **Accounts with no paired handset — legacy e-mail invitations, web sign-ups —
  pair first.** The profile card now offers pairing before the business line; it
  used to offer the line first and pair on the way through. Step 6 makes every
  account handset-born, which ends the case.

## Decision 2 — signing in from the handset

### The flow

The login page leads with **Entrar com WhatsApp**; *e-mail e senha* stays below
it.

1. The button opens an **unbound challenge**: a code naming no account, in the
   cache under the code (claimed with `Cache::add`, ten-minute TTL), its handle
   kept in the browser's session. The page shows the code and the
   `wa.me?text=LOGIN <code>` link, as `auth/whatsapp-login.blade.php` does now.
2. The person sends it. `RecordAssistantEvent` handles `LOGIN` before the
   classifier, as today, and resolves the **sender** with
   `User::forWhatsappNumber($from)`. The challenge records "answered by user N".
   First confirmation wins; an answered challenge cannot be rebound.
3. The poll sees it, signs that user in with `remember` on, and spends the
   challenge.

**The browser never names an account**, so there is no number field and nothing
to enumerate. An unregistered number gets the silence it gets today; the page
therefore says, after a minute, *"Se nada aconteceu, esse número ainda não tem
conta"* with the `ENTRAR` link — the same sentence for everybody.

**One action, two modes.** `ChallengeWhatsappLogin::issue(User)` — password
first, handset second — is untouched. The unbound mode is new beside it.

**A hardened account cannot use the unbound mode.** An account with
`wantsWhatsappTwoFactor()` answering an unbound challenge is not signed in; the
page is told to ask for e-mail and password. Without this, the button would be a
way around the factor for every account that turned it on, and the hardened mode
would be decoration.

**Sessions are long on purpose.** `SESSION_LIFETIME` is 120 minutes
(`.env.example`); without `remember` the person would be back at the phone every
two hours. Signing in costs a trip to the handset, so it should happen rarely —
and the revocation lever below is what makes a long session tolerable.

### What it gives up

The existing factor is safe because **the password identifies the account
first**, and the handset must then match *that* account. The unbound mode drops
that step, which makes it a device-code flow, with three known weaknesses:

- **Phishing by relay.** An attacker opens `/login`, gets a code, and persuades
  somebody to tap the prefilled link — "confirme seu acesso ao AKOP Pro". What
  the victim sends reads `LOGIN ABC123` and nothing else. The attacker's browser
  is now signed in as the victim.
- **Number recycling.** Carriers reassign numbers. Whoever holds a recycled one
  signs in as the previous owner. `PairSellerNumber::bind()` already moves a
  number to whoever binds it last; phone-as-identity raises what that is worth.
- **SIM swap.** The same, with a human in the middle.

None can be designed away while the handset is the only proof. What answers
them:

1. **A notice and a lever, on every handset sign-in.** One reply, inside the
   24-hour window the person has just opened: *"Novo acesso ao AKOP Pro
   confirmado agora. Não foi você? Responda ENCERRAR."* `ENCERRAR` ends every
   session (below). It is recognised before the classifier,
   like `PAREAR` and `LOGIN`, and anchored to the whole message.
   **Not `SAIR`**: `Shortcuts` already lists `sair` under
   `AssistantIntent::Stop`, so "sair" means "stop the notices" to every seller
   today, and reusing it would log people out who meant to mute.
   Cost: one service message per sign-in — `usage.whatsapp_prices.service` is
   `0.0068` now that Meta charges for them — from AKOP's own number, so AKOP is
   the payer. It goes through the metered send path under its own
   `UsageFeature`. With long sessions that is a few cents a month per seller.
   It does not prevent the relay; it ends it for a victim who reads the phone.
2. **The hardened mode.** Password plus handset, exactly as today, untouched.
   Settings describe it as what it is for — an owner with a client base worth
   stealing should turn it on — rather than as a "second factor".
3. **Throttles.** Issuing is throttled per IP. Confirming is throttled **per
   sending handset**, and falls silent past the ceiling: a guessed live code
   (30⁶ ≈ 7×10⁸) would sign the *victim's* browser into the *attacker's*
   account (login CSRF), so the limit belongs on the handset doing the guessing.

**As built (step 3).** `ChallengeWhatsappLogin::open()` beside `issue()`,
`SendAccessNotice` (`UsageFeature::AccessNotice`), `EndSessionsFromHandset`.
Where it departs from or settles what is above:

- **A code no account holds is read as unbound**, after the bound lookup: a bound
  code proves more and must never be read as the weaker kind, and a new code of
  either kind skips one live in the other.
- **`ENCERRAR` answers**, once confirming what it ended (capped at three replies an
  hour per account; the sessions end on every message). Silence there would leave
  a victim not knowing whether it worked.
- **The ceiling on answers is ten per handset per ten minutes**, for both modes.
- **The hardened mode cannot be turned on without a password**, and an account
  without one asks for the link that sets it from the profile
  (`SendPasswordSetupLink`). It is the invitation's signed link rather than the
  reset one, because the reset page is `guest` and would bounce a person already
  signed in from the handset. Settings now call it *modo protegido*.

### Revoking the other sessions

A session made by the handset ends like any other. What has no lever is ending
the person's **other** sessions — the notebook left open, or the attacker's.

Laravel's built-in lever is `AuthenticateSession`, which compares a *password
hash* and returns early when `getAuthPassword()` is empty (first condition of
its `handle()`); `Auth::logoutOtherDevices()` likewise needs a password to
rewrite. And the store cannot be asked either: `SESSION_DRIVER=redis` keys
sessions by session id, not by user. Invisible today, because every account that
signs in has a password.

**The lever: a stamp.**

- `users.sessions_revoked_at` (nullable timestamp); the login writes the time
  into the session.
- A middleware beside `AuthenticateWebSession` — same guard check, for the
  reason its docblock gives — drops a session older than the column.
  **A session with no stamp counts as old** once the column is set, or every
  session from before this shipped survives its own revocation.
- Revoking sets the column and rotates `remember_token` — what `ChangePassword`
  already performs for passwords.
- Triggers: `ENCERRAR`, a change of number, a move to another organization,
  unpairing, a change of password, and *Sair de todos os dispositivos* on the
  profile.

**As built (step 1).** `RevokeSessions`, `EndRevokedSessions` and
`StampSessionSignIn`, which stamps on the `Login` event so the "lembrar de mim"
cookie's sign-in is stamped too. Where it departs from the bullets above:

- **The column keeps microseconds.** At whole seconds a session signed in a
  fraction of a second before a revocation compares equal and survives.
- **A reset is a change of password** and pulls the lever.
- **The change of number is `PAREAR` from a different handset** (`claim()`), and
  it ends every session, the pairing browser's included — it arrives on the
  webhook, which has no browser to keep; `poll-slot.js` now follows that 401 to
  the login page instead of leaving the card waiting. Coexistence rewriting the
  login number (`ClaimNumberForSeller::pairSeller()`) is deliberately **not** a
  trigger: today it happens to an administrator connecting a line other than
  their login handset, and signing them out of the screen they connected from
  would turn a silent rewrite into a confusing one. Step 5 removes it.
- **The profile button keeps the browser pressing it**, like a password change
  does, and reads *Sair dos outros dispositivos*. Unpairing keeps it too.
  `ENCERRAR` and the move, when they exist, keep none.

The alternative was moving sessions to the `database` driver, whose table
already has `user_id` — revoking becomes one `DELETE`. Not chosen: it is a
Postgres write on most requests and a change to infrastructure that is not this
feature's to change. If the driver is revisited for its own reasons, it replaces
the stamp.

## Decision 3 — e-mail is optional, and mandatory at checkout

`users.email` becomes nullable by an incremental migration — the table is
deployed, and a migration that ran in production is never edited. The unique
index on `LOWER(email)` already admits any number of NULLs.

### Where an address is asked for

- **Never at sign-up.**
- **On the profile**, and when it buys something: turning on the hardened mode
  (it needs a password, and a password needs an inbox — below).
- **At checkout, mandatory**, through the *add and verify* flow defined here.
  Checkout itself belongs to `billing-ai-allowance.md` (not started), as does
  whether that address is the user's or the organization's — the
  recommendation is the organization's, because a fiscal document should not
  leave with a seller.

### An address counts only once it is verified

With the handset as identity, an address is something anybody holding the phone
can type. A reset link mailed to an *unverified* address would hand the
account's credential to whoever typed it. So:

- **Adding or changing an address sends a code to it** (`ConfirmSignupEmail`'s
  mechanics, renamed for what it now does; its expiry becomes a plain code TTL,
  not a deadline on the account). Until confirmed the address shows as
  *pendente* and is used for nothing.
- **Changing a verified address also mails the old one** — free, and the only
  signal the owner gets if somebody holding their phone is quietly moving
  recovery to an inbox of their own.
- **`User::mailableAddress()`** returns the address when verified and null
  otherwise. Every send to a user goes through it, except the two that must
  reach an unverified address by design: the confirmation code and the change
  notice.
- **`ForgotPasswordController`** acts on verified addresses only and keeps
  answering identically whether one matched — the enumeration rule it already
  states.

**The first password goes through the inbox too.** A handset-only account that
wants the hardened mode sets its password through the mailed reset link to a
verified address — no new way of choosing a password, so the table in
`AGENTS.md` keeps the flows it has.

**Existing accounts are grandfathered once.** A migration with a positive
criterion, `password IS NOT NULL AND email_verified_at IS NULL` → `created_at`.
A password was set either through a mailed link (a proven inbox) or through the
web sign-up (an address nobody proved, trusted by recovery since day one). The
second case is a gap this does not widen, and at soft-launch scale it is a
handful of accounts.

**As built (step 2).** `User::mailableAddress()`, `VerifyEmailAddress` (the
renamed `ConfirmSignupEmail`, code TTL 30 minutes), `EmailAddressChanged` and
`MailRecipientContractTest`. Where it departs from or settles what is above:

- **The address waits in `pending_email`** and `email` changes only when the code
  comes back. `email` is what signs in with a password and what recovery mails, so
  a typo written there would take both at once.
- **The code is answered only from inside the account.** The public
  `/confirmar-email` page went with the assistant's gate it served, and the
  WhatsApp sign-up no longer mails a code: the welcome's signed password link
  already proves that inbox (`markConfirmed()`). Without this, an administrator who
  typed their own address onto a member would receive the code and could finish
  the verification.
- **An address an administrator changes (`UpdateMember`) is left unverified**,
  and the verified one it replaced gets the change notice. Before this, editing a
  colleague's e-mail and then using *esqueci a senha* was an administrator
  choosing somebody else's password.
- **The change notice goes at confirmation**, when recovery actually moves, not
  at the request — asking repeatedly would otherwise mail the old inbox each time.
- **The excused list has five sends, not two**, until step 6: the two invitation
  mails (`MemberInvitation`, `WhatsappSignupWelcome`) carry the signed link that
  *is* the proof, and three staff alerts go to configured addresses. (Both
  invitation mails went later — the second in step 6, the first when it was
  retired — leaving the two plus the staff alerts.)
- **The web sign-up stays trusted at creation**
  (`RegisterAdminAccount`, and `akop:setup`'s support account): an unverified one
  would leave somebody who forgets their new password with no recovery and, until
  step 3, no other way in. They go with their doors in step 6.
- **No address can be removed from the profile yet.** Until handset sign-in
  exists, an account whose address is removed cannot sign in with its password.

### Losing the handset

1. **With a live session:** pair the new handset (`profile.whatsapp.pairing.store`
   and `PAREAR`, which already move the number). Then revoke — the change of
   number is a trigger — and release the lines the person owned (see *The
   business line is the login handset*).
2. **No session, a verified address:** a signed, single-use link to it opens
   *Vincule seu novo número*, which still ends in an inbound code from the new
   handset. The link alone signs nobody in — an inbox is not an account.
3. **Neither:** not recoverable by self-service, and the product says so where
   the address is offered. Support cannot do it either: rewriting somebody's
   identity is the class of act `GuardSupportSession` refuses throughout a
   visit. If that ever needs an answer it is a spec of its own.

## What degrades, and to what

Found by grep, not recalled:

| Site | With no verified address |
|---|---|
| `User::sendPasswordResetNotification()` | sends nothing; the screen answers the same |
| `SendSellerConnectLink` (`members.whatsapp-link`) | the team screen shows the signed link to copy and share instead of mailing it |
| `ReportAgendaDuplicates` (`Mail::to($seller->email)`) | that seller is skipped |
| `CheckWhatsAppTokens` (admins' addresses) | admins without one are skipped; if **no** admin of the organization has one, that is reported to us — a token alert that reaches nobody is the outage it exists to announce |
| Weekly digest, pulse alerts | unchanged; they go to configured staff addresses, not to users |
| Member list, layout header | the number, through `PhoneNumber::display()` |
| `ProfileUpdateRequest` | `email` nullable; `NormalizesEmail` already handles whatever is present |

## Migrations

One concern each, on `pgsql_migrations`, no `down()`:

1. `add_sessions_revoked_at_to_users_table`
2. `make_email_nullable_on_users_table`
3. the grandfathering `UPDATE` (positive criterion above)
4. `whatsapp_onboardings`: delete rows still mid-script, then drop `email` and
   `business_number_confirmed` (two migrations if the project's one-concern rule
   is read strictly — the delete is a backfill, the drop is a schema change)

`users` and `whatsapp_onboardings` are both outside RLS, so none of these has a
tenant question.

## Order

1. **Revocation** (stamp, middleware, triggers, profile button). First, because
   no new way in may exist before a way to end what it grants.
2. **Nullable address**, `mailableAddress()`, the verify flow, the degraded
   sites.
3. **Handset sign-in**: unbound challenge, notice, `ENCERRAR`, hardened refusal.
   It can ship beside the existing login with nothing removed.
4. **The move** (`MoveToOrganization`, the `RemoveMember` changes, `TROCAR`).
   Before the doors close, because once bare `ENTRAR` is the only way to start,
   the mistaken sign-up becomes the common failure and this is its remedy.
5. **The line rule** (the check in `ConnectWhatsappAccount`, the member list on
   the team screen, `pairSeller()` out, the release on a number change). After
   the move, because it adds a refusal to it; before the doors close, because
   the sign-up's "NÃO" starts pointing at it.
6. **Closing the doors**: script, web sign-up, join form,
   `members.store`, and the two-doors wording. The only step visitors notice;
   last, so everything it sends people to already works.

## Tests — each goes red when its subject is removed

- **An unbound challenge is answered only from a verified handset.** Drop the
  `forWhatsappNumber()` resolution and it fails.
- **An answered challenge cannot be rebound** by a second confirmation.
- **A hardened account is not signed in by an unbound challenge.** Drop the
  `wantsWhatsappTwoFactor()` check and it fails.
- **Revocation ends a session that predates it, including one with no stamp.**
  Remove the middleware and it fails. Call `$this->app['auth']->forgetGuards()`
  between revocation and assertion — the guard memoises the user.
- **`ENCERRAR` revokes and `sair` does not** — `sair` still reaches
  `AssistantIntent::Stop`.
- **The notice is metered** under its own feature, through the real send action,
  the way `WhatsAppUsageMeterTest` drives sends.
- **An unverified address receives nothing**, reset included. Drop the check in
  `mailableAddress()` and it fails.
- **The assistant answers a seller with no address and with an unconfirmed one.**
- **No route creates an account from an address**, and `OnboardingStep` has no
  e-mail and no business-number case.
- **A sign-up completes on the name.** One message after `ENTRAR`, the account
  exists, the handset is bound, and the reply offers the connection — for a
  founder and for a joiner. Put an extra step back into the script and it fails.
- **A conversation redelivered after completion creates nothing twice**, with the
  one question that is left (`last_wa_message_id`).
- **A known sender's `ENTRAR <code>` never reaches the classifier.** Remove the
  branch and it goes back to being answered as ordinary text.
- **`TROCAR` does nothing without a live pending request**, and a second one
  after the first has run does nothing either (`Cache::pull()`; redeliver the
  webhook payload to prove it).
- **The leaving rule**: a salesperson moves; an administrator with another
  administrator moves; the only member moves; the sole administrator of an
  organization with other people is refused; an organization that would be left
  empty while it has a connected `WhatsappAccount` is refused. Each refusal
  leaves the account exactly where it was.
- **Join first, remove second.** Make `RemoveMember` throw inside the action and
  assert the person has the handset on the **new** account and the old one still
  exists — never none. Swap the order in the action and it fails.
- **A move ends the old row's sessions**, with the guard forgotten between the
  move and the assertion.
- **Removing a member with no address works** (`releaseIdentity()` on a null
  column), and the team screen still refuses to let a sole administrator remove
  themselves — the exception belongs to the move alone.
- **The revoked link is re-read at `TROCAR`**, not trusted from the question
  ten minutes earlier.
- **A different number is refused before anything is kept.** Connect a number
  that is not the person's login handset and assert no token, no
  `whatsapp_numbers` row, no `subscribed_apps` call and no import job. Move the
  check after `subscribeApp()` and it fails. The Graph answers go through the one
  reassignable closure of `FakesWhatsAppGraph`, because a `['*' => …]` stub would
  keep the first answer and pass against the wrong one.
- **Both spellings of a Brazilian mobile pass** (with and without the 9th digit).
- **With no number reported by the popup**, the connection passes only if the
  WABA holds one that matches the login handset.
- **A connection never rewrites the login handset.** The regression that
  motivated the rule: remove the `pairSeller()` deletion and a mismatch that
  somehow reached the claim would lock the person out.
- **The administrator's screen connects only their own number**, and the member
  list offers the action only to members with a verified handset.
- **A person who owns a connected line cannot move**, and a change of login
  number releases the lines they owned.
- **A contract test**, in the spirit of `TenancyContractTest` and
  `EmailNormalizationContractTest`: under `app/`, a `Mail::to()` whose argument
  is a user or a user's `email` is refused unless it goes through
  `mailableAddress()` or is on an excused list with its reason (the two above).
  An absence is not reviewable; a list is.

The unbound challenge runs in the webhook with no tenant. That is correct for
the reason `ChallengeWhatsappLogin::confirm()` already gives: `users` is outside
RLS, and the handset lookup is the only read.

## Done looks like

- Somebody with no e-mail creates an account on WhatsApp, signs in on the web,
  uses the assistant and the customer screen, and is not asked for an address
  until checkout.
- `ENCERRAR` ends every session of an account that has no
  password.
- Somebody who signed up by mistake, or to try it, sends the invitation's
  `ENTRAR <code>` from the same handset, answers `TROCAR`, and is in the
  inviter's team — with nothing of the old organization visible and nothing of
  it deleted.
- A seller's WhatsApp Business line is always the number they sign in with: an
  administrator picks the member from the team list, and a connection to any
  other number is refused before AKOP keeps a byte of it.
- An account with the hardened mode signs in exactly as it does today, and the
  WhatsApp button does not get it in.
- Checkout, when it is built, sends people through *add and verify* without
  inventing a second flow.

## Not in scope

- Checkout, and the user-or-organization billing address.
- Passkeys or TOTP for the hardened mode.
- Support-assisted recovery of a lost number.
- Anyone without WhatsApp. The product is not for them.
- Bringing the old organization's data along on a move, merging organizations,
  or one person belonging to two. The model stays one person, one organization.
- Nested organizations (head office and branches). Nothing in the schema models
  a parent.
