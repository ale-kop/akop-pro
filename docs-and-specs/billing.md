# Billing

**Status: prices decided and on the landing page; nothing is charged yet.**
The first paying organizations get their plan assigned by hand. No meter, no
checkout and no invoice exist, and none should be built before there is
somebody to invoice. This replaces "an allowance of AI actions" (decided
2026-09-03), which was demoted and is kept below as fair use.

## What is decided

**The price follows the connected WhatsApp numbers, never the features or the
people** (`marketing/landing.blade.php`, `#planos`; `PublicPagesTest` pins the
numbers):

| Plan | Numbers | Monthly | Annual |
|---|---|---|---|
| Solo | 1 | R$ 99 | R$ 990 |
| Dupla | 2 | R$ 179 | R$ 1.790 |
| Equipe | up to 5 | R$ 390 | R$ 3.900 |
| Número adicional | each from the 6th, on Equipe | R$ 69 | R$ 690 |
| Personalizado | many | sob consulta | — |

- **Annual is always monthly × 10**, with no exception.
- **Web users are unlimited, and every plan has every feature.**
- **A number is a person.** Each seller signs in from their own handset and
  that handset is their line, so "1 / 2 / 5 pessoas" and "1 / 2 / 5 números"
  are the same count. The landing says numbers; the extra number is a line
  on the Equipe card rather than a card of its own.
- **Three or four people buy Equipe.** Dupla plus extra numbers is not
  offered: the extra price starts at the 6th.
- **Why numbers.** The assistant answers from AKOP Pro's own number to each
  paired handset. Since 2026-10-01 that is a billed service message, and it is
  the cost that scales with phones, not with customers or logins. "Só eu / meu
  time" is also how a buyer reads it at once.
- **These are launch hypotheses.** They have changed several times since
  October. Early customers keep the price they joined at.

**Rejected, and not to be revisited without new information:**

- **Per-seat pricing.** The owner does not want it.
- **Billing on `usage_events.cost_micros`.** That column is our provider cost,
  not a price. An invoice built on it exposes margin, moves when Anthropic
  reprices, and moves when *we* change a prompt. The classifier's instructions
  grew 58% in one week once, and that would have read as a price rise to every
  customer.
- **Per-analysis credits or packs** (2026-09-04). A counter people ration is a
  counter on the feature that builds the habit.

## Deferred, not dropped

- **Fair use on AI actions.** The old headline allowance survives as a ceiling
  sized so almost nobody sees it. If it is built, the unit is a
  **person-initiated action, never a model call**: `briefing`,
  `recommendation`, `customer_answer`. `conversation_insight` (fired when a
  customer writes), `pending_request` (the scan) and `assistant_intent` (every
  message, "obrigado" included) are the cost of doing business. Counting them
  would drain an organization's allowance because its customers were chatty.
  The discriminator is a method on `UsageFeature`, beside `kind()` and
  `payer()`, with a test pinning the list. Otherwise the next feature added
  starts consuming every customer's allowance the day it ships.
- **Bands of clientes ativos** (90-day window, settled 2026-09-04; the
  qualifying act is proposed, not decided). It is the meter that would charge
  for the automatic per-customer costs. It was left out of the launch because
  nothing meters it and soft-launch volume does not need it. Before
  introducing it, count per organization the customers with a person-initiated
  act in the last 90 days, and see whether that separates organizations at all.
  The raw customer count is not a candidate: the webhook and the import write
  it.

## What is open

1. **Checkout and who is billed.** An e-mail becomes mandatory at checkout,
   through the *add and verify* flow that already exists (README, "The e-mail
   is optional, and counts only once verified"). **Decided 2026-11-10: it is
   the organization's address**, so a fiscal document does not leave with a
   seller. Still open under it: the payment processor, which nothing in the
   repo has chosen, and the e-mail's place on the organization (there is no
   such field yet).
2. **Per-seller attribution. Built 2026-11-10.** `usage_events.user_id` is now
   whoever asked, and otherwise whose work it is (`Measured`'s docblock,
   AGENTS.md "Usage metering"). Rows written before the deploy keep a null
   wherever a queue ran them, and cannot be backfilled, so a per-seller figure
   is honest only from the deploy onwards. What is left is the report that
   reads it, which belongs with the checkout.
3. **The period and the limit.** **The period is monthly (decided 2026-11-10)**;
   whether it is the calendar month or a per-organization anchor is still open. What happens at a limit is also open, with one
   constraint: silence from the assistant reads as broken, so somebody past a
   ceiling gets an answer, never nothing. Overage is graceful: never block
   creating a customer; warn in the app and move up on the next invoice. A
   failed call follows `RecordWhatsAppUsage`'s precedent: it fires after the
   failure check, so a refused send is not billed.

## Invariants for any screen built here

- **Never one blended total.** "What AKOP Pro charges you" and "what Meta
  charges you for your own WABA's traffic" are two people's invoices.
  `OrganizationUsage` has no `total()` on purpose, and an organization shown
  the two added together would reasonably conclude AKOP Pro is billing them
  for their own WhatsApp bill.
- **Two currencies, never converted.** Prices are in reais. The AI cost
  underneath is in dollars and never appears on an invoice.
- `usage_events` is already billing-grade: per organization under RLS, indexed,
  cost frozen at write time with `price_version`, and `invocation_id` unique so
  a retry cannot count twice. An organization-facing screen is a plain query
  inside the tenant, with no `SECURITY DEFINER` door.
