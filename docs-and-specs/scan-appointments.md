# Agreed visits and meetings on the agenda

**Status: built 2026-11-10 and deployed; waiting for the after-audit (step 4).** The
count passed its gate, 19 real agreed appointments against a stop at 5, and it changed
the design (below). The owner decided to build the same day. `RecordAppointments` is the
writer and `ScanAppointmentsTest` holds every rule below; each was broken once to see its
test go red. Split out of
[`scan-entry-quality.md`](scan-entry-quality.md), "What is left", item 2.

## Step 1: the count

Read-only, over the two test lines, the last 90 days, the simulated customers left out.
Two searches, one on meeting words and a wider one on hours, found 283 messages. The
reader was the agent that wrote this spec. It had seen the prompt, but the questions are
about the messages, not the prompt, and the result is far from the gate on either side.

| | Count |
|---|---|
| Agreed by both sides, with a day | 19 |
| of which agreed at least a day ahead | 4 |
| Doubtful | 5 |
| Cancelled or declined after being proposed or agreed | 9 |
| Since the scan began (2026-10-23): agreed appointments | 4 |
| of which the scan wrote anything | 1, as a promise, with the right day and hour |

The first search found only half of them: an appointment is often arranged with an hour
and a yes, with no meeting word. Read 19 as a lower bound.

What it changes:

- **These lines can measure this, unlike the scan's precision.** They hold enough agreed
  appointments for this one question, so the after-audit in step 4 can run on them.
- **Cancelling is about half as common as agreeing.** "Moving and cancelling" below is
  the core of the design.
- **Most appointments are agreed the same day, hours ahead.** The 07:00 digest gains from
  the 4 agreed days ahead. For the rest, what is gained is the hour on the day's agenda, a
  smaller win. This is the main input to step 2.
- **One message can name several days.** The design must allow several events out of one
  message, and the same-customer-same-day check is what keeps a re-read from repeating
  them.
- **Proposals that were refused are frequent traps**, and so are open invitations. The
  rule that a proposal needs an answer agreeing to it is what keeps these out.

## Why

The conversation scan (`RecordPendingRequests`) writes tasks and promises. It never
writes an event, so a visit or a call both sides agreed to reaches the agenda only when
somebody types it.

| Where | What happened |
|---|---|
| Local simulation, 2026-11-09 | 4 written appointments, 3 reads each: 2 of 12 reads made a task, 0 made an event |
| Production simulation, on written conversations | Of 4 appointments, one visit arrived, as a task with its hour. Two visits left nothing. The call left only "Enviar o link do Meet", dated the day after the call |
| Production, all organizations | No `agenda_entries` row of kind `event` exists, typed or scanned |
| Production, last 90 days | 35 WhatsApp messages contain a meeting word (broad search, not judged). Step 1 below judged a wider search |

What the seller loses is concrete. The 07:00 digest is the one place the product speaks
first, and on the morning of the visit it says nothing about it. An agreed visit is also
the strongest buying signal a conversation carries, and today it lives only in the
seller's head.

The 35 was the number to doubt, since it came from a word search. Step 1 replaced it
with a judged count.

## Why this is not one more line in the prompt

An event is the most expensive kind to get wrong, because a seller acts on it: they drive
to the customer. It also differs from a task in three ways the scan does not handle today.

1. **It needs a day somebody said.** A task with no date falls back to three days
   (`DEFAULT_DUE_DAYS`). A visit "um dia desses" has no day. Giving it one invents an
   appointment, and `StoreAgendaEntryRequest` already refuses an event with no date for
   that reason.
2. **It changes after it is written.** Visits get moved later or cancelled. The scan can
   only move an entry *earlier* (`bringForward()`, which refuses later dates on purpose
   so a re-read "domingo" cannot walk an entry forward). It can never remove an entry.
   A visit cancelled after it was written would stay on the agenda and show up on the
   morning digest as if it were on.
3. **It is over when its moment passes.** Nothing needs building for this part:
   `scopeOnTheDayOf()` shows an event only on its own day, it can never be done
   (`completable()`), and `FollowUpQueue` reads only tasks and promises. The rule to
   keep is that no new code may treat an event as late.

## The design

### One more answer in the same call

The scan answers an "appointments" list in the call it already makes, so there is no
second model call, the same way highlights joined it. Each item has these fields:

- `title`: what happens, short enough for a phone, e.g. "Visita para medir o galpão" or
  "Call com o diretor da Bianca".
- `when`: the day and hour, copied verbatim, e.g. "amanhã às 9h" or "quarta às 15h". It
  must never be converted to a date.
- `quote` and `message`: the words that *agree* to it, and the number of that message.
  A proposal nobody answered is not an appointment ("passo aí amanhã?" with no reply).
  Neither is an invitation left open ("pode vir quando quiser").
- `duplicate_of`: the label of an event already on the agenda, the same mechanism tasks
  use.

### What PHP checks before writing

Nothing is written that PHP cannot stand behind, the same rule highlights follow:

- **The quote is in the message it cites, word for word.** `ConversationHighlight::quotes()`
  is the check to reuse.
- **The day comes from `Moment::parse($when, $sentOn)`, counted from the day the cited
  message was sent.** It never comes from the model and never from today. Counting from
  the message is what makes a re-read sentence land on the same day every time, so
  moving an event in either direction is safe, which it is not for tasks.
- **No day, no event.** It does not fall back to a guess and does not become a task. The
  hour is optional, and an event with no hour is an all-day line.
