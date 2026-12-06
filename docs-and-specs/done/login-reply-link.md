# Signing in from the handset — the reply that brings the person back

> **Delivered 2026-11-26 (merge `6eb1b2e`). A historical document:** it shows
> the intent and the decisions of the time, roast included. The current
> behaviour is in [`README.md`](../../README.md#signing-in-from-the-handset--entrar-com-whatsapp)
> ("Signing in from the handset" and "The sign-up ends with a sign-in link")
> and in `AGENTS.md`. Where they disagree with this file, they win.

## The problem

"Entrar com WhatsApp" on a phone takes the person out of the browser: the
`wa.me` link opens WhatsApp with `LOGIN <código>` prefilled, they send it, and
then nothing happens *where they are*. The answer is recorded silently, the
browser tab sits frozen in the background, and the "Novo acesso confirmado"
notice only goes out when that tab wakes up and polls. The person is left in
WhatsApp, looking at silence, with no way back but finding the tab by hand.

When the tab is in a browser that is not the phone's default — Instagram's or
Facebook's in-app browser, a link opened from an e-mail app — there is often no
obvious way back to it at all.

## What was considered and refused

**"The button asks for a message with a sign-in link."** Refused, for four
reasons, each sufficient:

- the browser would have to name the account (a number field), which makes
  AKOP Pro's number send messages to any number anybody types — a spam
  amplifier, a cost per attempt, a quality-rating risk and account enumeration;
- a message we start is outside the 24h window, so it needs a template; login
  content is the AUTHENTICATION category, billed per attempt and built around a
  code, not a free URL;
- from a computer it signs the *phone* in, not the screen the person is at;
- it turns a bearer link into the everyday way in.

**A reply that only says "go back".** A plain link to the site does not help
the case above: it opens the default browser, which does not hold the
challenge, so the person lands on "volte à aba onde você começou" — exactly
where they could not get to. Refused by the owner (2026-11-26): the customer
must not be limited by which browser they started in.

## The design

When a correct `LOGIN <código>` arrives for an **unbound** challenge (signing
in from the handset alone), AKOP Pro answers in the same conversation, at once:

> Código confirmado. A tela do AKOP Pro já vai abrir sozinha.
> Se ela não abrir, toque para entrar: https://akop.pro/login/link/…
> Não foi você? Responda ENCERRAR.

- The link is the existing `MagicLoginLink` — fifteen minutes, single use, the
  GET only shows "Entrar", the POST redeems, refused for an unpaired handset and
  for the hardened mode. It signs in **whichever browser it opens in**.
- **Two doors, each good once.** The tab that opened the challenge still
  completes on its own poll; the link is independent of it. Neither spends the
  other: on Android the backgrounded tab can complete while the person is still
  in WhatsApp, and a link that died then would put them back where they started.
- **The reply is the announcement.** It goes out when the code is answered,
  which is earlier than today's notice (sent when the tab polls), so a relayed
  code is heard about sooner. The tab's completion no longer sends a notice of
  its own — one message per sign-in, as today.
- Free-form, from the assistant's number, inside the window the person just
  opened. Metered under `UsageFeature::AccessNotice`, as the notice is.

## Roast, 2026-11-26: what changed

Each claim checked against the code before being accepted.

1. **A redelivered webhook would send the reply twice.** — *Rejected for the
   unbound path, with evidence:* `ChallengeWhatsappLogin::answer()` records the
   answer with `Cache::add`, so a second delivery of the same `LOGIN` returns
   null and nothing is dispatched. The reply hangs off that `add()` succeeding,
   which is what makes it once-only. The **bound** path (`confirm()` for the
   hardened mode) does re-stamp `whatsapp_login_confirmed_at` on every delivery
   and would duplicate — which is one more reason it gets no reply (point 5).

2. **`ENCERRAR` does not kill a link that has not been used yet.** — *Accepted.*
   `RevokeSessions` writes `sessions_revoked_at` and rotates `remember_token`;
   neither touches a token sitting in the cache. A link forwarded to somebody,
   and the victim answering `ENCERRAR` to the reply, would still leave fifteen
   minutes in which the forward signs in. Fix: the token stores when it was
   issued, and `MagicLoginLink::user()` refuses one issued at or before the
   account's `sessionsRevokedAt()`. It applies to the sign-up's link too, which
   had the same gap.

3. **The magic link was documented as the sign-up's one-off** ("Notice links
   carry no credential, by decision… the magic link stays the sign-up's
   one-off", README). — *Accepted as a deliberate change, by the owner's
   decision above.* The README is rewritten to say there are two places that
   mint it, and why each is acceptable. Notice links about customers still
   carry no credential; that part of the decision is untouched.

4. **Redeeming the link announces again — two messages per sign-in.** —
   *Accepted as the cost of the one new risk.* The only thing this adds to the
   threat model is the link being forwarded within its fifteen minutes. The
   notice at redemption ("Novo acesso… ENCERRAR") is what tells the victim when
   that happens, so `MagicLoginController::store()` keeps sending it. The
   common case (the tab completes) stays at one message; the link case is two.

5. **The hardened mode (password, then handset) has the same silence.** —
   *Accepted as a known gap, left out on purpose.* A link there would walk past
   the password, and the mode's whole README section is the decision that
   nothing is ever sent on that path (`WhatsappTwoFactorTest` asserts it). The
   person typed their password in that browser, so they know which one to go
   back to. Likewise, a hardened account answering an *unbound* code gets no
   reply: no session is granted, and the tab sends them to the password form.

6. **Desktop: the phone gets a link it did not need.** — *Accepted, handled in
   the copy.* The first line says the screen opens by itself; the link is
   offered as the fallback, not the instruction.

7. **Cost abuse by answering many codes.** — *Rejected.* A reply needs a live
   challenge answered from a verified handset, which is the attacker's own, and
   answers are already capped at ten per handset per ten minutes, silently
   past it (`ANSWERS_PER_HANDSET`). Same exposure as the notice had.

8. **Link previews spending the token.** — *Rejected.* `SendWhatsAppMessage`
   sends `preview_url: false`, and a GET spends nothing anyway.

## Done means

- A correct unbound `LOGIN` from a verified, non-hardened handset dispatches
  one reply carrying a working `/login/link/{token}` and `ENCERRAR`.
- The tab's completion sends no notice; the link's redemption does.
- A redelivered `LOGIN`, a wrong code, an unknown number and a hardened account
  get no reply.
- A link issued before `ENCERRAR` signs nobody in.
- The tab and the link each sign in once, independently.
- README's handset sign-in and sign-up link sections describe this.
