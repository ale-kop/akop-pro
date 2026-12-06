# What the conversation scan writes to the agenda

**Status: open, 2026-11-19.** The dates are done (below) and the precision is not: the
second audit (below) scored 22 of 32 with one attribution error, under the bar. It is
the next front, and it comes before any new notice. Already shipped on the way: a commitment still open no
longer gets a second line (`RecordPendingRequests::stillWaiting()`).

## Why

`RecordPendingRequests` turns conversations into tasks and promises, and every
proactive feature reads those rows. On 2026-11-08 an agent judged the 16 automatic
entries of the previous 30 days against the raw messages, on customers whose
messages are all on the two test lines. The seller's deletions were included.

| Verdict | Entries |
|---|---|
| Right | 8 |
| Wrong | 7 |
| Doubtful | 1 |

| Wrong, by kind | Entries | What it looks like |
|---|---|---|
| Attribution | 1 | The seller's request to the customer, filed as the seller's task |
| No commitment | 3 | Conversation, a courtesy, or somebody else's promise |
| Already resolved when written | 1 | Done before the entry was created |
| Title unfaithful | 2 | A title the messages do not support |

**The dates are the sharper finding.** 14 of the 16 were the three-day fallback
(`RecordPendingRequests::DEFAULT_DUE_DAYS`), 2 were said by somebody, and 0 were
wrong. In 3 of the 14 the person meant "now" ("agora", "daqui a pouco"), and the
entry says three days from now.

Read it as a signal: 16 entries, about 10 customers, on lines that are not sales lines.
It is still the only measurement there is.

The result stopped a feature: "Novo para hoje" had a bar of 12 of 16 right and no
attribution error, and it is not built (`proactive-notices.md`, §5).

## What is already done

- `agenda_entries.due_quoted` records whether a date was said, and
  `AgendaEntry::dueWasGuessed()` reads it. Rows from before 2026-11-08 are all
  false, because nothing recorded it.
- The 07:00 digest lists a guessed date with no "atrasada" or "não veio".
- A guessed date is never late, on any screen (owner, 2026-11-09). `AgendaEntry::overdue()`
  says so and `scopeDayWasSaid()` is its query twin, so "Para decidir hoje" asks nothing
  about one. The home shows "Sem prazo combinado", "Me devem" and WhatsApp carry no date,
  and the agenda keeps the day in a neutral colour. A day a person sets counts as said.
- "Agora", "daqui a pouco" and the like are today (`DueDate::TODAY_PHRASE`, whole
  phrases only) and the prompt lists them as deadlines. **To verify at the next audit:**
  whether the model copies them, which no test can show, and whether a "now" that was
  done in minutes and never ticked becomes noise the next morning, since it now counts
  as late. A prompt change is an extraction change, so the measurement rule below applies.

- A part of the day no longer hides the date, and a weekday of next week is that weekday
  (2026-11-09, found by the simulation below). "Amanhã de manhã", "hoje à noite" and "até o
  fim do dia" fell to the three-day guess; "semana que vem na terça" was read as the
  coming Tuesday. `DueDate::parse()` only for the part of the day, so a typed task still
  keeps those words and the assistant still answers "sem prazo" for them.
- "Essa semana" and "até o fim da semana" are Friday (owner, 2026-11-09): today on a
  Friday, the coming Friday on a weekend. `DueDate::THIS_WEEK_PHRASE`, whole phrases only.

- A bare hour still ahead when it was said is that day (2026-11-19, found by the audit
  below). An hour said alone ("18h") got the three-day guess with 18:00 attached.
  `Moment::parseSaidAt()` is the rule, shared with the appointment scan, which already
  read hours this way.

## The second audit, 2026-11-19

Same method and the same bar as the first, over every automatic entry from 2026-11-08 to
2026-11-18, with the simulated customers left out. All 19 customers' WhatsApp rows are on
the two test lines. There were 37 entries. 5 could not be judged, because their messages
were deleted with "Pessoal" (see the end of this section). The reader was the agent that
fixed the defect below. It had not read the scan's prompt.

| Verdict | Tasks and promises | Events |
|---|---|---|
| Right | 20 | 2 |
| Wrong | 6 | 0 |
| Doubtful | 4 | 0 |

| Wrong, by kind | Entries | What it looks like |
|---|---|---|
| Attribution | 1 | The line's holder was the buyer, and what the supplier owed was filed as the holder's task |
| No commitment | 2 | A wish read as a request; an announcement read as a promise |
| Title unfaithful | 3 | A title the messages do not support |
| Already resolved when written | 0 | Several were answered minutes *after* the entry, which is the scan working |

**22 of 32 is 69%, and there is one attribution error, so the bar is not met** and "Novo
para hoje" stays unbuilt. The first audit had 8 of 16 right. The rate went up, but neither
corpus is a sales corpus. So the comparison says little.
Nothing about the prompt changes on this result, under the measurement rule below.

What the audit adds:

- **The attribution error has a shape.** The line's holder was the buyer, and the
  counterpart was selling. The scan assumes the line owner is the one selling. A seller's
  real line holds suppliers too. A second case of this shape would justify fixing it.