- **A day in the past is not written.** "Como foi a reunião de ontem" is history. A day
  past `MAX_DEADLINE_DAYS` is also refused, for the roll-forward reason that constant
  gives.
- **The same customer, day and hour already on the agenda is a duplicate.** That is a
  fourth signal next to the three `alreadyOnTheAgenda()` has, and the only one that is a
  fact rather than a judgement. It also catches an event the seller typed through the
  assistant before the scan read the conversation.
- Colleague threads write no events. Only tasks come out of them (README, "Colleague
  conversations").

### Moving and cancelling

Built on the agenda list the model already sees: an event there is marked "(evento)"
and keeps its A label, so no second list was needed. It may answer
`rescheduled: [{entry, when, message}]` and `cancelled: [{entry, message}]`, shaped like
highlights' `resolved`, with these rules:

- **The cited message must be newer than the event's own source message.** Time passing
  is not evidence, and neither is the old sentence read again.
- **Either side may move or cancel.** A seller writing "vou ter que remarcar" counts.
  This is unlike highlights, where only the customer's words resolve one.
- **Only an event the scan wrote, still live, is touched.** One a person typed is the
  person's. If a message contradicts it, the scan writes nothing and the seller sees
  the message.
- **A cancelled event is soft-deleted** (owner, 2026-11-10: removal, with a bar). README's
  fence "Letting the scan close what it opened" says why that does not reopen it for
  tasks and promises.
- **A message that already made an event never makes another.** Without this, the old
  sentence read again would put a moved or removed slot back.
- **`changed_by_interaction_id` holds the message that moved or called it off.** No
  screen shows it. It exists because a removal by the scan otherwise looks exactly like
  one by the seller, and the after-audit has to tell them apart.

### The task beside it

The simulated call left a task with a guessed date ("Enviar o link do Meet", D+3) that
belongs before an appointment written in the same conversation. The proposed rule: when
one reading writes an event, a task from that reading whose day was *guessed* is due no
later than the event's day. A date somebody said is never moved.

It is cheap, but it is a guess about which tasks belong to the appointment, so it is
**not built**. It ships only if the after-audit (step 4) shows the cap would have been
right more often than wrong. The simulation still shows the defect: the link task came
out dated two days after the call in both reads.

## Order of work

1. **The before-count, read-only. Done 2026-11-10; the result is at the top.** Take the WhatsApp messages of the last 90 days
   on the two test lines that match a meeting word, leaving the simulated customers out.
   A reader who has not seen the prompt marks each one:
   - Is it an appointment both sides agreed to, with a day? (yes / no / doubtful)
   - What day and hour?
   - Was it later moved or cancelled in the messages?
   - What did the scan write for it: nothing, a task, or a task dated after it?

   The tally keeps ids and verdicts only, never the words. **Fewer than 5 real agreed
   appointments stops this spec here.** Those lines then cannot measure it, and it
   waits for a seller's conversations like the scan's precision does.
2. **The owner decides**, with that count in hand, whether to build.
3. **Build** what "The design" says. **Done 2026-11-10.** The synthetic cases v1 to v6
   from the 2026-11-09 simulation are a defect check run before merging, not the audit:
   written cases pass where real ones do not (`scan-entry-quality.md`). 28 written
   conversations, 2 reads each, against the real model locally:
   - the 4 agreed appointments became an event in all 8 reads, with the right day and
     hour;
   - the visit agreed and then called off, the one already over and the open invitation
     produced nothing;
   - "posso te ligar amanhã?" / "Pode" became an event with no hour;
   - tasks and promises came out as in the earlier rounds.
4. **The after-audit**, over the first 30 days in production, or over the step 1 set
   replayed through the new scan locally if 30 days hold too few. A replay must leave out
   nothing from step 1's list of cancellations and declines: those are where precision
   is lost. The bar, written now
   and before any result:
   - **At least 3 of every 4 events written are right**: agreed by both sides, the right
     day, and the right hour when one was said. Doubtful does not count as right.
   - **No event for something already cancelled or already past** when it was written.
   - **No change** to an event the seller typed.
   - **None moved or removed without a message that moves or calls it off.** Read from
     `changed_by_interaction_id` (owner, 2026-11-10, the condition for letting the scan
     remove an event).
   - **At least half** of the step 1 appointments become an event. The baseline is 0, so
     this is the gain, and it is not traded for precision.
   - **Tasks and promises do not get worse.** The prompt is longer, and the 16-entry
     audit of `scan-entry-quality.md` is the comparison.

   **Interim, 2026-11-19, not the audit:** in its first 9 days the scan wrote 2 events,
   both right, with the day and hour agreed. Tasks and promises in the same period came out
   20 of 30 right, against 8 of 16 before
   ([`scan-entry-quality.md`](scan-entry-quality.md), "The second audit").

   Missing the bar retires the feature to a fence in README's "Planned improvements",
   the way the shadow memory went. It is not rewritten into a second attempt.

## Costs and what it does not do

- No new model call. The prompt grows by one section and one list, and every scan pass
  pays for it. Read the change in `usage_events` for `UsageFeature::PendingRequest`
  after step 4, not before.
- Nothing is sent to the customer, and no confirmation is asked. The event is a line on
  the seller's own agenda that they can delete. Deleting it is a disagreement `known()`
  remembers.
- It does not sync to Google or Outlook. When [`calendar-sync.md`](calendar-sync.md) is
  built, these events will be the first thing worth pushing, which is one more reason to
  get the precision right first.
