# Silence alert

**Status: open** — a product feature, not technical debt.

It is item 02 on the landing page and priority 1 of the OPC framework: *detect
cooling-off patterns before the customer disappears — a drop in response speed, a
change in tone, time without contact — and warn in time to react*. Anchored in the
product's thesis: a customer does not leave over price, they leave because they
were forgotten, and the blind spot is the 60–120 days after the sale.

**The feature itself is not implemented.** One narrow signal exists since the
home's "Para decidir hoje": `FollowUpQueue::silentDeals()` asks about an open
negotiation a week without a word. It covers deals only, by time alone, and
says nothing about the post-sale months, response speed or tone that this spec
is about. Beyond it there is the raw data in `interactions`, and the table
below is a **recipe for whoever implements it**, not a ready API:

| Signal | How we would read it | What exists today |
|---|---|---|
| We spoke and it did not arrive | `Interaction::scopeFailed()` | The scope exists (`app/Models/Interaction.php`), **with no caller at all** — left for the future |
| It arrived and was not read | `deliveryStatus() === Delivered` | The method exists, used **only** in the timeline to draw a message's badge |
| It was read and they did not reply | `Read`, with no `direction: in` afterwards | Nothing |

The difference in altitude matters: the badge answers *"what happened to this
message?"*, with the interaction already in hand. Silence is a question about a
whole conversation — *"what was this customer's last inbound message, and what
came after it?"* — and calls for a per-customer sweep, date comparison and
cross-referencing of direction.

And the receipts are the **smallest** of the inputs. What holds up most of the
feature is already recorded without depending on them: `occurred_at` (Meta's time,
not ours), `metadata->direction` and the `(customer_id, occurred_at)` index are
enough for time without contact and response speed. What is missing is comparing
the speed against the customer's own history, and reading tone — AI work, in line
with the other analyses, and no longer blind to what carries the most tone now
that voice notes arrive transcribed (see
[Attachments](../README.md#attachments)).

Two caveats for whoever implements it:

- **Do not treat "unread" as cooling off.** Plenty of people reply without
  opening, and WhatsApp only sends `read` when read receipts are turned on —
  alerting on the absence of `read` would produce false alarms for anyone who
  disabled the feature.
- **Connection silence ≠ customer silence.** If the integration has dropped (see
  the section above), *every* customer looks like they are cooling off at the same
  time. The number's health check exists now (`WhatsappNumber::silentSince()`) —
  whoever implements this alert should exclude, or at least separately flag,
  customers whose number is itself already reported silent, or the alert becomes
  mass noise exactly when the system is blind. A number read by the direct connection has the
  same question with a different answer: `whatsapp_linked_device_events` holds
  every `connected`, `disconnected` and `breaker_open` with its time, and the
  periods between them are when it was listening. A customer quiet only while
  the device was down is not quiet.

**How it reaches the salesperson is already decided** (2026-08-12): a WhatsApp
message from AKOP Pro's own number (`WHATSAPP_PHONE_NUMBER_ID`, through
`SendWhatsAppMessage::handle()`) — "it has been a while since you talked to
Fulano" — not an e-mail and not a badge waiting to be noticed on a screen nobody
opened. This is the sending the product does, and the counterpart of
[not replying to customers from inside the app](../README.md#replying-to-a-customer-from-inside-akop-pro-is-not-the-plan).
Two things follow for whoever builds it:

- **it is addressed to a `User`, not to a `Customer`.** It must not go through
  `SendWhatsAppMessage::from()`, or `RecordOutboundMessage` opens a customer whose
  phone number is the salesperson's own, once per nudge;
- **it is the part of the product that Meta's pricing change actually touches.**
  From 2026-10-01 an API reply inside the 24h window is billed as a Service
  Message, and a bot reply is necessarily an API send. Reply volume is the cost
  driver, not how many messages the salesperson forwards — receiving is free.