- **Dates.** 7 of the 30 tasks and promises had a date somebody said, and 2 of those were
  wrong. One was an "agora" inside a wish, which is the case the first audit asked about:
  it became due today and late the next morning. The other was a weekday of the next week
  read as the coming one, written before the seller's-line rule of 2026-11-10. Two dates
  said were missed: one in a language the parser does not read, and the bare hour, now
  fixed. 23 were guesses.
- **Both events were right**: the day and the hour as agreed, and no hour where none was
  said. This is early evidence for step 4 of
  [`scan-appointments.md`](scan-appointments.md), not that audit.
- **"Pessoal" left the scan's entries behind.** The 5 entries that could not be judged
  are on a chat that was marked personal. Its messages were deleted, but the
  tasks the scan wrote from them stayed, each quoting the deleted words. `MarkChatPersonal`
  now deletes them too (2026-11-19). The 5 already on production are not reached by that
  fix, because their `interaction_id` is already null. Removing them is a write, which
  is the owner's decision.

## What is left

1. **The scan's precision**, by the four kinds of error above. Only real sales
   conversations can measure it. Two audits on the test lines are done: 8 of 16 right,
   then 22 of 32. A third on those lines adds nothing.
2. **An agreed visit or meeting mostly becomes no entry.** The scan writes tasks and
   promises, never an event: of 4 written appointments read 3 times each, 2 of the 12 reads
   produced a task and none an event. One read made a task to send the call's link dated
   the day after the call. In production no agenda entry of kind `event` exists at all,
   and 35 WhatsApp messages in the last 90 days mention a meeting word on a broad search.
   Teaching the scan this is a widening, so the measurement rule below applies. Its own
   spec, with the bar written down first: [`scan-appointments.md`](scan-appointments.md),
   built 2026-11-10 and waiting for its after-audit.

## The simulation of 2026-11-09, and what it does not show

On the owner's go-ahead, since no seller's conversations are available. 36 written sales
conversations, with the expected entries written down before the run and without
reading the prompt, aimed at the four kinds of error plus real commitments. Each ran
three times through the real `RecordPendingRequests`, locally, in a transaction rolled
back. 108 reads, cents.

| | Result |
|---|---|
| Entries that should not exist | 0 |
| Expected entries written | 57 of 60 (3 are the visit, by design above) |
| Date said but read as a guess, before the fix | 10 |
| Same, after the part-of-day fix | 4 (3 are "essa semana", fixed since; 1 the model left out a date) |

**The zero is not a precision of 100%.** On real conversations the same scan was wrong in
7 of 16. The written cases reproduced every error kind and the scan avoided all of them,
which is what happened to `akop:eval-scan`, at 39/39 against a real 10%: a written case
is clear, and a real chat is not. So this justified no prompt change and closes nothing.
What it is good for is what it found: a defect in PHP, which behaves the same on any text.

**A second, harder round the same day** changed nothing about that. 28 cases written to be
messy (a retracted decision, a forwarded third party's promise, irony, a bot's auto-reply,
life noise, audios with no text, several subjects at once), 84 reads. No entry was wrong
apart from one case: on a chat that was all audios, 2 of 3 reads wrote a task saying the
request is in the audios, which is true and useless. 36 of 36 expected entries came out.

**In production too, on the owner's authorization (2026-11-09).** 22 of those conversations
were written on the owner's account so they can be seen on screen: 22 customers named
"(simulado)", no phone, messages carrying `metadata.simulated`, none in `MessageLog`. The
scan read them on its own schedule and wrote 16 entries, all as expected, and 8 deals
nobody asked for. Two of the 4 appointments became nothing, and one more only a task to send
the link, dated after the call. **They stay, on purpose** (owner, 2026-11-10: on the owner's own
account they do no harm). They enter the 07:00 digest and "Para decidir hoje", and any count
of users' answers has to leave them out.

**Do not run a third.** Two rounds and 192 reads say the scan handles what a person can
write down clearly, and nothing about the 7 of 16. Only real conversations can add to that.

## How to measure it

The rule, from the ficha's failure: **audit real output against the raw messages
before and after changing an extraction**, with the categories and the bar written
down first. A synthetic eval is not the audit: one passed 39/39 where the real
rate was 10%, and replaying a real failure on the old prompt did not reproduce it.

The audit that produced these numbers, so it can be repeated: for each automatic
entry of the period, on customers whose WhatsApp rows are all on the line owner's
lines, export the entry, 8 messages before its source and the following ones, plus
the customer's whole history. An agent that has not seen the prompt then answers
three questions for each: is the commitment real, is it filed against the right
person, and was the date said (said / not said / wrong). Doubtful does not count as
right. The bar: 3 in 4 right and no attribution error.

**The data limit is the real obstacle.** The test lines are not sales lines, so a rate
measured there says little about selling. A second measurement wants a seller's real
conversations, and that needs their consent: a WhatsApp message's words are its line owner's
(AGENTS.md).

## Then

Only after this holds does "Novo para hoje" come back. Its design is kept in
`proactive-notices.md`, §5.
