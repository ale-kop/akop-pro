# Mixed WhatsApp business portfolios have no fix action

**Status: open, and no longer growing.** Since 2026-11-28 Embedded Signup only
renews lines already connected through Coexistence — a new number connects
through the direct connection ([`done/direct-connection-for-every-number.md`](done/direct-connection-for-every-number.md)).
A renewal is still a full Embedded Signup, so it can land in a wrong portfolio,
but only an existing line can be affected.

Embedded Signup lets whoever runs it pick a fresh personal Meta Business
Portfolio instead of the company's own — silently, with no error from Meta.
`WhatsappAccount::hasMixedBusinessIds()` / `primaryBusinessId()` catch this
after the fact by comparing `business_id` across the organization's WABAs: the
Embedded Signup completion toast turns into a warning
(`EmbeddedSignupController::finish()`), and `/organizacao` shows a "Portfólio
diferente" badge next to the affected number
(`organization/partials/number-list.blade.php`).

**Comparison needs two WABAs, so the first connection is compared to nothing** —
and the first is precisely the one most likely to land in a personal portfolio
created on the spot. There is no reference to check it against automatically, so
`/organizacao` prints the portfolio id next to each number's WABA: a human can
match it against Meta Business Manager by eye, which is the only verification
available before a second connection exists. The connect card also says, before
the popup opens, which account to use — Meta will ask for a Facebook login, and
it has to be one that administers the company's portfolio.

**None of this offers a way to fix it.** Detection stops at the badge — there
is no in-app action, and correcting it today means the customer manually
finding the WABA in Meta Business Manager and moving it to the right
portfolio, entirely outside this app.

**Where to touch, when the time comes.** Two directions, and it is worth
checking which Meta actually exposes before committing to either: a direct
link from the badge into Meta Business Manager's WABA-transfer flow, or — if
the Graph API allows reassigning a WABA's portfolio programmatically — a
guided re-run of Embedded Signup with the correct portfolio pre-selected.
