# What we are working on

One file per thing we intend to do. **The top of this folder is the queue; the
archive is [`done/`](done/)** — if a file is listed here, it is still work; if
it has shipped, its behaviour lives in [`../README.md`](../README.md), which
describes the product as it stands, and the file itself sits in `done/` as a
historical record.

That is the whole rule, and it is what makes opening this folder worth anything:
whatever is listed is what somebody would pick up next. Read the file before
starting — each one carries what it costs, what it breaks, what was already
tried and what "done" looks like, so the work does not begin by re-deriving the
reasoning from the code.

| Spec | Status |
|---|---|
| [Silence alert](silence-alert.md) | Open — product feature |
| [Mixed WhatsApp business portfolios](mixed-whatsapp-portfolios.md) | Open, no longer growing — Embedded Signup only renews since 2026-11-28 |
| [Billing](billing.md) | Prices decided and on the landing; nothing charged yet. Per-seller attribution built 2026-11-10; checkout open |
| [Calendar sync — Google & Outlook](calendar-sync.md) | Open — product feature |
| [Read-only MCP server (Claude, ChatGPT)](mcp-spec.md) | Draft 2026-09-28 — awaiting review |
| [One customer ficha — phase 1](customer-ficha.md) | Phase 1 closed 2026-11-07: context assembly kept, durable facts retired; kept for a second attempt on sales conversations |
| [One section about the customer — phase 2](customer-ficha-phase-2.md) | Step 1 built 2026-11-11 (one "Quem é" drawn by the conversation read, briefing retired, "Reler do zero"); step 2 on in production since 2026-11-12 by the owner's decision, over gate B's unmet benefit row — what is left is the gate on a real sales corpus |
| [What the conversation scan writes to the agenda](scan-entry-quality.md) | Next front — 8 of 16 entries right, 14 of 16 dates invented; comes before any new notice |
| [Agreed visits and meetings on the agenda](scan-appointments.md) | Built 2026-11-10; deploy, then the after-audit (step 4) decides whether it stays |
| [Proactive notices — phase 1](proactive-notices.md) | Rebuilt 2026-11-08 after the roast; Links shipped and proven; "What is left" at the top is the checklist. Read the numbers from 2026-11-22 |

The ones in [Where we stopped](../README.md#where-we-stopped) are the
ones that are live right now; the rest of this list is queued behind them.

## When one closes

Move whatever the code now needs to keep doing into the README section
documenting that feature — the behaviour is the record of how things work, and
it belongs where somebody reading the code will find it. Then **move the file to
[`done/`](done/)** and remove its row from the table above, in the same commit.

`done/` is the archive, and it exists for two reasons. Code cites specs —
docblocks, `AGENTS.md`, migrations that can never be edited again — and a
deleted file turns every one of those into a dead link. And a spec keeps what
nothing else does: the roast, and why each finding was accepted or refused.

What it must never become is a second answer to the code. So every file moved
there opens with a notice, written in the same commit:

> **Delivered YYYY-MM-DD (merge `<hash>`). A historical document:** it shows the
> intent and the decisions of the time. The current behaviour is in `<README
> section>`. Where they disagree with this file, they win.

**References follow the file.** In the same commit, every citation of the
spec outside this folder — docblocks, `config/`, `AGENTS.md`, the README — is
changed to its `done/` path (`grep -rn "docs-and-specs/<name>.md"`). Migrations
are the exception: they are never edited once deployed, so theirs keep the old
path, and a reader finds the file under the same name in `done/`.

Never edit a file in `done/` to bring it up to date; the README is what moves.

The exception is an item **decided against**, which also leaves this folder but
does not disappear: it goes to [Planned
improvements](../README.md#planned-improvements) as a fence. It is not work, so
it does not belong in a queue; it is worth keeping, because a rejected idea with
no record gets re-derived from the code every few months.

## Where things live

- **[`../README.md`](../README.md)** — how the product works today.
- **[Where we stopped](../README.md#where-we-stopped)** — which of these
  are live right now, and nothing more.
- **[What the product answers, and what it does
  not](../README.md#what-the-product-answers-and-what-it-does-not)** — the
  coverage map. A gap there is not yet a spec: it is something nobody has
  weighed, and it becomes a file here on the day somebody does.
- **[`../AGENTS.md`](../AGENTS.md)** — the rules for writing code in this repo.

`check-anchors.py` in this folder verifies a Markdown file's internal links.
